<?php
require_once '../config.php';

if (!isLoggedIn() || (!isAdmin() && !isManager())) {
    header('Location: ../index.php');
    exit();
}

$currency_symbol = $settings['currency_symbol'] ?? 'PKR';
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-d');
$report_type = $_GET['report_type'] ?? 'daily_sales';

$report_data = [];

// Fetch categories for the filter
$cat_stmt = $pdo->prepare("SELECT id, name FROM categories ORDER BY name");
$cat_stmt->execute();
$categories = $cat_stmt->fetchAll();

switch ($report_type) {
    case 'daily_sales':
        $stmt = $pdo->prepare("SELECT DATE(s.created_at) as date, COUNT(s.id) as total_sales, SUM(s.total_amount) as total_revenue, SUM(s.total_amount - s.amount_paid) as total_due FROM sales s WHERE DATE(s.created_at) BETWEEN ? AND ? GROUP BY DATE(s.created_at) ORDER BY date DESC");
        $stmt->execute([$start_date, $end_date]);
        $report_data = $stmt->fetchAll();
        break;

    case 'product_performance':
        $stmt = $pdo->prepare("SELECT p.name, p.barcode, c.name as category_name, SUM(si.quantity) as total_qty, SUM(si.total_price) as total_revenue FROM sale_items si JOIN products p ON si.product_id = p.id JOIN categories c ON p.category_id = c.id JOIN sales s ON si.sale_id = s.id WHERE DATE(s.created_at) BETWEEN ? AND ? GROUP BY p.id ORDER BY total_qty DESC");
        $stmt->execute([$start_date, $end_date]);
        $report_data = $stmt->fetchAll();
        break;

    case 'inventory_status':
        // FIX: First, let's check if the column exists to prevent the Fatal Error
        $checkCol = $pdo->query("SHOW COLUMNS FROM `products` LIKE 'min_stock_level'")->fetch();
        $minStockCol = $checkCol ? "p.min_stock_level" : "0 as min_stock_level";
        
        $stmt = $pdo->prepare("SELECT p.name, p.barcode, c.name as category_name, p.stock_quantity, $minStockCol FROM products p JOIN categories c ON p.category_id = c.id ORDER BY p.stock_quantity ASC");
        $stmt->execute();
        $report_data = $stmt->fetchAll();
        break;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Reports & Analytics | POS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background-color: #f0f2f5; font-family: 'Inter', sans-serif; }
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
        .filter-card { background: #fff; border-radius: 15px; border-left: 5px solid #4e73df; padding: 25px; margin-bottom: 25px; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
        .report-card { border: none; border-radius: 15px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); overflow: hidden; }
        .table thead th { background-color: #f8f9fc; color: #4e73df; font-weight: 700; border: none; padding: 15px; text-transform: uppercase; font-size: 0.75rem; }
    </style>
</head>
<body>

<div class="d-flex">
    <?php include '../includes/sidebar.php'; ?>

    <div class="flex-grow-1">
        <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">REPORTS & ANALYTICS</h5>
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
            <div class="filter-card shadow-sm">
                <form action="" method="GET" class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">Report Type</label>
                        <select name="report_type" class="form-select border-0 bg-light">
                            <option value="daily_sales" <?= $report_type == 'daily_sales' ? 'selected' : '' ?>>Daily Sales</option>
                            <option value="product_performance" <?= $report_type == 'product_performance' ? 'selected' : '' ?>>Best Sellers</option>
                            <option value="inventory_status" <?= $report_type == 'inventory_status' ? 'selected' : '' ?>>Inventory Status</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">From</label>
                        <input type="date" name="start_date" class="form-control border-0 bg-light" value="<?= $start_date ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-bold">To</label>
                        <input type="date" name="end_date" class="form-control border-0 bg-light" value="<?= $end_date ?>">
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary w-100 fw-bold py-2 shadow-sm">REFRESH</button>
                    </div>
                </form>
            </div>

            <div class="card report-card">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0" id="reportTable">
                            <thead>
                                <?php if ($report_type == 'daily_sales'): ?>
                                    <tr>
                                        <th class="ps-4">Date</th>
                                        <th class="text-center">Sales</th>
                                        <th class="text-end">Revenue</th>
                                        <th class="text-end pe-4">Due</th>
                                    </tr>
                                <?php elseif ($report_type == 'product_performance'): ?>
                                    <tr>
                                        <th class="ps-4">Product</th>
                                        <th>Category</th>
                                        <th class="text-center">Sold</th>
                                        <th class="text-end pe-4">Revenue</th>
                                    </tr>
                                <?php else: ?>
                                    <tr>
                                        <th class="ps-4">Product Name</th>
                                        <th>Category</th>
                                        <th class="text-center">Stock</th>
                                        <th class="pe-4">Status</th>
                                    </tr>
                                <?php endif; ?>
                            </thead>
                            <tbody>
                                <?php foreach ($report_data as $row): ?>
                                    <?php if ($report_type == 'daily_sales'): ?>
                                        <tr>
                                            <td class="ps-4 fw-bold"><?= date('d-M-Y', strtotime($row['date'])) ?></td>
                                            <td class="text-center"><?= $row['total_sales'] ?></td>
                                            <td class="text-end"><?= number_format($row['total_revenue'], 2) ?></td>
                                            <td class="text-end pe-4 text-danger"><?= number_format($row['total_due'], 2) ?></td>
                                        </tr>
                                    <?php elseif ($report_type == 'product_performance'): ?>
                                        <tr>
                                            <td class="ps-4"><b><?= $row['name'] ?></b><br><small><?= $row['barcode'] ?></small></td>
                                            <td><?= $row['category_name'] ?></td>
                                            <td class="text-center"><?= $row['total_qty'] ?></td>
                                            <td class="text-end pe-4"><?= number_format($row['total_revenue'], 2) ?></td>
                                        </tr>
                                    <?php else: ?>
                                        <tr>
                                            <td class="ps-4"><?= $row['name'] ?></td>
                                            <td><?= $row['category_name'] ?></td>
                                            <td class="text-center fw-bold"><?= $row['stock_quantity'] ?></td>
                                            <td class="pe-4">
                                                <?php if($row['stock_quantity'] <= ($row['min_stock_level'] ?? 0)): ?>
                                                    <span class="badge bg-danger">Low Stock</span>
                                                <?php else: ?>
                                                    <span class="badge bg-success">Healthy</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.17.5/xlsx.full.min.js"></script>
<script>
    function exportToExcel() {
        var table = document.getElementById("reportTable");
        var ws = XLSX.utils.table_to_sheet(table);
        var wb = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(wb, ws, "Report");
        XLSX.writeFile(wb, "POS_Report.xlsx");
    }
</script>
</body>
</html>