<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

$action = $_GET['action'] ?? '';
$error = '';

// --- DATABASE LOGIC ---

// 1. ADD / UPDATE / DELETE SUPPLIER
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $company = trim($_POST['company'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if (isset($_POST['save_supplier'])) {
        if (isset($_POST['id']) && !empty($_POST['id'])) {
            // Update
            $stmt = $pdo->prepare("UPDATE suppliers SET name=?, company=?, phone=?, email=?, address=? WHERE id=?");
            $stmt->execute([$name, $company, $phone, $email, $address, $_POST['id']]);
        } else {
            // Add New
            $stmt = $pdo->prepare("INSERT INTO suppliers (name, company, phone, email, address) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$name, $company, $phone, $email, $address]);
        }
        header("Location: suppliers.php?msg=success");
        exit();
    }

    if (isset($_POST['delete_id'])) {
        $pdo->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$_POST['delete_id']]);
        header("Location: suppliers.php?msg=deleted");
        exit();
    }
}

// 2. FETCH SUPPLIERS WITH STATS
$search = $_GET['search'] ?? '';
$query = "SELECT s.*, 
          (SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = s.id) as total_orders,
          (SELECT SUM(grand_total) FROM purchase_orders WHERE supplier_id = s.id) as total_spent
          FROM suppliers s";

if (!empty($search)) {
    $query .= " WHERE s.name LIKE ? OR s.company LIKE ? ORDER BY s.name ASC";
    $stmt = $pdo->prepare($query);
    $stmt->execute(["%$search%", "%$search%"]);
} else {
    $query .= " ORDER BY s.id DESC";
    $stmt = $pdo->query($query);
}
$suppliers = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Suppliers - Grocery POS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root { --ds-blue: #3B82F6; --bg-body: #f1f5f9; }
        body { background-color: var(--bg-body); font-family: 'Segoe UI', sans-serif; }
        
        /* Navbar Style (Matching Category Page) */
        .top-navbar { 
            background: var(--ds-blue); 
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

        .btn-ds { background: var(--ds-blue); color: white; border: none; border-radius: 8px; padding: 10px 24px; font-weight: 500; transition: 0.2s; }
        .btn-ds:hover { background: #2563eb; color: white; box-shadow: 0 4px 12px rgba(37,99,235,0.2); }
        
        .supplier-card { background: white; border-radius: 16px; border: 1px solid #e2e8f0; transition: 0.3s; height: 100%; position: relative; overflow: hidden; }
        .supplier-card:hover { transform: translateY(-5px); box-shadow: 0 12px 24px rgba(0,0,0,0.05); border-color: var(--ds-blue); }
        .avatar-ui { width: 50px; height: 50px; background: #eff6ff; color: var(--ds-blue); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-weight: bold; font-size: 1.2rem; }
        .contact-info { font-size: 0.85rem; color: #64748b; margin-bottom: 8px; display: flex; align-items: center; }
        .stats-box { background: #f1f5f9; border-radius: 10px; padding: 10px; margin-top: 15px; display: flex; justify-content: space-around; text-align: center; }
        .stats-item span { display: block; font-size: 0.7rem; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; }
        .stats-item b { font-size: 0.9rem; color: #1e293b; }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include '../includes/sidebar.php'; ?>
            
            <div class="col-md-10">
                <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">Suppliers Directory</h5>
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
                    <div class="row align-items-center mb-4">
                        <div class="col-md-6">
                            <button class="btn btn-ds text-white" onclick="openAddModal()">
                                <i class="bi bi-plus-lg me-2"></i> Register New Supplier
                            </button>
                        </div>
                        <div class="col-md-6">
                            <form method="GET" class="d-flex gap-2 justify-content-md-end">
                                <div class="input-group" style="max-width: 300px;">
                                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                                    <input type="text" name="search" class="form-control border-start-0" placeholder="Search by name..." value="<?php echo htmlspecialchars($search); ?>">
                                </div>
                                <?php if($search): ?> <a href="suppliers.php" class="btn btn-light border"><i class="bi bi-x"></i></a> <?php endif; ?>
                            </form>
                        </div>
                    </div>

                    <div class="row g-4">
                        <?php foreach ($suppliers as $s): ?>
                        <div class="col-md-4">
                            <div class="card supplier-card p-4">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div class="avatar-ui"><?php echo strtoupper(substr($s['name'], 0, 1)); ?></div>
                                    <div class="dropdown">
                                        <button class="btn btn-light btn-sm rounded-circle" data-bs-toggle="dropdown" style="width:32px; height:32px;"><i class="bi bi-three-dots-vertical"></i></button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                            <li><a class="dropdown-item" href="javascript:void(0)" onclick='openEditModal(<?php echo json_encode($s); ?>)'><i class="bi bi-pencil me-2"></i> Edit Profile</a></li>
                                            <li><hr class="dropdown-divider"></li>
                                            <li>
                                                <form method="POST" onsubmit="return confirm('Deleting this supplier might affect purchase records. Continue?');">
                                                    <input type="hidden" name="delete_id" value="<?php echo $s['id']; ?>">
                                                    <button type="submit" class="dropdown-item text-danger"><i class="bi bi-trash me-2"></i> Remove</button>
                                                </form>
                                            </li>
                                        </ul>
                                    </div>
                                </div>
                                
                                <h6 class="fw-bold mb-1 text-dark"><?php echo htmlspecialchars($s['name']); ?></h6>
                                <p class="text-primary small mb-3 fw-medium"><?php echo htmlspecialchars($s['company'] ?: 'Individual'); ?></p>
                                
                                <div class="contact-info"><i class="bi bi-phone me-2 text-primary"></i> <?php echo $s['phone']; ?></div>
                                <div class="contact-info"><i class="bi bi-envelope me-2 text-primary"></i> <?php echo $s['email'] ?: 'No Email'; ?></div>
                                
                                <div class="stats-box">
                                    <div class="stats-item">
                                        <span>Orders</span>
                                        <b><?php echo $s['total_orders']; ?></b>
                                    </div>
                                    <div class="stats-item">
                                        <span>Total Spent</span>
                                        <b>Rs. <?php echo number_format($s['total_spent'] ?? 0, 0); ?></b>
                                    </div>
                                </div>

                                <div class="row g-2 mt-3">
                                    <div class="col-6">
                                        <a href="manage_purchases.php?action=add&supplier_id=<?php echo $s['id']; ?>" class="btn btn-sm btn-primary w-100 py-2">
                                            <i class="bi bi-plus-circle me-1"></i> New PO
                                        </a>
                                    </div>
                                    <div class="col-6">
                                        <a href="manage_purchases.php?supplier_id=<?php echo $s['id']; ?>" class="btn btn-sm btn-outline-secondary w-100 py-2">
                                            <i class="bi bi-journal-text me-1"></i> History
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="supplierModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
                <form method="POST" id="supplierForm">
                    <div class="modal-header border-0 pb-0 pt-4 px-4">
                        <h5 class="fw-bold" id="modalTitle">Supplier Details</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body p-4">
                        <input type="hidden" name="id" id="supplierId">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">FULL NAME</label>
                                <input type="text" name="name" id="supName" class="form-control shadow-none" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">COMPANY / SHOP NAME</label>
                                <input type="text" name="company" id="supCompany" class="form-control shadow-none">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted">PHONE NUMBER</label>
                                <input type="text" name="phone" id="supPhone" class="form-control shadow-none" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-bold text-muted">EMAIL ADDRESS</label>
                                <input type="email" name="email" id="supEmail" class="form-control shadow-none">
                            </div>
                            <div class="col-12">
                                <label class="form-label small fw-bold text-muted">PHYSICAL ADDRESS</label>
                                <textarea name="address" id="supAddress" class="form-control shadow-none" rows="2"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer border-0 p-4 pt-0">
                        <button type="submit" name="save_supplier" class="btn btn-ds w-100 py-3">Update Database</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const supModal = new bootstrap.Modal(document.getElementById('supplierModal'));
        function openAddModal() {
            document.getElementById('supplierForm').reset();
            document.getElementById('supplierId').value = '';
            document.getElementById('modalTitle').innerText = 'Register New Supplier';
            supModal.show();
        }
        function openEditModal(data) {
            document.getElementById('supplierId').value = data.id;
            document.getElementById('supName').value = data.name;
            document.getElementById('supCompany').value = data.company;
            document.getElementById('supPhone').value = data.phone;
            document.getElementById('supEmail').value = data.email;
            document.getElementById('supAddress').value = data.address;
            document.getElementById('modalTitle').innerText = 'Edit Supplier Profile';
            supModal.show();
        }
    </script>
</body>
</html>