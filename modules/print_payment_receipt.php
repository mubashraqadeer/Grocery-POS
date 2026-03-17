<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$po_id = $_GET['po_id'] ?? 0;

if ($po_id == 0) {
    die("Invalid Purchase Order ID");
}

// Fetch store settings from database - same as receipt.php
$settings = [];
$settings_stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
$settings_data = $settings_stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($settings_data as $row) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Get purchase order details with supplier information
$stmt = $pdo->prepare("
    SELECT po.*, 
           s.name as supplier_name, 
           s.company, 
           s.address, 
           s.phone, 
           s.email,
           u.username as created_by_name
    FROM purchase_orders po
    JOIN suppliers s ON po.supplier_id = s.id
    JOIN users u ON po.created_by = u.id
    WHERE po.id = ?
");
$stmt->execute([$po_id]);
$purchase_order = $stmt->fetch();

if (!$purchase_order) {
    die("Purchase Order not found");
}

// Calculate paid and pending amounts
$grand_total = (float)$purchase_order['grand_total'];
$paid_amount = (float)$purchase_order['paid_amount'];
$pending_amount = $grand_total - $paid_amount;

// Set default values for missing fields to avoid warnings
$purchase_order['tax_amount'] = $purchase_order['tax_amount'] ?? 0;
$purchase_order['discount_amount'] = $purchase_order['discount_amount'] ?? 0;
$purchase_order['payment_status'] = $purchase_order['payment_status'] ?? 'PAID';

// Get purchase order items for display
$stmt = $pdo->prepare("
    SELECT poi.*, p.name as product_name
    FROM purchase_order_items poi
    JOIN products p ON poi.product_id = p.id
    WHERE poi.po_id = ?
");
$stmt->execute([$po_id]);
$items = $stmt->fetchAll();

// Generate receipt number
$receipt_no = 'PUR-' . date('Ymd') . '-' . str_pad($po_id, 4, '0', STR_PAD_LEFT);

// Get store information from settings with defaults - EXACTLY like receipt.php
$store_info = [
    'name' => defined('COMPANY_NAME') ? COMPANY_NAME : (defined('SITE_NAME_FINAL') ? SITE_NAME_FINAL : 'My Store'),
    'address' => defined('COMPANY_ADDRESS') ? COMPANY_ADDRESS : '',
    'phone' => defined('COMPANY_PHONE') ? COMPANY_PHONE : '',
    'email' => defined('COMPANY_EMAIL') ? COMPANY_EMAIL : ''
];

// Override with settings from database if available
$store_info['name'] = $settings['company_name'] ?? $store_info['name'];
$store_info['address'] = $settings['company_address'] ?? $store_info['address'];
$store_info['phone'] = $settings['company_phone'] ?? $store_info['phone'];
$store_info['email'] = $settings['company_email'] ?? $store_info['email'];

// ============== FIXED CURRENCY SECTION FOR HOSTINGER ==============
// Force currency symbol to be PKR by default
$currency_symbol = 'PKR';

try {
    // Check if we have currency in settings
    if (isset($settings['currency_symbol']) && !empty($settings['currency_symbol'])) {
        $db_currency = trim($settings['currency_symbol']);
        
        // If it's numeric (like 262145), ignore it and use PKR
        if (!is_numeric($db_currency)) {
            $currency_symbol = $db_currency;
        }
    } else {
        // Try direct database query as fallback
        $check_stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol' LIMIT 1");
        $check_stmt->execute();
        $db_currency = $check_stmt->fetchColumn();
        
        if ($db_currency && !empty($db_currency) && !is_numeric($db_currency)) {
            $currency_symbol = $db_currency;
        }
    }
} catch (Exception $e) {
    // Keep default PKR on error
    $currency_symbol = 'PKR';
}

// Define currency constant
if (!defined('CURRENCY_SYMBOL')) {
    define('CURRENCY_SYMBOL', $currency_symbol);
}

// Helper function to safely format currency
function formatCurrency($amount) {
    $symbol = CURRENCY_SYMBOL;
    // Double-check symbol is not numeric
    if (is_numeric($symbol)) {
        $symbol = 'PKR';
    }
    return $symbol . ' ' . number_format((float)$amount, 2);
}
// ============== END FIXED CURRENCY SECTION ==============

// Check for invoice logo
$invoice_logo = null;
if (isset($settings['invoice_logo']) && !empty($settings['invoice_logo'])) {
    $logo_path = '../' . $settings['invoice_logo'];
    if (file_exists($logo_path)) {
        $invoice_logo = $settings['invoice_logo'];
    }
}

// Define INVOICE_LOGO if not defined
if (!defined('INVOICE_LOGO') && $invoice_logo) {
    define('INVOICE_LOGO', $invoice_logo);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Receipt - <?php echo htmlspecialchars($purchase_order['po_number']); ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <style>
        /* ALL TEXT BOLD - same as receipt.php */
        * {
            font-weight: bold !important;
            color: #000000 !important;
        }
        
        /* Action buttons text white */
        .action-buttons .btn {
            color: #fff !important;
        }
        
        .action-buttons .btn i {
            color: #fff !important;
        }
        
        @media print {
            body {
                font-size: 14px;
                padding: 0;
                margin: 0;
                background: white !important;
            }
            
            .no-print {
                display: none !important;
            }
            
            .receipt-container {
                width: 80mm !important;
                margin: 0 auto !important;
                padding: 8px !important;
                border: none !important;
                box-shadow: none !important;
            }
            
            .receipt-header, .receipt-footer {
                text-align: center;
            }
            
            table {
                width: 100% !important;
            }
            
            th, td {
                padding: 4px 6px !important; 
                font-size: 12px !important; 
                font-weight: bold !important;
            }
            
            .store-name {
                font-size: 20px !important;
            }
            
            .store-info {
                font-size: 12px !important; 
            }
            
            .receipt-title {
                font-size: 16px !important; 
            }
            
            .receipt-info {
                font-size: 13px !important; 
            }
            
            .info-row {
                font-size: 13px !important; 
                margin-bottom: 6px;
            }
            
            .payment-details {
                font-size: 13px !important; 
                margin-top: 10px;
                padding-top: 8px;
                border-top: 2px dashed #000;
            }
            
            .amount-words {
                font-size: 11px !important; 
            }
            
            .receipt-footer {
                font-size: 12px !important; 
            }
            
            h1, h2, h3, h4, h5, h6, p, span, div {
                font-weight: bold !important;
            }
        }
        
        .receipt-container {
            width: 80mm;
            margin: 20px auto;
            padding: 18px;
            border: 1px solid #ddd;
            background: white;
            font-family: 'Courier New', monospace;
            font-weight: bold;
        }
        
        .receipt-header {
            text-align: center;
            border-bottom: 2px dashed #000;
            padding-bottom: 12px;
            margin-bottom: 18px; 
        }
        
        .store-name {
            font-size: 20px; 
            font-weight: bold;
            margin-bottom: 8px; 
            color: #000;
        }
        
        .store-info {
            font-size: 12px; 
            line-height: 1.4; 
            margin-bottom: 8px; 
            font-weight: bold;
            color: #000;
        }
        
        .receipt-title {
            font-size: 16px;
            font-weight: bold;
            text-align: center;
            margin: 12px 0; 
            padding: 8px 0;
            border-top: 2px solid #000;
            border-bottom: 2px solid #000;
            color: #000;
        }
        
        .receipt-info {
            font-size: 13px;
            margin-bottom: 18px;
        }
        
        .info-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 6px;
            font-size: 13px;
        }
        
        .info-label {
            font-weight: bold;
        }
        
        .info-value {
            font-weight: bold;
            text-align: right;
        }
        
        .receipt-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
        }
        
        .receipt-table th {
            text-align: left;
            border-bottom: 1px solid #000;
            padding: 8px 5px;
            font-size: 13px;
            font-weight: bold;
            color: #000;
        }
        
        .receipt-table td {
            padding: 6px 5px;
            font-size: 13px;
            border-bottom: 2px dashed #000;
            font-weight: bold;
            color: #000;
        }
        
        .receipt-table .total-row td {
            border-top: 2px solid #000;
            font-weight: bold;
            padding-top: 8px;
        }
        
        .payment-details {
            margin: 15px 0;
            padding: 10px;
            background: #f8f9fa;
            border: 1px solid #000;
            border-radius: 5px;
        }
        
        .payment-row {
            display: flex;
            justify-content: space-between;
            margin-bottom: 8px;
            font-size: 14px;
        }
        
        .paid-amount {
            color: black !important;
        }
        
        .pending-amount {
            color: black !important;
        }
        
        .receipt-footer {
            margin-top: 20px;
            padding-top: 12px;
            text-align: center;
            font-size: 12px;
        }
        
        .receipt-footer div {
            font-weight: bold;
            color: #000;
        }
        
        .barcode-container {
            text-align: center;
            margin: 15px 0;
        }
        
        .action-buttons {
            margin-top: 20px;
            text-align: center;
        }
        
        .action-buttons .btn {
            color: #fff !important;
        }
        
        .action-buttons .btn i {
            color: #fff !important;
        }
        
        .invoice-logo {
            max-width: 150px;
            max-height: 80px;
            margin-bottom: 12px;
        }
        
        h1, h2, h3, h4, h5, h6, p, span, div, td, th, li, a, strong, b {
            font-weight: bold !important;
            color: #000000 !important;
        }
        
        .text-muted {
            color: #000000 !important;
            opacity: 1;
        }
        
        .amount-words {
            font-size: 11px;
            text-align: center;
            margin: 12px 0;
            font-style: italic;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <!-- Action Buttons - Text White -->
                <div class="action-buttons no-print mb-3">
                    <button onclick="window.print()" class="btn btn-primary me-2">
                        <i class="fas fa-print"></i> Print Receipt
                    </button>
                    <a href="manage_purchases.php" class="btn btn-success">
                        <i class="fas fa-arrow-left"></i> Back to Purchases
                    </a>
                </div>
                
                <!-- Receipt Container -->
                <div class="receipt-container">
                    <!-- Store Header -->
                    <div class="receipt-header">
                        <?php if (isset($invoice_logo) && !empty($invoice_logo)): ?>
                        <div>
                            <img src="../<?php echo htmlspecialchars($invoice_logo); ?>" 
                                 alt="<?php echo htmlspecialchars($store_info['name']); ?> Logo" 
                                 class="invoice-logo">
                        </div>
                        <?php endif; ?>
                        
                        <div class="store-name"><?php echo htmlspecialchars($store_info['name']); ?></div>
                        <div class="store-info">
                            <?php echo htmlspecialchars($store_info['address']); ?><br>
                            <?php if ($store_info['phone']): ?>
                            Tel: <?php echo $store_info['phone']; ?><br>
                            <?php endif; ?>
                            <?php if ($store_info['email']): ?>
                            Email: <?php echo $store_info['email']; ?><br>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- Receipt Title -->
                    <div class="receipt-title">
                        PURCHASE RECEIPT
                    </div>
                    
                    <!-- Receipt Information -->
                    <div class="receipt-info">
                        <div class="info-row">
                            <span class="info-label">Receipt No:</span>
                            <span class="info-value"><?php echo $receipt_no; ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Date:</span>
                            <span class="info-value"><?php echo date('d/m/Y', strtotime($purchase_order['order_date'])); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Time:</span>
                            <span class="info-value"><?php echo date('h:i A'); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">PO Number:</span>
                            <span class="info-value"><?php echo htmlspecialchars($purchase_order['po_number']); ?></span>
                        </div>
                        <div class="info-row">
                            <span class="info-label">Supplier:</span>
                            <span class="info-value"><?php echo htmlspecialchars($purchase_order['supplier_name']); ?></span>
                        </div>
                        <?php if (!empty($purchase_order['address'])): ?>
                        <div class="info-row">
                            <span class="info-label">Address:</span>
                            <span class="info-value"><?php echo htmlspecialchars($purchase_order['address']); ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($purchase_order['phone'])): ?>
                        <div class="info-row">
                            <span class="info-label">Phone:</span>
                            <span class="info-value"><?php echo htmlspecialchars($purchase_order['phone']); ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Barcode -->
                    <div class="barcode-container">
                        <div id="poBarcode"></div>
                    </div>
                    
                    <!-- Items Table -->
                    <?php if (!empty($items)): ?>
                    <table class="receipt-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $total_qty = 0;
                            foreach ($items as $item): 
                                $total_qty += $item['quantity'];
                            ?>
                            <tr>
                                <td>
                                    <?php echo htmlspecialchars($item['product_name']); ?>
                                </td>
                                <td><?php echo $item['quantity']; ?></td>
                                <td><?php echo formatCurrency($item['unit_price']); ?></td>
                                <td><?php echo formatCurrency($item['total_price']); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                    
                    <!-- Totals -->
                    <table class="receipt-table">
                        <tr>
                            <td colspan="3" style="text-align: right;">Subtotal:</td>
                            <td><?php echo formatCurrency($purchase_order['grand_total']); ?></td>
                        </tr>
                        
                        <?php if ($purchase_order['tax_amount'] > 0): ?>
                        <tr>
                            <td colspan="3" style="text-align: right;">Tax:</td>
                            <td><?php echo formatCurrency($purchase_order['tax_amount']); ?></td>
                        </tr>
                        <?php endif; ?>
                        
                        <?php if ($purchase_order['discount_amount'] > 0): ?>
                        <tr>
                            <td colspan="3" style="text-align: right;">Discount:</td>
                            <td>-<?php echo formatCurrency($purchase_order['discount_amount']); ?></td>
                        </tr>
                        <?php endif; ?>
                        
                        <tr>
                            <td colspan="4" style="padding: 10px 0 5px 0; border-bottom: 1px solid #000;">
                                <strong>PAYMENT DETAILS</strong>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="3" style="text-align: right; border-bottom: none;">Paid:</td>
                            <td style="border-bottom: none;" class="paid-amount"><?php echo formatCurrency($paid_amount); ?></td>
                        </tr>
                        <tr>
                            <td colspan="3" style="text-align: right; border-bottom: none;">Pending:</td>
                            <td style="border-bottom: none;" class="pending-amount"><?php echo formatCurrency($pending_amount); ?></td>
                        </tr>
                        
                        <tr>
                            <td colspan="3" style="text-align: right;">Payment Status:</td>
                            <td><?php echo strtoupper($purchase_order['payment_status']); ?></td>
                        </tr>
                        
                    </table>
                    
                    <!-- Footer -->
                    <div class="receipt-footer">
                        <div style="margin-bottom: 10px;">
                            <strong>Thank you for your purchase!</strong>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- JavaScript Libraries -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    
    <script>
        $(document).ready(function() {
            JsBarcode("#poBarcode", "<?php echo $purchase_order['po_number']; ?>", {
                format: "CODE128",
                lineColor: "#000",
                width: 2,
                height: 40,
                displayValue: true,
                fontSize: 12,
                font: "monospace",
                textMargin: 5
            });
            
            <?php if (isset($_GET['auto_print'])): ?>
            setTimeout(function() {
                window.print();
            }, 500);
            <?php endif; ?>
        });
    </script>
</body>
</html>