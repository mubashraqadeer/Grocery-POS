<?php
// includes/sidebar.php
$current_page = basename($_SERVER['PHP_SELF']);
$is_in_modules = strpos($_SERVER['PHP_SELF'], '/modules/') !== false;
$dashboard_link = $is_in_modules ? '../dashboard.php' : 'dashboard.php';
$logout_link = $is_in_modules ? '../logout.php' : 'logout.php';
$modules_prefix = $is_in_modules ? '' : 'modules/';
?>
<style>
/* Professional Sidebar Styling */
.custom-sidebar {
    background: #1e1e2d; /* Dark Premium Theme */
    min-height: 100vh;
    height: 100vh;
    position: sticky;
    top: 0;
    overflow-y: auto;
    display: flex;
    flex-direction: column;
    padding: 0 !important;
    border-right: 1px solid rgba(255,255,255,0.05);
}

/* Nav Link Styling */
.nav-link {
    color: white !important;
    padding: 12px 15px !important;
    margin-bottom: 5px;
    border-radius: 8px;
    transition: all 0.3s ease;
    font-size: 0.94rem;
    display: flex;
    align-items: center;
}

.nav-link i {
    width: 30px;
    font-size: 1.1rem;
    margin-right: 10px;
}

.nav-link:hover {
    background: rgba(255, 255, 255, 0.05);
    color: #ffffff !important;
}

.nav-link.active {
    background: #2b2b40 !important;
    color: #ffffff !important;
    font-weight: 500;
}

/* Icon Colors */
.icon-blue { color: #3b82f6; }
.icon-orange { color: #fb923c; }
.icon-green { color: #4ade80; }
.icon-purple { color: #a855f7; }
.icon-cyan { color: #22d3ee; }
.icon-yellow { color: #facc15; }
.icon-pink { color: #f472b6; }
.icon-teal { color: #2dd4bf; }
.icon-red { color: #f87171; }
.icon-indigo { color: #6366f1; }
.icon-grey { color: #9ca3af; }

/* User Card Styling */
.user-card {
    background: rgba(255, 255, 255, 0.03);
    border-radius: 12px;
    border: 1px solid rgba(255, 255, 255, 0.05);
}

/* Scrollbar styling for sidebar */
.custom-sidebar::-webkit-scrollbar {
    width: 4px;
}
.custom-sidebar::-webkit-scrollbar-thumb {
    background: #393945;
    border-radius: 10px;
}



</style>
<div class="col-md-2 custom-sidebar">
    <div class="sidebar-header text-center py-4">
    <div class="logo-icon mb-2">
        <i class="fas fa-shopping-cart" style="color: #3B82F6; font-size: 2rem;"></i>
    </div>
    <h5 class="fw-bold text-white m-0">GROCERY <span style="color: #3B82F6;">POS</span></h5>
</div>
    
    <div class="nav flex-column px-3">
        <a href="<?php echo $dashboard_link; ?>" class="nav-link <?php echo $current_page == 'dashboard.php' ? 'active' : ''; ?>">
            <i class="fas fa-th-large icon-blue"></i> Dashboard
        </a>
        
        <?php if (isAdmin()): ?>
        
        <a href="<?php echo $modules_prefix; ?>categories.php" class="nav-link <?php echo $current_page == 'categories.php' ? 'active' : ''; ?>">
            <i class="fas fa-tags icon-orange"></i> Categories
        </a>
        <a href="<?php echo $modules_prefix; ?>products.php" class="nav-link <?php echo $current_page == 'products.php' ? 'active' : ''; ?>">
            <i class="fas fa-box-open icon-green"></i> Products
        </a>
        <a href="<?php echo $modules_prefix; ?>suppliers.php" class="nav-link <?php echo $current_page == 'suppliers.php' ? 'active' : ''; ?>">
            <i class="fas fa-truck-loading icon-cyan"></i> Suppliers
        </a>
        <a href="<?php echo $modules_prefix; ?>label.php" class="nav-link <?php echo $current_page == 'label.php' ? 'active' : ''; ?>">
            <i class="fas fa-barcode icon-yellow"></i> Labels
        </a>
        <?php endif; ?>
        
        
        <?php if (isAdmin() || isCashier()): ?>
        <a href="<?php echo $modules_prefix; ?>pos.php" class="nav-link <?php echo $current_page == 'pos.php' ? 'active' : ''; ?> pos-btn">
            <i class="fas fa-cash-register icon-pink"></i> POS / New Sale
        </a>
        <a href="<?php echo $modules_prefix; ?>credit.php" class="nav-link <?php echo $current_page == 'credit.php' ? 'active' : ''; ?>">
            <i class="fas fa-hand-holding-usd icon-teal"></i> Credit Management
        </a>
        <?php endif; ?>
        
        <?php if (isAdmin()): ?>
        <a href="<?php echo $modules_prefix; ?>returns.php" class="nav-link <?php echo $current_page == 'returns.php' ? 'active' : ''; ?>">
            <i class="fas fa-undo-alt icon-red"></i> Returns
        </a>
        <a href="<?php echo $modules_prefix; ?>reports.php" class="nav-link <?php echo $current_page == 'reports.php' ? 'active' : ''; ?>">
            <i class="fas fa-chart-line icon-indigo"></i> Reports
        </a>
        <a href="<?php echo $modules_prefix; ?>settings.php" class="nav-link <?php echo $current_page == 'settings.php' ? 'active' : ''; ?>">
            <i class="fas fa-user-cog icon-grey"></i> Settings
        </a>
        <?php endif; ?>
    </div>

    <div class="sidebar-footer mt-auto p-3">
        <div class="user-card d-flex align-items-center p-2">
            <div class="user-avatar me-2">
                <div class="rounded-circle bg-primary d-flex align-items-center justify-content-center text-white" style="width: 35px; height: 35px; font-weight: bold;">
                    <?php echo strtoupper(substr($_SESSION['username'], 0, 1)); ?>
                </div>
            </div>
            <div class="user-info flex-grow-1">
                <p class="m-0 text-white small fw-bold"><?php echo htmlspecialchars($_SESSION['username']); ?></p>
               
            </div>
            <a href="<?php echo $logout_link; ?>" class="text-danger ms-2" title="Logout">
                <i class="fas fa-power-off"></i>
            </a>
        </div>
    </div>
</div>