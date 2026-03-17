<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

if (!isAdmin()) {
    die("Access Denied! Admin access required.");
}

$action = $_GET['action'] ?? '';
$id = $_GET['id'] ?? 0;
$message = '';
$error = '';

// Original Logic: Barcode Settings
$barcode_settings = getBarcodeSettings();

// Handle POST actions (Add/Edit/Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_product'])) {
        $name = trim($_POST['name']);
        $category_id = $_POST['category_id'];
        $brand = trim($_POST['brand'] ?? '');
        $unit_type = $_POST['unit_type'];
        $purchase_price = floatval($_POST['purchase_price']);
        $sale_price = floatval($_POST['sale_price']);
        $stock_quantity = floatval($_POST['stock_quantity']);
        $min_stock_alert = floatval($_POST['min_stock_alert']);
        $barcode = trim($_POST['barcode'] ?? '');

        if (empty($barcode)) {
            $barcode = time() . str_pad(mt_rand(1, 999), 3, '0', STR_PAD_LEFT);
        }

        try {
            $stmt = $pdo->prepare("INSERT INTO products (name, category_id, brand, unit_type, purchase_price, sale_price, stock_quantity, min_stock_alert, barcode) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $category_id, $brand, $unit_type, $purchase_price, $sale_price, $stock_quantity, $min_stock_alert, $barcode]);
            header("Location: products.php?msg=added");
            exit();
        } catch (Exception $e) { $error = $e->getMessage(); }
    }

    if (isset($_POST['edit_product'])) {
        $id = $_POST['id'];
        $name = trim($_POST['name']);
        $category_id = $_POST['category_id'];
        $brand = trim($_POST['brand'] ?? '');
        $unit_type = $_POST['unit_type'];
        $purchase_price = floatval($_POST['purchase_price']);
        $sale_price = floatval($_POST['sale_price']);
        $stock_quantity = floatval($_POST['stock_quantity']);
        $min_stock_alert = floatval($_POST['min_stock_alert']);
        $barcode = trim($_POST['barcode'] ?? '');

        try {
            $stmt = $pdo->prepare("UPDATE products SET name=?, category_id=?, brand=?, unit_type=?, purchase_price=?, sale_price=?, stock_quantity=?, min_stock_alert=?, barcode=? WHERE id=?");
            $stmt->execute([$name, $category_id, $brand, $unit_type, $purchase_price, $sale_price, $stock_quantity, $min_stock_alert, $barcode, $id]);
            header("Location: products.php?msg=updated");
            exit();
        } catch (Exception $e) { $error = $e->getMessage(); }
    }

    if (isset($_POST['delete_product'])) {
        $del_id = $_POST['id'];
        $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$del_id]);
        header("Location: products.php?msg=deleted");
        exit();
    }
}

// Data Fetching
$search = $_GET['search'] ?? '';
$sql = "SELECT p.*, c.name as category_name FROM products p LEFT JOIN categories c ON p.category_id = c.id";
if (!empty($search)) {
    $sql .= " WHERE p.name LIKE ? OR p.barcode LIKE ? OR p.brand LIKE ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(["%$search%", "%$search%", "%$search%"]);
} else {
    $stmt = $pdo->query($sql);
}
$products = $stmt->fetchAll();
$categories = $pdo->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();

$edit_product = null;
if ($action == 'edit' && $id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->execute([$id]);
    $edit_product = $stmt->fetch();
}

// Count Calculations
$low_stock_count = 0;
$out_of_stock_count = 0;
foreach ($products as $p) {
    if ($p['stock_quantity'] <= 0) { 
        $out_of_stock_count++; 
    } elseif ($p['stock_quantity'] <= $p['min_stock_alert']) { 
        $low_stock_count++; 
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Inventory Management - Grocery POS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root { --ds-blue: #3B82F6; --bg-body: #f1f5f9; }
        body { background-color: var(--bg-body); font-family: 'Segoe UI', sans-serif; }
         .top-navbar {
            background: var(--ds-blue);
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
        .stat-card { background: white; border-radius: 12px; padding: 20px; border-left: 4px solid var(--ds-blue); box-shadow: 0 2px 4px rgba(0,0,0,0.05); }
        .data-card { background: white; border-radius: 15px; border: none; box-shadow: 0 4px 6px rgba(0,0,0,0.05); }
        .table thead th { background: #f8fafc; color: #64748b; font-size: 0.75rem; text-transform: uppercase; padding: 15px 12px; }
        .btn-ds { background: var(--ds-blue); color: white; border: none; border-radius: 8px; padding: 10px 24px; font-weight: 500; }
        .text-danger-custom { color: #dc2626 !important; font-weight: 700; }
        .text-success-custom { color: #16a34a !important; font-weight: 700; }
        .barcode-box { background: #f1f5f9; padding: 2px 8px; border-radius: 4px; font-family: monospace; font-size: 0.85rem; display: inline-block; margin-top: 4px; }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include '../includes/sidebar.php'; ?>
            
            <div class="col-md-10">
               <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">Inventory Management</h5>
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

                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <div class="stat-card">
                                <h6 class="text-muted small fw-bold">TOTAL SKUs</h6>
                                <div class="fs-2 fw-bold"><?php echo count($products); ?></div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card" style="border-left-color: #dc2626;">
                                <h6 class="text-muted small fw-bold text-danger">OUT OF STOCK</h6>
                                <div class="fs-2 fw-bold text-danger"><?php echo $out_of_stock_count; ?></div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card" style="border-left-color: #f59e0b;">
                                <h6 class="text-muted small fw-bold text-warning">LOW STOCK ALERTS</h6>
                                <div class="fs-2 fw-bold text-warning"><?php echo $low_stock_count; ?></div>
                            </div>
                        </div>
                    </div>

                     <div class="d-flex justify-content-between align-items-center mb-4">
                        <button class="btn btn-ds" data-bs-toggle="modal" data-bs-target="#addProductModal">
                            <i class="bi bi-plus-lg me-2"></i> Add New Product
                        </button>
                        <form method="GET" class="d-flex gap-2">
                            <input type="text" name="search" class="form-control" placeholder="Search product/barcode..." value="<?php echo htmlspecialchars($search); ?>">
                            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search"></i></button>
                        </form>
                    </div>

                    <div class="card data-card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-4">Product Details</th>
                                            <th>Category</th>
                                            <th>Purchase</th>
                                            <th>Sale</th>
                                            <th>Stock Status</th>
                                            <th class="text-end pe-4">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($products as $p): 
                                            $is_out = ($p['stock_quantity'] <= 0);
                                            $is_low = (!$is_out && $p['stock_quantity'] <= $p['min_stock_alert']);
                                        ?>
                                        <tr>
                                            <td class="ps-4 py-3">
                                                <div class="fw-bold text-dark"><?php echo htmlspecialchars($p['name']); ?></div>
                                                <div class="text-muted small">Brand: <?php echo htmlspecialchars($p['brand'] ?: 'N/A'); ?></div>
                                                <div class="barcode-box"><i class="bi bi-upc"></i> <?php echo $p['barcode']; ?></div>
                                            </td>
                                            <td><span class="badge bg-light text-secondary border px-2 py-1"><?php echo htmlspecialchars($p['category_name']); ?></span></td>
                                            <td><?php echo number_format($p['purchase_price'], 2); ?></td>
                                            <td class="fw-bold text-primary"><?php echo number_format($p['sale_price'], 2); ?></td>
                                            <td>
                                                <div class="<?php echo ($is_out || $is_low) ? 'text-danger-custom' : 'text-success-custom'; ?>">
                                                    <?php 
                                                        if($is_out) echo 'Out of Stock';
                                                        elseif($is_low) echo 'Low StockQty';
                                                        else echo 'StockQty';
                                                    ?>: <?php echo number_format($p['stock_quantity'], 2); ?> <?php echo $p['unit_type']; ?>
                                                </div>
                                                <div class="text-muted small">Min Set: <?php echo number_format($p['min_stock_alert'], 2); ?></div>
                                            </td>
                                            <td class="text-end pe-4">
                                                <a href="products.php?action=edit&id=<?php echo $p['id']; ?>" class="btn btn-sm btn-outline-primary border-0"><i class="bi bi-pencil-square"></i></a>
                                                <button onclick="confirmDelete(<?php echo $p['id']; ?>, '<?php echo addslashes($p['name']); ?>')" class="btn btn-sm btn-outline-danger border-0"><i class="bi bi-trash"></i></button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="addProductModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 15px;">
                <form method="POST">
                    <div class="modal-header">
                        <h5 class="fw-bold"><?php echo $edit_product ? 'Edit Product' : 'Add New Grocery Product'; ?></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <?php if($edit_product): ?><input type="hidden" name="id" value="<?php echo $edit_product['id']; ?>"><?php endif; ?>
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">PRODUCT NAME</label>
                                <input type="text" class="form-control" name="name" value="<?php echo $edit_product['name'] ?? ''; ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">CATEGORY</label>
                                <select class="form-select" name="category_id" required>
                                    <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>" <?php echo (isset($edit_product) && $edit_product['category_id'] == $cat['id']) ? 'selected' : ''; ?>><?php echo $cat['name']; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">BRAND / MANUFACTURER</label>
                                <input type="text" class="form-control" name="brand" value="<?php echo $edit_product['brand'] ?? ''; ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">UNIT TYPE</label>
                                <select class="form-select" name="unit_type">
                                    <option value="pcs" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'pcs') ? 'selected' : ''; ?>>Pieces (pcs)</option>
                                    <option value="kg" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'kg') ? 'selected' : ''; ?>>Kilogram (kg)</option>
                                    <option value="g" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'g') ? 'selected' : ''; ?>>Gram (g)</option>
                                    <option value="ltr" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'ltr') ? 'selected' : ''; ?>>Liter (ltr)</option>
                                    <option value="ml" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'ml') ? 'selected' : ''; ?>>Milliliter (ml)</option>
                                    <option value="pack" <?php echo (isset($edit_product) && $edit_product['unit_type'] == 'pack') ? 'selected' : ''; ?>>Pack</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">BARCODE (SCAN NOW)</label>
                                <div class="input-group">
                                    <span class="input-group-text"><i class="bi bi-upc-scan text-primary"></i></span>
                                    <input type="text" class="form-control" name="barcode" id="scan_barcode" value="<?php echo $edit_product['barcode'] ?? ''; ?>" placeholder="Ready to scan...">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">MIN STOCK ALERT</label>
                                <input type="number" step="0.01" class="form-control" name="min_stock_alert" value="<?php echo $edit_product['min_stock_alert'] ?? '5.00'; ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">PURCHASE PRICE</label>
                                <input type="number" step="0.01" class="form-control" name="purchase_price" value="<?php echo $edit_product['purchase_price'] ?? ''; ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">SALE PRICE</label>
                                <input type="number" step="0.01" class="form-control" name="sale_price" value="<?php echo $edit_product['sale_price'] ?? ''; ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold">STOCK QUANTITY</label>
                                <input type="number" step="0.01" class="form-control" name="stock_quantity" value="<?php echo $edit_product['stock_quantity'] ?? ''; ?>" required>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" name="<?php echo $edit_product ? 'edit_product' : 'add_product'; ?>" class="btn btn-ds">
                            <?php echo $edit_product ? 'Update Changes' : 'Save Product'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="deleteModal" tabindex="-1">
        <div class="modal-dialog modal-sm modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg">
                <div class="modal-body text-center p-4">
                    <h6 class="fw-bold mb-3">Delete Product?</h6>
                    <p class="small text-muted mb-4" id="delName"></p>
                    <form method="POST">
                        <input type="hidden" name="id" id="delId">
                        <input type="hidden" name="delete_product" value="1">
                        <div class="d-flex gap-2 justify-content-center">
                            <button type="button" class="btn btn-light btn-sm px-3" data-bs-dismiss="modal">No</button>
                            <button type="submit" class="btn btn-danger btn-sm px-3">Yes, Delete</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function confirmDelete(id, name) {
            document.getElementById('delId').value = id;
            document.getElementById('delName').innerText = name;
            new bootstrap.Modal(document.getElementById('deleteModal')).show();
        }

        var myModal = document.getElementById('addProductModal');
        myModal.addEventListener('shown.bs.modal', function () {
            document.getElementById('scan_barcode').focus();
        });

        $(document).ready(function() {
            <?php if ($action == 'edit'): ?>
                new bootstrap.Modal(document.getElementById('addProductModal')).show();
            <?php endif; ?>
        });
    </script>
</body>
</html>