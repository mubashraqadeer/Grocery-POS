<?php
session_start();
ob_start();

// Database configuration
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'grocery_pos');

// Default site name (will be overridden by database settings)
define('SITE_NAME', 'Grocery Store POS');

date_default_timezone_set('Asia/Karachi');

// Create database connection
try {
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME, DB_USER, DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("Connection failed: " . $e->getMessage());
}

// Fetch settings from database
$settings = [];
try {
    $settings_stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
    $settings_data = $settings_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($settings_data as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch (Exception $e) {
    // Continue with default settings if table doesn't exist yet
}

// Define constants from settings
define('CURRENCY_SYMBOL', $settings['currency_symbol'] ?? 'PKR');
define('SITE_NAME_FINAL', $settings['site_name'] ?? SITE_NAME);
define('TAX_RATE', $settings['tax_rate'] ?? 16);
define('INVOICE_PREFIX', $settings['invoice_prefix'] ?? 'INV');
define('BARCODE_PREFIX', $settings['barcode_prefix'] ?? 'BC'); // New
define('BARCODE_TYPE', $settings['barcode_type'] ?? 'Code128'); // New
define('COMPANY_NAME', $settings['company_name'] ?? '');
define('COMPANY_ADDRESS', $settings['company_address'] ?? '');
define('COMPANY_PHONE', $settings['company_phone'] ?? '');
define('COMPANY_EMAIL', $settings['company_email'] ?? '');
define('INVOICE_LOGO', $settings['invoice_logo'] ?? '');

// Authentication functions
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function isAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] == 'admin';
}

function isCashier() {
    return isset($_SESSION['role']) && $_SESSION['role'] == 'cashier';
}

function initUserSession($user) {
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['login_time'] = time();
}

function redirect($url) {
    header("Location: " . $url);
    exit();
}

function formatPrice($price) {
    global $settings;
    $currency_symbol = $settings['currency_symbol'] ?? CURRENCY_SYMBOL;
    return $currency_symbol . ' ' . number_format($price, 2);
}

function displayMessages() {
    if (isset($_SESSION['success'])) {
        echo '<div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="fas fa-check-circle me-2"></i>
                ' . $_SESSION['success'] . '
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
              </div>';
        unset($_SESSION['success']);
    }
    
    if (isset($_SESSION['error'])) {
        echo '<div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="fas fa-exclamation-triangle me-2"></i>
                ' . $_SESSION['error'] . '
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
              </div>';
        unset($_SESSION['error']);
    }
}

function hasAccess($permission_key) {
    if (!isset($_SESSION['user_id'])) {
        return false;
    }
    
    if (isAdmin()) {
        return true;
    }
    
    global $pdo;
    try {
        $stmt = $pdo->prepare("SELECT granted FROM user_permissions 
                              WHERE user_id = ? AND permission_key = ?");
        $stmt->execute([$_SESSION['user_id'], $permission_key]);
        $result = $stmt->fetchColumn();
        return $result ? true : false;
    } catch(Exception $e) {
        return false;
    }
}

// Improved barcode generation function that uses settings
function generateBarcode($pdo = null, $forProductId = null) {
    global $settings;
    
    // Get barcode type from settings
    $barcode_type = $settings['barcode_type'] ?? 'Code128';
    $barcode_prefix = $settings['barcode_prefix'] ?? 'BC';
    
    // Generate barcode based on type
    switch($barcode_type) {
        case 'EAN13':
            $barcode = generateEAN13($pdo, $forProductId);
            break;
        case 'EAN8':
            $barcode = generateEAN8($pdo, $forProductId);
            break;
        case 'UPC':
            $barcode = generateUPC($pdo, $forProductId);
            break;
        case 'Code128':
        default:
            $barcode = generateCode128($pdo, $barcode_prefix, $forProductId);
            break;
    }
    
    return $barcode;
}

// Generate Code128 barcode
function generateCode128($pdo = null, $prefix = 'BC', $forProductId = null) {
    $timestamp = time();
    $random = rand(1000, 9999);
    $barcode = $prefix . $timestamp . $random;
    
    // Check if barcode already exists (if PDO connection provided)
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ? AND id != ?");
            $stmt->execute([$barcode, $forProductId ?? 0]);
            $exists = $stmt->fetchColumn();
            
            // If exists, generate another one (max 5 attempts)
            $attempts = 0;
            while ($exists > 0 && $attempts < 5) {
                $barcode = $prefix . $timestamp . rand(1000, 9999);
                $stmt->execute([$barcode, $forProductId ?? 0]);
                $exists = $stmt->fetchColumn();
                $attempts++;
            }
        } catch(PDOException $e) {
            // Continue with generated barcode
        }
    }
    
    return $barcode;
}

// Generate EAN-13 barcode
function generateEAN13($pdo = null, $forProductId = null) {
    // EAN-13: 13 digits
    $country_code = '89'; // Default country code for Pakistan
    $manufacturer = str_pad(rand(0, 99999), 5, '0', STR_PAD_LEFT); // 5-digit manufacturer code
    $product_code = str_pad(rand(0, 999), 3, '0', STR_PAD_LEFT); // 3-digit product code
    $partial = $country_code . $manufacturer . $product_code; // 12 digits
    
    // Calculate check digit
    $check_digit = calculateEANCheckDigit($partial);
    $barcode = $partial . $check_digit; // 13 digits total
    
    // Check if exists
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ? AND id != ?");
        $stmt->execute([$barcode, $forProductId ?? 0]);
        if ($stmt->fetchColumn() > 0) {
            return generateEAN13($pdo, $forProductId); // Recursively generate new one
        }
    }
    
    return $barcode;
}

// Generate EAN-8 barcode
function generateEAN8($pdo = null, $forProductId = null) {
    // EAN-8: 8 digits
    $country_code = '89'; // Default country code for Pakistan
    $product_code = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT); // 4-digit product code
    $partial = $country_code . $product_code; // 6 digits
    
    // Calculate check digit
    $check_digit = calculateEANCheckDigit($partial);
    $barcode = $partial . $check_digit; // 7 digits total
    
    // Add leading zero to make 8 digits
    $barcode = '0' . $barcode;
    
    // Check if exists
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ? AND id != ?");
        $stmt->execute([$barcode, $forProductId ?? 0]);
        if ($stmt->fetchColumn() > 0) {
            return generateEAN8($pdo, $forProductId);
        }
    }
    
    return $barcode;
}

// Generate UPC-A barcode
function generateUPC($pdo = null, $forProductId = null) {
    // UPC-A: 12 digits
    $number_system = '0'; // Regular UPC codes
    $manufacturer = str_pad(rand(0, 99999), 5, '0', STR_PAD_LEFT); // 5-digit manufacturer code
    $product_code = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT); // 4-digit product code
    $partial = $number_system . $manufacturer . $product_code; // 10 digits
    
    // Calculate check digit (UPC uses same algorithm as EAN)
    $check_digit = calculateEANCheckDigit($partial);
    $barcode = $partial . $check_digit; // 11 digits total
    
    // Add leading zero to make 12 digits
    $barcode = '0' . $barcode;
    
    // Check if exists
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ? AND id != ?");
        $stmt->execute([$barcode, $forProductId ?? 0]);
        if ($stmt->fetchColumn() > 0) {
            return generateUPC($pdo, $forProductId);
        }
    }
    
    return $barcode;
}

// Calculate EAN/UPC check digit
function calculateEANCheckDigit($partial) {
    $sum = 0;
    $length = strlen($partial);
    
    for ($i = 0; $i < $length; $i++) {
        $digit = intval($partial[$i]);
        if (($i % 2) == ($length % 2 == 0 ? 1 : 0)) { // Even position (starting from 1)
            $sum += $digit * 3;
        } else { // Odd position
            $sum += $digit;
        }
    }
    
    $check_digit = (10 - ($sum % 10)) % 10;
    return $check_digit;
}

// Get barcode settings
function getBarcodeSettings() {
    global $settings;
    return [
        'type' => $settings['barcode_type'] ?? 'Code128',
        'width' => $settings['barcode_width'] ?? 2,
        'height' => $settings['barcode_height'] ?? 50,
        'show_text' => isset($settings['show_barcode_text']) ? $settings['show_barcode_text'] : true,
        'prefix' => $settings['barcode_prefix'] ?? 'BC'
    ];
}

function generateInvoiceNo() {
    global $pdo, $settings;
    $prefix = $settings['invoice_prefix'] ?? INVOICE_PREFIX;
    
    // Get last invoice number
    $stmt = $pdo->prepare("SELECT invoice_no FROM sales WHERE invoice_no LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["$prefix%"]);
    $last_invoice = $stmt->fetchColumn();
    
    if ($last_invoice) {
        $last_num = intval(substr($last_invoice, strlen($prefix)));
        $new_num = str_pad($last_num + 1, 5, '0', STR_PAD_LEFT);
    } else {
        $new_num = '00001';
    }
    
    return $prefix . $new_num;
}

// Get current tax rate
function getTaxRate() {
    global $settings;
    return floatval($settings['tax_rate'] ?? TAX_RATE);
}

// WhatsApp Settings
define('WHATSAPP_NUMBER', '+955555555555'); // Your store WhatsApp number

?>