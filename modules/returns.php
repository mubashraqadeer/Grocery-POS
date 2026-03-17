<?php
require_once '../config.php';

if (!isLoggedIn() || (!isAdmin() && !isManager())) {
    header('Location: ../index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['username'];
$is_admin = isAdmin();

// Get currency from settings
$currency_symbol = 'PKR';
try {
    $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol'");
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($result && !empty($result['setting_value'])) {
        $currency_symbol = $result['setting_value'];
    }
} catch (Exception $e) {
    $currency_symbol = 'PKR';
}

// Function to format currency
function formatCurrency($amount) {
    global $currency_symbol;
    return $currency_symbol . ' ' . number_format($amount, 2);
}

// Handle barcode scan
if (isset($_GET['scan_barcode'])) {
    $scanned_barcode = trim($_GET['scan_barcode']);
    
    if (!empty($scanned_barcode)) {
        try {
            $stmt = $pdo->prepare("
                SELECT s.*, u.username as created_by_name
                FROM sales s
                JOIN sale_items si ON s.id = si.sale_id
                JOIN products p ON si.product_id = p.id
                JOIN users u ON s.user_id = u.id
                WHERE p.barcode = ?
                ORDER BY s.created_at DESC
                LIMIT 1
            ");
            $stmt->execute([$scanned_barcode]);
            $invoice = $stmt->fetch();
            
            if ($invoice) {
                $_SESSION['message'] = "Invoice found for barcode: " . $scanned_barcode;
                header('Location: returns.php?search_type=invoice_no&search=' . urlencode($scanned_barcode));
                exit();
            } else {
                $_SESSION['error'] = "No invoice found with product barcode: " . $scanned_barcode;
                header('Location: returns.php?error=1');
                exit();
            }
        } catch(PDOException $e) {
            $_SESSION['error'] = "Database error: " . $e->getMessage();
            header('Location: returns.php?error=1');
            exit();
        }
    }
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['search_invoice'])) {
        $search_type = 'invoice_no'; // Force to invoice_no only
        $search_value = trim($_POST['search_value']);
        
        if (empty($search_value)) {
            $_SESSION['error'] = "Please enter invoice number";
            header('Location: returns.php');
            exit();
        }
        
        header('Location: returns.php?search_type=' . $search_type . '&search=' . urlencode($search_value));
        exit();
    }
    
    elseif (isset($_POST['process_return'])) {
        $invoice_id = intval($_POST['invoice_id']);
        $return_type = $_POST['return_type'];
        $refund_method = $_POST['refund_method'];
        $return_date = $_POST['return_date'];
        $return_reason = trim($_POST['return_reason'] ?? '');
        
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("
                SELECT s.*, u.username as created_by_name
                FROM sales s
                JOIN users u ON s.user_id = u.id
                WHERE s.id = ?
            ");
            $stmt->execute([$invoice_id]);
            $invoice = $stmt->fetch();
            
            if (!$invoice) {
                throw new Exception("Invoice not found");
            }
            
            $check_table = $pdo->query("SHOW TABLES LIKE 'sale_returns'")->fetch();
            if (!$check_table) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS sale_returns (
                    id INT PRIMARY KEY AUTO_INCREMENT,
                    return_no VARCHAR(50) UNIQUE,
                    invoice_id INT,
                    customer_id INT,
                    customer_name VARCHAR(255),
                    return_date DATE,
                    return_type ENUM('full', 'partial'),
                    total_amount DECIMAL(10,2),
                    refund_method VARCHAR(50),
                    reason TEXT,
                    status ENUM('pending', 'completed', 'cancelled') DEFAULT 'pending',
                    created_by INT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    processed_at TIMESTAMP NULL
                )");
                
                $pdo->exec("CREATE TABLE IF NOT EXISTS sale_returns_items (
                    id INT PRIMARY KEY AUTO_INCREMENT,
                    return_id INT,
                    invoice_item_id INT,
                    product_id INT,
                    quantity DECIMAL(10,2),
                    unit_price DECIMAL(10,2),
                    total_price DECIMAL(10,2),
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                )");
            }
            
            $check_stmt = $pdo->prepare("
                SELECT COUNT(*) FROM sale_returns 
                WHERE invoice_id = ? AND status = 'completed'
            ");
            $check_stmt->execute([$invoice_id]);
            $existing_returns = $check_stmt->fetchColumn();
            
            if ($existing_returns > 0 && $return_type == 'full') {
                throw new Exception("Invoice already has completed returns");
            }
            
            $stmt = $pdo->prepare("
                SELECT si.*, p.name as product_name, p.barcode, p.category_id,
                       p.unit_type, p.sale_price as current_price,
                       COALESCE(SUM(sri.quantity), 0) as already_returned
                FROM sale_items si
                JOIN products p ON si.product_id = p.id
                LEFT JOIN sale_returns_items sri ON si.id = sri.invoice_item_id
                LEFT JOIN sale_returns sr ON sri.return_id = sr.id AND sr.status = 'completed'
                WHERE si.sale_id = ?
                GROUP BY si.id, p.id
            ");
            $stmt->execute([$invoice_id]);
            $invoice_items = $stmt->fetchAll();
            
            if (empty($invoice_items)) {
                throw new Exception("No items found in invoice");
            }
            
            $total_return_amount = 0;
            $return_items = [];
            
            if ($return_type == 'full') {
                foreach ($invoice_items as $item) {
                    $available_qty = $item['quantity'] - $item['already_returned'];
                    if ($available_qty > 0) {
                        $return_amount = $item['unit_price'] * $available_qty;
                        $total_return_amount += $return_amount;
                        
                        $return_items[] = [
                            'item_id' => $item['id'],
                            'product_id' => $item['product_id'],
                            'quantity' => $available_qty,
                            'unit_price' => $item['unit_price'],
                            'total_price' => $return_amount
                        ];
                    }
                }
            } else {
                $partial_items = $_POST['return_items'] ?? [];
                foreach ($partial_items as $item_id => $item_data) {
                    $return_qty = floatval($item_data['quantity']);
                    
                    if ($return_qty > 0) {
                        $original_item = null;
                        foreach ($invoice_items as $item) {
                            if ($item['id'] == $item_id) {
                                $original_item = $item;
                                break;
                            }
                        }
                        
                        if ($original_item) {
                            $available_qty = $original_item['quantity'] - $original_item['already_returned'];
                            if ($return_qty > $available_qty) {
                                throw new Exception("Return quantity for " . $original_item['product_name'] . " exceeds available quantity");
                            }
                            
                            $return_amount = ($original_item['unit_price'] * $return_qty);
                            $total_return_amount += $return_amount;
                            
                            $return_items[] = [
                                'item_id' => $original_item['id'],
                                'product_id' => $original_item['product_id'],
                                'quantity' => $return_qty,
                                'unit_price' => $original_item['unit_price'],
                                'total_price' => $return_amount
                            ];
                        }
                    }
                }
            }
            
            if ($total_return_amount <= 0) {
                throw new Exception("No items selected for return");
            }
            
            $year = date('Y');
            $month = date('m');
            $day = date('d');
            
            $return_stmt = $pdo->prepare("
                SELECT MAX(return_no) as last_return 
                FROM sale_returns 
                WHERE return_no LIKE 'RET-$year$month$day-%'
            ");
            $return_stmt->execute();
            $return_result = $return_stmt->fetch();
            
            if ($return_result && $return_result['last_return']) {
                $last_num = intval(substr($return_result['last_return'], -4));
                $new_num = str_pad($last_num + 1, 4, '0', STR_PAD_LEFT);
            } else {
                $new_num = '0001';
            }
            
            $return_no = "RET-$year$month$day-$new_num";
            
            $return_stmt = $pdo->prepare("
                INSERT INTO sale_returns (return_no, invoice_id, customer_id, customer_name, 
                                         return_date, return_type, total_amount, 
                                         refund_method, reason, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?)
            ");
            $return_stmt->execute([
                $return_no, $invoice_id, $invoice['customer_id'] ?? 0, $invoice['customer_name'] ?? 'Walk-in Customer',
                $return_date, $return_type, $total_return_amount,
                $refund_method, $return_reason, $user_id
            ]);
            
            $return_id = $pdo->lastInsertId();
            
            foreach ($return_items as $item) {
                $item_stmt = $pdo->prepare("
                    INSERT INTO sale_returns_items (return_id, invoice_item_id, product_id, 
                                                   quantity, unit_price, total_price)
                VALUES (?, ?, ?, ?, ?, ?)
                ");
                $item_stmt->execute([
                    $return_id, $item['item_id'], $item['product_id'],
                    $item['quantity'], $item['unit_price'], $item['total_price']
                ]);
                
                $update_stmt = $pdo->prepare("
                    UPDATE products 
                    SET stock_quantity = stock_quantity + ?
                    WHERE id = ?
                ");
                $update_stmt->execute([$item['quantity'], $item['product_id']]);
                
                $adj_stmt = $pdo->prepare("
                    INSERT INTO stock_adjustments (product_id, adjustment, reason, user_id)
                    VALUES (?, ?, ?, ?)
                ");
                $adj_stmt->execute([
                    $item['product_id'], 
                    $item['quantity'],
                    "Sale Return: " . $return_no . " - Invoice " . $invoice['invoice_no'],
                    $user_id
                ]);
            }
            
            $update_return_stmt = $pdo->prepare("
                UPDATE sale_returns 
                SET status = 'completed', processed_at = NOW()
                WHERE id = ?
            ");
            $update_return_stmt->execute([$return_id]);
            
            if ($refund_method != 'no_refund') {
                $check_refunds = $pdo->query("SHOW TABLES LIKE 'sale_refunds'")->fetch();
                if (!$check_refunds) {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS sale_refunds (
                        id INT PRIMARY KEY AUTO_INCREMENT,
                        return_id INT,
                        invoice_id INT,
                        refund_date DATE,
                        refund_method VARCHAR(50),
                        amount DECIMAL(10,2),
                        reference_no VARCHAR(100),
                        notes TEXT,
                        status ENUM('pending', 'completed', 'cancelled') DEFAULT 'pending',
                        created_by INT,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    )");
                }
                
                $refund_stmt = $pdo->prepare("
                    INSERT INTO sale_refunds (return_id, invoice_id, refund_date, 
                                            refund_method, amount, reference_no, 
                                            notes, status, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'completed', ?)
                ");
                $refund_stmt->execute([
                    $return_id, $invoice_id, $return_date, $refund_method,
                    $total_return_amount, '', $return_reason, $user_id
                ]);
            }
            
            $pdo->commit();
            
            $_SESSION['message'] = "Return processed successfully! Return Number: " . $return_no;
            header('Location: returns.php?view_return=' . $return_id);
            exit();
            
        } catch(PDOException $e) {
            $pdo->rollBack();
            $_SESSION['error'] = "Error processing return: " . $e->getMessage();
            header('Location: returns.php' . ($invoice_id ? '?search=' . $invoice_id : ''));
            exit();
        } catch(Exception $e) {
            $_SESSION['error'] = $e->getMessage();
            header('Location: returns.php' . ($invoice_id ? '?search=' . $invoice_id : ''));
            exit();
        }
    }
    
    elseif (isset($_POST['delete_return'])) {
        $return_id = intval($_POST['return_id']);
        
        try {
            $pdo->beginTransaction();
            
            if (!$is_admin) {
                throw new Exception("Only administrators can delete returns");
            }
            
            $stmt = $pdo->prepare("
                SELECT sr.*, s.invoice_no
                FROM sale_returns sr
                JOIN sales s ON sr.invoice_id = s.id
                WHERE sr.id = ?
            ");
            $stmt->execute([$return_id]);
            $return = $stmt->fetch();
            
            if (!$return) {
                throw new Exception("Return not found");
            }
            
            $stmt = $pdo->prepare("
                SELECT sri.*, p.name as product_name
                FROM sale_returns_items sri
                JOIN products p ON sri.product_id = p.id
                WHERE sri.return_id = ?
            ");
            $stmt->execute([$return_id]);
            $return_items = $stmt->fetchAll();
            
            foreach ($return_items as $item) {
                $update_stmt = $pdo->prepare("
                    UPDATE products 
                    SET stock_quantity = stock_quantity - ?
                    WHERE id = ?
                ");
                $update_stmt->execute([$item['quantity'], $item['product_id']]);
                
                $adj_stmt = $pdo->prepare("
                    INSERT INTO stock_adjustments (product_id, adjustment, reason, user_id)
                VALUES (?, ?, ?, ?)
                ");
                $adj_stmt->execute([
                    $item['product_id'], 
                    -$item['quantity'],
                    "Return Deleted: " . $return['return_no'] . " - Reversal",
                    $user_id
                ]);
            }
            
            $check_refunds = $pdo->query("SHOW TABLES LIKE 'sale_refunds'")->fetch();
            if ($check_refunds) {
                $refund_stmt = $pdo->prepare("DELETE FROM sale_refunds WHERE return_id = ?");
                $refund_stmt->execute([$return_id]);
            }
            
            $del_items = $pdo->prepare("DELETE FROM sale_returns_items WHERE return_id = ?");
            $del_items->execute([$return_id]);
            
            $del_return = $pdo->prepare("DELETE FROM sale_returns WHERE id = ?");
            $del_return->execute([$return_id]);
            
            $pdo->commit();
            
            $_SESSION['message'] = "Return deleted successfully!";
            header('Location: returns.php');
            exit();
            
        } catch(PDOException $e) {
            $pdo->rollBack();
            $_SESSION['error'] = "Error deleting return: " . $e->getMessage();
            header('Location: returns.php?view_return=' . $return_id);
            exit();
        } catch(Exception $e) {
            $_SESSION['error'] = $e->getMessage();
            header('Location: returns.php?view_return=' . $return_id);
            exit();
        }
    }
}

// Get search parameters
$search_type = 'invoice_no'; // Always invoice_no now
$search_value = $_GET['search'] ?? '';
$invoice_details = null;
$invoice_items = [];
$view_return_id = $_GET['view_return'] ?? 0;
$return_details = null;

// Search invoice
if (!empty($search_value)) {
    $stmt = $pdo->prepare("
        SELECT s.*, u.username as created_by_name
        FROM sales s
        JOIN users u ON s.user_id = u.id
        WHERE s.invoice_no LIKE ? OR s.id = ?
        ORDER BY s.id DESC
        LIMIT 1
    ");
    $search_term = "%$search_value%";
    $stmt->execute([$search_term, $search_value]);
    $invoice_details = $stmt->fetch();
    
    if ($invoice_details) {
        $stmt = $pdo->prepare("
            SELECT si.*, p.name as product_name, p.barcode, p.category_id,
                   p.unit_type, p.sale_price as current_price,
                   COALESCE(SUM(sri.quantity), 0) as already_returned
            FROM sale_items si
            JOIN products p ON si.product_id = p.id
            LEFT JOIN sale_returns_items sri ON si.id = sri.invoice_item_id
            LEFT JOIN sale_returns sr ON sri.return_id = sr.id AND sr.status = 'completed'
            WHERE si.sale_id = ?
            GROUP BY si.id, p.id
        ");
        $stmt->execute([$invoice_details['id']]);
        $invoice_items = $stmt->fetchAll();
    }
}

// Get return details if viewing
if ($view_return_id > 0) {
    $check_table = $pdo->query("SHOW TABLES LIKE 'sale_returns'")->fetch();
    if ($check_table) {
        $stmt = $pdo->prepare("
            SELECT sr.*, s.invoice_no, u.username as created_by_name
            FROM sale_returns sr
            JOIN sales s ON sr.invoice_id = s.id
            JOIN users u ON sr.created_by = u.id
            WHERE sr.id = ?
        ");
        $stmt->execute([$view_return_id]);
        $return_details = $stmt->fetch();
        
        if ($return_details) {
            $stmt = $pdo->prepare("
                SELECT sri.*, p.name as product_name, p.barcode, p.unit_type
                FROM sale_returns_items sri
                JOIN products p ON sri.product_id = p.id
                WHERE sri.return_id = ?
            ");
            $stmt->execute([$view_return_id]);
            $return_items = $stmt->fetchAll();
        }
    }
}

// Get recent returns
$recent_returns = [];
$check_table = $pdo->query("SHOW TABLES LIKE 'sale_returns'")->fetch();
if ($check_table) {
    $stmt = $pdo->prepare("
        SELECT sr.*, s.invoice_no, s.customer_name, u.username as created_by_name
        FROM sale_returns sr
        JOIN sales s ON sr.invoice_id = s.id
        JOIN users u ON sr.created_by = u.id
        ORDER BY sr.id DESC
        LIMIT 10
    ");
    $stmt->execute();
    $recent_returns = $stmt->fetchAll();
}

// Check for messages
$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Returns & Refunds - POS System</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    
    <style>
        :root {
            --ds-blue: #3B82F6;
            --bg-body: #f1f5f9;
        }
        
        body { 
            background-color: var(--bg-body); 
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; 
        }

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

        .stat-card {
            background: #ffffff;
            border: none;
            border-radius: 12px;
            padding: 15px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            border-left: 4px solid var(--ds-blue);
        }

        .data-card { 
            background: #fff; 
            border-radius: 15px; 
            border: none; 
            box-shadow: 0 4px 6px rgba(0,0,0,0.05); 
            margin-bottom: 20px;
            overflow: hidden;
        }
        
        .card-header-custom {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 1rem 1.5rem;
            border-radius: 12px 12px 0 0 !important;
        }
        
        /* Table Styles - Clean and Professional */
        .table {
            color: #1e293b;
            margin-bottom: 0;
        }
        .table thead th {
            background-color: #f8fafc;
            color: #475569;
            font-weight: 600;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 2px solid #e2e8f0;
            padding: 1rem 0.75rem;
            white-space: nowrap;
        }
        .table tbody td {
            padding: 1rem 0.75rem;
            vertical-align: middle;
            border-bottom: 1px solid #e9ecef;
            font-size: 0.9rem;
        }
        .table-hover tbody tr:hover {
            background-color: #f8fafc;
            transition: background-color 0.2s;
        }

        /* Status Badges - Soft and Modern */
        .badge {
            font-weight: 500;
            padding: 0.5em 1em;
            border-radius: 20px;
            font-size: 0.75rem;
        }
        .badge.bg-success-soft {
            background-color: rgba(40, 167, 69, 0.1) !important;
            color: #28a745 !important;
            border: 1px solid rgba(40, 167, 69, 0.3);
        }
        .badge.bg-warning-soft {
            background-color: rgba(255, 193, 7, 0.1) !important;
            color: #d39e00 !important;
            border: 1px solid rgba(255, 193, 7, 0.3);
        }
        .badge.bg-danger-soft {
            background-color: rgba(220, 53, 69, 0.1) !important;
            color: #dc3545 !important;
            border: 1px solid rgba(220, 53, 69, 0.3);
        }
        .badge.bg-info-soft {
            background-color: rgba(23, 162, 184, 0.1) !important;
            color: #17a2b8 !important;
            border: 1px solid rgba(23, 162, 184, 0.3);
        }
        .badge.bg-secondary-soft {
            background-color: rgba(108, 117, 125, 0.1) !important;
            color: #6c757d !important;
            border: 1px solid rgba(108, 117, 125, 0.3);
        }
        .badge.bg-light {
            background-color: #f8f9fa !important;
            color: #495057 !important;
            border: 1px solid #dee2e6 !important;
        }

        /* Action Buttons - Clean and Compact */
        .action-buttons {
            display: flex;
            gap: 4px;
            justify-content: center;
        }
        .btn-icon {
            width: 32px;
            height: 32px;
            padding: 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            transition: all 0.2s;
        }
        .btn-outline-primary {
            border: 1px solid #dee2e6;
            color: #3B82F6;
            background: white;
        }
        .btn-outline-primary:hover {
            background-color: #3B82F6;
            border-color: #3B82F6;
            color: white;
        }
        .btn-outline-danger {
            border: 1px solid #dee2e6;
            color: #dc3545;
            background: white;
        }
        .btn-outline-danger:hover {
            background-color: #dc3545;
            border-color: #dc3545;
            color: white;
        }

        /* Search Box - UPDATED: Smaller, Left-aligned */
        .search-box {
            background: #3B82F6;
            color: white;
            padding: 20px;
            border-radius: 15px;
            margin-bottom: 30px;
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
            max-width: 800px;
            margin-left: 0;
        }
        
        .invoice-card {
            border: none;
            border-radius: 15px;
            padding: 25px;
            margin-bottom: 20px;
            background: white;
            box-shadow: 0 5px 15px rgba(0,0,0,0.08);
        }
        
        .return-item-row {
            border-left: 4px solid var(--ds-blue);
            background-color: #f8fafc;
        }
        
        .total-row {
            background-color: #f1f5f9;
            font-weight: bold;
        }
        
        .barcode-input {
            font-size: 16px;
            height: 45px;
            border-radius: 8px !important;
            border: 2px solid rgba(255,255,255,0.3);
            background: rgba(255,255,255,0.95);
            font-weight: 500;
        }
        .barcode-input:focus {
            border-color: #fff;
            box-shadow: 0 0 0 3px rgba(255,255,255,0.3);
        }
        
        .scanner-active {
            animation: pulse 1.5s infinite;
        }
        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(255,255,255,0.7); }
            70% { box-shadow: 0 0 0 10px rgba(255,255,255,0); }
            100% { box-shadow: 0 0 0 0 rgba(255,255,255,0); }
        }
        
        .alert {
            animation: slideDown 0.5s;
        }
        @keyframes slideDown {
            from { transform: translateY(-100%); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        
        .modal-content {
            border-radius: 12px;
            overflow: hidden;
        }
        .modal-header {
            padding: 1rem 1.5rem;
        }
        .modal-header.bg-danger {
            background: linear-gradient(135deg, #dc3545 0%, #c82333 100%) !important;
        }
        .modal-footer {
            padding: 1rem 1.5rem;
        }
        
        .admin-badge {
            background: #ffc107;
            color: #000;
            font-size: 0.7rem;
            padding: 2px 5px;
            border-radius: 3px;
            margin-left: 5px;
        }
        
        /* Amount styling */
        .amount-positive {
            color: #28a745;
            font-weight: 600;
        }
        .amount-negative {
            color: #dc3545;
            font-weight: 600;
        }
        .fw-600 {
            font-weight: 600;
        }
        
        /* Custom button styles */
        .btn-scan {
            background-color: #ffc107;
            border: none;
            color: #000;
            font-weight: 500;
            height: 45px;
            padding: 0 25px;
            border-radius: 8px;
            white-space: nowrap;
        }
        .btn-scan:hover {
            background-color: #e0a800;
        }
        
        .btn-search {
            background-color: #f8f9fa;
            border: none;
            color: #000;
            font-weight: 500;
            height: 45px;
            padding: 0 20px;
            border-radius: 8px;
            white-space: nowrap;
        }
        .btn-search:hover {
            background-color: #e2e6ea;
        }
        
        .invoice-badge {
            background-color: #eef2ff;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            color: #4f46e5;
            display: inline-block;
        }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <!-- Sidebar -->
            <?php include '../includes/sidebar.php'; ?>
            
            <!-- Main Content -->
            <div class="col-md-10">
                <!-- Professional Navbar -->
                <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">
                            <i class="fas fa-undo-alt me-2"></i> Returns & Refunds
                        </h5>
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
                    <!-- Messages -->
                    <?php if ($message): ?>
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            <i class="bi bi-check-circle-fill me-2"></i>
                            <?php echo htmlspecialchars($message); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <i class="bi bi-exclamation-triangle-fill me-2"></i>
                            <?php echo htmlspecialchars($error); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($view_return_id > 0 && $return_details): ?>
                    <!-- Return Details View -->
                    <div class="card data-card mb-4">
                        <div class="card-header-custom d-flex justify-content-between align-items-center">
                            <h5 class="mb-0">
                                <i class="fas fa-file-invoice me-2"></i> 
                                Return Details: <?php echo $return_details['return_no']; ?>
                            </h5>
                            <div>
                                <span class="badge bg-white text-dark me-2">
                                    <?php echo ucfirst($return_details['status']); ?>
                                </span>
                                
                                <?php if ($is_admin): ?>
                                <button type="button" class="btn btn-sm btn-light" 
                                        data-bs-toggle="modal" 
                                        data-bs-target="#deleteReturnModal<?php echo $return_details['id']; ?>">
                                    <i class="fas fa-trash-alt me-1"></i> Delete
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="row mb-4">
                                <div class="col-md-6">
                                    <h6 class="fw-bold text-primary mb-3">Invoice Information</h6>
                                    <table class="table table-sm">
                                        <tr>
                                            <th width="40%">Invoice Number:</th>
                                            <td><?php echo $return_details['invoice_no']; ?></td>
                                        </tr>
                                        <tr>
                                            <th>Customer:</th>
                                            <td><?php echo htmlspecialchars($return_details['customer_name']); ?></td>
                                        </tr>
                                        <tr>
                                            <th>Return Type:</th>
                                            <td><span class="badge bg-info-soft"><?php echo ucfirst($return_details['return_type']); ?></span></td>
                                        </tr>
                                        <tr>
                                            <th>Processed By:</th>
                                            <td><?php echo $return_details['created_by_name']; ?></td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <h6 class="fw-bold text-primary mb-3">Return Information</h6>
                                    <table class="table table-sm">
                                        <tr>
                                            <th width="40%">Return Number:</th>
                                            <td><?php echo $return_details['return_no']; ?></td>
                                        </tr>
                                        <tr>
                                            <th>Return Date:</th>
                                            <td><?php echo date('d M Y', strtotime($return_details['return_date'])); ?></td>
                                        </tr>
                                        <tr>
                                            <th>Refund Method:</th>
                                            <td>
                                                <span class="badge bg-info-soft">
                                                    <?php echo ucfirst($return_details['refund_method']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th>Total Amount:</th>
                                            <td class="amount-negative"><?php echo formatCurrency($return_details['total_amount']); ?></td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                            
                            <!-- Return Items Table -->
                            <h6 class="fw-bold text-primary mb-3">Returned Items</h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-bordered table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Product</th>
                                            <th>Quantity</th>
                                            <th>Unit Price</th>
                                            <th>Total Price</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php 
                                        $total_amount = 0;
                                        foreach ($return_items as $index => $item): 
                                            $total_amount += $item['total_price'];
                                        ?>
                                        <tr>
                                            <td><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($item['product_name']); ?></strong>
                                                <br>
                                                <small class="text-muted">Code: <?php echo $item['barcode']; ?></small>
                                            </td>
                                            <td><?php echo number_format($item['quantity'], 2); ?></td>
                                            <td><?php echo formatCurrency($item['unit_price']); ?></td>
                                            <td><?php echo formatCurrency($item['total_price']); ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                        
                                        <tr class="total-row">
                                            <td colspan="4" class="text-end"><strong>TOTAL REFUND:</strong></td>
                                            <td><strong class="amount-negative"><?php echo formatCurrency($total_amount); ?></strong></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            
                            <?php if ($return_details['reason']): ?>
                            <div class="alert alert-info mt-3">
                                <i class="fas fa-info-circle me-2"></i>
                                <strong>Reason:</strong> <?php echo htmlspecialchars($return_details['reason']); ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Delete Modal for Return Details -->
                    <?php if ($is_admin): ?>
                    <div class="modal fade" id="deleteReturnModal<?php echo $return_details['id']; ?>" tabindex="-1">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content border-0 shadow">
                                <div class="modal-header bg-danger text-white">
                                    <h5 class="modal-title">
                                        <i class="fas fa-exclamation-triangle me-2"></i>
                                        Delete Return
                                    </h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body p-4">
                                    <p>Are you sure you want to delete return <strong><?php echo $return_details['return_no']; ?></strong>?</p>
                                    <p class="text-danger small mb-0">
                                        <i class="fas fa-info-circle me-1"></i>
                                        This will reverse all stock adjustments and cannot be undone.
                                    </p>
                                </div>
                                <div class="modal-footer bg-light">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="return_id" value="<?php echo $return_details['id']; ?>">
                                        <button type="submit" name="delete_return" class="btn btn-danger">
                                            <i class="fas fa-trash-alt me-1"></i> Yes, Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <?php else: ?>
                    
                    <!-- UPDATED SEARCH SECTION - Smaller, Left-aligned, No Dropdown -->
                    <div class="search-box">
                        <h5 class="mb-3" style="color: white;">
                            <i class="fas fa-search me-2"></i> Search Invoice for Return
                        </h5>
                        
                        <!-- Barcode Scan Row -->
                        <div class="mb-3">
                            <div class="d-flex align-items-center gap-2">
                                <div style="flex: 1;">
                                    <input type="text" class="form-control barcode-input scanner-active" 
                                           id="barcodeInput" 
                                           placeholder="Scan product barcode to find invoice..." 
                                           autocomplete="off" autofocus>
                                </div>
                                <div>
                                    <button class="btn btn-scan" onclick="scanBarcode()">
                                        <i class="fas fa-sync-alt me-2"></i> Scan
                                    </button>
                                </div>
                            </div>
                            
                            <div id="scanStatus" class="alert alert-success d-none mt-2" style="padding: 8px 12px;">
                                <i class="fas fa-check-circle me-2"></i>
                                <span id="scanMessage">Scanning...</span>
                            </div>
                        </div>
                        
                        <!-- Manual Invoice Search - No Dropdown -->
                        <form method="POST">
                            <div class="d-flex align-items-center gap-2">
                                <div style="flex: 1;">
                                    <input type="text" class="form-control" name="search_value" id="searchValue"
                                           placeholder="Enter invoice number" 
                                           value="<?php echo htmlspecialchars($search_value); ?>" 
                                           required
                                           style="height: 45px; border-radius: 8px;">
                                </div>
                                <div>
                                    <button type="submit" name="search_invoice" class="btn btn-search">
                                        <i class="fas fa-search me-2"></i> Search
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                    
                    <?php if ($invoice_details): ?>
                    <!-- Invoice Found - Show Return Form -->
                    <div class="invoice-card">
                        <div class="invoice-summary bg-light p-3 rounded mb-4">
                            <div class="row">
                                <div class="col-md-4">
                                    <p class="mb-1"><strong>Invoice No:</strong> <span class="invoice-badge"><?php echo $invoice_details['invoice_no']; ?></span></p>
                                    <p class="mb-1"><strong>Customer:</strong> <?php echo htmlspecialchars($invoice_details['customer_name'] ?? 'Walk-in Customer'); ?></p>
                                </div>
                                <div class="col-md-4">
                                    <p class="mb-1"><strong>Date:</strong> <?php echo date('d M Y', strtotime($invoice_details['created_at'] ?? 'now')); ?></p>
                                    <p class="mb-1"><strong>Payment:</strong> <?php echo ucfirst($invoice_details['payment_method'] ?? 'cash'); ?></p>
                                </div>
                                <div class="col-md-4 text-end">
                                    <p class="mb-1"><strong>Items:</strong> <?php echo count($invoice_items); ?> items</p>
                                </div>
                            </div>
                        </div>
                        
                        <form method="POST" id="returnForm">
                            <input type="hidden" name="invoice_id" value="<?php echo $invoice_details['id']; ?>">
                            
                            <div class="row mb-4">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Return Type</label>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="return_type" 
                                               id="full_return" value="full" checked onchange="toggleReturnType()">
                                        <label class="form-check-label" for="full_return">
                                            Full Return (Return all items)
                                        </label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="return_type" 
                                               id="partial_return" value="partial" onchange="toggleReturnType()">
                                        <label class="form-check-label" for="partial_return">
                                            Partial Return (Select specific items)
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Return Date</label>
                                        <input type="date" class="form-control" name="return_date" 
                                               value="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                </div>
                            </div>
                            
                            <h6 class="fw-bold text-primary mb-3">Invoice Items</h6>
                            <div class="table-responsive mb-4">
                                <table class="table table-bordered">
                                    <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Product</th>
                                            <th>Sold Qty</th>
                                            <th>Returned</th>
                                            <th>Available</th>
                                            <th>Unit Price</th>
                                            <th>Return Qty</th>
                                            <th>Return Amount</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php 
                                        $total_available = 0;
                                        $total_returnable_amount = 0;
                                        
                                        foreach ($invoice_items as $index => $item): 
                                            $available_qty = $item['quantity'] - $item['already_returned'];
                                            $total_available += $available_qty;
                                            $available_amount = $available_qty * $item['unit_price'];
                                            $total_returnable_amount += $available_amount;
                                        ?>
                                        <tr class="<?php echo $available_qty > 0 ? 'return-item-row' : ''; ?>">
                                            <td><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($item['product_name']); ?></strong>
                                                <br>
                                                <small class="text-muted">Code: <?php echo $item['barcode']; ?></small>
                                            </td>
                                            <td class="text-center"><?php echo number_format($item['quantity'], 2); ?></td>
                                            <td class="text-center"><?php echo number_format($item['already_returned'], 2); ?></td>
                                            <td class="text-center text-success fw-bold"><?php echo number_format($available_qty, 2); ?></td>
                                            <td class="text-end"><?php echo formatCurrency($item['unit_price']); ?></td>
                                            <td>
                                                <?php if ($available_qty > 0): ?>
                                                <input type="number" class="form-control form-control-sm qty-input" 
                                                       name="return_items[<?php echo $item['id']; ?>][quantity]" 
                                                       value="<?php echo $available_qty; ?>" 
                                                       min="0" max="<?php echo $available_qty; ?>" 
                                                       step="0.01" style="display: none;"
                                                       onchange="calculateReturnAmount(this, <?php echo $item['unit_price']; ?>, <?php echo $index; ?>)">
                                                <div class="text-muted small text-center">Max: <?php echo number_format($available_qty, 2); ?></div>
                                                <?php else: ?>
                                                <span class="text-muted">N/A</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end" id="return_amount_<?php echo $index; ?>">
                                                <?php echo formatCurrency($available_amount); ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                        
                                        <tr class="total-row">
                                            <td colspan="6" class="text-end"><strong>MAXIMUM RETURNABLE:</strong></td>
                                            <td class="text-center"><strong><?php echo number_format($total_available, 2); ?></strong></td>
                                            <td class="text-end"><strong class="amount-positive"><?php echo formatCurrency($total_returnable_amount); ?></strong></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            
                            <?php if ($total_available > 0): ?>
                            <div class="row mb-4">
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Refund Method</label>
                                    <select class="form-select" name="refund_method" required>
                                        <option value="cash">Cash</option>
                                        <option value="bank_transfer">Bank Transfer</option>
                                        <option value="cheque">Cheque</option>
                                        <option value="credit_card">Credit Card</option>
                                        <option value="debit_card">Debit Card</option>
                                        <option value="wallet">Wallet Credit</option>
                                        <option value="no_refund">No Refund (Exchange Only)</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-bold">Return Reason</label>
                                    <textarea class="form-control" name="return_reason" rows="2" 
                                              placeholder="Reason for return (optional)"></textarea>
                                </div>
                            </div>
                            
                            <div class="text-center">
                                <button type="submit" name="process_return" class="btn btn-danger btn-lg px-5">
                                    <i class="fas fa-undo me-2"></i> Process Return & Refund
                                </button>
                            </div>
                            <?php else: ?>
                            <div class="alert alert-warning text-center">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                No items available for return. All items have already been returned.
                            </div>
                            <?php endif; ?>
                        </form>
                    </div>
                    <?php elseif (!empty($search_value)): ?>
                    <div class="alert alert-warning text-center" style="max-width: 800px;">
                        <i class="fas fa-exclamation-triangle fa-3x mb-3"></i>
                        <h4>No invoice found!</h4>
                        <p class="mb-0">No invoice found with invoice number: <strong><?php echo htmlspecialchars($search_value); ?></strong></p>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Recent Returns -->
                    <?php if (!empty($recent_returns)): ?>
                    <div class="card data-card mt-4">
                        <div class="card-header-custom d-flex justify-content-between align-items-center">
                            <h5 class="mb-0">
                                <i class="fas fa-history me-2"></i> Recent Returns
                                <span class="badge bg-white text-primary ms-2"><?php echo count($recent_returns); ?> returns</span>
                            </h5>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th>Return No</th>
                                            <th>Invoice No</th>
                                            <th>Customer</th>
                                            <th>Date</th>
                                            <th>Type</th>
                                            <th>Amount</th>
                                            <th>Refund Method</th>
                                            <th>Status</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($recent_returns as $return): ?>
                                        <tr>
                                            <td>
                                                <span class="fw-600 text-primary"><?php echo $return['return_no']; ?></span>
                                            </td>
                                            <td><?php echo $return['invoice_no']; ?></td>
                                            <td><?php echo htmlspecialchars($return['customer_name']); ?></td>
                                            <td>
                                                <span class="text-muted small"><?php echo date('d M Y', strtotime($return['return_date'])); ?></span>
                                            </td>
                                            <td>
                                                <?php if ($return['return_type'] == 'full'): ?>
                                                    <span class="badge bg-light">Full</span>
                                                <?php else: ?>
                                                    <span class="badge bg-info-soft">Partial</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="amount-negative fw-600">
                                                <?php echo formatCurrency($return['total_amount']); ?>
                                            </td>
                                            <td>
                                                <span class="badge bg-secondary-soft">
                                                    <?php echo ucfirst($return['refund_method']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php 
                                                $status_class = '';
                                                switch($return['status']) {
                                                    case 'completed':
                                                        $status_class = 'bg-success-soft';
                                                        break;
                                                    case 'pending':
                                                        $status_class = 'bg-warning-soft';
                                                        break;
                                                    case 'cancelled':
                                                        $status_class = 'bg-danger-soft';
                                                        break;
                                                    default:
                                                        $status_class = 'bg-secondary-soft';
                                                }
                                                ?>
                                                <span class="badge <?php echo $status_class; ?>">
                                                    <?php echo ucfirst($return['status']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="action-buttons">
                                                    <!-- View Button -->
                                                    <a href="returns.php?view_return=<?php echo $return['id']; ?>" 
                                                       class="btn btn-icon btn-outline-primary" 
                                                       title="View Details"
                                                       data-bs-toggle="tooltip">
                                                        <i class="fas fa-eye"></i>
                                                    </a>
                                                    
                                                    <!-- Delete Button - Only for admin -->
                                                    <?php if ($is_admin): ?>
                                                    <button type="button" 
                                                            class="btn btn-icon btn-outline-danger" 
                                                            title="Delete Return"
                                                            data-bs-toggle="modal" 
                                                            data-bs-target="#deleteReturnModal<?php echo $return['id']; ?>">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </button>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    
                    <!-- Delete Modals for Each Return -->
                    <?php if ($is_admin): ?>
                        <?php foreach ($recent_returns as $return): ?>
                        <div class="modal fade" id="deleteReturnModal<?php echo $return['id']; ?>" tabindex="-1">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content border-0 shadow">
                                    <div class="modal-header bg-danger text-white">
                                        <h5 class="modal-title">
                                            <i class="fas fa-exclamation-triangle me-2"></i>
                                            Delete Return
                                        </h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <p>Are you sure you want to delete return <strong><?php echo $return['return_no']; ?></strong>?</p>
                                        <p class="text-danger small mb-0">
                                            <i class="fas fa-info-circle me-1"></i>
                                            This will reverse all stock adjustments and cannot be undone.
                                        </p>
                                    </div>
                                    <div class="modal-footer bg-light">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="return_id" value="<?php echo $return['id']; ?>">
                                            <button type="submit" name="delete_return" class="btn btn-danger">
                                                <i class="fas fa-trash-alt me-1"></i> Yes, Delete
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    
    <!-- JavaScript -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
    $(document).ready(function() {
        $('#barcodeInput').focus();
        
        // Initialize tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl)
        });
        
        let scanTimeout;
        $('#barcodeInput').on('input', function() {
            const barcode = $(this).val().trim();
            clearTimeout(scanTimeout);
            
            scanTimeout = setTimeout(function() {
                if (barcode.length >= 3) {
                    scanBarcode();
                }
            }, 500);
        });
        
        toggleReturnType();
        
        $('#barcodeInput').on('change', function() {
            const barcode = $(this).val().trim();
            if (barcode) {
                $('#searchValue').val(barcode);
            }
        });
        
        setTimeout(() => {
            document.querySelectorAll('.alert').forEach(alert => {
                alert.classList.remove('show');
                setTimeout(() => alert.remove(), 300);
            });
        }, 5000);
    });
    
    function scanBarcode() {
        const barcode = $('#barcodeInput').val().trim();
        
        if (!barcode) {
            showScanStatus('Please enter a barcode', 'danger');
            return;
        }
        
        showScanStatus('Scanning...', 'info');
        
        $.ajax({
            url: 'returns.php',
            method: 'GET',
            data: { scan_barcode: barcode },
            success: function(response) {
                if (response.includes('search=') || response.includes('success=1')) {
                    showScanStatus('Invoice found!', 'success');
                    setTimeout(() => {
                        window.location.href = 'returns.php?search=' + encodeURIComponent(barcode);
                    }, 1000);
                } else if (response.includes('error=1') || response.includes('error')) {
                    showScanStatus('No invoice found', 'danger');
                    setTimeout(() => {
                        $('#barcodeInput').val('').focus();
                    }, 1500);
                } else {
                    window.location.href = 'returns.php?search=' + encodeURIComponent(barcode);
                }
            },
            error: function() {
                showScanStatus('Error scanning', 'danger');
                setTimeout(() => {
                    $('#barcodeInput').val('').focus();
                }, 1500);
            }
        });
    }
    
    function showScanStatus(message, type) {
        const scanStatus = $('#scanStatus');
        const scanMessage = $('#scanMessage');
        
        scanMessage.text(message);
        scanStatus.removeClass('alert-success alert-danger alert-info d-none');
        scanStatus.addClass('alert-' + type);
        scanStatus.removeClass('d-none');
        
        setTimeout(() => {
            scanStatus.addClass('d-none');
        }, 3000);
    }
    
    function toggleReturnType() {
        var returnType = $('input[name="return_type"]:checked').val();
        
        if (returnType === 'full') {
            $('.qty-input').hide();
            $('.qty-input').each(function() {
                var maxQty = $(this).attr('max');
                $(this).val(maxQty);
                var index = $(this).attr('onchange').match(/calculateReturnAmount\(this, ([\d\.]+), (\d+)\)/);
                if (index) {
                    calculateReturnAmount(this, parseFloat(index[1]), parseInt(index[2]));
                }
            });
        } else {
            $('.qty-input').show();
            $('.qty-input').each(function() {
                $(this).val(0);
                var index = $(this).attr('onchange').match(/calculateReturnAmount\(this, ([\d\.]+), (\d+)\)/);
                if (index) {
                    calculateReturnAmount(this, parseFloat(index[1]), parseInt(index[2]));
                }
            });
        }
    }
    
    function calculateReturnAmount(input, unitPrice, index) {
        var quantity = parseFloat($(input).val()) || 0;
        var maxQty = parseFloat($(input).attr('max')) || 0;
        
        if (quantity > maxQty) {
            quantity = maxQty;
            $(input).val(maxQty);
        }
        
        var amount = quantity * unitPrice;
        $('#return_amount_' + index).text('<?php echo $currency_symbol; ?> ' + amount.toFixed(2));
    }
    
    $('#returnForm').submit(function(e) {
        var returnType = $('input[name="return_type"]:checked').val();
        
        if (returnType === 'partial') {
            var hasSelectedItems = false;
            $('.qty-input').each(function() {
                if ($(this).val() > 0) {
                    hasSelectedItems = true;
                }
            });
            
            if (!hasSelectedItems) {
                alert('Please select at least one item for return.');
                e.preventDefault();
                return false;
            }
        }
        
        return true;
    });
    </script>
</body>
</html>