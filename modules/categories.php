<?php
require_once '../config.php';

if (!isLoggedIn()) {
    header('Location: ../index.php');
    exit();
}

if (!isAdmin()) {
    die("Access Denied! Admin access required.");
}

$action = $_GET['action'] ?? '';
$id = $_GET['id'] ?? 0;
$message = '';
$error = '';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_category'])) {
        // Add new category
        $name = trim($_POST['name']);
        $description = trim($_POST['description'] ?? '');
        
        // Validate
        if (empty($name)) {
            $error = "Category name is required!";
        } elseif (strlen($name) > 100) {
            $error = "Category name must be less than 100 characters!";
        }
        
        if (empty($error)) {
            try {
                // Check if category already exists
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM categories WHERE LOWER(name) = LOWER(?)");
                $stmt->execute([$name]);
                $exists = $stmt->fetchColumn();
                
                if ($exists > 0) {
                    $error = "Category '$name' already exists!";
                } else {
                    // Insert category
                    $sql = "INSERT INTO categories (name, description) VALUES (?, ?)";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([$name, $description]);
                    
                    $category_id = $pdo->lastInsertId();
                    
                    // Log activity
                    logActivity("Category added: $name (ID: $category_id)", $pdo);
                    
                    $message = "Category added successfully!";
                    header('Location: categories.php?message=' . urlencode($message));
                    exit();
                }
            } catch(PDOException $e) {
                $error = "Error adding category: " . $e->getMessage();
            }
        }
    } 
    elseif (isset($_POST['update_category'])) {
        // Update existing category
        $name = trim($_POST['name']);
        $description = trim($_POST['description'] ?? '');
        
        if (empty($name)) {
            $error = "Category name is required!";
        }
        
        if (empty($error)) {
            try {
                // Check if category name already exists (excluding current one)
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM categories WHERE LOWER(name) = LOWER(?) AND id != ?");
                $stmt->execute([$name, $id]);
                $exists = $stmt->fetchColumn();
                
                if ($exists > 0) {
                    $error = "Category '$name' already exists!";
                } else {
                    $sql = "UPDATE categories SET name = ?, description = ? WHERE id = ?";
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([$name, $description, $id]);
                    
                    // Log activity
                    logActivity("Category updated: $name (ID: $id)", $pdo);
                    
                    $message = "Category updated successfully!";
                    header('Location: categories.php?message=' . urlencode($message));
                    exit();
                }
            } catch(PDOException $e) {
                $error = "Error updating category: " . $e->getMessage();
            }
        }
    } 
    elseif (isset($_POST['delete_category'])) {
        // Delete category
        $delete_id = $_POST['id'] ?? 0;
        try {
            // Get category name for logging
            $stmt = $pdo->prepare("SELECT name FROM categories WHERE id = ?");
            $stmt->execute([$delete_id]);
            $category_name = $stmt->fetchColumn();
            
            // Check if category has products
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ?");
            $stmt->execute([$delete_id]);
            $product_count = $stmt->fetchColumn();
            
            if ($product_count > 0) {
                $error = "Cannot delete category. It has $product_count products. Move or delete products first.";
            } else {
                // Delete from database
                $stmt = $pdo->prepare("DELETE FROM categories WHERE id = ?");
                $stmt->execute([$delete_id]);
                
                // Log activity
                logActivity("Category deleted: $category_name (ID: $delete_id)", $pdo);
                
                $message = "Category deleted successfully!";
                header('Location: categories.php?message=' . urlencode($message));
                exit();
            }
        } catch(PDOException $e) {
            $error = "Error deleting category: " . $e->getMessage();
        }
    }
}

// Check for messages
if (isset($_GET['message'])) {
    $message = $_GET['message'];
}

// Fetch category for edit
$category = null;
if ($action == 'edit' && $id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
    $stmt->execute([$id]);
    $category = $stmt->fetch();
    
    if (!$category) {
        $error = "Category not found!";
        header('Location: categories.php');
        exit();
    }
}

// Fetch all categories
$search = $_GET['search'] ?? '';
$query = "SELECT c.*, 
          (SELECT COUNT(*) FROM products WHERE category_id = c.id) as product_count 
          FROM categories c 
          WHERE 1=1";
$params = [];

if (!empty($search)) {
    $query .= " AND (c.name LIKE ? OR c.description LIKE ?)";
    $search_term = "%$search%";
    $params = array_merge($params, [$search_term, $search_term]);
}

$query .= " ORDER BY c.name";
$stmt = $pdo->prepare($query);
$stmt->execute($params);
$categories = $stmt->fetchAll();

// Count statistics
try {
    $total_categories = count($categories);
    
    // Get total products
    $stmt = $pdo->query("SELECT COUNT(*) FROM products");
    $total_products = $stmt->fetchColumn() ?: 0;
    
    // Get categories with most products
    $stmt = $pdo->query("SELECT c.name, COUNT(p.id) as product_count 
                         FROM categories c 
                         LEFT JOIN products p ON c.id = p.category_id 
                         GROUP BY c.id 
                         ORDER BY product_count DESC 
                         LIMIT 5");
    $top_categories = $stmt->fetchAll();
} catch(PDOException $e) {
    $total_categories = $total_products = 0;
    $top_categories = [];
}

// Helper function to log activity
function logActivity($action, $pdo) {
    try {
        $stmt = $pdo->prepare("INSERT INTO audit_log (user_id, action, ip_address) VALUES (?, ?, ?)");
        $stmt->execute([$_SESSION['user_id'], $action, $_SERVER['REMOTE_ADDR']]);
    } catch(Exception $e) {
        // Ignore if audit_log doesn't exist
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories - Grocery POS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root { --ds-blue: #3B82F6; --bg-body: #f1f5f9; }
        body { background-color: var(--bg-body); font-family: 'Segoe UI', sans-serif; }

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

        /* Compact Stat Cards */
        .stat-card {
            background: #ffffff;
            border: none;
            border-radius: 12px;
            padding: 15px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            border-left: 4px solid var(--ds-blue);
        }

        /* Data Card & Table */
        .data-card { background: #fff; border-radius: 15px; border: none; box-shadow: 0 4px 6px rgba(0,0,0,0.05); }
        .table thead th { 
            background-color: #f8fafc; 
            font-size: 0.75rem; 
            text-transform: uppercase; 
            letter-spacing: 0.5px; 
            padding: 12px;
            border-bottom: 2px solid #e2e8f0;
        }

        /* DeepSeek style Button */
        .btn-ds {
            background-color: var(--ds-blue);
            color: white;
            border: none;
            border-radius: 8px;
            padding: 8px 16px;
            font-weight: 500;
            transition: 0.3s;
        }
        .btn-ds:hover { background-color: #2563eb; color: white; box-shadow: 0 4px 12px rgba(59, 130, 246, 0.2); }
    </style>
</head>
<body>
    <div class="container-fluid p-0">
        <div class="row g-0">
            <?php include '../includes/sidebar.php'; ?>
            
            <div class="col-md-10">
                <nav class="top-navbar">
                    <div class="d-flex align-items-center">
                        <h5 class="m-0 fw-bold">Category Management</h5>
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
                    

                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <div class="stat-card">
                                <h6 class="text-muted small fw-bold">TOTAL CATEGORIES</h6>
                                <div class="fs-4 fw-bold"><?php echo count($categories); ?></div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card" style="border-left-color: #10B981;">
                                <h6 class="text-muted small fw-bold">TOTAL PRODUCTS</h6>
                                <div class="fs-4 fw-bold"><?php echo $total_products; ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="mb-4">
                        <button class="btn btn-ds" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                            <i class="bi bi-plus-lg me-2"></i> Add New Category
                        </button>
                    </div>

                    <div class="card data-card">
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover mb-0">
                                    <thead>
                                        <tr>
                                            <th class="ps-4">#</th>
                                            <th>Name</th>
                                            <th>Description</th>
                                            <th>Products</th>
                                            <th class="text-end pe-4">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($categories as $index => $cat): ?>
                                        <tr>
                                            <td class="ps-4 text-muted"><?php echo $index + 1; ?></td>
                                            <td><span class="fw-bold text-dark"><?php echo htmlspecialchars($cat['name']); ?></span></td>
                                            <td class="text-muted small"><?php echo htmlspecialchars($cat['description'] ?: '-'); ?></td>
                                            <td><span class="badge bg-light text-primary border"><?php echo $cat['product_count']; ?></span></td>
                                            <td class="text-end pe-4">
                                                <a href="categories.php?action=edit&id=<?php echo $cat['id']; ?>" class="btn btn-sm btn-outline-primary border-0">
                                                    <i class="bi bi-pencil-square"></i>
                                                </a>
                                                <button onclick="confirmDelete(<?php echo $cat['id']; ?>, '<?php echo addslashes($cat['name']); ?>')" class="btn btn-sm btn-outline-danger border-0">
                                                    <i class="bi bi-trash3"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="addCategoryModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 15px;">
                <form method="POST">
                    <div class="modal-header border-0 pb-0">
                        <h5 class="fw-bold"><?php echo ($action == 'edit') ? 'Update' : 'New'; ?> Category</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <?php if ($action == 'edit'): ?>
                            <input type="hidden" name="id" value="<?php echo $id; ?>">
                        <?php endif; ?>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">CATEGORY NAME</label>
                            <input type="text" class="form-control" name="name" value="<?php echo htmlspecialchars($category['name'] ?? ''); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">DESCRIPTION</label>
                            <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($category['description'] ?? ''); ?></textarea>
                        </div>
                    </div>
                    <div class="modal-footer border-0">
                        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                        <button type="submit" name="<?php echo ($action == 'edit') ? 'update_category' : 'add_category'; ?>" class="btn btn-ds">
                            <?php echo ($action == 'edit') ? 'Save Changes' : 'Create Category'; ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 12px;">
            <div class="modal-body text-center p-4">
                <i class="bi bi-exclamation-circle text-danger" style="font-size: 3rem;"></i>
                <h6 class="fw-bold mt-3">Delete Category?</h6>
                <p class="text-muted small">Are you sure you want to delete <br><span id="delCatName" class="text-dark fw-bold"></span>?</p>
                
                <form method="POST" action="categories.php">
                    <input type="hidden" name="id" id="delCatId">
                    <input type="hidden" name="delete_category" value="1">
                    
                    <div class="d-flex gap-2 justify-content-center mt-3">
                        <button type="button" class="btn btn-light btn-sm px-3" data-bs-dismiss="modal">No</button>
                        <button type="submit" class="btn btn-danger btn-sm px-3">Yes, Delete</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
    
    <!-- JavaScript -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        $(document).ready(function() {
            <?php if ($action == 'edit'): ?>
                // Show edit modal
                var editModal = new bootstrap.Modal(document.getElementById('addCategoryModal'));
                editModal.show();
            <?php endif; ?>
            
            // Form validation
            $('#categoryForm').submit(function(e) {
                var name = $('input[name="name"]').val().trim();
                
                if (name.length === 0) {
                    alert('Category name is required.');
                    e.preventDefault();
                    return false;
                }
                
                if (name.length > 100) {
                    alert('Category name must be less than 100 characters.');
                    e.preventDefault();
                    return false;
                }
                
                return true;
            });
        });
        
      function confirmDelete(id, name) {
    // Modal ke andar hidden input aur text update karna
    document.getElementById('delCatId').value = id;
    document.getElementById('delCatName').innerText = name;
    
    // Modal ko manually show karna
    var myModal = new bootstrap.Modal(document.getElementById('deleteModal'));
    myModal.show();
}
    </script>
</body>
</html>