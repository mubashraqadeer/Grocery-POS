<?php
require_once '../config.php';

if (!isLoggedIn() || !isAdmin()) {
    header('Location: ../index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_name = $_SESSION['username'];
$is_admin = isAdmin();

// Initialize variables
$message = '';
$error = '';
$current_tab = $_GET['tab'] ?? 'general';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        switch ($current_tab) {
            case 'general':
                // Update general settings
                $tax_rate = floatval($_POST['tax_rate'] ?? 0);
                $currency_symbol = $_POST['currency_symbol'] ?? '$';
                $site_name = $_POST['site_name'] ?? 'POS System';
                
                // Validate
                if ($tax_rate < 0 || $tax_rate > 100) {
                    throw new Exception("Tax rate must be between 0 and 100");
                }
                
                // Update settings in database
                $stmt = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value) 
                    VALUES 
                    ('tax_rate', :tax_rate),
                    ('currency_symbol', :currency_symbol),
                    ('site_name', :site_name)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                ");
                $stmt->execute([
                    ':tax_rate' => $tax_rate,
                    ':currency_symbol' => $currency_symbol,
                    ':site_name' => $site_name
                ]);
                
                $message = "General settings updated successfully";
                break;
                
            case 'invoice':
                // Update invoice settings
                $invoice_prefix = $_POST['invoice_prefix'] ?? 'INV';
                $invoice_logo = $_FILES['invoice_logo'] ?? null;
                $company_name = $_POST['company_name'] ?? '';
                $company_address = $_POST['company_address'] ?? '';
                $company_phone = $_POST['company_phone'] ?? '';
                $company_email = $_POST['company_email'] ?? '';
                
                $invoice_logo_path = null;
                
                // Handle logo upload
                if ($invoice_logo && $invoice_logo['error'] == UPLOAD_ERR_OK) {
                    $allowed_types = ['image/jpeg', 'image/png', 'image/gif'];
                    $max_size = 2 * 1024 * 1024; // 2MB
                    
                    if (!in_array($invoice_logo['type'], $allowed_types)) {
                        throw new Exception("Invalid image type. Only JPG, PNG and GIF are allowed");
                    }
                    
                    if ($invoice_logo['size'] > $max_size) {
                        throw new Exception("Image size too large. Maximum 2MB allowed");
                    }
                    
                    $ext = pathinfo($invoice_logo['name'], PATHINFO_EXTENSION);
                    $filename = 'invoice_logo_' . time() . '.' . $ext;
                    $upload_path = '../uploads/' . $filename;
                    
                    if (move_uploaded_file($invoice_logo['tmp_name'], $upload_path)) {
                        $invoice_logo_path = 'uploads/' . $filename;
                    }
                }
                
                // Update settings
                $stmt = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value) 
                    VALUES 
                    ('invoice_prefix', :invoice_prefix),
                    ('company_name', :company_name),
                    ('company_address', :company_address),
                    ('company_phone', :company_phone),
                    ('company_email', :company_email)
                    " . ($invoice_logo_path ? ", ('invoice_logo', :invoice_logo)" : "") . "
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                ");
                
                $params = [
                    ':invoice_prefix' => $invoice_prefix,
                    ':company_name' => $company_name,
                    ':company_address' => $company_address,
                    ':company_phone' => $company_phone,
                    ':company_email' => $company_email
                ];
                
                if ($invoice_logo_path) {
                    $params[':invoice_logo'] = $invoice_logo_path;
                }
                
                $stmt->execute($params);
                $message = "Invoice settings updated successfully";
                break;
                
            case 'barcode':
                // Update barcode settings
                $barcode_type = $_POST['barcode_type'] ?? 'Code128';
                $barcode_width = intval($_POST['barcode_width'] ?? 2);
                $barcode_height = intval($_POST['barcode_height'] ?? 50);
                $show_barcode_text = isset($_POST['show_barcode_text']) ? 1 : 0;
                
                // Validate
                if (!in_array($barcode_type, ['Code128', 'EAN13', 'EAN8', 'UPC'])) {
                    throw new Exception("Invalid barcode type");
                }
                
                if ($barcode_width < 1 || $barcode_width > 5) {
                    throw new Exception("Barcode width must be between 1 and 5");
                }
                
                if ($barcode_height < 20 || $barcode_height > 200) {
                    throw new Exception("Barcode height must be between 20 and 200");
                }
                
                // Update settings
                $stmt = $pdo->prepare("
                    INSERT INTO settings (setting_key, setting_value) 
                    VALUES 
                    ('barcode_type', :barcode_type),
                    ('barcode_width', :barcode_width),
                    ('barcode_height', :barcode_height),
                    ('show_barcode_text', :show_barcode_text)
                    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
                ");
                $stmt->execute([
                    ':barcode_type' => $barcode_type,
                    ':barcode_width' => $barcode_width,
                    ':barcode_height' => $barcode_height,
                    ':show_barcode_text' => $show_barcode_text
                ]);
                
                $message = "Barcode settings updated successfully";
                break;
                
            case 'users':
                // Handle user management actions
                $action = $_POST['action'] ?? '';
                
                if ($action == 'add_user') {
                    // Add new user
                    $username = $_POST['username'] ?? '';
                    // Create email from username since field is removed
                    $email = $username . '@pos.local';
                    $password = $_POST['password'] ?? '';
                    $role = $_POST['role'] ?? 'cashier';
                    $full_name = $_POST['full_name'] ?? '';
                    
                    // Validate
                    if (empty($username) || empty($password)) {
                        throw new Exception("Username and password are required");
                    }
                    
                    if (strlen($password) < 6) {
                        throw new Exception("Password must be at least 6 characters long");
                    }
                    
                    // Check if username exists
                    $check_stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
                    $check_stmt->execute([$username]);
                    
                    if ($check_stmt->rowCount() > 0) {
                        throw new Exception("Username already exists");
                    }
                    
                    // Insert new user
                    $hash_password = password_hash($password, PASSWORD_DEFAULT);
                    $insert_stmt = $pdo->prepare("
                        INSERT INTO users (username, email, password, role, full_name, is_active) 
                        VALUES (?, ?, ?, ?, ?, 1)
                    ");
                    $insert_stmt->execute([$username, $email, $hash_password, $role, $full_name]);
                    
                    $message = "User added successfully";
                }
                elseif ($action == 'update_user') {
                    // Update user
                    $user_id = intval($_POST['user_id'] ?? 0);
                    $role = $_POST['role'] ?? 'cashier';
                    $full_name = $_POST['full_name'] ?? '';
                    $is_active = isset($_POST['is_active']) ? 1 : 0;
                    
                    // Don't allow admin to disable themselves
                    if ($user_id == $_SESSION['user_id'] && !$is_active) {
                        throw new Exception("You cannot deactivate your own account");
                    }
                    
                    $update_stmt = $pdo->prepare("
                        UPDATE users 
                        SET role = ?, full_name = ?, is_active = ? 
                        WHERE id = ?
                    ");
                    $update_stmt->execute([$role, $full_name, $is_active, $user_id]);
                    
                    $message = "User updated successfully";
                }
                elseif ($action == 'reset_password') {
                    // Reset user password
                    $user_id = intval($_POST['user_id'] ?? 0);
                    $new_password = $_POST['new_password'] ?? '';
                    $confirm_password = $_POST['confirm_password'] ?? '';
                    
                    if (empty($new_password)) {
                        throw new Exception("New password is required");
                    }
                    
                    if ($new_password !== $confirm_password) {
                        throw new Exception("Passwords do not match");
                    }
                    
                    if (strlen($new_password) < 6) {
                        throw new Exception("Password must be at least 6 characters long");
                    }
                    
                    $hash_password = password_hash($new_password, PASSWORD_DEFAULT);
                    $update_stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
                    $update_stmt->execute([$hash_password, $user_id]);
                    
                    $message = "Password reset successfully";
                }
                elseif ($action == 'delete_user') {
                    // Delete user
                    $user_id = intval($_POST['user_id'] ?? 0);
                    
                    // Don't allow admin to delete themselves
                    if ($user_id == $_SESSION['user_id']) {
                        throw new Exception("You cannot delete your own account");
                    }
                    
                    // Don't allow to delete the last admin
                    $admin_count = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
                    $is_admin_user = $pdo->query("SELECT role FROM users WHERE id = $user_id")->fetchColumn();
                    
                    if ($is_admin_user == 'admin' && $admin_count <= 1) {
                        throw new Exception("Cannot delete the last administrator");
                    }
                    
                    $delete_stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                    $delete_stmt->execute([$user_id]);
                    
                    $message = "User deleted successfully";
                }
                break;
                
            case 'backup':
                // Handle backup creation only (removed restore)
                if (isset($_POST['create_backup'])) {
                    // Create database backup
                    $backup_name = 'backup_' . date('Y-m-d_H-i-s') . '.sql';
                    $backup_path = '../backups/' . $backup_name;
                    
                    // Ensure backups directory exists
                    if (!is_dir('../backups')) {
                        mkdir('../backups', 0777, true);
                    }
                    
                    // Get all tables
                    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
                    
                    $backup_content = "-- Database Backup\n";
                    $backup_content .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
                    $backup_content .= "-- Database: " . DB_NAME . "\n\n";
                    
                    foreach ($tables as $table) {
                        // Drop table if exists
                        $backup_content .= "DROP TABLE IF EXISTS `$table`;\n";
                        
                        // Create table structure
                        $create_table = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
                        $backup_content .= $create_table['Create Table'] . ";\n\n";
                        
                        // Get table data
                        $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
                        
                        if (count($rows) > 0) {
                            $columns = array_keys($rows[0]);
                            $column_names = '`' . implode('`, `', $columns) . '`';
                            
                            $backup_content .= "INSERT INTO `$table` ($column_names) VALUES\n";
                            
                            $row_values = [];
                            foreach ($rows as $row) {
                                $values = array_map(function($value) use ($pdo) {
                                    if ($value === null) return 'NULL';
                                    return $pdo->quote($value);
                                }, $row);
                                
                                $row_values[] = '(' . implode(', ', $values) . ')';
                            }
                            
                            $backup_content .= implode(",\n", $row_values) . ";\n\n";
                        }
                    }
                    
                    // Save to file
                    if (file_put_contents($backup_path, $backup_content)) {
                        $message = "Backup created successfully: $backup_name";
                    } else {
                        throw new Exception("Failed to create backup file");
                    }
                }
                break;
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// Handle backup deletion via AJAX or GET request
if (isset($_GET['delete_backup'])) {
    $filename = $_GET['delete_backup'];
    $filepath = '../backups/' . $filename;
    
    // Security: Prevent directory traversal
    if (strpos($filename, '..') !== false || strpos($filename, '/') !== false) {
        die("Invalid filename");
    }
    
    if (file_exists($filepath) && is_file($filepath)) {
        unlink($filepath);
        $_SESSION['message'] = "Backup deleted successfully";
    } else {
        $_SESSION['error'] = "Backup file not found";
    }
    
    header('Location: settings.php?tab=backup');
    exit();
}

// Fetch current settings
$settings = [];
$settings_stmt = $pdo->query("SELECT setting_key, setting_value FROM settings");
$settings_data = $settings_stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($settings_data as $row) {
    $settings[$row['setting_key']] = $row['setting_value'];
}

// Fetch users for user management
$users = [];
$users_stmt = $pdo->query("SELECT id, username, role, full_name, is_active FROM users ORDER BY id");
$users = $users_stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch available backups
$backups = [];
$backup_dir = '../backups/';
if (is_dir($backup_dir)) {
    $backup_files = scandir($backup_dir);
    foreach ($backup_files as $file) {
        if ($file != '.' && $file != '..' && pathinfo($file, PATHINFO_EXTENSION) == 'sql') {
            $file_path = $backup_dir . $file;
            $backups[] = [
                'name' => $file,
                'size' => filesize($file_path),
                'modified' => filemtime($file_path)
            ];
        }
    }
    // Sort by modification time (newest first)
    usort($backups, function($a, $b) {
        return $b['modified'] - $a['modified'];
    });
}

// Get messages from session if any
$message = $_SESSION['message'] ?? $message;
$error = $_SESSION['error'] ?? $error;
unset($_SESSION['message'], $_SESSION['error']);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings - POS System</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <style>
        :root {
            --ds-blue: #3B82F6;
            --bg-body: #f1f5f9;
        }
        
        body { 
            background-color: var(--bg-body); 
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; 
        }

        /* Dashboard-style Navbar */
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

        /* Settings Card */
        .settings-card {
            background: white;
            border-radius: 15px;
            padding: 25px;
            margin-bottom: 25px;
            box-shadow: 0 5px 15px rgba(0,0,0,0.05);
            border: none;
        }
        
        /* Tabs Styling */
        .nav-tabs {
            border-bottom: 2px solid #dee2e6;
            margin-bottom: 25px;
            background: white;
            padding: 0 10px;
        }

        .nav-tabs .nav-item {
            margin-bottom: -2px;
        }

        .nav-tabs .nav-link {
            color: #495057 !important;
            background-color: transparent;
            border: none;
            padding: 12px 20px;
            margin-right: 5px;
            font-weight: 500;
            font-size: 0.95rem;
            border-radius: 8px 8px 0 0;
            transition: all 0.2s;
        }

        .nav-tabs .nav-link i {
            margin-right: 8px;
            color: #6c757d;
        }

        .nav-tabs .nav-link:hover {
            color: #007bff !important;
            background-color: #f8f9fa;
        }

        .nav-tabs .nav-link:hover i {
            color: #007bff;
        }

        .nav-tabs .nav-link.active {
            color: #007bff !important;
            font-weight: 600;
            background-color: transparent;
            border-bottom: 3px solid #007bff;
        }

        .nav-tabs .nav-link.active i {
            color: #007bff;
        }
                
        /* Form Elements */
        .form-label {
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 8px;
            font-size: 0.9rem;
        }
        .form-control, .form-select {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 10px 15px;
            transition: all 0.2s;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--ds-blue);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }
        .form-text {
            color: #94a3b8;
            font-size: 0.8rem;
            margin-top: 5px;
        }
        
        /* Section Headers */
        .settings-section {
            border-bottom: 1px solid #e9ecef;
            padding-bottom: 25px;
            margin-bottom: 25px;
        }
        .settings-section:last-child {
            border-bottom: none;
            margin-bottom: 0;
            padding-bottom: 0;
        }
        .settings-section h4 {
            color: #1e293b;
            font-weight: 600;
            font-size: 1.1rem;
            margin-bottom: 20px;
        }
        .settings-section h4 i {
            color: var(--ds-blue);
            margin-right: 8px;
        }
        
        /* Preview Box */
        .preview-box {
            background: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 12px;
            padding: 25px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        
        /* Buttons */
        .btn-primary {
            background-color: var(--ds-blue);
            border: none;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 500;
            transition: all 0.2s;
        }
        .btn-primary:hover {
            background-color: #2563eb;
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(59, 130, 246, 0.2);
        }
        .btn-success {
            background-color: #10b981;
            border: none;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 500;
        }
        .btn-success:hover {
            background-color: #059669;
        }
        .btn-warning {
            background-color: #f59e0b;
            border: none;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 500;
        }
        .btn-danger {
            background-color: #dc3545;
            border: none;
            padding: 10px 25px;
            border-radius: 8px;
            font-weight: 500;
        }
        
        /* Alerts */
        .alert {
            border-radius: 10px;
            border: none;
            padding: 15px 20px;
            margin-bottom: 20px;
        }
        .alert-success {
            background-color: #d1fae5;
            color: #065f46;
        }
        .alert-danger {
            background-color: #fee2e2;
            color: #991b1b;
        }
        .alert-warning {
            background-color: #fef3c7;
            color: #92400e;
        }
        .alert-info {
            background-color: #dbeafe;
            color: #1e40af;
        }
        
        /* Admin badge */
        .admin-badge {
            background: #ffc107;
            color: #000;
            font-size: 0.7rem;
            padding: 2px 5px;
            border-radius: 3px;
            margin-left: 5px;
        }
        
        /* Tables */
        .table {
            color: #1e293b;
        }
        .table thead th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 600;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 2px solid #e2e8f0;
            padding: 12px;
        }
        .table tbody td {
            padding: 12px;
            vertical-align: middle;
            border-bottom: 1px solid #e9ecef;
        }
        
        /* Role Badges */
        .role-badge {
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-block;
        }
        .role-admin {
            background-color: #fee2e2;
            color: #991b1b;
        }
        .role-manager {
            background-color: #fef3c7;
            color: #92400e;
        }
        .role-cashier {
            background-color: #dbeafe;
            color: #1e40af;
        }
        
        /* User Status */
        .user-status-active {
            color: #059669;
            font-weight: 600;
        }
        .user-status-inactive {
            color: #dc2626;
            font-weight: 600;
        }
        
        /* Modal */
        .modal-content {
            border-radius: 12px;
            border: none;
        }
        .modal-header {
            padding: 1rem 1.5rem;
        }
        .modal-footer {
            padding: 1rem 1.5rem;
        }

        /* Backup item styling */
        .backup-item {
            background: #f8f9fa;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .backup-item:hover {
            background: #e9ecef;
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
                        <h5 class="m-0 fw-bold"> System Settings</h5>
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
                            <i class="fas fa-check-circle me-2"></i>
                            <?php echo htmlspecialchars($message); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($error): ?>
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            <?php echo htmlspecialchars($error); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    <?php endif; ?>
                    
                    <!-- Settings Tabs -->
                    <div class="settings-card">
                        <ul class="nav nav-tabs" id="settingsTabs">
                            <li class="nav-item">
                                <a class="nav-link <?php echo $current_tab == 'general' ? 'active' : ''; ?>" 
                                   href="?tab=general">
                                    <i class="fas fa-sliders-h"></i> General
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?php echo $current_tab == 'invoice' ? 'active' : ''; ?>" 
                                   href="?tab=invoice">
                                    <i class="fas fa-receipt"></i> Invoice
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?php echo $current_tab == 'barcode' ? 'active' : ''; ?>" 
                                   href="?tab=barcode">
                                    <i class="fas fa-barcode"></i> Barcode
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?php echo $current_tab == 'users' ? 'active' : ''; ?>" 
                                   href="?tab=users">
                                    <i class="fas fa-users"></i> User Management
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link <?php echo $current_tab == 'backup' ? 'active' : ''; ?>" 
                                   href="?tab=backup">
                                    <i class="fas fa-database"></i> Backup
                                </a>
                            </li>
                        </ul>
                        
                        <div class="tab-content mt-4">
                            <!-- General Settings Tab -->
                            <?php if ($current_tab == 'general'): ?>
                            <form method="POST">
                                <div class="settings-section">
                                    <h4><i class="fas fa-calculator"></i> Tax Settings</h4>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Tax Rate (%)</label>
                                                <input type="number" class="form-control" name="tax_rate" 
                                                       value="<?php echo htmlspecialchars($settings['tax_rate'] ?? '16'); ?>" 
                                                       min="0" max="100" step="0.01" required>
                                                <div class="form-text">Sales tax percentage applied to all sales</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Currency Symbol</label>
                                                <input type="text" class="form-control" name="currency_symbol" 
                                                       value="<?php echo htmlspecialchars($settings['currency_symbol'] ?? 'PKR'); ?>" 
                                                       maxlength="5" required>
                                                <div class="form-text">Currency symbol for prices (e.g., $, €, ₹, PKR)</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="settings-section">
                                    <h4><i class="fas fa-globe"></i> Site Settings</h4>
                                    <div class="row">
                                        <div class="col-md-12">
                                            <div class="mb-3">
                                                <label class="form-label">Site Name</label>
                                                <input type="text" class="form-control" name="site_name" 
                                                       value="<?php echo htmlspecialchars($settings['site_name'] ?? SITE_NAME); ?>" 
                                                       required>
                                                <div class="form-text">Display name for your POS system</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="text-end">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-save me-2"></i> Save General Settings
                                    </button>
                                </div>
                            </form>
                            <?php endif; ?>
                            
                            <!-- Invoice Settings Tab -->
                            <?php if ($current_tab == 'invoice'): ?>
                            <form method="POST" enctype="multipart/form-data">
                                <div class="settings-section">
                                    <h4><i class="fas fa-receipt"></i> Invoice Format</h4>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Invoice Prefix</label>
                                                <input type="text" class="form-control" name="invoice_prefix" 
                                                       value="<?php echo htmlspecialchars($settings['invoice_prefix'] ?? 'INV'); ?>" 
                                                       required>
                                                <div class="form-text">Prefix for invoice numbers (e.g., INV-001)</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Invoice Logo</label>
                                                <input type="file" class="form-control" name="invoice_logo" 
                                                       accept="image/*">
                                                <div class="form-text">Logo to display on invoices (Max 2MB)</div>
                                                <?php if (isset($settings['invoice_logo'])): ?>
                                                <div class="mt-2">
                                                    <small>Current Logo: </small>
                                                    <a href="../<?php echo htmlspecialchars($settings['invoice_logo']); ?>" target="_blank">
                                                        View Logo
                                                    </a>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="settings-section">
                                    <h4><i class="fas fa-building"></i> Company Information</h4>
                                    <div class="row">
                                        <div class="col-md-12">
                                            <div class="mb-3">
                                                <label class="form-label">Company Name</label>
                                                <input type="text" class="form-control" name="company_name" 
                                                       value="<?php echo htmlspecialchars($settings['company_name'] ?? ''); ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-12">
                                            <div class="mb-3">
                                                <label class="form-label">Company Address</label>
                                                <textarea class="form-control" name="company_address" rows="3"><?php echo htmlspecialchars($settings['company_address'] ?? ''); ?></textarea>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Company Phone</label>
                                                <input type="text" class="form-control" name="company_phone" 
                                                       value="<?php echo htmlspecialchars($settings['company_phone'] ?? ''); ?>">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Company Email</label>
                                                <input type="email" class="form-control" name="company_email" 
                                                       value="<?php echo htmlspecialchars($settings['company_email'] ?? ''); ?>">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="text-end">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-save me-2"></i> Save Invoice Settings
                                    </button>
                                </div>
                            </form>
                            <?php endif; ?>
                            
                            <!-- Barcode Settings Tab -->
                            <?php if ($current_tab == 'barcode'): ?>
                            <form method="POST">
                                <div class="settings-section">
                                    <h4><i class="fas fa-barcode"></i> Barcode Configuration</h4>
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Barcode Type</label>
                                                <select class="form-select" name="barcode_type" id="barcode_type" onchange="updateBarcodePreview()" required>
                                                    <option value="CODE128" <?php echo ($settings['barcode_type'] ?? 'CODE128') == 'CODE128' ? 'selected' : ''; ?>>Code 128</option>
                                                    <option value="EAN13" <?php echo ($settings['barcode_type'] ?? 'CODE128') == 'EAN13' ? 'selected' : ''; ?>>EAN-13</option>
                                                    <option value="CODE39" <?php echo ($settings['barcode_type'] ?? 'CODE128') == 'CODE39' ? 'selected' : ''; ?>>CODE 39</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label class="form-label">Width (px)</label>
                                                <input type="number" class="form-control" name="barcode_width" id="barcode_width" 
                                                    value="<?php echo htmlspecialchars($settings['barcode_width'] ?? '2'); ?>" 
                                                    min="1" max="5" onchange="updateBarcodePreview()" required>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="mb-3">
                                                <label class="form-label">Height (px)</label>
                                                <input type="number" class="form-control" name="barcode_height" id="barcode_height" 
                                                    value="<?php echo htmlspecialchars($settings['barcode_height'] ?? '50'); ?>" 
                                                    min="20" max="200" onchange="updateBarcodePreview()" required>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="row">
                                        <div class="col-md-12">
                                            <div class="form-check form-switch mb-3">
                                                <input class="form-check-input" type="checkbox" name="show_barcode_text" 
                                                    id="show_barcode_text" value="1" onchange="updateBarcodePreview()"
                                                    <?php echo isset($settings['show_barcode_text']) && $settings['show_barcode_text'] ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="show_barcode_text">
                                                    Show barcode text (numbers below barcode)
                                                </label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- Barcode Preview - FIXED -->
                                <div class="settings-section">
                                    <h4><i class="fas fa-eye"></i> Barcode Preview</h4>
                                    <div class="preview-box">
                                        <div class="text-center">
                                            <div class="mb-3">
                                                <div class="bg-white p-3 d-inline-block border rounded">
                                                    <!-- Actual Barcode Preview using SVG -->
                                                    <div id="barcode-preview-container">
                                                        <svg id="barcodePreviewSVG"></svg>
                                                    </div>
                                                    <div id="barcode-text-preview" class="mt-2 font-monospace" style="display: <?php echo (isset($settings['show_barcode_text']) && $settings['show_barcode_text']) ? 'block' : 'none'; ?>">
                                                        123456789012
                                                    </div>
                                                </div>
                                            </div>
                                            <p class="text-muted mb-0 small">Live preview with current settings</p>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="text-end">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-save me-2"></i> Save Barcode Settings
                                    </button>
                                </div>
                            </form>
                            <?php endif; ?>
                            
                            <!-- User Management Tab - FIXED -->
                            <?php if ($current_tab == 'users'): ?>
                            <div class="settings-section">
                                <h4><i class="fas fa-user-plus"></i> Add New User</h4>
                                <form method="POST">
                                    <input type="hidden" name="action" value="add_user">
                                    <div class="row">
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Username *</label>
                                                <input type="text" class="form-control" name="username" required>
                                            </div>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Password *</label>
                                                <input type="password" class="form-control" name="password" required>
                                                <div class="form-text">Minimum 6 characters</div>
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Full Name</label>
                                                <input type="text" class="form-control" name="full_name">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <div class="mb-3">
                                                <label class="form-label">Role *</label>
                                                <select class="form-select" name="role" required>
                                                    <option value="cashier">Cashier</option>
                                                    <option value="manager">Manager</option>
                                                    <option value="admin">Administrator</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-12">
                                            <button type="submit" class="btn btn-success">
                                                <i class="fas fa-user-plus me-2"></i> Add User
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                            
                            <div class="settings-section">
                                <h4><i class="fas fa-users"></i> Manage Users</h4>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>ID</th>
                                                <th>Username</th>
                                                <th>Full Name</th>
                                                <th>Role</th>
                                                <th>Status</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($users as $user): ?>
                                            <tr>
                                                <td><?php echo $user['id']; ?></td>
                                                <td><strong><?php echo htmlspecialchars($user['username']); ?></strong></td>
                                                <td><?php echo htmlspecialchars($user['full_name'] ?? '-'); ?></td>
                                                <td>
                                                    <span class="role-badge role-<?php echo htmlspecialchars($user['role']); ?>">
                                                        <?php echo ucfirst(htmlspecialchars($user['role'])); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php if ($user['is_active']): ?>
                                                    <span class="user-status-active">
                                                        <i class="fas fa-check-circle me-1"></i> Active
                                                    </span>
                                                    <?php else: ?>
                                                    <span class="user-status-inactive">
                                                        <i class="fas fa-times-circle me-1"></i> Inactive
                                                    </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="btn-group btn-group-sm">
                                                        <button type="button" class="btn btn-outline-primary" 
                                                                data-bs-toggle="modal" 
                                                                data-bs-target="#editUserModal<?php echo $user['id']; ?>">
                                                            <i class="fas fa-edit"></i>
                                                        </button>
                                                        <button type="button" class="btn btn-outline-warning" 
                                                                data-bs-toggle="modal" 
                                                                data-bs-target="#resetPasswordModal<?php echo $user['id']; ?>">
                                                            <i class="fas fa-key"></i>
                                                        </button>
                                                        <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                                        <button type="button" class="btn btn-outline-danger" 
                                                                data-bs-toggle="modal" 
                                                                data-bs-target="#deleteUserModal<?php echo $user['id']; ?>">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                        <?php endif; ?>
                                                    </div>
                                                    
                                                    <!-- Edit User Modal -->
                                                    <div class="modal fade" id="editUserModal<?php echo $user['id']; ?>" tabindex="-1">
                                                        <div class="modal-dialog">
                                                            <div class="modal-content">
                                                                <form method="POST">
                                                                    <input type="hidden" name="action" value="update_user">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <div class="modal-header">
                                                                        <h5 class="modal-title">Edit User: <?php echo htmlspecialchars($user['username']); ?></h5>
                                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                                    </div>
                                                                    <div class="modal-body">
                                                                        <div class="mb-3">
                                                                            <label class="form-label">Full Name</label>
                                                                            <input type="text" class="form-control" name="full_name" 
                                                                                   value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>">
                                                                        </div>
                                                                        <div class="mb-3">
                                                                            <label class="form-label">Role</label>
                                                                            <select class="form-select" name="role">
                                                                                <option value="cashier" <?php echo $user['role'] == 'cashier' ? 'selected' : ''; ?>>Cashier</option>
                                                                                <option value="manager" <?php echo $user['role'] == 'manager' ? 'selected' : ''; ?>>Manager</option>
                                                                                <option value="admin" <?php echo $user['role'] == 'admin' ? 'selected' : ''; ?>>Administrator</option>
                                                                            </select>
                                                                        </div>
                                                                        <div class="form-check form-switch">
                                                                            <input class="form-check-input" type="checkbox" name="is_active" 
                                                                                   id="is_active_<?php echo $user['id']; ?>" value="1" 
                                                                                   <?php echo $user['is_active'] ? 'checked' : ''; ?>>
                                                                            <label class="form-check-label" for="is_active_<?php echo $user['id']; ?>">
                                                                                Active User
                                                                            </label>
                                                                        </div>
                                                                    </div>
                                                                    <div class="modal-footer">
                                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                        <button type="submit" class="btn btn-primary">Save Changes</button>
                                                                    </div>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    
                                                    <!-- Reset Password Modal -->
                                                    <div class="modal fade" id="resetPasswordModal<?php echo $user['id']; ?>" tabindex="-1">
                                                        <div class="modal-dialog">
                                                            <div class="modal-content">
                                                                <form method="POST">
                                                                    <input type="hidden" name="action" value="reset_password">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <div class="modal-header">
                                                                        <h5 class="modal-title">Reset Password: <?php echo htmlspecialchars($user['username']); ?></h5>
                                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                                    </div>
                                                                    <div class="modal-body">
                                                                        <div class="alert alert-warning">
                                                                            <i class="fas fa-exclamation-triangle me-2"></i>
                                                                            This will reset the user's password immediately.
                                                                        </div>
                                                                        <div class="mb-3">
                                                                            <label class="form-label">New Password *</label>
                                                                            <input type="password" class="form-control" name="new_password" required>
                                                                            <div class="form-text">Minimum 6 characters</div>
                                                                        </div>
                                                                        <div class="mb-3">
                                                                            <label class="form-label">Confirm New Password *</label>
                                                                            <input type="password" class="form-control" name="confirm_password" required>
                                                                        </div>
                                                                    </div>
                                                                    <div class="modal-footer">
                                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                        <button type="submit" class="btn btn-warning">Reset Password</button>
                                                                    </div>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    
                                                    <!-- Delete User Modal -->
                                                    <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                                    <div class="modal fade" id="deleteUserModal<?php echo $user['id']; ?>" tabindex="-1">
                                                        <div class="modal-dialog">
                                                            <div class="modal-content">
                                                                <form method="POST">
                                                                    <input type="hidden" name="action" value="delete_user">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <div class="modal-header">
                                                                        <h5 class="modal-title">Delete User: <?php echo htmlspecialchars($user['username']); ?></h5>
                                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                                    </div>
                                                                    <div class="modal-body">
                                                                        <div class="alert alert-danger">
                                                                            <i class="fas fa-exclamation-triangle me-2"></i>
                                                                            <strong>Warning:</strong> This action cannot be undone.
                                                                        </div>
                                                                        <p>Are you sure you want to delete user <strong><?php echo htmlspecialchars($user['username']); ?></strong>?</p>
                                                                    </div>
                                                                    <div class="modal-footer">
                                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                        <button type="submit" class="btn btn-danger">Delete User</button>
                                                                    </div>
                                                                </form>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>
                            
                            <!-- Backup & Restore Tab - FIXED (Removed Restore) -->
                            <?php if ($current_tab == 'backup'): ?>
                            <div class="row">
                                <div class="col-md-12">
                                    <div class="settings-section">
                                        <h4><i class="fas fa-database"></i> Create Backup</h4>
                                        <form method="POST">
                                            <div class="alert alert-info">
                                                <i class="fas fa-info-circle me-2"></i>
                                                This will create a complete backup of your database.
                                            </div>
                                            <button type="submit" name="create_backup" class="btn btn-success">
                                                <i class="fas fa-save me-2"></i> Create Database Backup
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <br>
                            <div class="settings-section">
                                <h4><i class="fas fa-history"></i> Available Backups</h4>
                                <?php if (empty($backups)): ?>
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle me-2"></i>
                                    No backup files found.
                                </div>
                                <?php else: ?>
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Backup File</th>
                                                <th>Size</th>
                                                <th>Modified</th>
                                                <th>Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($backups as $backup): ?>
                                            <tr>
                                                <td><code><?php echo htmlspecialchars($backup['name']); ?></code></td>
                                                <td><?php echo formatBytes($backup['size']); ?></td>
                                                <td><?php echo date('Y-m-d H:i:s', $backup['modified']); ?></td>
                                                <td>
                                                    <div class="btn-group btn-group-sm">
                                                        <a href="../backups/<?php echo htmlspecialchars($backup['name']); ?>" 
                                                           class="btn btn-outline-primary" download>
                                                            <i class="fas fa-download"></i>
                                                        </a>
                                                        <a href="?tab=backup&delete_backup=<?php echo urlencode($backup['name']); ?>" 
                                                           class="btn btn-outline-danger" 
                                                           onclick="return confirm('Are you sure you want to delete this backup?')">
                                                            <i class="fas fa-trash"></i>
                                                        </a>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- JavaScript -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.5/dist/JsBarcode.all.min.js"></script>
    
    <script>
            // Auto close alerts after 5 seconds
            setTimeout(() => {
                document.querySelectorAll('.alert').forEach(alert => {
                    alert.classList.remove('show');
                    setTimeout(() => alert.remove(), 300);
                });
            }, 5000);

            function updateBarcodePreview() {
            const barcodeType = document.getElementById('barcode_type').value;
            const barcodeWidth = document.getElementById('barcode_width').value;
            const barcodeHeight = document.getElementById('barcode_height').value;
            const showText = document.getElementById('show_barcode_text').checked;
            
            // Sample barcode number based on type
            let barcodeNumber = "123456789012";
            if (barcodeType === 'EAN13') {
                barcodeNumber = "5901234123457";
            } else if (barcodeType === 'CODE39') {
                barcodeNumber = "ABC-123";
            }
            
            // Show/hide text
            document.getElementById('barcode-text-preview').style.display = showText ? 'block' : 'none';
            
            // Generate barcode
            try {
                JsBarcode("#barcodePreviewSVG", barcodeNumber, {
                    format: barcodeType,
                    width: parseInt(barcodeWidth),
                    height: parseInt(barcodeHeight),
                    displayValue: false, // We show text separately
                    margin: 5
                });
            } catch (e) {
                console.log("Barcode preview error: " + e);
                // Fallback preview if barcode generation fails
                document.getElementById('barcodePreviewSVG').innerHTML = '';
            }
        }

        // Initialize preview on page load
        document.addEventListener('DOMContentLoaded', function() {
            updateBarcodePreview();
        });

    </script>
    
</body>
</html>

<?php
// Helper function to format bytes
function formatBytes($bytes, $decimals = 2) {
    if ($bytes === 0) return '0 Bytes';
    
    $k = 1024;
    $dm = $decimals < 0 ? 0 : $decimals;
    $sizes = ['Bytes', 'KB', 'MB', 'GB'];
    
    $i = floor(log($bytes) / log($k));
    
    return number_format($bytes / pow($k, $i), $dm) . ' ' . $sizes[$i];
}
?>