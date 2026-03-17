<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

// Only admin and manager can access inventory management
if (!isAdmin() && !isManager()) {
    $_SESSION['error'] = "Access denied.";
    header('Location: dashboard.php');
    exit();
}

$currency_symbol = $settings['currency_symbol'] ?? 'PKR';

try {
    // 1. Get Out of Stock Items (Sab se critical)
    $stmt = $pdo->prepare("
        SELECT p.*, c.name as category_name
        FROM products p 
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.stock_quantity <= 0
        ORDER BY p.name ASC
    ");
    $stmt->execute();
    $out_of_stock = $stmt->fetchAll();

    // 2. Get Low Stock Alerts (Jo threshold se niche hain)
    $stmt = $pdo->prepare("
        SELECT p.*, c.name as category_name
        FROM products p 
        LEFT JOIN categories c ON p.category_id = c.id
        WHERE p.stock_quantity <= p.min_stock_alert 
          AND p.stock_quantity > 0
        ORDER BY p.stock_quantity ASC
    ");
    $stmt->execute();
    $low_stock = $stmt->fetchAll();

    // 3. Recent Inventory Activity (Fetch latest updated products)
    $stmt = $pdo->prepare("
        SELECT p.name, p.stock_quantity, p.unit_type, p.updated_at, p.barcode
        FROM products p 
        ORDER BY p.updated_at DESC LIMIT 5
    ");
    $stmt->execute();
    $recent_activity = $stmt->fetchAll();

} catch (Exception $e) {
    $error = $e->getMessage();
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
        :root { --ds-blue: #3B82F6; --bg-body: #f8fafc; --card-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1); }
        body { background-color: var(--bg-body); font-family: 'Inter', system-ui, sans-serif; }
        
        .top-navbar { background: var(--ds-blue); height: 60px; padding: 0 25px; display: flex; justify-content: space-between; align-items: center; color: white; box-shadow: 0 2px 10px rgba(59,130,246,0.3); position: sticky; top: 0; z-index: 1000; }
        
        /* Stats Cards */
        .stat-box { background: white; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; box-shadow: var(--card-shadow); transition: transform 0.2s; }
        .stat-box:hover { transform: translateY(-3px); }
        .icon-circle { width: 48px; height: 48px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 24px; }
        
        /* Inventory Tables/Lists */
        .inventory-card { background: white; border-radius: 16px; border: none; box-shadow: var(--card-shadow); margin-bottom: 24px; overflow: hidden; }
        .card-header-main { padding: 18px 24px; background: white; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; }
        .card-header-main h6 { margin: 0; font-weight: 700; color: #1e293b; text-transform: uppercase; letter-spacing: 0.5px; font-size: 0.85rem; }
        
        .stock-row { padding: 15px 24px; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; }
        .stock-row:last-child { border-bottom: none; }
        .stock-row:hover { background-color: #f8fafc; }

        .barcode-badge { background: #f1f5f9; color: #64748b; font-family: monospace; font-size: 0.75rem; padding: 2px 8px; border-radius: 4px; }
        .qty-pill { font-weight: 700; padding: 4px 12px; border-radius: 20px; font-size: 0.85rem; }
        .qty-out { background: #fee2e2; color: #dc2626; }
        .qty-low { background: #fef3c7; color: #d97706; }
        
        .btn-action { padding: 8px 16px; border-radius: 8px; font-weight: 600; font-size: 0.85rem; transition: 0.2s; }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include '../includes/sidebar.php'; ?>
            
            <div class="col-md-10">
                <nav class="top-navbar">
                    <h5 class="m-0 fw-bold"><i class="bi bi-box-seam me-2"></i> Inventory Insights</h5>
                    <div class="d-flex align-items-center gap-3">
                        <span class="badge bg-white text-primary px-3 py-2"><?php echo date('D, d M Y'); ?></span>
                        <i class="fas fa-user-circle fa-lg"></i>
                    </div>
                </nav>

                <div class="p-4">
                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <div class="stat-box d-flex align-items-center gap-3">
                                <div class="icon-circle bg-danger bg-opacity-10 text-danger"><i class="bi bi-x-octagon"></i></div>
                                <div>
                                    <div class="text-muted small fw-bold uppercase">Out of Stock</div>
                                    <div class="fs-3 fw-bold"><?php echo count($out_of_stock); ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="stat-box d-flex align-items-center gap-3">
                                <div class="icon-circle bg-warning bg-opacity-10 text-warning"><i class="bi bi-exclamation-triangle"></i></div>
                                <div>
                                    <div class="text-muted small fw-bold uppercase">Low Stock</div>
                                    <div class="fs-3 fw-bold"><?php echo count($low_stock); ?></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="stat-box d-flex align-items-center gap-3">
                                <div class="icon-circle bg-primary bg-opacity-10 text-primary"><i class="bi bi-printer"></i></div>
                                <div>
                                    <div class="text-muted small fw-bold uppercase">Reports</div>
                                    <button onclick="window.print()" class="btn btn-sm btn-link p-0 text-decoration-none fw-bold">Print Stock Sheet</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-8">
                            <div class="inventory-card">
                                <div class="card-header-main border-start border-danger border-4">
                                    <h6><i class="bi bi-slash-circle me-2 text-danger"></i> Critical: Out of Stock</h6>
                                    <a href="products.php" class="btn btn-sm btn-outline-danger btn-action">Update Stock</a>
                                </div>
                                <div class="card-body p-0">
                                    <?php if(empty($out_of_stock)): ?>
                                        <div class="p-5 text-center text-muted">Excellent! All items are available.</div>
                                    <?php else: ?>
                                        <?php foreach($out_of_stock as $item): ?>
                                            <div class="stock-row">
                                                <div>
                                                    <div class="fw-bold"><?php echo htmlspecialchars($item['name']); ?></div>
                                                    <div class="d-flex gap-2 align-items-center">
                                                        <span class="barcode-badge"><?php echo $item['barcode']; ?></span>
                                                        <small class="text-muted"><?php echo $item['category_name']; ?></small>
                                                    </div>
                                                </div>
                                                <div class="qty-pill qty-out">0.00 <?php echo $item['unit_type']; ?></div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="inventory-card">
                                <div class="card-header-main border-start border-warning border-4">
                                    <h6><i class="bi bi-graph-down-arrow me-2 text-warning"></i> Reorder Required (Low Stock)</h6>
                                </div>
                                <div class="card-body p-0">
                                    <?php if(empty($low_stock)): ?>
                                        <div class="p-5 text-center text-muted">Stock levels are healthy.</div>
                                    <?php else: ?>
                                        <?php foreach($low_stock as $item): ?>
                                            <div class="stock-row">
                                                <div>
                                                    <div class="fw-bold"><?php echo htmlspecialchars($item['name']); ?></div>
                                                    <small class="text-muted">Threshold: <?php echo $item['min_stock_alert']; ?> <?php echo $item['unit_type']; ?></small>
                                                </div>
                                                <div class="text-end">
                                                    <div class="qty-pill qty-low"><?php echo number_format($item['stock_quantity'], 2); ?> <?php echo $item['unit_type']; ?></div>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="inventory-card">
                                <div class="card-header-main">
                                    <h6><i class="bi bi-lightning-charge me-2 text-primary"></i> Last Updates</h6>
                                </div>
                                <div class="card-body p-3">
                                    <div class="timeline">
                                        <?php foreach($recent_activity as $act): ?>
                                            <div class="mb-3 border-bottom pb-2">
                                                <div class="d-flex justify-content-between">
                                                    <span class="small fw-bold text-dark"><?php echo htmlspecialchars($act['name']); ?></span>
                                                    <span class="small text-primary fw-bold"><?php echo number_format($act['stock_quantity'], 1); ?></span>
                                                </div>
                                                <div class="d-flex justify-content-between mt-1">
                                                    <span class="barcode-badge" style="font-size: 0.65rem;"><?php echo $act['barcode']; ?></span>
                                                    <span class="text-muted" style="font-size: 0.65rem;"><?php echo date('h:i A', strtotime($act['updated_at'])); ?></span>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>

                            <div class="stat-box bg-dark text-white border-0">
                                <h6 class="small fw-bold mb-3 opacity-75">QUICK GUIDANCE</h6>
                                <p class="small mb-0">Red items should be purchased immediately to avoid sales loss. Yellow items are below your safe limit.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>