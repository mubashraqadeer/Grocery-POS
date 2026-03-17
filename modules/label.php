<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

if (!isAdmin()) {
    die("Access Denied! Admin access required.");
}

$shop_name = defined('COMPANY_NAME') ? COMPANY_NAME : 'Grocery POS';
$currency_symbol = defined('CURRENCY_SYMBOL') ? CURRENCY_SYMBOL : 'Rs.';

// Fix for currency symbol issue on hosting
if (empty($currency_symbol) || $currency_symbol === 'Rs.') {
    $currency_symbol = 'Rs.';
}
// Additional check for any numeric value that might be appearing
if (is_numeric($currency_symbol)) {
    $currency_symbol = 'Rs.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Label Designer - Grocery POS</title>
     <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        /* UI Consistency */
        body { background-color: #f8f9fa; }
        .card { border: none; box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075); border-radius: 0.75rem; }
         .top-navbar { 
            background: #3B82F6;
            height: 60px; 
            padding: 0 25px; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            position: sticky; 
            top: 0; 
            z-index: 1000; 
            color: white; 
            box-shadow: 0 2px 10px rgba(59,130,246,0.3); 
        }
        /* Label Preview Logic */
        .preview-wrapper {
            background: #dee2e6;
            border-radius: 10px;
            padding: 40px;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 450px;
        }
        
        .label-box {
            background: white;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            box-shadow: 0 4px 15px rgba(0,0,0,0.1);
            border: 1px dashed #adb5bd;
            overflow: hidden;
            padding: 10px;
            box-sizing: border-box;
        }

        .l-shop { font-weight: bold; margin-bottom: 2px; text-transform: uppercase; line-height: 1; }
        .l-name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; width: 100%; }
        .l-price { font-weight: bold; margin-top: 5px; }
        .l-barcode-number { font-size: 10px; margin-top: 2px; color: #333; }
        #barcode-svg { max-width: 95%; height: auto !important; }

        /* Print Specifics - FIXED: Hide sidebar and navbar completely */
        @media print {
            .no-print, 
            #sidebar, 
            .top-navbar, 
            .btn,
            .navbar,
            nav,
            .sidebar,
            [class*="sidebar"],
            .container-fluid > .row > .col-md-4,
            .top-navbar *,
            .no-print * {
                display: none !important;
            }
            
            body { 
                background: white !important; 
                padding: 0 !important; 
                margin: 0 !important; 
            }
            
            .container-fluid, 
            .row, 
            .col-md-8, 
            .preview-wrapper { 
                display: block !important; 
                padding: 0 !important; 
                margin: 0 !important; 
                background: none !important;
                width: 100% !important;
                max-width: 100% !important;
            }
            
            /* Ensure only the label shows */
            .preview-wrapper {
                min-height: auto !important;
                padding: 0 !important;
                display: flex !important;
                justify-content: center !important;
                align-items: center !important;
            }
            
            .label-box { 
                border: none !important; 
                box-shadow: none !important; 
                margin: 0 auto !important;
                page-break-after: avoid !important;
                break-inside: avoid !important;
            }
        }
    </style>
</head>
<body>
<div class="d-flex" id="wrapper">
      <?php include '../includes/sidebar.php'; ?>
    <div id="page-content-wrapper" style="width: 100%;">
        <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">Label Generation</h5>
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

        <div class="container-fluid p-4">

            <div class="row">
                <div class="col-md-4 no-print mb-4">
                    <div class="card p-4">
                        <h6 class="fw-bold mb-3"><i class="bi bi-gear-fill me-2 text-primary"></i>Designer Settings</h6>
                        
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Product</label>
                            <select id="prod" class="form-select border-0 bg-light" onchange="draw()">
                                <option value="">-- Choose --</option>
                                <?php
                                $stmt = $pdo->query("SELECT name, barcode, sale_price FROM products WHERE barcode != '' ORDER BY name ASC LIMIT 50");
                                while($row = $stmt->fetch()) {
                                    echo "<option value='{$row['barcode']}' data-name='".htmlspecialchars($row['name'])."' data-price='{$row['sale_price']}'>{$row['name']}</option>";
                                }
                                ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-bold">Type</label>
                            <select id="type" class="form-select border-0 bg-light" onchange="draw()">
                                <option value="CODE128">Code 128</option>
                                <option value="EAN13">EAN-13</option>
                                <option value="CODE39">CODE 39</option>
                            </select>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="small fw-bold">Width (mm)</label>
                                <input type="number" id="w" class="form-control" value="50" oninput="draw()">
                            </div>
                            <div class="col-6">
                                <label class="small fw-bold">Height (mm)</label>
                                <input type="number" id="h" class="form-control" value="30" oninput="draw()">
                            </div>
                        </div>

                        <div class="mb-4">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="sShop" checked onchange="draw()">
                                <label class="form-check-label small">Show Shop Name</label>
                            </div>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="sPrice" checked onchange="draw()">
                                <label class="form-check-label small">Show Price</label>
                            </div>
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="sBarcodeNum" checked onchange="draw()">
                                <label class="form-check-label small">Show Barcode Number</label>
                            </div>
                        </div>

                        <button onclick="window.print()" class="btn btn-dark w-100 py-3 fw-bold">
                            <i class="bi bi-printer-fill me-2"></i> PRINT NOW
                        </button>
                    </div>
                </div>

                <div class="col-md-8">
                    <div class="preview-wrapper">
                        <div id="label" class="label-box">
                            <div id="outShop" class="l-shop"><?php echo $shop_name; ?></div>
                            <div id="outName" class="l-name">Product Name</div>
                            <svg id="barcode-svg"></svg>
                            <div id="outBarcodeNum" class="l-barcode-number">1234567890</div>
                            <div id="outPrice" class="l-price"><?php echo $currency_symbol; ?> 0.00</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>

<script>
    // Menu Toggle Logic (Same as your system)
    $("#menu-toggle").click(function(e) {
        e.preventDefault();
        $("#wrapper").toggleClass("toggled");
    });

    function draw() {
        const width = $('#w').val();
        const height = $('#h').val();
        const symb = $('#type').val();
        const shopOk = $('#sShop').is(':checked');
        const priceOk = $('#sPrice').is(':checked');
        const barcodeNumOk = $('#sBarcodeNum').is(':checked');
        
        const sel = $('#prod option:selected');
        const pName = sel.data('name') || "Sample Item Name";
        const pCode = sel.val() || "1234567890";
        const pPrice = sel.data('price') || "0.00";

        // Apply Sizes
        $('#label').css({
            'width': width + 'mm',
            'height': height + 'mm'
        });

        // Apply Content - FIXED: Currency symbol issue
        $('#outShop').toggle(shopOk);
        $('#outName').text(pName);
        
        // Show/hide barcode number
        $('#outBarcodeNum').toggle(barcodeNumOk).text(pCode);
        
        // Ensure currency symbol is properly displayed
        var currencySymbol = '<?php echo $currency_symbol; ?>';
        // Clean the currency symbol if it has any numeric issues
        if (currencySymbol.match(/^\d+$/)) {
            currencySymbol = 'Rs.';
        }
        $('#outPrice').toggle(priceOk).text(currencySymbol + ' ' + pPrice);
        
        // Generate SVG Barcode (Best for printing)
        try {
            JsBarcode("#barcode-svg", pCode, {
                format: symb,
                width: 2,
                height: 40,
                displayValue: false,  // False because we show number separately
                margin: 0
            });
        } catch(e) { console.warn("Symbology error: " + e); }
    }

    $(document).ready(function() {
        draw();
    });

    // Refresh barcode data right before printing
    window.onbeforeprint = function() {
        draw();
    };
    
    // Additional fix for print preview
    window.onload = function() {
        // Ensure currency symbol is clean on page load
        var currencySymbol = '<?php echo $currency_symbol; ?>';
        if (currencySymbol.match(/^\d+$/)) {
            $('#outPrice').text('Rs. 0.00');
        }
    };
</script>

</body>
</html>