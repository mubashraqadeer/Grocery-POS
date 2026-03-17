<?php
require_once '../config.php';

// Ensure Pakistan timezone is set
if (date_default_timezone_get() != 'Asia/Karachi') {
    date_default_timezone_set('Asia/Karachi');
}

if (!isLoggedIn() || (!isAdmin() && !isCashier())) {
    header('Location: ../index.php');
    exit();
}

$invoice_no = $_GET['invoice'] ?? '';

// FIX: Validate and correct currency symbol if it's numeric
$currency_symbol = CURRENCY_SYMBOL;
// Check if currency symbol is numeric (like 262145) and force PKR
if (is_numeric($currency_symbol) || !preg_match('/[^\d]/', $currency_symbol)) {
    $currency_symbol = 'PKR'; // Force to PKR if it's numeric
}

// ALWAYS fetch fresh data from database, don't rely on session
try {
    // Fetch sale details
    $stmt = $pdo->prepare("SELECT s.*, u.username as cashier_name, c.name as customer_name, c.phone as customer_phone 
                           FROM sales s 
                           JOIN users u ON s.user_id = u.id 
                           LEFT JOIN customers c ON s.credit_customer_id = c.id 
                           WHERE s.invoice_no = ?");
    $stmt->execute([$invoice_no]);
    $sale = $stmt->fetch();
    
    if (!$sale) {
        die("Invoice not found!");
    }
    
    // Fetch sale items
    $stmt = $pdo->prepare("SELECT si.*, p.name as product_name, p.barcode, p.unit_type 
                          FROM sale_items si 
                          JOIN products p ON si.product_id = p.id 
                          WHERE si.sale_id = ?");
    $stmt->execute([$sale['id']]);
    $items = $stmt->fetchAll();
    
    // Convert database time to Pakistan time
    $date_obj = new DateTime($sale['created_at']);
    $date_obj->setTimezone(new DateTimeZone('Asia/Karachi'));
    $pakistan_date = $date_obj->format('Y-m-d H:i:s');
    
    // Calculate subtotal (total - tax + discount) - Ensure all are treated as floats
    $subtotal = (float)$sale['total_amount'] + (float)$sale['discount_amount'] - (float)$sale['tax_amount'];
    
    $invoice_data = [
        'invoice_no' => $sale['invoice_no'],
        'date' => $pakistan_date,
        'db_date' => $sale['created_at'],
        'items' => [],
        'subtotal' => $subtotal,
        'discount' => (float)$sale['discount_amount'],
        'tax' => (float)$sale['tax_amount'],
        'grand_total' => (float)$sale['total_amount'],
        'payment_method' => $sale['payment_method'],
        'payment_status' => $sale['payment_status'],
        'amount_paid' => (float)$sale['amount_paid'],
        'change_amount' => (float)$sale['change_amount'],
        'cashier' => $sale['cashier_name'],
        'customer_name' => $sale['customer_name'] ?? 'Walk-in Customer',
        'customer_phone' => $sale['customer_phone'] ?? 'N/A',
        'credit_due_date' => $sale['credit_due_date'] ?? null
    ];
    
    foreach ($items as $item) {
        $invoice_data['items'][] = [
            'name' => $item['product_name'],
            'unit_type' => $item['unit_type'],
            'quantity' => (float)$item['quantity'],
            'sale_price' => (float)$item['unit_price'],
            'total' => (float)$item['total_price']
        ];
    }
    
} catch(PDOException $e) {
    die("Error fetching invoice: " . $e->getMessage());
}

// Store contact info from settings
$store_info = [
    'name' => COMPANY_NAME ?: SITE_NAME_FINAL,
    'address' => COMPANY_ADDRESS,
    'phone' => COMPANY_PHONE,
    'email' => COMPANY_EMAIL,
];

// Get tax rate from settings
$tax_rate = getTaxRate();

// Generate invoice message for WhatsApp
$whatsapp_message = generateWhatsAppMessage($invoice_data, $store_info, $tax_rate, $currency_symbol);

function generateWhatsAppMessage($invoice_data, $store_info, $tax_rate, $currency_symbol) {
    // Format date in Pakistan time
    $date_obj = new DateTime($invoice_data['date']);
    $date_obj->setTimezone(new DateTimeZone('Asia/Karachi'));
    $formatted_date = $date_obj->format('d/m/Y h:i A');
    
    $message = "📋 *INVOICE RECEIPT*\n";
    $message .= "====================\n";
    $message .= "*Store:* " . $store_info['name'] . "\n";
    $message .= "*Invoice:* #" . $invoice_data['invoice_no'] . "\n";
    $message .= "*Date:* " . $formatted_date . "\n";
    $message .= "*Cashier:* " . $invoice_data['cashier'] . "\n";
    
    // Add customer info for credit sales
    if (isset($invoice_data['customer_name']) && $invoice_data['customer_name'] != 'Walk-in Customer') {
        $message .= "*Customer:* " . $invoice_data['customer_name'] . "\n";
        $message .= "*Phone:* " . $invoice_data['customer_phone'] . "\n";
    }
    
    $message .= "====================\n";
    
    // Items
    foreach ($invoice_data['items'] as $item) {
        $message .= "• " . $item['name'] . " - " . formatNumber($item['quantity'], 0) . "x " . $currency_symbol . " " . formatNumber($item['sale_price'], 2) . "\n";
    }
    
    $message .= "====================\n";
    $message .= "*Subtotal:* " . $currency_symbol . " " . formatNumber($invoice_data['subtotal'], 2) . "\n";
    
    if ($invoice_data['discount'] > 0) {
        $message .= "*Discount:* -" . $currency_symbol . " " . formatNumber($invoice_data['discount'], 2) . "\n";
    }
    
    $message .= "*Tax (" . $tax_rate . "%):* " . $currency_symbol . " " . formatNumber($invoice_data['tax'], 2) . "\n";
    $message .= "*Grand Total:* " . $currency_symbol . " " . formatNumber($invoice_data['grand_total'], 2) . "\n";
    $message .= "*Payment Method:* CREDIT\n";
    $message .= "*Status:* " . strtoupper($invoice_data['payment_status']) . "\n";
    
    
    $message .= "====================\n";
    $message .= "💳 *" . $store_info['name'] . "*\n";
    $message .= "📍 " . $store_info['address'] . "\n";
    $message .= "📞 " . $store_info['phone'] . "\n";
    $message .= "====================\n";
    
    // Add different message based on payment status
    if ($invoice_data['payment_status'] == 'completed') {
        $message .= "✅ *PAYMENT COMPLETED*\n";
        $message .= "Thank you for your payment!\n";
    } else {
        $message .= "Please pay by due date to avoid late fees.\n";
    }
    
    $message .= "Thank you for shopping with us! 🛒";
    
    return urlencode($message);
}

// Function to format date in Pakistan time
function pakistanDate($date_string, $format = 'd/m/Y h:i A') {
    $date = new DateTime($date_string);
    $date->setTimezone(new DateTimeZone('Asia/Karachi'));
    return $date->format($format);
}

// Safe number formatting function to prevent Hostinger issues
function formatNumber($number, $decimals = 2) {
    // Handle null or empty values
    if ($number === null || $number === '') {
        return number_format(0, $decimals, '.', '');
    }
    
    // Convert to float and ensure proper formatting
    $number = (float)str_replace(',', '', $number);
    
    // Use number_format with explicit parameters
    return number_format($number, $decimals, '.', '');
}

// Function specifically for currency display with symbol validation
function formatCurrency($amount, $currency_symbol) {
    return $currency_symbol . ' ' . formatNumber($amount, 2);
}

// Function to validate and fix currency symbol
function getValidCurrencySymbol() {
    $symbol = CURRENCY_SYMBOL;
    // Check if symbol is numeric or contains only digits
    if (is_numeric($symbol) || preg_match('/^\d+$/', $symbol)) {
        return 'Rs.'; // Return proper currency symbol
    }
    return $symbol;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice #<?php echo $invoice_data['invoice_no']; ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <!-- Thermal printer styles - INCREASED SIZE AND ALL BOLD -->
    <style>
        /* ALL TEXT BOLD - Main style */
        * {
            font-weight: bold !important;
        }
        
        @media print {
            body {
                font-size: 14px !important;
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
            
            .store-name {
                font-size: 20px !important;
                font-weight: bold !important;
                margin-bottom: 8px !important;
            }
            
            .store-info {
                font-size: 12px !important;
                line-height: 1.4 !important;
                font-weight: bold !important;
            }
            
            .invoice-title {
                font-size: 16px !important;
                font-weight: bold !important;
                margin: 12px 0 !important;
            }
            
            table {
                width: 100% !important;
                border-collapse: collapse !important;
            }
            
            th, td {
                padding: 4px 6px !important;
                font-size: 12px !important;
                font-weight: bold !important;
            }
            
            th {
                border-bottom: 2px solid #000 !important;
                font-size: 13px !important;
            }
            
            td {
                border-bottom: 1px dotted #333 !important;
            }
            
            .total-row td {
                border-top: 2px solid #000 !important;
                font-size: 14px !important;
                padding-top: 8px !important;
            }
            
            h1, h2, h3, h4, h5, h6, p, span, div, strong, b {
                font-weight: bold !important;
            }
            
            .credit-info {
                background: #fff3cd !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                font-size: 13px !important;
                padding: 10px !important;
            }
            
            .customer-info {
                font-size: 13px !important;
                padding: 10px !important;
            }
            
            .receipt-footer {
                font-size: 12px !important;
                margin-top: 15px !important;
            }
            
            .barcode-container svg {
                width: 100% !important;
                height: 50px !important;
            }
            
            .status-badge {
                font-size: 11px !important;
                padding: 3px 8px !important;
            }
        }
        
        .receipt-container {
            width: 80mm;
            margin: 20px auto;
            padding: 15px;
            border: 1px solid #ddd;
            background: white;
            font-family: 'Courier New', monospace;
            font-weight: bold;
            font-size: 14px;
        }
        
        .receipt-header {
            text-align: center;
            border-bottom: 2px dashed #333;
            padding-bottom: 12px;
            margin-bottom: 15px;
        }
        
        .store-name {
            font-size: 20px;
            font-weight: bold;
            margin-bottom: 8px;
        }
        
        .store-info {
            font-size: 12px;
            line-height: 1.4;
            margin-bottom: 8px;
            font-weight: bold;
        }
        
        .invoice-title {
            font-size: 16px;
            font-weight: bold;
            margin: 12px 0;
        }
        
        .credit-info {
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            padding: 10px;
            margin: 12px 0;
            border-radius: 5px;
            font-size: 13px;
            text-align: center;
            font-weight: bold;
        }
        
        .customer-info {
            padding: 10px;
            margin: 12px 0;
            border-radius: 5px;
            font-size: 13px;
            font-weight: bold;
        }
        
        .receipt-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
        }
        
        .receipt-table th {
            text-align: left;
            border-bottom: 2px solid #333;
            padding: 6px 5px;
            font-size: 13px;
            font-weight: bold;
        }
        
        .receipt-table td {
            padding: 4px 5px;
            font-size: 12px;
            border-bottom: 1px dotted #ccc;
            font-weight: bold;
        }
        
        .receipt-table .total-row td {
            border-top: 2px solid #333;
            font-weight: bold;
            padding-top: 8px;
            font-size: 14px;
        }
        
        .receipt-footer {
            margin-top: 20px;
            padding-top: 12px;
            border-top: 2px dashed #333;
            text-align: center;
            font-size: 12px;
            font-weight: bold;
        }
        
        .barcode-container {
            text-align: center;
            margin: 15px 0;
        }
        
        .action-buttons {
            margin-top: 20px;
            text-align: center;
        }
        
        /* WhatsApp Modal Styles */
        .whatsapp-modal .form-control {
            margin-bottom: 10px;
            font-weight: bold;
            font-size: 14px;
        }
        
        .whatsapp-preview {
            background: #f0f0f0;
            padding: 15px;
            border-radius: 10px;
            margin: 15px 0;
            font-family: 'Segoe UI', sans-serif;
            max-height: 300px;
            overflow-y: auto;
            white-space: pre-wrap;
            word-wrap: break-word;
            font-weight: bold;
            font-size: 14px;
        }
        
        .whatsapp-btn {
            background: #25D366;
            color: white;
            border: none;
            padding: 12px 25px;
            border-radius: 5px;
            font-weight: bold;
            font-size: 16px;
        }
        
        .whatsapp-btn:hover {
            background: #128C7E;
            color: white;
        }
        
        /* Logo styles */
        .invoice-logo {
            max-width: 180px;
            max-height: 100px;
            margin-bottom: 12px;
        }
        
        .status-badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: bold;
            margin-left: 5px;
        }
        
        .status-pending {
            background: #ffc107;
            color: #000;
        }
        
        .status-completed {
            background: #28a745;
            color: white;
        }
        
        /* Override any Bootstrap styles that might remove bold */
        .text-muted, .text-primary, .text-success, .text-danger {
            font-weight: bold !important;
        }
        
        h1, h2, h3, h4, h5, h6, p, span, div, strong, b, td, th, li, a {
            font-weight: bold !important;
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
                        <i class="fas fa-print"></i> Print Receipt
                    </button>
                    <button type="button" class="btn btn-success me-2" data-bs-toggle="modal" data-bs-target="#whatsappModal">
                        <i class="fab fa-whatsapp"></i> Send via WhatsApp
                    </button>
                </div>
                
                <!-- Receipt Container -->
                <div class="receipt-container">
                    <!-- Store Header -->
                    <div class="receipt-header">
                        <!-- Company Logo -->
                        <?php if (INVOICE_LOGO): ?>
                        <div>
                            <img src="../<?php echo htmlspecialchars(INVOICE_LOGO); ?>" 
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
                        
                        <div style="font-size: 13px; margin-bottom: 8px;">
                            Invoice #: <?php echo $invoice_data['invoice_no']; ?><br>
                            Date: <?php echo pakistanDate($invoice_data['date'], 'd/m/Y h:i A'); ?><br>
                            Cashier: <?php echo htmlspecialchars($invoice_data['cashier']); ?>
                        </div>
                        
                    </div>
                    
                    <!-- Customer Information (for credit sales) -->
                    <?php if (isset($invoice_data['customer_name']) && $invoice_data['customer_name'] != 'Walk-in Customer'): ?>
                    <div class="customer-info">
                        <strong>Customer:</strong> <?php echo htmlspecialchars($invoice_data['customer_name']); ?><br>
                        <strong>Phone:</strong> <?php echo $invoice_data['customer_phone']; ?>
                    </div>
                    <?php endif; ?>
                    
                    <!-- Barcode -->
                    <div class="barcode-container">
                        <div id="invoiceBarcode"></div>
                    </div>
                    
                    <!-- Items Table -->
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
                                    <?php echo htmlspecialchars($item['name']); ?>
                                </td>
                                <td><?php echo formatNumber($item['quantity'], 0); ?> <?php echo $item['unit_type']; ?></td>
                                <td><?php echo $currency_symbol; ?> <?php echo formatNumber($item['sale_price'], 2); ?></td>
                                <td><?php echo $currency_symbol; ?> <?php echo formatNumber($item['total'], 2); ?></td>
                            </tr>
                            <?php endforeach; ?>
                            
                            <!-- Totals -->
                            <tr>
                                <td colspan="3" style="text-align: right;">Subtotal:</td>
                                <td><?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['subtotal'], 2); ?></td>
                            </tr>
                            
                            <?php if ($invoice_data['discount'] > 0): ?>
                            <tr>
                                <td colspan="3" style="text-align: right;">Discount:</td>
                                <td class="text-danger">-<?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['discount'], 2); ?></td>
                            </tr>
                            <?php endif; ?>
                            
                            <tr>
                                <td colspan="3" style="text-align: right;">Tax (<?php echo $tax_rate; ?>%):</td>
                                <td><?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['tax'], 2); ?></td>
                            </tr>
                            
                            <tr class="total-row">
                                <td colspan="3" style="text-align: right;"><strong>TOTAL AMOUNT:</strong></td>
                                <td><strong><?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['grand_total'], 2); ?></strong></td>
                            </tr>
                            
                            <!-- Updated Payment Section for Credit -->
                            <tr>
                                <td colspan="3" style="text-align: right;">Payment Method:</td>
                                <td><strong>CREDIT</strong></td>
                            </tr>
                            
                            <tr>
                                <td colspan="3" style="text-align: right;">Payment Status:</td>
                                <td>
                                    <?php echo strtoupper($invoice_data['payment_status']); ?>
                                </td>
                            </tr>
                            
                            <!-- Don't show Amount Paid and Change for Credit -->
                        </tbody>
                    </table>
                    
                    <!-- Credit Terms Footer -->
                    <div class="receipt-footer">
                        <div>
                            Thank you for your purchase!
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
                        <i class="fab fa-whatsapp me-2"></i> Send Invoice via WhatsApp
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
                                   value="<?php echo isset($invoice_data['customer_phone']) && $invoice_data['customer_phone'] != 'N/A' ? substr(preg_replace('/[^0-9]/', '', $invoice_data['customer_phone']), 0, 10) : ''; ?>"
                                   pattern="[0-9]{10}" maxlength="10">
                        </div>
                        <small class="text-muted">Enter 10-digit number (e.g., 3001234567)</small>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Customer Name</label>
                        <input type="text" class="form-control" id="customerName" 
                               value="<?php echo isset($invoice_data['customer_name']) && $invoice_data['customer_name'] != 'Walk-in Customer' ? htmlspecialchars($invoice_data['customer_name']) : ''; ?>"
                               placeholder="Enter customer name">
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Message Preview</label>
                        <div class="whatsapp-preview" id="whatsappPreview">
                            <?php echo urldecode($whatsapp_message); ?>
                        </div>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        The invoice will be sent as a WhatsApp message. Make sure the customer's number is correct.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn whatsapp-btn" onclick="sendWhatsAppInvoice()">
                        <i class="fab fa-whatsapp me-2"></i> Send on WhatsApp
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
                fontSize: 14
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
            
            // Initial preview update
            updateWhatsAppPreview();
        });
        
        // Update WhatsApp preview
        function updateWhatsAppPreview() {
            var customerName = $('#customerName').val().trim();
            var customerPhone = $('#whatsappNumber').val().trim();
            
            var baseMessage = `📋 *INVOICE RECEIPT*\n`;
            baseMessage += `====================\n`;
            baseMessage += `*Store:* <?php echo $store_info['name']; ?>\n`;
            baseMessage += `*Invoice:* #<?php echo $invoice_data['invoice_no']; ?>\n`;
            baseMessage += `*Date:* <?php echo pakistanDate($invoice_data['date'], 'd/m/Y h:i A'); ?>\n`;
            baseMessage += `*Cashier:* <?php echo htmlspecialchars($invoice_data['cashier']); ?>\n`;
            
            // Add customer info
            if (customerName) {
                baseMessage += `*Customer:* ${customerName}\n`;
            } else if ('<?php echo isset($invoice_data['customer_name']) && $invoice_data['customer_name'] != 'Walk-in Customer' ? $invoice_data['customer_name'] : ''; ?>') {
                baseMessage += `*Customer:* <?php echo $invoice_data['customer_name'] ?? ''; ?>\n`;
            }
            
            if (customerPhone) {
                baseMessage += `*Phone:* ${customerPhone}\n`;
            } else if ('<?php echo isset($invoice_data['customer_phone']) && $invoice_data['customer_phone'] != 'N/A' ? $invoice_data['customer_phone'] : ''; ?>') {
                baseMessage += `*Phone:* <?php echo $invoice_data['customer_phone'] ?? ''; ?>\n`;
            }
            
            baseMessage += `====================\n`;
            
            // Add items
            <?php foreach ($invoice_data['items'] as $item): ?>
            baseMessage += `• <?php echo $item['name']; ?> - <?php echo formatNumber($item['quantity'], 0); ?>x <?php echo $currency_symbol; ?> <?php echo formatNumber($item['sale_price'], 2); ?>\n`;
            <?php endforeach; ?>
            
            baseMessage += `====================\n`;
            baseMessage += `*Subtotal:* <?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['subtotal'], 2); ?>\n`;
            
            <?php if ($invoice_data['discount'] > 0): ?>
            baseMessage += `*Discount:* -<?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['discount'], 2); ?>\n`;
            <?php endif; ?>
            
            baseMessage += `*Tax (<?php echo $tax_rate; ?>%):* <?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['tax'], 2); ?>\n`;
            baseMessage += `*Total Amount:* <?php echo $currency_symbol; ?> <?php echo formatNumber($invoice_data['grand_total'], 2); ?>\n`;
            baseMessage += `*Payment Method:* CREDIT\n`;
            baseMessage += `*Status:* <?php echo strtoupper($invoice_data['payment_status']); ?>\n`;
            
            baseMessage += `====================\n`;
            baseMessage += `Please pay by due date to avoid late fees.\n`;
            baseMessage += `Thank you for shopping with us! 🛒`;
            
            $('#whatsappPreview').text(baseMessage);
        }
        
        // Send WhatsApp Invoice
        function sendWhatsAppInvoice() {
            var phone = $('#whatsappNumber').val().trim();
            var customerName = $('#customerName').val().trim();
            
            // Validate phone number
            if (!phone || phone.length !== 10) {
                alert('Please enter a valid 10-digit WhatsApp number (e.g., 3001234567)');
                $('#whatsappNumber').focus();
                return;
            }
            
            // Get the message from preview
            var message = $('#whatsappPreview').text();
            
            // Encode message for URL
            var encodedMessage = encodeURIComponent(message);
            
            // Create WhatsApp URL
            var whatsappUrl = `https://wa.me/92${phone}?text=${encodedMessage}`;
            
            // Open WhatsApp in new tab
            window.open(whatsappUrl, '_blank');
            
            // Show success message
            alert('WhatsApp is opening with the invoice message. Please click send to share with customer.');
            
            // Close modal
            $('#whatsappModal').modal('hide');
        }
    </script>
</body>
</html>