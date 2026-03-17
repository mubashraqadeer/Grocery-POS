<?php
require_once '../config.php';

// Ensure Pakistan timezone is set
date_default_timezone_set('Asia/Karachi');

if (!isLoggedIn() || (!isAdmin() && !isCashier())) {
    header('Location: ../index.php');
    exit();
}

$invoice_no = $_GET['invoice'] ?? '';

// Initialize invoice_data array to avoid undefined warnings
$invoice_data = [];

// Fetch store settings from database FIRST (for live server)
$settings = [];
try {
    $settings_stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    $settings_data = $settings_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($settings_data as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch(Exception $e) {
    // If settings table doesn't exist, use defaults
    $settings = [];
}

// Check if invoice data exists in session
if (!empty($_SESSION['invoice_data']) && $_SESSION['invoice_data']['invoice_no'] == $invoice_no) {
    $invoice_data = $_SESSION['invoice_data'];
    
    // Convert session date to Pakistan time
    if (isset($invoice_data['date'])) {
        $date_obj = new DateTime($invoice_data['date']);
        $date_obj->setTimezone(new DateTimeZone('Asia/Karachi'));
        $invoice_data['date'] = $date_obj->format('Y-m-d H:i:s');
    }
    
    // FIX: Session data mein price ko sale_price mein bhi copy karein
    if (isset($invoice_data['items'])) {
        foreach ($invoice_data['items'] as &$item) {
            // Agar price hai lekin sale_price nahi, to sale_price = price kar do
            if (isset($item['price']) && !isset($item['sale_price'])) {
                $item['sale_price'] = $item['price'];
            }
            // Agar sale_price hai lekin price nahi, to price = sale_price kar do
            if (isset($item['sale_price']) && !isset($item['price'])) {
                $item['price'] = $item['sale_price'];
            }
        }
    }
} else {
    // Try to fetch from database
    try {
        $stmt = $pdo->prepare("SELECT s.*, u.username as cashier_name FROM sales s 
                               JOIN users u ON s.user_id = u.id 
                               WHERE s.invoice_no = ?");
        $stmt->execute([$invoice_no]);
        $sale = $stmt->fetch();
        
        if (!$sale) {
            die("Invoice not found!");
        }
        
        // Fetch sale items - FIXED: Added all price columns
        $stmt = $pdo->prepare("SELECT si.*, p.name as product_name, p.barcode, p.unit_type, p.sale_price 
                              FROM sale_items si 
                              JOIN products p ON si.product_id = p.id 
                              WHERE si.sale_id = ?");
        $stmt->execute([$sale['id']]);
        $items = $stmt->fetchAll();
        
        // Convert database time to Pakistan time
        $date_obj = new DateTime($sale['created_at']);
        $date_obj->setTimezone(new DateTimeZone('Asia/Karachi'));
        $pakistan_date = $date_obj->format('Y-m-d H:i:s');
        
        // Calculate subtotal correctly
        $subtotal = 0;
        foreach ($items as $item) {
            // FIX: Better price detection
            $unit_price = 0;
            if (isset($item['unit_price']) && $item['unit_price'] > 0) {
                $unit_price = (float)$item['unit_price'];
            } elseif (isset($item['price']) && $item['price'] > 0) {
                $unit_price = (float)$item['price'];
            } elseif (isset($item['sale_price']) && $item['sale_price'] > 0) {
                $unit_price = (float)$item['sale_price'];
            }
            
            $quantity = (int)($item['quantity'] ?? 0);
            $total = (float)($item['total_price'] ?? ($unit_price * $quantity));
            $subtotal += $total;
        }
        
        $invoice_data = [
            'invoice_no' => $sale['invoice_no'] ?? 'N/A',
            'date' => $pakistan_date,
            'items' => [],
            'subtotal' => $subtotal,
            'discount' => (float)($sale['discount_amount'] ?? 0),
            'tax' => (float)($sale['tax_amount'] ?? 0),
            'grand_total' => (float)($sale['total_amount'] ?? 0),
            'payment_method' => $sale['payment_method'] ?? 'cash',
            'amount_paid' => (float)($sale['amount_paid'] ?? 0),
            'change_amount' => (float)($sale['change_amount'] ?? 0),
            'cashier' => $sale['cashier_name'] ?? 'Unknown',
            'customer_name' => $sale['customer_name'] ?? 'Walk-in Customer'
        ];
        
        foreach ($items as $item) {
            // FIX: Better price detection for each item
            $unit_price = 0;
            if (isset($item['unit_price']) && $item['unit_price'] > 0) {
                $unit_price = (float)$item['unit_price'];
            } elseif (isset($item['price']) && $item['price'] > 0) {
                $unit_price = (float)$item['price'];
            } elseif (isset($item['sale_price']) && $item['sale_price'] > 0) {
                $unit_price = (float)$item['sale_price'];
            }
            
            $quantity = (int)($item['quantity'] ?? 0);
            $total = (float)($item['total_price'] ?? ($unit_price * $quantity));
            
            // FIX: Store both price keys for compatibility
            $invoice_data['items'][] = [
                'name' => $item['product_name'] ?? 'Unknown Product',
                'unit_type' => $item['unit_type'] ?? '',
                'quantity' => $quantity,
                'sale_price' => $unit_price,  // For database compatibility
                'price' => $unit_price,        // For session compatibility
                'total' => $total
            ];
        }
        
    } catch(PDOException $e) {
        die("Error fetching invoice: " . $e->getMessage());
    }
}

// Make sure all required keys exist to avoid warnings
$invoice_data = array_merge([
    'invoice_no' => 'N/A',
    'date' => date('Y-m-d H:i:s'),
    'items' => [],
    'subtotal' => 0,
    'discount' => 0,
    'tax' => 0,
    'grand_total' => 0,
    'payment_method' => 'cash',
    'amount_paid' => 0,
    'change_amount' => 0,
    'cashier' => 'Unknown',
    'customer_name' => 'Walk-in Customer'
], $invoice_data);

// Store contact info from settings
$store_info = [
    'name' => 'My Store', // Default fallback
    'address' => '',
    'phone' => '',
    'email' => ''
];

// Try to get from settings table first
if (!empty($settings['company_name'])) {
    $store_info['name'] = $settings['company_name'];
} elseif (defined('COMPANY_NAME') && COMPANY_NAME) {
    $store_info['name'] = COMPANY_NAME;
} elseif (defined('SITE_NAME_FINAL') && SITE_NAME_FINAL) {
    $store_info['name'] = SITE_NAME_FINAL;
}

// Address from settings
if (!empty($settings['company_address'])) {
    $store_info['address'] = $settings['company_address'];
} elseif (defined('COMPANY_ADDRESS') && COMPANY_ADDRESS) {
    $store_info['address'] = COMPANY_ADDRESS;
}

// Phone from settings
if (!empty($settings['company_phone'])) {
    $store_info['phone'] = $settings['company_phone'];
} elseif (defined('COMPANY_PHONE') && COMPANY_PHONE) {
    $store_info['phone'] = COMPANY_PHONE;
}

// Email from settings
if (!empty($settings['company_email'])) {
    $store_info['email'] = $settings['company_email'];
} elseif (defined('COMPANY_EMAIL') && COMPANY_EMAIL) {
    $store_info['email'] = COMPANY_EMAIL;
}

// Get currency symbol
$currency_symbol = 'Rs.';
if (!empty($settings['currency_symbol'])) {
    $currency_symbol = $settings['currency_symbol'];
} else {
    try {
        $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'currency_symbol'");
        $db_currency = $stmt->fetchColumn();
        if ($db_currency && !empty($db_currency)) {
            $currency_symbol = $db_currency;
        }
    } catch(Exception $e) {
        $currency_symbol = 'Rs.'; // Fallback
    }
}

// Define CURRENCY_SYMBOL if not defined
if (!defined('CURRENCY_SYMBOL')) {
    define('CURRENCY_SYMBOL', $currency_symbol);
}

// Get tax rate from settings
$tax_rate = 0;
if (!empty($settings['tax_rate'])) {
    $tax_rate = floatval($settings['tax_rate']);
} else {
    try {
        $stmt = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'tax_rate'");
        $tax_rate = floatval($stmt->fetchColumn() ?: 0);
    } catch(Exception $e) {}
}

// Get invoice logo
$invoice_logo = null;
if (!empty($settings['invoice_logo'])) {
    $invoice_logo = $settings['invoice_logo'];
}

// Define INVOICE_LOGO if not defined
if (!defined('INVOICE_LOGO') && $invoice_logo) {
    define('INVOICE_LOGO', $invoice_logo);
}

// Generate invoice message for WhatsApp
$whatsapp_message = generateWhatsAppMessage($invoice_data, $store_info, $tax_rate, $currency_symbol);

function generateWhatsAppMessage($invoice_data, $store_info, $tax_rate, $currency_symbol) {
    // Format date in Pakistan time
    $date_obj = new DateTime($invoice_data['date']);
    $formatted_date = $date_obj->format('d/m/Y h:i A');
    
    $message = "📋 *INVOICE RECEIPT*\n";
    $message .= "====================\n";
    $message .= "*Store:* " . $store_info['name'] . "\n";
    $message .= "*Invoice:* #" . $invoice_data['invoice_no'] . "\n";
    $message .= "*Date:* " . $formatted_date . "\n";
    $message .= "*Cashier:* " . $invoice_data['cashier'] . "\n";
    if (!empty($invoice_data['customer_name']) && $invoice_data['customer_name'] != 'Walk-in Customer') {
        $message .= "*Customer:* " . $invoice_data['customer_name'] . "\n";
    }
    $message .= "====================\n";
    
    // Items - FIXED: Check for both price and sale_price
    foreach ($invoice_data['items'] as $item) {
        // Try both price keys
        $price = 0;
        if (isset($item['price']) && $item['price'] > 0) {
            $price = (float)$item['price'];
        } elseif (isset($item['sale_price']) && $item['sale_price'] > 0) {
            $price = (float)$item['sale_price'];
        }
        
        $message .= "• " . ($item['name'] ?? 'Unknown') . "\n";
        $message .= "  " . ($item['quantity'] ?? 0) . " x " . $currency_symbol . " " . 
                    number_format($price, 2) . 
                    " = " . $currency_symbol . " " . number_format((float)($item['total'] ?? 0), 2) . "\n";
    }
    
    $message .= "====================\n";
    $message .= "*Subtotal:* " . $currency_symbol . " " . number_format((float)$invoice_data['subtotal'], 2) . "\n";
    
    if ($invoice_data['discount'] > 0) {
        $message .= "*Discount:* -" . $currency_symbol . " " . number_format((float)$invoice_data['discount'], 2) . "\n";
    }
    
    $message .= "*Tax (" . $tax_rate . "%):* " . $currency_symbol . " " . number_format((float)$invoice_data['tax'], 2) . "\n";
    $message .= "*Grand Total:* " . $currency_symbol . " " . number_format((float)$invoice_data['grand_total'], 2) . "\n";
    $message .= "*Payment Method:* " . strtoupper($invoice_data['payment_method']) . "\n";
    
    if ($invoice_data['amount_paid'] > 0) {
        $message .= "*Amount Paid:* " . $currency_symbol . " " . number_format((float)$invoice_data['amount_paid'], 2) . "\n";
    }
    
    if ($invoice_data['change_amount'] > 0) {
        $message .= "*Change:* " . $currency_symbol . " " . number_format((float)$invoice_data['change_amount'], 2) . "\n";
    }
    
    $message .= "====================\n";
    $message .= "💳 *" . $store_info['name'] . "*\n";
    if (!empty($store_info['address'])) {
        $message .= "📍 " . $store_info['address'] . "\n";
    }
    if (!empty($store_info['phone'])) {
        $message .= "📞 " . $store_info['phone'] . "\n";
    }
    $message .= "====================\n";
    $message .= "Thank you for shopping with us! 🛒\n";
    $message .= "Please visit again! ✨";
    
    return $message;
}

// Function to format date in Pakistan time
function pakistanDate($date_string, $format = 'd/m/Y h:i A') {
    try {
        $date = new DateTime($date_string);
        $date->setTimezone(new DateTimeZone('Asia/Karachi'));
        return $date->format($format);
    } catch(Exception $e) {
        return date($format);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice #<?php echo htmlspecialchars($invoice_data['invoice_no']); ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <!-- Google Fonts - Roboto -->
    <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;700;900&display=swap" rel="stylesheet">
    
    <!-- Thermal printer styles - INCREASED TEXT SIZE for better visibility -->
    <style>
        * {
            font-family: 'Roboto', sans-serif !important;
            font-weight: 700 !important;
            color: #000000 !important;
        }
        
        @media print {
            body {
                font-size: 16px;
                padding: 0;
                margin: 0;
                background: white !important;
                font-family: 'Roboto', sans-serif !important;
            }
            
            .no-print {
                display: none !important;
            }
            
            .receipt-container {
                width: 80mm !important;
                margin: 0 auto !important;
                padding: 10px !important;
                border: none !important;
                box-shadow: none !important;
            }
            
            table {
                width: 100% !important;
                border-collapse: collapse !important;
            }
            
            th, td {
                padding: 6px 8px !important;
                font-size: 14px !important;
                font-weight: 700 !important;
                border-bottom: 1px solid #000 !important;
            }
            
            th {
                font-weight: 900 !important;
                font-size: 15px !important;
                background-color: #f0f0f0 !important;
            }
            
            .store-name {
                font-size: 24px !important;
                font-weight: 900 !important;
                letter-spacing: 0.5px;
                margin-bottom: 10px;
            }
            
            .store-info {
                font-size: 14px !important;
                line-height: 1.5 !important;
                font-weight: 700 !important;
            }
            
            .total-row td {
                font-size: 16px !important;
                font-weight: 900 !important;
                border-top: 3px solid #000 !important;
            }
        }
        
        .receipt-container {
            width: 80mm;
            margin: 20px auto;
            padding: 15px;
            border: 1px solid #ddd;
            background: white;
            font-family: 'Roboto', sans-serif;
            font-weight: 700;
        }
        
        .receipt-header {
            text-align: center;
            border-bottom: 2px dashed #000;
            padding-bottom: 10px;
            margin-bottom: 15px;
        }
        
        .store-name {
            font-size: 22px;
            font-weight: 900;
            margin-bottom: 8px;
            color: #000;
        }
        
        .receipt-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
        }
        
        .receipt-table th {
            text-align: left;
            border-bottom: 2px solid #000;
            padding: 8px 5px;
            font-size: 14px;
            font-weight: 900;
            background-color: #f5f5f5;
        }
        
        .receipt-table td {
            padding: 8px 5px;
            font-size: 13px;
            border-bottom: 1px dotted #000;
            font-weight: 700;
        }
        
        .receipt-table .total-row td {
            border-top: 3px solid #000;
            font-weight: 900;
            padding-top: 8px;
            font-size: 15px;
        }
        
        .action-buttons {
            margin-top: 20px;
            text-align: center;
        }
        
        .btn {
            font-weight: 700 !important;
            color: white !important;
        }
        .modal-title
        {
            color:white;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <!-- Action Buttons -->
                <div class="action-buttons no-print mb-3">
                    <button onclick="window.print()" class="btn btn-primary me-2">
                         Print Receipt
                    </button>
                    <a href="pos.php" class="btn btn-success me-2">
                         New Sale
                    </a>
                    <button type="button" class="btn btn-success me-2" data-bs-toggle="modal" data-bs-target="#whatsappModal">
                         Send via WhatsApp
                    </button>
                </div>
                
                <!-- Receipt Container -->
                <div class="receipt-container">
                    <!-- Store Header -->
                    <div class="receipt-header">
                        <!-- Company Logo -->
                        <?php if (defined('INVOICE_LOGO') && INVOICE_LOGO): ?>
                        <div>
                            <img src="../<?php echo htmlspecialchars(INVOICE_LOGO); ?>" 
                                 alt="<?php echo htmlspecialchars($store_info['name']); ?> Logo" 
                                 style="max-width: 150px; max-height: 80px; margin-bottom: 10px;">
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
                        
                        <div style="font-size: 14px; margin-bottom: 8px; font-weight: 700;">
                            <strong>Invoice #:</strong> <?php echo htmlspecialchars($invoice_data['invoice_no']); ?><br>
                            <strong>Date:</strong> <?php echo pakistanDate($invoice_data['date'], 'd/m/Y h:i A'); ?><br>
                            <strong>Cashier:</strong> <?php echo htmlspecialchars($invoice_data['cashier']); ?><br>
                            <strong>Customer:</strong> <?php echo htmlspecialchars($invoice_data['customer_name']); ?>
                        </div>
                    </div>
                    
                    <!-- Barcode -->
                    <div class="barcode-container">
                        <div id="invoiceBarcode"></div>
                    </div>
                    
                    <!-- Items Table - FIXED: Price display -->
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
                            <?php foreach ($invoice_data['items'] as $item): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($item['name'] ?? ''); ?></strong>
                                </td>
                                <td><strong><?php echo $item['quantity'] ?? 0; ?> <?php echo $item['unit_type'] ?? ''; ?></strong></td>
                                <td><strong>
                                    <?php 
                                    // FIX: Check for both price and sale_price
                                    $price = 0;
                                    if (isset($item['price']) && $item['price'] > 0) {
                                        $price = (float)$item['price'];
                                    } elseif (isset($item['sale_price']) && $item['sale_price'] > 0) {
                                        $price = (float)$item['sale_price'];
                                    }
                                    echo $currency_symbol; ?> <?php echo number_format($price, 2); 
                                    ?>
                                </strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)($item['total'] ?? 0), 2); ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                            
                            <!-- Totals -->
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Subtotal:</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['subtotal'], 2); ?></strong></td>
                            </tr>
                            
                            <?php if ($invoice_data['discount'] > 0): ?>
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Discount:</strong></td>
                                <td><strong>-<?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['discount'], 2); ?></strong></td>
                            </tr>
                            <?php endif; ?>
                            
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Tax (<?php echo $tax_rate; ?>%):</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['tax'], 2); ?></strong></td>
                            </tr>
                            
                            <tr class="total-row">
                                <td colspan="3" style="text-align: right;"><strong>GRAND TOTAL:</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['grand_total'], 2); ?></strong></td>
                            </tr>
                            
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Payment Method:</strong></td>
                                <td><strong><?php echo strtoupper($invoice_data['payment_method']); ?></strong></td>
                            </tr>
                            
                            <?php if ($invoice_data['amount_paid'] > 0): ?>
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Amount Paid:</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['amount_paid'], 2); ?></strong></td>
                            </tr>
                            <?php endif; ?>
                            
                            <?php if ($invoice_data['change_amount'] > 0): ?>
                            <tr>
                                <td colspan="3" style="text-align: right;"><strong>Change:</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo number_format((float)$invoice_data['change_amount'], 2); ?></strong></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                    
                    <!-- Footer -->
                    <div class="receipt-footer">
                        <div style="margin-bottom: 12px; font-size: 14px; font-weight: 900;text-align: center;">
                            <strong>Thank you for shopping with us!</strong>
                        </div>
                        <div style="font-size: 12px; font-weight: 700;text-align: center;">
                            Software Provided by NetZonix: 0326-4374624
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- WhatsApp Modal -->
    <div class="modal fade" id="whatsappModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title">
                        Send Invoice via WhatsApp
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Customer WhatsApp Number</label>
                        <div class="input-group">
                            <span class="input-group-text">+92</span>
                            <input type="text" class="form-control" id="whatsappNumber" 
                                   placeholder="3XX XXXXXXX (without +92)" 
                                   pattern="[0-9]{10}" maxlength="10">
                        </div>
                        <small class="text-muted">Enter 10-digit number (e.g., 3001234567)</small>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Customer Name (Optional)</label>
                        <input type="text" class="form-control" id="customerName" 
                               placeholder="Enter customer name" value="<?php echo htmlspecialchars($invoice_data['customer_name'] ?? ''); ?>">
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Message Preview</label>
                        <div class="whatsapp-preview" id="whatsappPreview">
                            <?php echo htmlspecialchars($whatsapp_message); ?>
                        </div>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        The invoice will be sent as a WhatsApp message. Make sure the customer's number is correct.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success" onclick="sendWhatsAppInvoice()">
                    Send on WhatsApp
                    </button>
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
            // Generate barcode for invoice
            JsBarcode("#invoiceBarcode", "<?php echo $invoice_data['invoice_no']; ?>", {
                format: "CODE128",
                lineColor: "#000",
                width: 2,
                height: 50,
                displayValue: true,
                fontSize: 14,
                font: "Roboto, monospace",
                textMargin: 5,
                fontOptions: "bold"
            });
            
            // Auto print if needed
            <?php if (isset($_GET['auto_print'])): ?>
            setTimeout(function() {
                window.print();
            }, 500);
            <?php endif; ?>
            
            // Format WhatsApp number input
            $('#whatsappNumber').on('input', function() {
                var value = $(this).val().replace(/\D/g, '');
                $(this).val(value);
            });
            
            // Update WhatsApp message preview with name
            $('#customerName').on('input', function() {
                updateWhatsAppPreview();
            });
        });
        
        // Update WhatsApp preview
        function updateWhatsAppPreview() {
            var customerName = $('#customerName').val().trim();
            var baseMessage = <?php echo json_encode($whatsapp_message); ?>;
            
            if (customerName) {
                var personalizedMessage = `Dear ${customerName},\n\n` + baseMessage;
                $('#whatsappPreview').text(personalizedMessage);
            } else {
                $('#whatsappPreview').text(baseMessage);
            }
        }
        
        // Send WhatsApp Invoice
        function sendWhatsAppInvoice() {
            var phone = $('#whatsappNumber').val().trim();
            var customerName = $('#customerName').val().trim();
            
            if (!phone || phone.length !== 10) {
                alert('Please enter a valid 10-digit WhatsApp number (e.g., 3001234567)');
                $('#whatsappNumber').focus();
                return;
            }
            
            var baseMessage = <?php echo json_encode($whatsapp_message); ?>;
            var message = baseMessage;
            if (customerName) {
                message = `Dear ${customerName},\n\n` + baseMessage;
            }
            
            var encodedMessage = encodeURIComponent(message);
            var whatsappUrl = `https://wa.me/92${phone}?text=${encodedMessage}`;
            
            window.open(whatsappUrl, '_blank');
            $('#whatsappModal').modal('hide');
        }
    </script>
</body>
</html>