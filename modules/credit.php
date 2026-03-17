<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['username'];
$is_admin = isAdmin(); // Check if user is admin

// Initialize variables
$customer_details = null;
$customer_sales = [];
$grouped_sales = [];

// View Customer Details
if (isset($_GET['id'])) {
    $customer_id = intval($_GET['id']);
    
    // Fetch customer details
    $stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $stmt->execute([$customer_id]);
    $customer_details = $stmt->fetch();
    
    if ($customer_details) {
        // Calculate total credit balance from sales
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0) as total_credit FROM sales 
                               WHERE credit_customer_id = ? AND payment_status = 'credit'");
        $stmt->execute([$customer_id]);
        $total_credit = $stmt->fetchColumn();
        $customer_details['total_credit'] = $total_credit ?: 0;
        
        // Fetch customer's credit sales with items
        $stmt = $pdo->prepare("SELECT 
            s.id as sale_id,
            s.invoice_no,
            s.total_amount,
            s.payment_status,
            s.credit_due_date,
            s.created_at,
            s.credit_notes,
            si.product_id,
            si.quantity,
            si.unit_price,
            si.total_price as item_total,
            COALESCE(p.name, 'Deleted Product') as product_name,
            p.barcode,
            p.unit_type
        FROM sales s 
        LEFT JOIN sale_items si ON s.id = si.sale_id
        LEFT JOIN products p ON si.product_id = p.id
        WHERE s.credit_customer_id = ? AND s.payment_method = 'credit'
        ORDER BY s.created_at DESC");
        $stmt->execute([$customer_id]);
        $customer_sales = $stmt->fetchAll();
        
        // Group sales by invoice for display
        foreach ($customer_sales as $sale) {
            $invoice_no = $sale['invoice_no'];
            if (!isset($grouped_sales[$invoice_no])) {
                $grouped_sales[$invoice_no] = [
                    'sale_id' => $sale['sale_id'],
                    'invoice_no' => $sale['invoice_no'],
                    'total_amount' => $sale['total_amount'],
                    'payment_status' => $sale['payment_status'],
                    'credit_due_date' => $sale['credit_due_date'],
                    'created_at' => $sale['created_at'],
                    'items' => []
                ];
            }
            
            // Only add item if there is a product_id
            if (!empty($sale['product_id'])) {
                $grouped_sales[$invoice_no]['items'][] = [
                    'product_name' => $sale['product_name'] ?: 'Product',
                    'quantity' => $sale['quantity'] ?: 0,
                    'unit_price' => $sale['unit_price'] ?: 0,
                    'item_total' => $sale['item_total'] ?: 0,
                    'barcode' => $sale['barcode'] ?: 'N/A',
                    'unit_type' => $sale['unit_type'] ?: 'pcs'
                ];
            }
        }
        
        // Clean up any empty items arrays
        foreach ($grouped_sales as $invoice_no => $sale_data) {
            if (empty($sale_data['items'])) {
                $grouped_sales[$invoice_no]['items'][] = [
                    'product_name' => 'Sale Items',
                    'quantity' => 1,
                    'unit_price' => $sale_data['total_amount'],
                    'item_total' => $sale_data['total_amount'],
                    'barcode' => 'N/A',
                    'unit_type' => 'item'
                ];
            }
        }
    }
}

// Handle payment received
if (isset($_POST['mark_paid'])) {
    $customer_id = intval($_POST['customer_id']);
    $payment_amount = floatval($_POST['payment_amount']);
    $payment_note = $_POST['payment_note'] ?? '';
    $print_receipt = isset($_POST['print_receipt']) ? true : false;
    
    try {
        $pdo->beginTransaction();
        
        // Get current balance
        $stmt = $pdo->prepare("SELECT credit_balance FROM customers WHERE id = ?");
        $stmt->execute([$customer_id]);
        $customer = $stmt->fetch();
        
        if (!$customer) {
            throw new Exception("Customer not found!");
        }
        
        if ($payment_amount > $customer['credit_balance']) {
            throw new Exception("Payment amount exceeds credit balance!");
        }
        
        // Generate receipt number
        $receipt_no = 'PAY-' . date('Ymd') . '-' . str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        
        // Update customer credit balance
        $stmt = $pdo->prepare("UPDATE customers SET credit_balance = credit_balance - ? WHERE id = ?");
        $stmt->execute([$payment_amount, $customer_id]);
        
        // Get all pending credit sales for this customer (FIFO - oldest first)
        $stmt = $pdo->prepare("SELECT id, total_amount FROM sales 
                               WHERE credit_customer_id = ? AND payment_status = 'credit' 
                               ORDER BY created_at ASC");
        $stmt->execute([$customer_id]);
        $pending_sales = $stmt->fetchAll();
        
        $remaining_payment = $payment_amount;
        
        // Apply payment to oldest sales first
        foreach ($pending_sales as $sale) {
            if ($remaining_payment <= 0) break;
            
            if ($sale['total_amount'] <= $remaining_payment) {
                // Full payment for this sale
                $stmt = $pdo->prepare("UPDATE sales SET payment_status = 'completed' WHERE id = ?");
                $stmt->execute([$sale['id']]);
                $remaining_payment -= $sale['total_amount'];
            } else {
                // Partial payment
                $stmt = $pdo->prepare("UPDATE sales SET total_amount = total_amount - ? WHERE id = ?");
                $stmt->execute([$remaining_payment, $sale['id']]);
                $remaining_payment = 0;
            }
        }
        
        $pdo->commit();
        
        $_SESSION['message'] = "Payment of " . $currency_symbol . " " . number_format($payment_amount, 2) . " recorded successfully!";
        
        // Redirect to payment receipt if print option is checked
        if ($print_receipt) {
            header('Location: payment_receipt.php?receipt=' . $receipt_no . '&customer_id=' . $customer_id . '&amount=' . $payment_amount);
            exit();
        } else {
            header('Location: credit.php?id=' . $customer_id);
            exit();
        }
        
    } catch(Exception $e) {
        $pdo->rollBack();
        $_SESSION['error'] = "Error recording payment: " . $e->getMessage();
        header('Location: credit.php?id=' . $customer_id);
        exit();
    }
}

// Handle delete customer (ONLY ADMIN CAN DELETE) - WITH FULL HISTORY AND REDIRECT
if (isset($_GET['delete_customer']) && $is_admin) {
    $customer_id = intval($_GET['delete_customer']);
    
    if (isset($_GET['confirm']) && $_GET['confirm'] == 'yes') {
        try {
            $pdo->beginTransaction();

            // 1. Get all sales of this customer
            $stmt = $pdo->prepare("SELECT id FROM sales WHERE credit_customer_id = ?");
            $stmt->execute([$customer_id]);
            $sales = $stmt->fetchAll(PDO::FETCH_COLUMN);

            // 2. Delete sale_items for each sale
            if (!empty($sales)) {
                $placeholders = implode(',', array_fill(0, count($sales), '?'));
                $stmt = $pdo->prepare("DELETE FROM sale_items WHERE sale_id IN ($placeholders)");
                $stmt->execute($sales);
            }

            // 3. Delete sales
            $stmt = $pdo->prepare("DELETE FROM sales WHERE credit_customer_id = ?");
            $stmt->execute([$customer_id]);

            // 4. Delete customer
            $stmt = $pdo->prepare("DELETE FROM customers WHERE id = ?");
            $stmt->execute([$customer_id]);

            $pdo->commit();

            $_SESSION['message'] = "Customer and all associated history deleted successfully!";
            
            // IMPORTANT: Redirect to main credit page, not to the deleted customer
            header('Location: credit.php');
            exit();

        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['error'] = "Error deleting customer: " . $e->getMessage();
            header('Location: credit.php');
            exit();
        }
    } else {
        $_SESSION['confirm_delete_customer'] = $customer_id;
        header('Location: credit.php?confirm_delete_customer=' . $customer_id . '&id=' . $customer_id);
        exit();
    }
}

// Fetch all customers with their credit balance
$customers = $pdo->query("
    SELECT c.*, 
           COALESCE((SELECT SUM(total_amount) FROM sales 
                     WHERE credit_customer_id = c.id AND payment_status = 'credit'), 0) as total_credit
    FROM customers c 
    WHERE c.is_credit_customer = 1 OR c.id IN (SELECT DISTINCT credit_customer_id FROM sales WHERE credit_customer_id IS NOT NULL)
    ORDER BY c.name ASC
")->fetchAll();

// Settings for currency
$currency_symbol = 'PKR';
try {
    $stmt_set = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol'");
    $res = $stmt_set->fetch();
    if($res) $currency_symbol = $res['setting_value'];
} catch(Exception $e) {}

// Check for messages
$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);

// Check for confirmations
$confirm_delete_customer = $_GET['confirm_delete_customer'] ?? $_SESSION['confirm_delete_customer'] ?? 0;
if ($confirm_delete_customer) unset($_SESSION['confirm_delete_customer']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Credit Management | POS System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8f9fc; font-family: 'Inter', sans-serif; }
       .top-navbar {
            background: #3B82F6; 
            padding: 10px 25px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 2px 10px rgba(59, 130, 246, 0.3);
            color: white;
        }
        .content-wrapper { padding: 25px; }
        .card { border: none; border-radius: 12px; box-shadow: 0 0.15rem 1.75rem 0 rgba(58, 59, 69, 0.1); }
        .card-header { background-color: #fff; border-bottom: 1px solid #e3e6f0; font-weight: bold; color: #4e73df; padding: 15px 20px; }
        
        /* Customer Sidebar List */
        .customer-list { max-height: 70vh; overflow-y: auto; border-radius: 0 0 12px 12px; }
        .customer-item { border-left: 4px solid transparent; transition: 0.2s; cursor: pointer; }
        .customer-item:hover { background-color: #f8f9fc; }
        .customer-item.active { border-left: 4px solid #4e73df; background-color: #f1f3f9; }
        
        /* Professional Gradient Card */
        .balance-card { 
            background: linear-gradient(135deg, #4e73df 0%, #224abe 100%); 
            color: white; 
            border: none; 
            border-radius: 12px;
            padding: 20px;
        }
        .invoice-badge { 
            background: #eef2ff; 
            color: #4338ca; 
            border: 1px solid #c7d2fe; 
            padding: 3px 8px; 
            border-radius: 6px; 
            font-weight: 600; 
            font-size: 0.8rem; 
        }
        
        .table thead th { 
            background-color: #f8f9fc; 
            color: #4e73df; 
            font-size: 0.75rem; 
            text-transform: uppercase; 
            letter-spacing: 0.05em; 
            border: none; 
        }
        
        .alert { animation: slideDown 0.5s; }
        @keyframes slideDown {
            from { transform: translateY(-100%); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        
        /* Delete Modal */
        .modal-content { border-radius: 12px; }
        .modal-header { border-radius: 12px 12px 0 0; }
        
        /* Item list styling */
        .item-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .item-list li {
            font-size: 0.8rem;
            padding: 2px 0;
            border-bottom: 1px dotted #eee;
        }
        .item-list li:last-child {
            border-bottom: none;
        }
        
        /* Admin badge */
        .admin-badge {
            background: #ffc107;
            color: #000;
            font-size: 0.7rem;
            padding: 2px 5px;
            border-radius: 3px;
            margin-left: 5px;
        }
        
        /* Action buttons */
        .action-btn {
            margin: 0 2px;
        }
        
        /* Customer row with delete button */
        .customer-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
        }
        
        .delete-customer-btn {
            opacity: 0.7;
            transition: opacity 0.2s;
        }
        
        .delete-customer-btn:hover {
            opacity: 1;
        }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include '../includes/sidebar.php'; ?>

    <div class="flex-grow-1">
        <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">Credit Panel</h5>
                    </div>
                    <div class="d-flex align-items-center gap-3">
                        <div class="text-end border-end pe-3">
                            <small class="d-block opacity-75"><?php echo date('l, d M'); ?></small>
                           
                        </div>
                        <div class="rounded-circle bg-white text-primary d-flex align-items-center justify-content-center" style="width: 35px; height: 35px;">
                            <i class="fas fa-user-circle fa-lg"></i>
                        </div>
                    </div>
                </nav>

        <div class="content-wrapper">
            <!-- Messages -->
            <?php if ($message): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <i class="fas fa-check-circle me-2"></i><?php echo $message; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            
            <?php if ($error): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <i class="fas fa-exclamation-triangle me-2"></i><?php echo $error; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="row">
                <div class="col-lg-4">
                    <div class="card shadow mb-4">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h6 class="m-0">Customers</h6>
                            <input type="text" id="custSearch" class="form-control form-control-sm w-50" placeholder="Search...">
                        </div>
                        <div class="card-body p-0">
                            <div class="list-group list-group-flush customer-list" id="customerList">
                                <?php foreach ($customers as $c): ?>
                                <div class="list-group-item list-group-item-action customer-item <?php echo (isset($customer_details) && $customer_details['id'] == $c['id']) ? 'active' : ''; ?>">
                                    <div class="customer-row">
                                        <a href="credit.php?id=<?php echo $c['id']; ?>" class="text-decoration-none flex-grow-1" style="color: inherit;">
                                            <div>
                                                <h6 class="mb-0 fw-bold"><?php echo htmlspecialchars($c['name']); ?></h6>
                                                <small class="text-muted"><i class="fas fa-phone-alt me-1"></i><?php echo $c['phone'] ?? 'No phone'; ?></small>
                                            </div>
                                        </a>
                                        <div class="d-flex align-items-center">
                                            <span class="badge <?php echo ($c['total_credit'] ?? 0) > 0 ? 'bg-danger' : 'bg-success'; ?> rounded-pill me-2">
                                                <?php echo $currency_symbol; ?> <?php echo number_format((float)($c['total_credit'] ?? 0), 0); ?>
                                            </span>
                                            <?php if ($is_admin): ?>
                                            <button class="btn btn-sm btn-danger delete-customer-btn" 
                                                    data-bs-toggle="modal" 
                                                    data-bs-target="#deleteCustomerModal<?php echo $c['id']; ?>"
                                                    title="Delete Customer">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Delete Modal for each customer -->
                                <?php if ($is_admin): ?>
                                <div class="modal fade" id="deleteCustomerModal<?php echo $c['id']; ?>" tabindex="-1">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0">
                                            <div class="modal-header bg-danger text-white">
                                                <h5 class="modal-title"><i class="fas fa-exclamation-triangle me-2"></i>Delete Customer</h5>
                                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body p-4">
                                                <p>Are you sure you want to delete <strong><?php echo htmlspecialchars($c['name']); ?></strong>?</p>
                                                
                                                <p class="fw-bold text-dark">This action cannot be undone!</p>
                                            </div>
                                            <div class="modal-footer bg-light">
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                <a href="credit.php?delete_customer=<?php echo $c['id']; ?>&confirm=yes" class="btn btn-danger">
                                                    <i class="fas fa-trash me-1"></i> Yes, Delete
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-8">
                    <?php if ($customer_details): ?>
                    <div class="row g-3 mb-4">
                        <div class="col-md-7">
                            <div class="card shadow h-100 p-3 d-flex flex-row align-items-center">
                                <div class="bg-primary text-white rounded-circle p-3 me-3">
                                    <i class="fas fa-user fa-2x"></i>
                                </div>
                                <div>
                                    <h4 class="mb-0 fw-bold"><?php echo htmlspecialchars($customer_details['name']); ?></h4>
                                    <p class="text-muted mb-0 small"><?php echo $customer_details['address'] ?? 'No address provided'; ?></p>
                                    <p class="text-muted mb-0 small"><i class="fas fa-phone-alt me-1"></i><?php echo $customer_details['phone'] ?? 'No phone'; ?></p>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-5">
                            <div class="balance-card">
                                <small class="text-white-50">Current Outstanding Balance</small>
                                <h2 class="fw-bold mb-1"><?php echo $currency_symbol; ?> <?php echo number_format((float)($customer_details['total_credit'] ?? 0), 2); ?></h2>
                                
                                <?php if (($customer_details['total_credit'] ?? 0) > 0): ?>
                                <button class="btn btn-sm btn-light fw-bold text-primary mt-2 w-100" data-bs-toggle="modal" data-bs-target="#paymentModal">
                                    <i class="fas fa-plus-circle me-1"></i> Receive Payment
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <span><i class="fas fa-history me-2"></i>Purchase History (Credit)</span>
                            <span class="badge bg-primary"><?php echo count($grouped_sales); ?> invoices</span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-4">Date</th>
                                            <th>Invoice #</th>
                                            <th>Items</th>
                                            <th>Due Date</th>
                                            <th>Status</th>
                                            <th class="text-end pe-4">Total</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($grouped_sales)): ?>
                                            <tr><td colspan="7" class="text-center py-4 text-muted">No credit purchase history found.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($grouped_sales as $invoice => $data): 
                                                $is_overdue = false;
                                                if (!empty($data['credit_due_date'])) {
                                                    $due_date = new DateTime($data['credit_due_date']);
                                                    $today = new DateTime();
                                                    $is_overdue = $due_date < $today && $data['payment_status'] == 'credit';
                                                }
                                            ?>
                                            <tr>
                                                <td class="ps-4 small"><?php echo date('d-M-Y', strtotime($data['created_at'])); ?></td>
                                                <td>
                                                    <span class="invoice-badge"><?php echo $invoice; ?></span>
                                                </td>
                                                <td class="small">
                                                    <?php if (!empty($data['items'])): ?>
                                                        <ul class="item-list">
                                                            <?php 
                                                            $display_count = 0;
                                                            foreach ($data['items'] as $item): 
                                                                if ($display_count >= 3) break;
                                                            ?>
                                                                <li>
                                                                    • <?php echo htmlspecialchars($item['product_name']); ?> 
                                                                    (x<?php echo $item['quantity']; ?>)
                                                                </li>
                                                            <?php 
                                                                $display_count++;
                                                            endforeach; 
                                                            ?>
                                                            <?php if (count($data['items']) > 3): ?>
                                                                <li class="text-muted">+<?php echo count($data['items']) - 3; ?> more items</li>
                                                            <?php endif; ?>
                                                        </ul>
                                                    <?php else: ?>
                                                        <span class="text-muted">Items not available</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="small">
                                                    <?php if (!empty($data['credit_due_date'])): ?>
                                                        <span class="<?php echo $is_overdue ? 'text-danger fw-bold' : ''; ?>">
                                                            <?php echo date('d-M-Y', strtotime($data['credit_due_date'])); ?>
                                                            <?php if ($is_overdue): ?>
                                                                <span class="badge bg-danger ms-1">Overdue</span>
                                                            <?php endif; ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="text-muted">Not set</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($data['payment_status'] == 'credit'): ?>
                                                        <span class="badge bg-warning">Pending</span>
                                                    <?php elseif ($data['payment_status'] == 'completed'): ?>
                                                        <span class="badge bg-success">Paid</span>
                                                    <?php else: ?>
                                                        <span class="badge bg-secondary"><?php echo $data['payment_status']; ?></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end pe-4 fw-bold">
                                                    <?php echo $currency_symbol; ?> <?php echo number_format((float)($data['total_amount'] ?? 0), 2); ?>
                                                </td>
                                                <td class="text-center">
                                                    <!-- SIRF PRINT SLIP BUTTON -->
                                                    <a href="credit_receipt.php?invoice=<?php echo $invoice; ?>" class="btn btn-sm btn-info action-btn" title="Print Slip">
                                                        <i class="fas fa-print"></i> Print
                                                    </a>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <?php else: ?>
                    <div class="card shadow h-100 d-flex flex-column align-items-center justify-content-center p-5 text-center text-muted">
                        <i class="fas fa-user-check fa-4x mb-3 opacity-25"></i>
                        <h4>Select a Customer</h4>
                        <p>Choose a customer from the left list to manage their credit and view purchase history.</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Payment Modal -->
<?php if ($customer_details && ($customer_details['total_credit'] ?? 0) > 0): ?>
<div class="modal fade" id="paymentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content border-0">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="fas fa-money-bill-wave me-2"></i>Receive Payment</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form action="credit.php?id=<?php echo $customer_details['id']; ?>" method="POST">
                <div class="modal-body p-4">
                    <input type="hidden" name="customer_id" value="<?php echo $customer_details['id']; ?>">
                    <div class="text-center mb-4">
                        <small class="text-muted">Current Outstanding Balance</small>
                        <h3 class="fw-bold text-danger"><?php echo $currency_symbol; ?> <?php echo number_format((float)($customer_details['total_credit'] ?? 0), 2); ?></h3>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Payment Amount *</label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text bg-white"><?php echo $currency_symbol; ?></span>
                            <input type="number" name="payment_amount" step="0.01" 
                                   class="form-control" 
                                   placeholder="0.00" 
                                   max="<?php echo $customer_details['total_credit']; ?>" 
                                   min="0.01" 
                                   required 
                                   autofocus>
                        </div>
                        <small class="text-muted">Maximum: <?php echo $currency_symbol; ?> <?php echo number_format($customer_details['total_credit'], 2); ?></small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Payment Note (Optional)</label>
                        <input type="text" name="payment_note" class="form-control" placeholder="e.g. Received cash / Bank transfer">
                    </div>
                    
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="mark_paid" class="btn btn-primary px-4 fw-bold">
                        <i class="fas fa-check me-1"></i> Record Payment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
    // Search Filter
    $("#custSearch").on("keyup", function() {
        var value = $(this).val().toLowerCase();
        $("#customerList .customer-item").filter(function() {
            $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
        });
    });
    
    // Auto close alerts after 5 seconds
    setTimeout(() => {
        document.querySelectorAll('.alert').forEach(alert => {
            alert.classList.remove('show');
            setTimeout(() => alert.remove(), 300);
        });
    }, 5000);
</script>
</body>
</html>