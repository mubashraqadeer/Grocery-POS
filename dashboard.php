<?php
// dashboard.php
require_once 'config.php';

if (!isLoggedIn()) {
    header('Location: index.php');
    exit();
}

// Get currency from settings
$currency_symbol = 'PKR'; // Default value
try {
    $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($result && !empty($result['setting_value'])) {
        $currency_symbol = $result['setting_value'];
    }
} catch (Exception $e) {
    // Use default if error occurs
    $currency_symbol = 'PKR';
}

// Get dashboard statistics
$today = date('Y-m-d');
$user_id = $_SESSION['user_id'];

// Initialize variables
$today_sales = 0;
$total_products = 0;
$low_stock_items = 0;
$total_profit = 0;
$my_sales = 0; // Initialize for cashier

// Admin sees all statistics
if (isAdmin()) {
    // Today's sales
    $stmt = $pdo->prepare("SELECT SUM(total_amount) as today_sales FROM sales WHERE DATE(created_at) = ?");
    $stmt->execute([$today]);
    $today_sales = $stmt->fetchColumn() ?: 0;

    // Total products
    $stmt = $pdo->query("SELECT COUNT(*) FROM products");
    $total_products = $stmt->fetchColumn();

    // Low stock items - FIXED: Use threshold of 5 units
    $stmt = $pdo->query("SELECT COUNT(*) FROM products WHERE stock_quantity > 0 AND stock_quantity <= 5");
    $low_stock_items = $stmt->fetchColumn();

    // Total profit (Admin only)
    $stmt = $pdo->prepare("
        SELECT SUM((si.unit_price - p.purchase_price) * si.quantity) as total_profit 
        FROM sale_items si 
        JOIN products p ON si.product_id = p.id 
        JOIN sales s ON si.sale_id = s.id 
        WHERE DATE(s.created_at) = ?
    ");
    $stmt->execute([$today]);
    $total_profit = $stmt->fetchColumn() ?: 0;
}

// Cashier sees sales-related stats only
elseif (isCashier()) {
    // Today's sales - ALL sales
    $stmt = $pdo->prepare("SELECT SUM(total_amount) as today_sales FROM sales WHERE DATE(created_at) = ?");
    $stmt->execute([$today]);
    $today_sales = $stmt->fetchColumn() ?: 0;
    
    // Cashier's own sales
    $stmt = $pdo->prepare("SELECT SUM(total_amount) as my_sales FROM sales WHERE DATE(created_at) = ? AND user_id = ?");
    $stmt->execute([$today, $user_id]);
    $my_sales = $stmt->fetchColumn() ?: 0;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Grocery POS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
        :root {
            --ds-blue: #3B82F6;
            --bg-body: #f1f5f9;
        }

        body {
            background-color: var(--bg-body);
            font-family: 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
        }

        /* DeepSeek Blue Navbar */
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

        /* Compact Stat Cards */
        .stat-card {
            background: #ffffff;
            border: none;
            border-radius: 12px;
            padding: 15px; /* Reduced padding */
            transition: all 0.3s ease;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            height: 100%;
            border-left: 4px solid transparent;
        }

        .stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.1);
        }

        .stat-card .icon-box {
            width: 40px; /* Smaller icon box */
            height: 40px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
        }

        .stat-card h6 {
            color: #64748b;
            font-weight: 600;
            font-size: 0.8rem; /* Smaller font */
            margin: 0;
            text-transform: uppercase;
        }

        .stat-card .value {
            font-size: 1.3rem; /* Compact value size */
            font-weight: 700;
            color: #1e293b;
            margin: 5px 0;
        }

        /* Action Buttons */
        .action-btn {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            padding: 8px 16px;
            border-radius: 8px;
            color: #475569;
            text-decoration: none;
            font-size: 0.9rem;
            transition: 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }

        .action-btn:hover {
            background: #f8fafc;
            border-color: var(--ds-blue);
            color: var(--ds-blue);
        }

        /* Color Coding */
        .border-blue { border-left-color: #3B82F6; }
        .border-green { border-left-color: #10B981; }
        .border-orange { border-left-color: #F59E0B; }
        .border-purple { border-left-color: #8B5CF6; }

        .bg-soft-blue { background: rgba(59, 130, 246, 0.1); color: #3B82F6; }
        .bg-soft-green { background: rgba(16, 185, 129, 0.1); color: #10B981; }
        .bg-soft-orange { background: rgba(245, 158, 11, 0.1); color: #F59E0B; }
        .bg-soft-purple { background: rgba(139, 92, 246, 0.1); color: #8B5CF6; }

    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include_once 'includes/sidebar.php'; ?>
            
            <div class="col-md-10">
                <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-bars me-3 d-md-none"></i>
                        <h5 class="m-0 fw-bold">Overview</h5>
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
                    <div class="row g-3">
                        <div class="col-xl-3 col-md-6">
                            <div class="stat-card border-blue">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Today's Sales</h6>
                                        <div class="value"><?php echo $currency_symbol; ?> <?php echo number_format($today_sales, 2); ?></div>
                                    </div>
                                    <div class="icon-box bg-soft-blue"><i class="fas fa-coins"></i></div>
                                </div>
                            </div>
                        </div>

                        <?php if (isAdmin()): ?>
                        <div class="col-xl-3 col-md-6">
                            <div class="stat-card border-green">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Inventory</h6>
                                        <div class="value"><?php echo $total_products; ?> Items</div>
                                    </div>
                                    <div class="icon-box bg-soft-green"><i class="fas fa-box"></i></div>
                                </div>
                            </div>
                        </div>

                        <div class="col-xl-3 col-md-6">
                            <div class="stat-card border-orange">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Low Stock</h6>
                                        <div class="value text-danger"><?php echo $low_stock_items; ?></div>
                                    </div>
                                    <div class="icon-box bg-soft-orange"><i class="fas fa-exclamation-circle"></i></div>
                                </div>
                            </div>
                        </div>

                        <div class="col-xl-3 col-md-6">
                            <div class="stat-card border-purple">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <h6>Daily Profit</h6>
                                        <div class="value"><?php echo $currency_symbol; ?> <?php echo number_format($total_profit, 2); ?></div>
                                    </div>
                                    <div class="icon-box bg-soft-purple"><i class="fas fa-chart-line"></i></div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="mt-4">
                        <h6 class="text-muted fw-bold mb-3">QUICK ACTIONS</h6>
                        <div class="d-flex flex-wrap gap-2">
                            <a href="modules/pos.php" class="action-btn" style="border-left: 3px solid var(--ds-blue);">
                                <i class="fas fa-plus text-primary"></i> New Sale
                            </a>
                            <a href="modules/products.php" class="action-btn">
                                <i class="fas fa-barcode"></i> Products
                            </a>
                            <a href="modules/reports.php" class="action-btn">
                                <i class="fas fa-file-alt"></i> Reports
                            </a>
                        </div>
                    </div>

                </div> </div>
        </div>
    </div>
    
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    // Auto-refresh dashboard every 60 seconds
    setTimeout(function() {
        location.reload();
    }, 60000);
    
    // Format long numbers with commas
    document.addEventListener('DOMContentLoaded', function() {
        // Find all elements with currency amounts and format them
        const amountElements = document.querySelectorAll('.card-amount');
        amountElements.forEach(el => {
            const text = el.textContent;
            // Match any currency symbol followed by amount
            const amountMatch = text.match(/[^\d\s,.]*[\s]*([\d,]+\.\d{2})/);
            if (amountMatch) {
                const amount = parseFloat(amountMatch[1].replace(/,/g, ''));
                if (amount > 999999) {
                    // For very large amounts, show in millions
                    const currencySymbol = text.match(/^[^\d\s,.]*/)[0] || '';
                    el.textContent = currencySymbol + ' ' + (amount / 1000000).toFixed(2) + 'M';
                }
            }
        });
    });
    </script>
</body>
</html>