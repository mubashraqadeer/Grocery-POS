<?php
require_once '../config.php';

if (!isLoggedIn() || (!isAdmin() && !isCashier())) {
    header('Location: ../index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['username'];

// --- PROCESS SALE SUBMISSION ---
if (isset($_POST['complete_sale'])) {
    $cart = $_SESSION['cart'] ?? [];
    
    if (empty($cart)) {
        $_SESSION['error'] = "Cart is empty!";
        header("Location: pos.php");
        exit();
    }
    
    try {
        $pdo->beginTransaction();
        
        // Calculate totals
        $subtotal = 0;
        foreach ($cart as $item) {
            $subtotal += $item['total'];
        }
        
        // Get tax rate
        $tax_rate = 0;
        $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'tax_rate'");
        $tax_rate = floatval($stmt->fetchColumn() ?: 0);
        
        $tax = ($subtotal * $tax_rate) / 100;
        $grand_total = $subtotal + $tax;
        
        // Generate UNIQUE and SHORT invoice number
        $date = date('ymd');
        $random = mt_rand(1000, 9999);
        
        $invoice_no = 'INV-' . $date . '-' . $random;
        
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sales WHERE invoice_no = ?");
        $stmt->execute([$invoice_no]);
        $count = $stmt->fetchColumn();
        
        $attempts = 0;
        while ($count > 0 && $attempts < 5) {
            $random = mt_rand(1000, 9999);
            $invoice_no = 'INV-' . $date . '-' . $random;
            $stmt->execute([$invoice_no]);
            $count = $stmt->fetchColumn();
            $attempts++;
        }
        
        if ($count > 0) {
            $time = date('His');
            $invoice_no = 'INV-' . $date . '-' . substr($time, -4);
        }
        
        $payment_method = $_POST['payment_method'];
        $amount_paid = $_POST['amount_paid'] ?? $grand_total;
        $change_amount = max(0, $amount_paid - $grand_total);
        $customer_name = !empty($_POST['customer_name']) ? $_POST['customer_name'] : 'Walk-in Customer';
        
        $payment_status = 'paid';
        $credit_customer_id = null;
        $credit_due_date = null;
        $credit_notes = null;
        
        if ($payment_method == 'credit') {
            $payment_status = 'credit';
            $credit_due_date = date('Y-m-d', strtotime('+30 days'));
            $credit_notes = $_POST['credit_notes'] ?? 'Credit sale';
            
            if (!empty($_POST['customer_name']) && $_POST['customer_name'] != 'Walk-in Customer') {
                $stmt = $pdo->prepare("SELECT id FROM customers WHERE name = ? AND is_credit_customer = 1");
                $stmt->execute([$_POST['customer_name']]);
                $existing_customer = $stmt->fetch();
                
                if ($existing_customer) {
                    $credit_customer_id = $existing_customer['id'];
                    $stmt = $pdo->prepare("UPDATE customers SET credit_balance = credit_balance + ? WHERE id = ?");
                    $stmt->execute([$grand_total, $credit_customer_id]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO customers (name, phone, credit_limit, credit_balance, is_credit_customer, created_at) 
                        VALUES (?, ?, ?, ?, 1, NOW())
                    ");
                    $phone = $_POST['customer_phone'] ?? '';
                    $credit_limit = $grand_total * 2;
                    $stmt->execute([$customer_name, $phone, $credit_limit, $grand_total]);
                    $credit_customer_id = $pdo->lastInsertId();
                }
            }
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO sales (
                invoice_no, user_id, subtotal, discount_amount, 
                tax_amount, total_amount, payment_method, payment_status,
                amount_paid, change_amount, customer_name, customer_id,
                credit_customer_id, credit_due_date, credit_notes, created_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, NOW()
            )
        ");
        
        $stmt->execute([
            $invoice_no,
            $user_id,
            $subtotal,
            0,
            $tax,
            $grand_total,
            $payment_method,
            $payment_status,
            $amount_paid,
            $change_amount,
            $customer_name,
            0,
            $credit_customer_id,
            $credit_due_date,
            $credit_notes
        ]);
        
        $sale_id = $pdo->lastInsertId();
        
        $stmt = $pdo->prepare("
            INSERT INTO sale_items (sale_id, product_id, quantity, unit_price, total_price) 
            VALUES (?, ?, ?, ?, ?)
        ");
        
        $stock_stmt = $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?");
        
        $items_for_invoice = [];
        foreach ($cart as $product_id => $item) {
            $stmt->execute([
                $sale_id,
                $product_id,
                $item['quantity'],
                $item['price'],
                $item['total']
            ]);
            
            $stock_stmt->execute([$item['quantity'], $product_id]);
            
            $items_for_invoice[] = [
                'name' => $item['name'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'total' => $item['total']
            ];
        }
        
        $pdo->commit();
        
        unset($_SESSION['cart']);
        
        if ($payment_method == 'credit') {
            $_SESSION['credit_success'] = "Credit sale recorded successfully! Invoice #" . $invoice_no . " has been saved in credit records.";
            header("Location: credit.php" . ($credit_customer_id ? "?id=" . $credit_customer_id : ""));
            exit();
        } else {
            $_SESSION['invoice_data'] = [
                'invoice_no' => $invoice_no,
                'date' => date('Y-m-d H:i:s'),
                'items' => $items_for_invoice,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'grand_total' => $grand_total,
                'payment_method' => $payment_method,
                'amount_paid' => $amount_paid,
                'change_amount' => $change_amount,
                'cashier' => $user_name,
                'customer_name' => $customer_name
            ];
            
            header("Location: receipt.php?invoice=" . $invoice_no);
            exit();
        }
        
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['error'] = "Error processing sale: " . $e->getMessage();
        header("Location: pos.php");
        exit();
    }
}

// --- CART LOGIC ---
if (isset($_GET['action'])) {
    $p_id = $_GET['id'] ?? 0;
    if ($_GET['action'] == 'add' && $p_id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
        $stmt->execute([$p_id]);
        $product = $stmt->fetch();
        if ($product && $product['stock_quantity'] > 0) {
            if (isset($_SESSION['cart'][$p_id])) {
                $_SESSION['cart'][$p_id]['quantity']++;
                $_SESSION['cart'][$p_id]['total'] = $_SESSION['cart'][$p_id]['quantity'] * $_SESSION['cart'][$p_id]['price'];
            } else {
                $_SESSION['cart'][$p_id] = [
                    'name' => $product['name'],
                    'price' => $product['sale_price'],
                    'quantity' => 1,
                    'total' => $product['sale_price']
                ];
            }
        }
        header("Location: pos.php");
        exit();
    }
    if ($_GET['action'] == 'remove' && $p_id > 0) {
        unset($_SESSION['cart'][$p_id]);
        header("Location: pos.php");
        exit();
    }
    if ($_GET['action'] == 'clear') {
        unset($_SESSION['cart']);
        header("Location: pos.php");
        exit();
    }
}

// --- HANDLE BARCODE SCAN (AJAX) ---
if (isset($_POST['scan_barcode'])) {
    header('Content-Type: application/json');
    $barcode = $_POST['barcode'];
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM products WHERE barcode = ? AND stock_quantity > 0");
        $stmt->execute([$barcode]);
        $product = $stmt->fetch();
        
        if ($product) {
            $p_id = $product['id'];
            
            if (isset($_SESSION['cart'][$p_id])) {
                $_SESSION['cart'][$p_id]['quantity']++;
                $_SESSION['cart'][$p_id]['total'] = $_SESSION['cart'][$p_id]['quantity'] * $_SESSION['cart'][$p_id]['price'];
            } else {
                $_SESSION['cart'][$p_id] = [
                    'name' => $product['name'],
                    'price' => $product['sale_price'],
                    'quantity' => 1,
                    'total' => $product['sale_price']
                ];
            }
            
            $cart = $_SESSION['cart'];
            $subtotal = 0;
            foreach ($cart as $item) { $subtotal += $item['total']; }
            
            $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'tax_rate'");
            $tax_rate = floatval($stmt->fetchColumn() ?: 0);
            $tax = ($subtotal * $tax_rate) / 100;
            $grand_total = $subtotal + $tax;
            
            $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol'");
            $currency_symbol = $stmt->fetchColumn() ?: 'PKR';
            
            echo json_encode([
                'success' => true,
                'message' => 'Product added successfully',
                'product' => [
                    'name' => $product['name'],
                    'price' => $product['sale_price']
                ],
                'cart_html' => getCartHTML($cart),
                'totals' => [
                    'subtotal' => number_format($subtotal, 2),
                    'tax' => number_format($tax, 2),
                    'grand_total' => number_format($grand_total, 2),
                    'currency' => $currency_symbol
                ]
            ]);
        } else {
            echo json_encode([
                'success' => false,
                'message' => 'Product not found or out of stock'
            ]);
        }
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'message' => 'Error: ' . $e->getMessage()
        ]);
    }
    exit();
}

function getCartHTML($cart) {
    if (empty($cart)) {
        return '<div class="text-center text-muted py-4">
                    <i class="fas fa-shopping-cart fa-3x mb-3"></i>
                    <p>Cart is empty</p>
                </div>';
    }
    
    $html = '';
    foreach ($cart as $id => $item) {
        $html .= '<div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                    <div>
                        <div class="fw-bold small">' . htmlspecialchars($item['name']) . '</div>
                        <div class="small text-muted">' . $item['quantity'] . ' x ' . number_format($item['price'], 2) . '</div>
                    </div>
                    <div class="text-end">
                        <div class="fw-bold text-primary small">' . number_format($item['total'], 2) . '</div>
                        <a href="pos.php?action=remove&id=' . $id . '" class="text-danger small" onclick="return confirm(\'Remove item?\')"><i class="fas fa-times"></i></a>
                    </div>
                </div>';
    }
    return $html;
}

// --- TOTALS CALCULATION ---
$cart = $_SESSION['cart'] ?? [];
$subtotal = 0;
$tax_rate = 0;
$currency_symbol = 'PKR';

try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    foreach ($stmt->fetchAll() as $row) {
        if ($row['setting_key'] == 'tax_rate') $tax_rate = floatval($row['setting_value']);
        if ($row['setting_key'] == 'currency_symbol') $currency_symbol = $row['setting_value'];
    }
} catch(Exception $e) {}

foreach ($cart as $item) { $subtotal += $item['total']; }
$tax = ($subtotal * $tax_rate) / 100;
$grand_total = $subtotal + $tax;

$categories = $pdo->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();
$products = $pdo->query("SELECT * FROM products WHERE stock_quantity > 0 ORDER BY name ASC")->fetchAll();

$error = $_SESSION['error'] ?? '';
$success = $_SESSION['success'] ?? '';
unset($_SESSION['error'], $_SESSION['success']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>POS System - Barcode Scanner Enabled</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #f8f9fc; font-family: 'Inter', sans-serif; overflow: hidden; }
       .top-navbar {
            background:  #3B82F6;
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

        .pos-wrapper { height: calc(100vh - 4.375rem); display: flex; }
        .product-area { flex: 1; overflow-y: auto; padding: 20px; background: #f4f6f9; }
        .billing-card { width: 380px; background: white; border-left: 1px solid #e3e6f0; display: flex; flex-direction: column; }
        .p-item { border: 1px solid #eee; border-radius: 10px; padding: 12px; text-align: center; background: #fff; cursor: pointer; transition: 0.2s; height: 100%; text-decoration: none; color: inherit; display: block; }
        .p-item:hover { border-color:  #3B82F6; transform: translateY(-3px); box-shadow: 0 4px 12px rgba(0,0,0,0.1); }
        .p-item h6 { font-size: 0.85rem; margin: 5px 0; font-weight: 600; color: #333; height: 35px; overflow: hidden; }
        .p-barcode { font-size: 0.7rem; color: #888; font-family: monospace; display: block; margin-bottom: 4px; }
        .price { color:  #3B82F6; font-weight: bold; font-size: 1rem; }
        .cart-list { flex-grow: 1; overflow-y: auto; padding: 15px; }
        .summary-box { background: #f8f9fc; padding: 20px; border-top: 1px solid #e3e6f0; }
        .cat-badge { padding: 6px 15px; border-radius: 50px; background: #fff; border: 1px solid #ddd; font-size: 0.75rem; cursor: pointer; color: #444; white-space: nowrap; border: none; }
        .cat-badge.active { background:  #3B82F6;; color: white; }
        
        /* Custom alert for credit info */
        .credit-info-alert {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 9999;
            min-width: 300px;
            animation: slideIn 0.5s;
        }

        /* Hidden scanner input */
        #barcodeScanner {
            position: absolute;
            opacity: 0;
            height: 0;
            width: 0;
            pointer-events: none;
        }
        
        .scan-toast {
            position: fixed;
            top: 20px;
            right: 20px;
            background: white;
            border-left: 4px solid #3B82F6;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
            padding: 15px 20px;
            border-radius: 8px;
            z-index: 10000;
            min-width: 300px;
            animation: slideInRight 0.3s;
        }
        
        @keyframes slideInRight {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }
        
        @keyframes slideIn {
            from {
                transform: translateX(100%);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include '../includes/sidebar.php'; ?>

    <div class="flex-grow-1">
        <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">POINT OF SALE</h5>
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

        <!-- Credit info alert from session -->
        <?php if (isset($_SESSION['credit_success'])): ?>
        <div class="credit-info-alert alert alert-success alert-dismissible fade show" role="alert">
            <i class="fas fa-handshake me-2"></i>
            <?php echo $_SESSION['credit_success']; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['credit_success']); ?>
        <?php endif; ?>

        <!-- Hidden barcode scanner input -->
        <input type="text" id="barcodeScanner" autocomplete="off">

        <div class="pos-wrapper">
            <div class="product-area">
                <div class="row g-3 mb-4">
                    <div class="col-md-5">
                        <div class="input-group shadow-sm">
                            <span class="input-group-text bg-white border-end-0"><i class="fas fa-search text-muted"></i></span>
                            <input type="text" class="form-control border-start-0" id="productSearch" placeholder="Search product or scan barcode..." autofocus>
                        </div>
                    </div>
                    <div class="col-md-7">
                        <div class="d-flex gap-2 overflow-auto pb-2" id="catFilters">
                            <button class="cat-badge active" data-filter="all">All Items</button>
                            <?php foreach($categories as $cat): ?>
                                <button class="cat-badge shadow-sm" data-filter="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name']); ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <div class="row row-cols-2 row-cols-md-4 row-cols-lg-5 g-3" id="productGrid">
                    <?php foreach ($products as $product): ?>
                    <div class="col product-card" data-category="<?php echo $product['category_id']; ?>" data-name="<?php echo strtolower($product['name']); ?>">
                        <a href="pos.php?action=add&id=<?php echo $product['id']; ?>" class="p-item shadow-sm">
                            <span class="p-barcode"><i class="fas fa-barcode me-1"></i><?php echo $product['barcode'] ?: 'N/A'; ?></span>
                            <h6><?php echo htmlspecialchars($product['name']); ?></h6>
                            <div class="price"><?php echo $currency_symbol; ?> <?php echo number_format($product['sale_price'], 2); ?></div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="billing-card shadow-lg">
                <div class="p-3 border-bottom d-flex justify-content-between align-items-center bg-white">
                    <h6 class="m-0 fw-bold text-dark"><i class="fas fa-shopping-cart me-2 text-primary"></i>Current Order</h6>
                    <a href="pos.php?action=clear" class="btn btn-sm btn-outline-danger border-0" onclick="return confirm('Clear all items?')"><i class="fas fa-trash"></i></a>
                </div>

                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible fade show m-2 p-2 small" role="alert">
                        <?php echo htmlspecialchars($error); ?>
                        <button type="button" class="btn-close p-2" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <div class="cart-list" id="cartList">
                    <?php if (empty($cart)): ?>
                        <div class="text-center text-muted py-4">
                            <i class="fas fa-shopping-cart fa-3x mb-3"></i>
                            <p>Cart is empty</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($cart as $id => $item): ?>
                        <div class="d-flex justify-content-between align-items-center mb-3 border-bottom pb-2">
                            <div>
                                <div class="fw-bold small"><?php echo htmlspecialchars($item['name']); ?></div>
                                <div class="small text-muted"><?php echo $item['quantity']; ?> x <?php echo number_format($item['price'], 2); ?></div>
                            </div>
                            <div class="text-end">
                                <div class="fw-bold text-primary small"><?php echo number_format($item['total'], 2); ?></div>
                                <a href="pos.php?action=remove&id=<?php echo $id; ?>" class="text-danger small" onclick="return confirm('Remove item?')"><i class="fas fa-times"></i></a>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <form method="POST" action="pos.php" class="summary-box" id="saleForm">
                    <div class="mb-3">
                        <div class="row g-2">
                            <div class="col-6">
                                <input type="text" name="customer_name" class="form-control form-control-sm" 
                                       placeholder="Customer Name" value="<?php echo htmlspecialchars($_POST['customer_name'] ?? ''); ?>">
                            </div>
                            <div class="col-6">
                                <input type="text" name="customer_phone" class="form-control form-control-sm" 
                                       placeholder="Phone (Optional)" value="<?php echo htmlspecialchars($_POST['customer_phone'] ?? ''); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="small mb-3 border-bottom pb-2">
                        <div class="d-flex justify-content-between mb-1">
                            <span>Subtotal</span>
                            <span id="subtotal"><?php echo $currency_symbol; ?> <?php echo number_format($subtotal, 2); ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-1 text-muted">
                            <span>Tax (<?php echo $tax_rate; ?>%)</span>
                            <span id="tax"><?php echo $currency_symbol; ?> <?php echo number_format($tax, 2); ?></span>
                        </div>
                        <div class="d-flex justify-content-between fw-bold fs-5 text-success">
                            <span>Total</span>
                            <span id="grandTotal"><?php echo $currency_symbol . ' ' . number_format($grand_total, 2); ?></span>
                        </div>
                    </div>

                    <div class="mb-3">
                        <select name="payment_method" id="paymentMethod" class="form-select form-select-sm mb-2" required>
                            <option value="cash">Cash Payment</option>
                            <option value="card">Card Payment</option>
                            <option value="credit">Credit</option>
                        </select>
                        
                        <div id="cashAmountDiv" class="mt-2">
                            <label class="small">Amount Paid</label>
                            <input type="number" name="amount_paid" class="form-control form-control-sm" 
                                   step="0.01" min="<?php echo $grand_total; ?>" value="<?php echo $grand_total; ?>">
                            <small class="text-muted">Change will be calculated automatically</small>
                        </div>

                        <div id="creditNotesDiv" class="mt-2" style="display: none;">
                            <label class="small">Credit Notes (Optional)</label>
                            <textarea name="credit_notes" class="form-control form-control-sm" rows="2" placeholder="Enter any notes for credit sale"></textarea>
                        </div>
                    </div>

                    <button type="submit" name="complete_sale" class="btn btn-primary w-100 fw-bold py-2 shadow-sm" 
                            <?php echo empty($cart) ? 'disabled' : ''; ?>
                            onclick="return confirm('Complete this sale?')">
                        COMPLETE SALE <i class="fas fa-check ms-1"></i>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Toast container for scan notifications -->
<div id="scanToast" style="display: none;"></div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
$(document).ready(function() {
    // Focus on search input when page loads
    $('#productSearch').focus();
    
    // Keep scanner input in sync with search field focus
    $('#productSearch').on('focus', function() {
        // When search gets focus, scanner input loses focus but still works
        // Scanner will still work because we're listening to document level
    });

    // Search filter
    $("#productSearch").on("keyup", function() {
        var value = $(this).val().toLowerCase();
        $("#productGrid .product-card").filter(function() {
            $(this).toggle($(this).data('name').indexOf(value) > -1);
        });
    });

    // Category filter
    $("#catFilters button").click(function() {
        $("#catFilters button").removeClass("active");
        $(this).addClass("active");
        var filter = $(this).data("filter");
        if(filter === "all") { 
            $(".product-card").show(); 
        } else { 
            $(".product-card").hide(); 
            $(".product-card[data-category='" + filter + "']").show(); 
        }
    });

    // Handle payment method change
    $('#paymentMethod').change(function() {
        var method = $(this).val();
        if (method === 'cash') {
            $('#cashAmountDiv').show();
            $('#creditNotesDiv').hide();
        } else if (method === 'credit') {
            $('#cashAmountDiv').hide();
            $('#creditNotesDiv').show();
            $('input[name="amount_paid"]').val(<?php echo $grand_total; ?>);
        } else {
            $('#cashAmountDiv').hide();
            $('#creditNotesDiv').hide();
            $('input[name="amount_paid"]').val(<?php echo $grand_total; ?>);
        }
    });

    // Auto-hide alerts after 5 seconds
    setTimeout(function() {
        $('.alert').alert('close');
    }, 5000);

    // --- BARCODE SCANNER FUNCTIONALITY ---
    let scanTimeout;
    let scanBuffer = '';
    
    // Listen for keypress anywhere on document
    $(document).on('keypress', function(e) {
        // Don't interfere with normal typing in search box
        if ($(e.target).is('#productSearch') || $(e.target).is('input')) {
            return;
        }
        
        // Most barcode scanners send an "Enter" key (code 13) after scanning
        if (e.which === 13) {
            e.preventDefault();
            
            const barcode = scanBuffer.trim();
            if (barcode) {
                processBarcode(barcode);
            }
            
            // Clear buffer
            scanBuffer = '';
            
            // Clear timeout
            if (scanTimeout) {
                clearTimeout(scanTimeout);
            }
        } else {
            // Add character to buffer
            scanBuffer += String.fromCharCode(e.which);
            
            // Reset timeout
            if (scanTimeout) {
                clearTimeout(scanTimeout);
            }
            
            // If no Enter key received within 100ms, treat as manual input
            scanTimeout = setTimeout(function() {
                if (scanBuffer) {
                    processBarcode(scanBuffer);
                    scanBuffer = '';
                }
            }, 100);
        }
    });

    // Handle manual search by barcode in search box
    $('#productSearch').on('keypress', function(e) {
        if (e.which === 13) {
            e.preventDefault();
            const searchTerm = $(this).val();
            
            // Check if it looks like a barcode (numeric only)
            if (/^\d+$/.test(searchTerm)) {
                processBarcode(searchTerm);
                $(this).val(''); // Clear search
            }
        }
    });

    function processBarcode(barcode) {
        // Show loading state in search placeholder
        $('#productSearch').attr('placeholder', 'Scanning...');
        
        $.ajax({
            url: 'pos.php',
            method: 'POST',
            data: {
                scan_barcode: 1,
                barcode: barcode
            },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    // Update cart display
                    $('#cartList').html(response.cart_html);
                    
                    // Update totals
                    $('#subtotal').text(response.totals.currency + ' ' + response.totals.subtotal);
                    $('#tax').text(response.totals.currency + ' ' + response.totals.tax);
                    $('#grandTotal').text(response.totals.currency + ' ' + response.totals.grand_total);
                    
                    // Update amount paid min value
                    $('input[name="amount_paid"]').attr('min', response.totals.grand_total.replace(/,/g, ''));
                    $('input[name="amount_paid"]').val(response.totals.grand_total.replace(/,/g, ''));
                    
                    // Enable complete sale button
                    $('button[name="complete_sale"]').prop('disabled', false);
                    
                    // Show success message
                    showToast('✓ ' + response.product.name + ' added to cart', 'success');
                    
                    // Refocus on search
                    $('#productSearch').focus();
                } else {
                    showToast('✗ ' + response.message, 'error');
                }
                
                // Reset placeholder
                $('#productSearch').attr('placeholder', 'Search product or scan barcode...');
            },
            error: function() {
                showToast('Error processing scan', 'error');
                $('#productSearch').attr('placeholder', 'Search product or scan barcode...');
            }
        });
    }

    function showToast(message, type) {
        const toast = $('#scanToast');
        const icon = type === 'success' ? 'fa-check-circle text-success' : 
                    type === 'error' ? 'fa-exclamation-circle text-danger' : 
                    'fa-info-circle text-info';
        
        toast.html(`
            <div class="scan-toast">
                <div class="d-flex align-items-center">
                    <i class="fas ${icon} fa-2x me-3"></i>
                    <div>
                        <strong>${type === 'success' ? 'Success' : type === 'error' ? 'Error' : 'Info'}</strong>
                        <div class="small">${message}</div>
                    </div>
                </div>
            </div>
        `);
        
        toast.fadeIn(300);
        
        setTimeout(function() {
            toast.fadeOut(300);
        }, 3000);
    }
});
</script>
</body>
</html>