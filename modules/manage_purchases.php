<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$action = $_GET['action'] ?? 'list';
$filter_supplier = $_GET['supplier_id'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pay_due_amount'])) {
    try {
        $pdo->beginTransaction();
        $po_id = $_POST['po_id'];
        $pay_amount = floatval($_POST['pay_amount']);
        $supplier_id = $_POST['supplier_id'];

        // Get current order details
        $stmt = $pdo->prepare("SELECT grand_total, paid_amount FROM purchase_orders WHERE id = ?");
        $stmt->execute([$po_id]);
        $order = $stmt->fetch();

        if ($order) {
            $new_paid = $order['paid_amount'] + $pay_amount;
            $new_status = ($new_paid >= $order['grand_total']) ? 'paid' : 'partial';

            // 1. Update Order
            $pdo->prepare("UPDATE purchase_orders SET paid_amount = ?, payment_status = ? WHERE id = ?")
                ->execute([$new_paid, $new_status, $po_id]);

            $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")
                ->execute([$pay_amount, $supplier_id]);
        }

        $pdo->commit();
        header("Location: manage_purchases.php?msg=payment_updated"); exit();
    } catch (Exception $e) { $pdo->rollBack(); die($e->getMessage()); }
}

// --- 2. DELETE PURCHASE LOGIC ---
if (isset($_GET['delete_purchase'])) {
    $id = $_GET['delete_purchase'];
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT supplier_id, grand_total, paid_amount FROM purchase_orders WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch();
        if ($order) {
            $pending = $order['grand_total'] - $order['paid_amount'];
            if ($pending > 0) {
                $pdo->prepare("UPDATE suppliers SET balance = balance - ? WHERE id = ?")
                    ->execute([$pending, $order['supplier_id']]);
            }
        }
        $stmt = $pdo->prepare("SELECT product_id, quantity FROM purchase_order_items WHERE po_id = ?");
        $stmt->execute([$id]);
        $items = $stmt->fetchAll();
        foreach ($items as $item) {
            $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity - ? WHERE id = ?")
                ->execute([$item['quantity'], $item['product_id']]);
        }
        $pdo->prepare("DELETE FROM purchase_order_items WHERE po_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM purchase_orders WHERE id = ?")->execute([$id]);
        $pdo->commit();
        header("Location: manage_purchases.php?msg=deleted"); exit();
    } catch (Exception $e) { $pdo->rollBack(); die($e->getMessage()); }
}

// --- 3. AJAX VIEW DETAILS ---
if (isset($_GET['view_details'])) {
    $po_id = $_GET['view_details'];
    $stmt = $pdo->prepare("SELECT pi.*, p.name as p_name FROM purchase_order_items pi JOIN products p ON pi.product_id = p.id WHERE pi.po_id = ?");
    $stmt->execute([$po_id]);
    $items = $stmt->fetchAll();
    echo '<table class="table table-sm"><thead><tr><th>Product</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead><tbody>';
    foreach($items as $i) { echo "<tr><td>{$i['p_name']}</td><td>{$i['quantity']}</td><td>{$i['unit_price']}</td><td>".number_format($i['total_price'], 2)."</td></tr>"; }
    echo '</tbody></table>';
    exit();
}

// --- 4. SAVE NEW PURCHASE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_purchase'])) {
    try {
        $pdo->beginTransaction();
        $grand_total = !empty($_POST['grand_total']) ? floatval($_POST['grand_total']) : 0;
        $paid_amount = !empty($_POST['paid_amount']) ? floatval($_POST['paid_amount']) : 0;
        $supplier_id = $_POST['supplier_id'];
        $po_number = "PO-" . time();
        $payment_status = ($paid_amount >= $grand_total) ? 'paid' : ($paid_amount > 0 ? 'partial' : 'pending');

        $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_id, order_date, status, grand_total, paid_amount, payment_status, created_by) VALUES (?, ?, ?, 'received', ?, ?, ?, ?)");
        $stmt->execute([$po_number, $supplier_id, date('Y-m-d'), $grand_total, $paid_amount, $payment_status, $_SESSION['user_id']]);
        $po_id = $pdo->lastInsertId();

        if ($paid_amount < $grand_total) {
            $balance_to_add = $grand_total - $paid_amount;
            $pdo->prepare("UPDATE suppliers SET balance = balance + ? WHERE id = ?")->execute([$balance_to_add, $supplier_id]);
        }

        foreach ($_POST['products'] as $item) {
           
            $p_name = trim($item['name']); $p_barcode = trim($item['barcode']); $p_cat = $item['category_id']; $qty = $item['qty']; $p_price = $item['price'];
            $s_price = $item['sale_price'] ?: ($p_price * 1.2); $total = $qty * $p_price;
            $check = $pdo->prepare("SELECT id FROM products WHERE (barcode = ? AND barcode != '') OR name = ?");
            $check->execute([$p_barcode, $p_name]); $product = $check->fetch();
            if ($product) { $p_id = $product['id']; $pdo->prepare("UPDATE products SET stock_quantity = stock_quantity + ?, purchase_price = ?, sale_price = ? WHERE id = ?")->execute([$qty, $p_price, $s_price, $p_id]); }
            else { $pdo->prepare("INSERT INTO products (name, barcode, category_id, stock_quantity, purchase_price, sale_price) VALUES (?, ?, ?, ?, ?, ?)")->execute([$p_name, $p_barcode, $p_cat, $qty, $p_price, $s_price]); $p_id = $pdo->lastInsertId(); }
            $pdo->prepare("INSERT INTO purchase_order_items (po_id, product_id, quantity, unit_price, total_price, received_quantity) VALUES (?, ?, ?, ?, ?, ?)")->execute([$po_id, $p_id, $qty, $p_price, $total, $qty]);
        }
        $pdo->commit();
        header("Location: manage_purchases.php?msg=success"); exit();
    } catch (Exception $e) { $pdo->rollBack(); die($e->getMessage()); }
}

$suppliers = $pdo->query("SELECT id, name, balance FROM suppliers WHERE status='active'")->fetchAll();
$categories = $pdo->query("SELECT id, name FROM categories")->fetchAll();
$q = "SELECT po.*, s.name as s_name FROM purchase_orders po JOIN suppliers s ON po.supplier_id = s.id";
if($filter_supplier) $q .= " WHERE po.supplier_id = ".intval($filter_supplier);
$q .= " ORDER BY po.id DESC";
$purchases = $pdo->query($q)->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Purchase Manager</title>
   <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root { --ds-blue: #3B82F6; --bg-body: #f1f5f9; }
        body { background-color: var(--bg-body); font-family: 'Segoe UI', sans-serif; }
        .top-navbar { background: var(--ds-blue); height: 60px; padding: 0 25px; display: flex; justify-content: space-between; align-items: center; color: white; }
        .card-pro { border: none; border-radius: 12px; background: white; box-shadow: 0 4px 6px rgba(0,0,0,0.02); }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include '../includes/sidebar.php'; ?>
            <div class="col-md-10">
                 <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">History Management</h5>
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

                <div class="p-4">
                    <?php if($action == 'list'): ?>
                        <div class="d-flex justify-content-between mb-4 align-items-center">
                            <h4 class="fw-bold m-0">Purchase History</h4>
                            <a href="manage_purchases.php?action=add" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Purchase</a>
                        </div>
                        
                        <div class="card card-pro">
                            <table class="table align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-4">Order ID</th>
                                        <th>Supplier</th>
                                        <th>Date</th>
                                        <th>Grand Total</th>
                                        <th>Paid</th>
                                        <th>Due Balance</th>
                                        <th class="text-end pe-4">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($purchases as $p): 
                                        $pending = (float)$p['grand_total'] - (float)$p['paid_amount'];
                                    ?>
                                    <tr>
                                        <td class="ps-4 fw-bold text-primary"><?php echo $p['po_number']; ?></td>
                                        <td><?php echo $p['s_name']; ?></td>
                                        <td><?php echo $p['order_date']; ?></td>
                                        <td>Rs. <?php echo number_format($p['grand_total'], 2); ?></td>
                                        <td class="text-success">Rs. <?php echo number_format($p['paid_amount'], 2); ?></td>
                                        <td class="text-danger fw-bold">Rs. <?php echo number_format($pending, 2); ?></td>
                                        <td class="text-end pe-4">
                                            <button class="btn btn-sm btn-outline-info" onclick="openViewModal(<?php echo $p['id']; ?>, '<?php echo $p['po_number']; ?>')"><i class="bi bi-eye"></i></button>
                                            
                                            <?php if($pending > 0): ?>
                                                <button class="btn btn-sm btn-success" onclick="openPayModal(<?php echo $p['id']; ?>, <?php echo $p['supplier_id']; ?>, <?php echo $pending; ?>, '<?php echo $p['po_number']; ?>')">
                                                    <i class="bi bi-cash"></i> Pay
                                                </button>
                                            <?php endif; ?>

                                            <a href="print_payment_receipt.php?po_id=<?php echo $p['id']; ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-printer"></i></a>
                                            <a href="manage_purchases.php?delete_purchase=<?php echo $p['id']; ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Delete this order?')"><i class="bi bi-trash"></i></a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <form method="POST">
                            <div class="row g-4">
                                <div class="col-md-9">
                                    <div class="card card-pro p-4">
                                        <div class="d-flex justify-content-between mb-3 border-bottom pb-2">
                                            <h6 class="fw-bold">Manual Product Entry</h6>
                                            <button type="button" class="btn btn-sm btn-primary" onclick="addRow()"><i class="bi bi-plus"></i> Add Row</button>
                                        </div>
                                        <table class="table" id="itemsTable">
                                            <tbody id="purchase_body">
                                                <tr class="product-row">
                                                    <td><input type="text" name="products[0][name]" placeholder="Product Name" class="form-control" required></td>
                                                    <td><input type="text" name="products[0][barcode]" placeholder="Barcode" class="form-control"></td>
                                                    <td><select name="products[0][category_id]" class="form-select"><?php foreach($categories as $c): ?><option value="<?php echo $c['id']; ?>"><?php echo $c['name']; ?></option><?php endforeach; ?></select></td>
                                                    <td><input type="number" name="products[0][price]" placeholder="P.Price" class="form-control price-input" step="0.01" oninput="calcTotal()" required></td>
                                                    <td><input type="number" name="products[0][sale_price]" placeholder="S.Price" class="form-control" step="0.01"></td>
                                                    <td><input type="number" name="products[0][qty]" class="form-control qty-input" value="1" oninput="calcTotal()" required></td>
                                                    <td class="row-total text-end fw-bold">0.00</td>
                                                    <td></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                                <div class="col-md-3">
                                    <div class="card card-pro p-4">
                                        <label class="small fw-bold">SUPPLIER</label>
                                        <select name="supplier_id" class="form-select mb-3" required>
                                            <option value="">Select Supplier</option>
                                            <?php foreach($suppliers as $s): ?>
                                            <option value="<?php echo $s['id']; ?>"><?php echo $s['name']; ?> (Bal: <?php echo $s['balance']; ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="payment-box bg-light p-3 rounded mb-3">
                                            <div class="d-flex justify-content-between"><span>Total:</span> <span id="grand_total_display">0.00</span></div>
                                            <label class="small fw-bold mt-2">PAID NOW</label>
                                            <input type="number" name="paid_amount" id="paid_amount_input" class="form-control" value="0" oninput="calcTotal()">
                                            <div class="d-flex justify-content-between mt-2 text-danger"><span>Credit:</span> <span id="balance_display">0.00</span></div>
                                        </div>
                                        <input type="hidden" name="grand_total" id="grand_total_input">
                                        <button type="submit" name="save_purchase" class="btn btn-primary w-100">SAVE</button>
                                    </div>
                                </div>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="payModal" tabindex="-1">
        <div class="modal-dialog">
            <form method="POST" class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Record Payment for <span id="payOrderNum"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="po_id" id="payPoId">
                    <input type="hidden" name="supplier_id" id="paySupId">
                    <div class="mb-3">
                        <label class="form-label">Amount to Pay</label>
                        <input type="number" name="pay_amount" id="payAmountInput" class="form-control" step="0.01" required>
                        <div class="form-text">Max pending: Rs. <span id="maxPendingText"></span></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" name="pay_due_amount" class="btn btn-primary">Submit Payment</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="viewModal" tabindex="-1">
        <div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h6>Details</h6><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body" id="viewBody"></div></div></div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function openPayModal(poId, supId, pending, poNum) {
            $('#payPoId').val(poId);
            $('#paySupId').val(supId);
            $('#payOrderNum').text(poNum);
            $('#payAmountInput').val(pending);
            $('#maxPendingText').text(pending);
            new bootstrap.Modal(document.getElementById('payModal')).show();
        }
        function openViewModal(id, poNum) { $('#viewBody').load('manage_purchases.php?view_details=' + id); new bootstrap.Modal(document.getElementById('viewModal')).show(); }
        
        let rowIdx = 1;
        function addRow() {
            let html = `<tr class="product-row">
                <td><input type="text" name="products[${rowIdx}][name]" class="form-control" required></td>
                <td><input type="text" name="products[${rowIdx}][barcode]" class="form-control"></td>
                <td><select name="products[${rowIdx}][category_id]" class="form-select"><?php foreach($categories as $c): ?><option value="<?php echo $c['id']; ?>"><?php echo $c['name']; ?></option><?php endforeach; ?></select></td>
                <td><input type="number" name="products[${rowIdx}][price]" class="form-control price-input" oninput="calcTotal()" required></td>
                <td><input type="number" name="products[${rowIdx}][sale_price]" class="form-control"></td>
                <td><input type="number" name="products[${rowIdx}][qty]" class="form-control qty-input" value="1" oninput="calcTotal()" required></td>
                <td class="row-total text-end fw-bold">0.00</td>
                <td><button type="button" class="btn text-danger btn-sm" onclick="$(this).closest('tr').remove(); calcTotal();"><i class="bi bi-trash"></i></button></td>
            </tr>`;
            $('#purchase_body').append(html); rowIdx++;
        }
        function calcTotal() {
            let grand = 0;
            $('.product-row').each(function() {
                let p = parseFloat($(this).find('.price-input').val()) || 0;
                let q = parseFloat($(this).find('.qty-input').val()) || 0;
                let t = p * q; $(this).find('.row-total').text(t.toFixed(2)); grand += t;
            });
            let paid = parseFloat($('#paid_amount_input').val()) || 0;
            $('#grand_total_display').text(grand.toFixed(2));
            $('#grand_total_input').val(grand.toFixed(2));
            $('#balance_display').text((grand - paid).toFixed(2));
        }
    </script>
</body>
</html>