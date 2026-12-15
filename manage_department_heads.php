<?php
/**
 * Manage Department Heads
 * View and manage department head assignments
 */

// Error handling (disable in production)
if (($_SERVER['SERVER_NAME'] ?? '') !== 'production') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('log_errors', 1);
}

session_start();

// Check authentication and authorization (admin only)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';

$success_message = '';
$error_message = '';

// Handle form submission (add/change department head)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_head'])) {
    $department_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : 0;
    $user_id = isset($_POST['user_id']) ? intval($_POST['user_id']) : 0;
    
    // Validate required fields
    if ($department_id <= 0) {
        $error_message = 'Please select a department.';
    } elseif ($user_id <= 0) {
        $error_message = 'Please select a user to assign as department head.';
    } else {
        try {
            $conn->begin_transaction();
            
            // Assign existing user as department head
            $update_stmt = $conn->prepare("UPDATE department SET head_user_id = ? WHERE department_id = ?");
            $update_stmt->bind_param("ii", $user_id, $department_id);
            
            if (!$update_stmt->execute()) {
                // Try alternative table structure
                $update_stmt->close();
                $insert_head_stmt = $conn->prepare("INSERT INTO head_department (user_id, department_id, created_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)");
                $insert_head_stmt->bind_param("ii", $user_id, $department_id);
                $insert_head_stmt->execute();
                $insert_head_stmt->close();
            } else {
                $update_stmt->close();
            }
            
            $conn->commit();
            $success_message = 'Department head has been successfully assigned!';
            
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = 'Failed to assign department head: ' . $e->getMessage();
        }
    }
}

// Handle removal of department head
if (isset($_GET['remove_head']) && isset($_GET['department_id'])) {
    $dept_id = intval($_GET['department_id']);
    
    try {
        // Remove department head by setting head_user_id to NULL
        $update_stmt = $conn->prepare("UPDATE department SET head_user_id = NULL WHERE department_id = ?");
        $update_stmt->bind_param("i", $dept_id);
        
        if ($update_stmt->execute()) {
            $success_message = 'Department head has been successfully removed!';
        } else {
            // Try alternative: delete from head_department table
            $update_stmt->close();
            $delete_stmt = $conn->prepare("DELETE FROM head_department WHERE department_id = ?");
            $delete_stmt->bind_param("i", $dept_id);
            $delete_stmt->execute();
            $delete_stmt->close();
            $success_message = 'Department head has been successfully removed!';
        }
        $update_stmt->close();
    } catch (Exception $e) {
        $error_message = 'Failed to remove department head: ' . $e->getMessage();
    }
}

// Fetch all departments list for dropdown
$all_departments = [];
$dept_list_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
if ($dept_list_stmt) {
    $dept_list_stmt->execute();
    $dept_list_result = $dept_list_stmt->get_result();
    while ($row = $dept_list_result->fetch_assoc()) {
        $all_departments[] = $row;
    }
    $dept_list_stmt->close();
}

// Fetch all users for dropdown (excluding students)
$all_users = [];
$user_list_stmt = $conn->prepare("
    SELECT u.user_id, u.username, u.email 
    FROM users u
    LEFT JOIN students s ON u.user_id = s.user_id
    WHERE s.user_id IS NULL
    ORDER BY u.username
");
if ($user_list_stmt) {
    $user_list_stmt->execute();
    $user_list_result = $user_list_stmt->get_result();
    while ($row = $user_list_result->fetch_assoc()) {
        $all_users[] = $row;
    }
    $user_list_stmt->close();
}

// Fetch all departments with their assigned heads
$departments = [];
$dept_stmt = $conn->prepare("
    SELECT 
        d.department_id,
        d.department_name,
        d.head_user_id,
        u.user_id,
        u.username,
        u.email
    FROM department d
    LEFT JOIN users u ON d.head_user_id = u.user_id
    ORDER BY d.department_name
");
if ($dept_stmt) {
    $dept_stmt->execute();
    $dept_result = $dept_stmt->get_result();
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
    }
    $dept_stmt->close();
}

// Statistics
$stats = [
    'total_departments' => count($departments),
    'with_heads' => 0,
    'without_heads' => 0
];

foreach ($departments as $dept) {
    if (!empty($dept['head_user_id'])) {
        $stats['with_heads']++;
    } else {
        $stats['without_heads']++;
    }
}

include 'header.php';
include 'navbar.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Department Heads | Admin Panel</title>
    
    <!-- Preconnect for Performance -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    
    <!-- DataTables CSS -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    
    <!-- Custom Styles -->
    <style>
        :root {
            --primary-color: #2563eb;
            --success-color: #10b981;
            --danger-color: #ef4444;
            --warning-color: #f59e0b;
            --info-color: #06b6d4;
            --dark-color: #1e293b;
            --light-bg: #f8fafc;
            --border-color: #e2e8f0;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: linear-gradient(135deg, #f1f5f9 0%, #e2e8f0 100%);
            min-height: 100vh;
            padding: 20px;
        }

        .dashboard-container {
            max-width: 1600px;
            margin: 0 auto;
            background: white;
            border-radius: 20px;
            box-shadow: var(--shadow-lg);
            overflow: hidden;
        }

        .dashboard-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, #1e40af 100%);
            color: white;
            padding: 40px 50px;
            position: relative;
            overflow: hidden;
        }

        .dashboard-header::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(255,255,255,0.15) 0%, transparent 70%);
            animation: pulse 20s infinite;
        }

        @keyframes pulse {
            0%, 100% { transform: scale(1) rotate(0deg); opacity: 1; }
            50% { transform: scale(1.1) rotate(180deg); opacity: 0.8; }
        }

        .dashboard-header h1 {
            font-size: 1.75rem;
            font-weight: 800;
            margin-bottom: 10px;
            position: relative;
            z-index: 1;
            text-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }

        .dashboard-header .subtitle {
            font-size: 0.95rem;
            opacity: 0.95;
            position: relative;
            z-index: 1;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            padding: 30px 50px;
            background: var(--light-bg);
            border-bottom: 2px solid var(--border-color);
        }

        .stat-card {
            background: white;
            padding: 25px;
            border-radius: 12px;
            box-shadow: var(--shadow-sm);
            transition: all 0.3s ease;
            border-left: 4px solid var(--primary-color);
        }

        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-md);
        }

        .stat-card.total { border-left-color: var(--primary-color); }
        .stat-card.with-heads { border-left-color: var(--success-color); }
        .stat-card.without-heads { border-left-color: var(--warning-color); }

        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--dark-color);
            margin-bottom: 4px;
        }

        .stat-label {
            font-size: 0.875rem;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .action-bar {
            padding: 25px 50px;
            background: white;
            border-bottom: 2px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .btn-modern {
            padding: 12px 24px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            box-shadow: var(--shadow-sm);
        }

        .btn-modern:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }

        .btn-primary-modern {
            background: linear-gradient(135deg, var(--primary-color), #1e40af);
            color: white;
        }

        .btn-primary-modern:hover {
            background: linear-gradient(135deg, #1e40af, var(--primary-color));
            color: white;
        }

        .btn-secondary-modern {
            background: linear-gradient(135deg, #64748b, #475569);
            color: white;
        }

        .btn-secondary-modern:hover {
            background: linear-gradient(135deg, #475569, #64748b);
            color: white;
        }

        .btn-danger-modern {
            background: linear-gradient(135deg, var(--danger-color), #dc2626);
            color: white;
        }

        .btn-danger-modern:hover {
            background: linear-gradient(135deg, #dc2626, var(--danger-color));
            color: white;
        }

        .btn-success-modern {
            background: linear-gradient(135deg, var(--success-color), #059669);
            color: white;
        }

        .btn-success-modern:hover {
            background: linear-gradient(135deg, #059669, var(--success-color));
            color: white;
        }

        .table-container {
            padding: 30px 50px;
        }

        .table-modern {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
        }

        .table-modern thead th {
            background: linear-gradient(135deg, var(--light-bg), #e2e8f0);
            color: var(--dark-color);
            font-weight: 700;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 1px;
            padding: 18px 15px;
            border-bottom: 3px solid var(--border-color);
        }

        .table-modern tbody td {
            padding: 16px 15px;
            vertical-align: middle;
            border-bottom: 1px solid var(--border-color);
        }

        .table-modern tbody tr:hover {
            background: linear-gradient(90deg, var(--light-bg), white);
            transform: scale(1.01);
            box-shadow: var(--shadow-sm);
        }

        .badge-modern {
            padding: 8px 14px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge-success {
            background: linear-gradient(135deg, var(--success-color), #059669);
            color: white;
        }

        .badge-warning {
            background: linear-gradient(135deg, var(--warning-color), #d97706);
            color: white;
        }

        .btn-sm-modern {
            padding: 8px 14px;
            font-size: 0.8rem;
            border-radius: 8px;
            font-weight: 600;
            border: none;
            transition: all 0.3s ease;
            margin: 2px;
            box-shadow: var(--shadow-sm);
        }

        .btn-sm-modern:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }

        .alert-modern {
            border-radius: 12px;
            border: none;
            padding: 18px 24px;
            margin: 20px 50px;
            box-shadow: var(--shadow-md);
        }

        .modal-modern .modal-content {
            border-radius: 15px;
            border: none;
            box-shadow: var(--shadow-lg);
        }

        .modal-modern .modal-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, #1e40af 100%);
            color: white;
            border-bottom: none;
            border-radius: 15px 15px 0 0;
            padding: 20px 30px;
        }

        .modal-modern .modal-header .btn-close {
            filter: brightness(0) invert(1);
        }

        .modal-modern .modal-title {
            font-weight: 700;
            font-size: 1.3rem;
        }

        .modal-modern .modal-body {
            padding: 30px;
        }

        .modal-modern .form-label {
            font-weight: 600;
            color: var(--dark-color);
            margin-bottom: 8px;
            font-size: 0.9rem;
        }

        .modal-modern .form-control,
        .modal-modern .form-select {
            border-radius: 8px;
            border: 2px solid var(--border-color);
            padding: 10px 14px;
            transition: all 0.3s ease;
        }

        .modal-modern .form-control:focus,
        .modal-modern .form-select:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1);
            outline: none;
        }

        .modal-modern .modal-footer {
            border-top: 2px solid var(--border-color);
            padding: 20px 30px;
        }

        @media (max-width: 768px) {
            .dashboard-header {
                padding: 25px 20px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
                padding: 20px;
            }

            .action-bar {
                padding: 20px;
                flex-direction: column;
                align-items: stretch;
            }

            .table-container {
                padding: 15px;
                overflow-x: auto;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <div class="dashboard-header">
            <h1><i class="fas fa-user-tie me-2"></i>Manage Department Heads</h1>
            <p class="subtitle">View and manage department head assignments across all departments</p>
        </div>

        <?php if ($success_message): ?>
            <div class="alert alert-success alert-modern alert-dismissible fade show" role="alert">
                <i class="fas fa-check-circle me-2"></i>
                <?php echo htmlspecialchars($success_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert alert-danger alert-modern alert-dismissible fade show" role="alert">
                <i class="fas fa-exclamation-circle me-2"></i>
                <?php echo htmlspecialchars($error_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-value"><?php echo number_format($stats['total_departments']); ?></div>
                <div class="stat-label"><i class="fas fa-building me-1"></i>Total Departments</div>
            </div>
            <div class="stat-card with-heads">
                <div class="stat-value"><?php echo number_format($stats['with_heads']); ?></div>
                <div class="stat-label"><i class="fas fa-user-check me-1"></i>With Heads</div>
            </div>
            <div class="stat-card without-heads">
                <div class="stat-value"><?php echo number_format($stats['without_heads']); ?></div>
                <div class="stat-label"><i class="fas fa-user-times me-1"></i>Without Heads</div>
            </div>
        </div>

        <div class="action-bar">
            <div>
                <button type="button" class="btn-modern btn-primary-modern" data-bs-toggle="modal" data-bs-target="#addHeadModal" data-dept-id="">
                    <i class="fas fa-user-plus"></i> Add New Department Head
                </button>
            </div>
            <div>
                <a href="admin_dashboard.php" class="btn-modern btn-secondary-modern">
                    <i class="fas fa-arrow-left"></i> Back to Dashboard
                </a>
            </div>
        </div>

        <div class="table-container">
            <table id="headsTable" class="table table-modern table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Department Name</th>
                        <th>Head Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>User ID</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($departments)): ?>
                        <?php 
                        $i = 0;
                        foreach ($departments as $dept): 
                            $i++;
                            $has_head = !empty($dept['head_user_id']);
                        ?>
                            <tr>
                                <td><strong><?php echo $i; ?></strong></td>
                                <td><strong><?php echo htmlspecialchars($dept['department_name']); ?></strong></td>
                                <td>
                                    <?php if ($has_head): ?>
                                        <i class="fas fa-user me-2 text-primary"></i>
                                        <strong><?php echo htmlspecialchars($dept['username'] ?? 'N/A'); ?></strong>
                                    <?php else: ?>
                                        <span class="text-muted"><i class="fas fa-minus-circle me-2"></i>Not Assigned</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($has_head): ?>
                                        <?php echo htmlspecialchars($dept['username'] ?? 'N/A'); ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($has_head): ?>
                                        <?php echo htmlspecialchars($dept['email'] ?? 'N/A'); ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($has_head): ?>
                                        <span class="badge bg-info">User ID: <?php echo htmlspecialchars($dept['user_id'] ?? 'N/A'); ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($has_head): ?>
                                        <span class="badge-modern badge-success">
                                            <i class="fas fa-check-circle me-1"></i>Assigned
                                        </span>
                                    <?php else: ?>
                                        <span class="badge-modern badge-warning">
                                            <i class="fas fa-exclamation-circle me-1"></i>Not Assigned
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="btn-group" role="group">
                                        <?php if ($has_head): ?>
                                            <button type="button" 
                                               class="btn btn-sm-modern btn-warning" 
                                               data-bs-toggle="modal" 
                                               data-bs-target="#addHeadModal"
                                               data-dept-id="<?php echo $dept['department_id']; ?>"
                                               title="Change Head">
                                                <i class="fas fa-edit"></i> Change
                                            </button>
                                            <a href="?remove_head=1&department_id=<?php echo $dept['department_id']; ?>" 
                                               class="btn btn-sm-modern btn-danger" 
                                               onclick="return confirm('Are you sure you want to remove the department head for <?php echo htmlspecialchars(addslashes($dept['department_name'])); ?>?');"
                                               title="Remove Head">
                                                <i class="fas fa-trash-alt"></i> Remove
                                            </a>
                                        <?php else: ?>
                                            <button type="button" 
                                               class="btn btn-sm-modern btn-success-modern" 
                                               data-bs-toggle="modal" 
                                               data-bs-target="#addHeadModal"
                                               data-dept-id="<?php echo $dept['department_id']; ?>"
                                               title="Assign Head">
                                                <i class="fas fa-user-plus"></i> Assign
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="text-center py-5">
                                <i class="fas fa-inbox fa-3x text-muted mb-3 d-block"></i>
                                <p class="text-muted">No departments found</p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Add/Change Department Head Modal -->
    <div class="modal fade modal-modern" id="addHeadModal" tabindex="-1" aria-labelledby="addHeadModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addHeadModalLabel">
                        <i class="fas fa-user-tie me-2"></i>Add/Change Department Head
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" id="addHeadForm">
                    <input type="hidden" name="assign_head" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="modal_department_id" class="form-label">
                                <i class="fas fa-building me-1"></i>Department
                            </label>
                            <select class="form-select" id="modal_department_id" name="department_id" required>
                                <option value="">Choose a department...</option>
                                <?php foreach ($all_departments as $dept): ?>
                                    <option value="<?php echo $dept['department_id']; ?>">
                                        <?php echo htmlspecialchars($dept['department_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-text text-muted">Select the department for which you want to assign a head</small>
                        </div>
                        <div class="mb-3">
                            <label for="modal_user_id" class="form-label">
                                <i class="fas fa-users me-1"></i>Select User
                            </label>
                            <select class="form-select" id="modal_user_id" name="user_id" required>
                                <option value="">Choose a user...</option>
                                <?php foreach ($all_users as $user): ?>
                                    <option value="<?php echo $user['user_id']; ?>">
                                        <?php echo htmlspecialchars($user['username'] . ' (' . $user['email'] . ')'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="form-text text-muted">Select a user to assign as department head</small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times me-1"></i>Cancel
                        </button>
                        <button type="submit" class="btn-modern btn-primary-modern">
                            <i class="fas fa-save me-1"></i>Assign Department Head
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" integrity="sha384-C6RzsynM9kWDrMNeT87bh95OGNyZPhcTNXj1NW7RuBCsyN/o0jlpcV8Qyq46cDfL" crossorigin="anonymous"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function() {
            // Initialize DataTable
            $('#headsTable').DataTable({
                responsive: true,
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                order: [[1, 'asc']],
                language: {
                    search: "",
                    searchPlaceholder: "Search departments or heads...",
                    lengthMenu: "Show _MENU_ entries",
                    info: "Showing _START_ to _END_ of _TOTAL_ departments",
                    infoEmpty: "No departments found",
                    infoFiltered: "(filtered from _MAX_ total departments)",
                    zeroRecords: "No matching departments found"
                },
                drawCallback: function(settings) {
                    // Add animations
                    $(this.api().table().body()).find('tr').each(function() {
                        $(this).css('opacity', '0');
                        setTimeout(() => $(this).css('opacity', '1'), 50);
                    });
                }
            });

            // Handle modal opening with pre-selected department
            $('#addHeadModal').on('show.bs.modal', function (event) {
                var button = $(event.relatedTarget);
                var deptId = button.data('dept-id');
                var modal = $(this);
                
                // Reset form
                modal.find('form')[0].reset();
                
                // If department ID is provided, select it
                if (deptId) {
                    modal.find('#modal_department_id').val(deptId);
                }
            });

            // Form validation before submission
            $('#addHeadForm').on('submit', function(e) {
                const departmentId = $('#modal_department_id').val();
                const userId = $('#modal_user_id').val();

                if (!departmentId) {
                    e.preventDefault();
                    alert('Please select a department.');
                    $('#modal_department_id').focus();
                    return false;
                }

                if (!userId) {
                    e.preventDefault();
                    alert('Please select a user to assign as department head.');
                    $('#modal_user_id').focus();
                    return false;
                }
            });

            // Auto-hide alerts after 5 seconds
            setTimeout(function() {
                $('.alert').fadeOut('slow', function() {
                    $(this).remove();
                });
            }, 5000);
        });
    </script>

    <?php include 'footer.php'; ?>
</body>
</html>

<?php
// Close database connection
if (isset($conn)) {
    $conn->close();
}
?>

