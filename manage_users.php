<?php
/**
 * Advanced User Management Dashboard
 * Optimized for Performance & Security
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

// Start session with secure settings
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 3600,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

// Check authentication and authorization
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';

// Get logged-in user ID
$logged_in_user_id = (int)$_SESSION['user_id'];

// Generate CSRF token
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$success_message = '';
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_login_lock'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $target_user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
    $new_lock_state = isset($_POST['new_lock_state']) ? (int)$_POST['new_lock_state'] : 0;

    if (!hash_equals($_SESSION['csrf_token'], $csrf_token)) {
        $error_message = 'Invalid request token. Please try again.';
    } elseif ($target_user_id <= 0) {
        $error_message = 'Invalid user selected.';
    } elseif ($target_user_id === $logged_in_user_id) {
        $error_message = 'You cannot lock or unlock your own account.';
    } else {
        $check_query = ($logged_in_user_id == 898)
            ? "SELECT user_id FROM users WHERE user_id = ?"
            : "SELECT user_id FROM users WHERE user_id = ? AND user_id != 898";

        $check_stmt = $conn->prepare($check_query);
        if ($check_stmt) {
            $check_stmt->bind_param("i", $target_user_id);
            $check_stmt->execute();
            $check_stmt->store_result();

            if ($check_stmt->num_rows === 0) {
                $error_message = 'User not found or cannot be updated.';
            } else {
                $check_stmt->close();
                $check_stmt = null;

                $update_stmt = $conn->prepare("UPDATE users SET is_login_locked = ? WHERE user_id = ?");
                if ($update_stmt) {
                    $update_stmt->bind_param("ii", $new_lock_state, $target_user_id);
                    if ($update_stmt->execute()) {
                        $success_message = $new_lock_state === 1
                            ? 'User login has been locked successfully.'
                            : 'User login has been unlocked successfully.';
                    } else {
                        $error_message = 'Failed to update login lock state.';
                    }
                    $update_stmt->close();
                } else {
                    $error_message = 'Failed to prepare lock update.';
                }
            }

            if ($check_stmt instanceof mysqli_stmt) {
                $check_stmt->close();
            }
        } else {
            $error_message = 'Failed to validate selected user.';
        }
    }
}

// Optimized: Fetch roles once and cache
$roles = [];
$roles_stmt = $conn->prepare("SELECT role_id, role_name FROM roles");
if ($roles_stmt) {
    $roles_stmt->execute();
    $roles_result = $roles_stmt->get_result();
    while ($row = $roles_result->fetch_assoc()) {
        $roles[$row['role_id']] = $row['role_name'];
    }
    $roles_stmt->close();
}

// Optimized: Use prepared statement for user query
$user_query = ($logged_in_user_id == 898) 
    ? "SELECT user_id, username, email, role_id, created_at, is_login_locked,
       (SELECT COUNT(*) FROM users) as total_users
       FROM users"
    : "SELECT user_id, username, email, role_id, created_at, is_login_locked,
       (SELECT COUNT(*) FROM users WHERE user_id != 898) as total_users
       FROM users WHERE user_id != 898";

$users_stmt = $conn->prepare($user_query);
if ($users_stmt) {
    $users_stmt->execute();
    $users_result = $users_stmt->get_result();
    $users = $users_result->fetch_all(MYSQLI_ASSOC);
    $users_stmt->close();
} else {
    $users = [];
}

// Get statistics for dashboard
$stats = [];
$stats_queries = [
    'total' => "SELECT COUNT(*) as count FROM users" . ($logged_in_user_id != 898 ? " WHERE user_id != 898" : ""),
    'admins' => "SELECT COUNT(*) as count FROM users WHERE role_id = 1" . ($logged_in_user_id != 898 ? " AND user_id != 898" : ""),
    'active_today' => "SELECT COUNT(DISTINCT user_id) as count FROM users WHERE DATE(created_at) = CURDATE()" . ($logged_in_user_id != 898 ? " AND user_id != 898" : "")
];

foreach ($stats_queries as $key => $query) {
    $stmt = $conn->prepare($query);
    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stats[$key] = $result['count'] ?? 0;
        $stmt->close();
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
    <meta name="csrf-token" content="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
    <title>User Management Dashboard | Advanced Admin Panel</title>
    
    <!-- Preconnect for Performance -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdn.datatables.net" crossorigin>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    
    <!-- DataTables CSS -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
    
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
            background: #f1f5f9;
            min-height: 100vh;
            padding: 20px;
        }

        .dashboard-container {
            max-width: 1600px;
            margin: 0 auto;
            background: white;
            border-radius: 16px;
            box-shadow: var(--shadow-lg);
            overflow: hidden;
        }

        .dashboard-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, #1e40af 100%);
            color: white;
            padding: 30px 40px;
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
            background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
            animation: pulse 15s infinite;
        }

        @keyframes pulse {
            0%, 100% { transform: scale(1); opacity: 1; }
            50% { transform: scale(1.1); opacity: 0.8; }
        }

        .dashboard-header h1 {
            font-size: 2rem;
            font-weight: 700;
            margin-bottom: 8px;
            position: relative;
            z-index: 1;
        }

        .dashboard-header .subtitle {
            font-size: 0.95rem;
            opacity: 0.9;
            position: relative;
            z-index: 1;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            padding: 30px 40px;
            background: var(--light-bg);
            border-bottom: 1px solid var(--border-color);
        }

        .stat-card {
            background: white;
            padding: 20px;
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
        .stat-card.admins { border-left-color: var(--success-color); }
        .stat-card.active { border-left-color: var(--warning-color); }

        .stat-value {
            font-size: 2rem;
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
            padding: 20px 40px;
            background: white;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .btn-group-modern {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn-modern {
            padding: 10px 20px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.875rem;
            transition: all 0.3s ease;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
        }

        .btn-modern:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }

        .btn-primary-modern {
            background: var(--primary-color);
            color: white;
        }

        .btn-primary-modern:hover {
            background: #1d4ed8;
            color: white;
        }

        .btn-secondary-modern {
            background: #64748b;
            color: white;
        }

        .btn-secondary-modern:hover {
            background: #475569;
            color: white;
        }

        .btn-success-modern {
            background: var(--success-color);
            color: white;
        }

        .btn-success-modern:hover {
            background: #059669;
            color: white;
        }

        .table-container {
            padding: 30px 40px;
        }

        .table-modern {
            width: 100%;
        }

        .table-modern thead th {
            background: var(--light-bg);
            color: var(--dark-color);
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            padding: 15px;
            border-bottom: 2px solid var(--border-color);
        }

        .table-modern tbody td {
            padding: 15px;
            vertical-align: middle;
            border-bottom: 1px solid var(--border-color);
        }

        .table-modern tbody tr {
            transition: all 0.2s ease;
        }

        .table-modern tbody tr:hover {
            background: var(--light-bg);
            transform: scale(1.01);
        }

        .badge-modern {
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .btn-sm-modern {
            padding: 6px 12px;
            font-size: 0.75rem;
            border-radius: 6px;
            font-weight: 600;
            border: none;
            transition: all 0.2s ease;
        }

        .btn-sm-modern:hover {
            transform: translateY(-1px);
            box-shadow: var(--shadow-sm);
        }

        .modal-modern .modal-content {
            border-radius: 12px;
            border: none;
            box-shadow: var(--shadow-lg);
        }

        .modal-modern .modal-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, #1e40af 100%);
            color: white;
            border-radius: 12px 12px 0 0;
            padding: 20px 25px;
        }

        .modal-modern .modal-body {
            padding: 25px;
        }

        .form-label-modern {
            font-weight: 600;
            color: var(--dark-color);
            margin-bottom: 8px;
            font-size: 0.875rem;
        }

        .form-control-modern {
            border-radius: 8px;
            border: 2px solid var(--border-color);
            padding: 10px 15px;
            transition: all 0.3s ease;
        }

        .form-control-modern:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
            outline: none;
        }

        .alert-modern {
            border-radius: 12px;
            border: none;
            padding: 15px 20px;
            margin: 20px 40px;
            box-shadow: var(--shadow-sm);
        }

        .loading-spinner {
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 3px solid rgba(255,255,255,.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s ease-in-out infinite;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        /* DataTables Customization */
        .dataTables_wrapper .dataTables_filter input {
            border-radius: 8px;
            border: 2px solid var(--border-color);
            padding: 8px 12px;
        }

        .dataTables_wrapper .dataTables_length {
            margin-right: 20px;
        }

        .dataTables_wrapper .dataTables_length select {
            border-radius: 8px;
            border: 2px solid var(--border-color);
            padding: 6px 35px 6px 12px;
            margin-right: 15px;
            min-width: 80px;
        }

        .dataTables_wrapper .dataTables_length label {
            margin-right: 10px;
        }

        .dataTables_wrapper .row {
            margin-bottom: 20px;
        }

        .dataTables_wrapper .dataTables_info {
            margin-right: 15px;
        }

        @media (max-width: 768px) {
            .dashboard-header {
                padding: 20px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
                padding: 20px;
            }

            .action-bar {
                padding: 15px 20px;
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
    <?php if (isset($_GET['message']) && isset($_GET['type'])): ?>
        <div class="alert alert-<?php echo htmlspecialchars($_GET['type']); ?> alert-modern alert-dismissible fade show" role="alert">
            <i class="fas fa-<?php echo $_GET['type'] === 'success' ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
            <?php echo htmlspecialchars($_GET['message']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="dashboard-container">
        <div class="dashboard-header">
            <h1><i class="fas fa-users-cog me-2"></i>User Management Dashboard</h1>
            <p class="subtitle">Advanced control panel for user administration and management</p>
        </div>

        <div class="stats-grid">
            <div class="stat-card total">
                <div class="stat-value"><?php echo number_format($stats['total'] ?? 0); ?></div>
                <div class="stat-label"><i class="fas fa-users me-1"></i>Total Users</div>
            </div>
            <div class="stat-card admins">
                <div class="stat-value"><?php echo number_format($stats['admins'] ?? 0); ?></div>
                <div class="stat-label"><i class="fas fa-user-shield me-1"></i>Administrators</div>
            </div>
            <div class="stat-card active">
                <div class="stat-value"><?php echo number_format($stats['active_today'] ?? 0); ?></div>
                <div class="stat-label"><i class="fas fa-calendar-day me-1"></i>Added Today</div>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="px-4 pt-4">
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <?php echo htmlspecialchars($success_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_message)): ?>
            <div class="px-4 pt-4">
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <?php echo htmlspecialchars($error_message); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            </div>
        <?php endif; ?>

        <div class="action-bar">
            <div class="btn-group-modern">
                <a href="add_user.php" class="btn-modern btn-primary-modern">
                    <i class="fas fa-user-plus"></i> Add New User
                </a>
                <a href="manage_roles.php" class="btn-modern btn-secondary-modern">
                    <i class="fas fa-user-tag"></i> Manage Roles
                </a>
            </div>
        </div>

        <div class="table-container">
            <table id="usersTable" class="table table-modern table-hover">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Login Status</th>
                        <th>Created At</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($users)): ?>
                        <?php foreach ($users as $user): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($user['user_id']); ?></strong></td>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center me-2" style="width: 32px; height: 32px; font-size: 0.75rem;">
                                            <?php echo strtoupper(substr($user['username'], 0, 1)); ?>
                                        </div>
                                        <?php echo htmlspecialchars($user['username']); ?>
                                    </div>
                                </td>
                                <td><?php echo htmlspecialchars($user['email']); ?></td>
                                <td>
                                    <span class="badge badge-modern bg-<?php 
                                        echo $user['role_id'] == 1 ? 'danger' : ($user['role_id'] == 6 ? 'warning' : 'info'); 
                                    ?>">
                                        <?php echo htmlspecialchars($roles[$user['role_id']] ?? 'Unknown'); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php $isLocked = (int)($user['is_login_locked'] ?? 0) === 1; ?>
                                    <span class="badge badge-modern bg-<?php echo $isLocked ? 'danger' : 'success'; ?>">
                                        <?php echo $isLocked ? 'Locked' : 'Unlocked'; ?>
                                    </span>
                                </td>
                                <td><?php echo date('M d, Y', strtotime($user['created_at'])); ?></td>
                                <td>
                                    <div class="btn-group" role="group">
                                        <a href="edit_user.php?user_id=<?php echo $user['user_id']; ?>" 
                                           class="btn btn-sm-modern btn-warning" 
                                           title="Edit User">
                                            <i class="fas fa-edit"></i>
                                        </a>
                                        <button class="btn btn-sm-modern btn-primary change-password-btn" 
                                                data-user-id="<?php echo $user['user_id']; ?>" 
                                                data-username="<?php echo htmlspecialchars($user['username']); ?>"
                                                title="Change Password">
                                            <i class="fas fa-key"></i>
                                        </button>
                                        <form method="POST" action="" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                                            <input type="hidden" name="toggle_login_lock" value="1">
                                            <input type="hidden" name="user_id" value="<?php echo (int)$user['user_id']; ?>">
                                            <input type="hidden" name="new_lock_state" value="<?php echo $isLocked ? 0 : 1; ?>">
                                            <button type="submit"
                                                    class="btn btn-sm-modern btn-<?php echo $isLocked ? 'success' : 'secondary'; ?>"
                                                    title="<?php echo $isLocked ? 'Unlock Login' : 'Lock Login'; ?>">
                                                <i class="fas fa-<?php echo $isLocked ? 'lock-open' : 'lock'; ?>"></i>
                                            </button>
                                        </form>
                                        <a href="delete_user.php?user_id=<?php echo (int)$user['user_id']; ?>&token=<?php echo urlencode($_SESSION['csrf_token']); ?>" 
                                           class="btn btn-sm-modern btn-danger" 
                                           onclick="return confirmDelete('<?php echo htmlspecialchars(addslashes($user['username'])); ?>');"
                                           title="Delete User">
                                            <i class="fas fa-trash-alt"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" class="text-center py-5">
                                <i class="fas fa-inbox fa-3x text-muted mb-3 d-block"></i>
                                <p class="text-muted">No users found</p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Change Password Modal -->
    <div class="modal fade modal-modern" id="changePasswordModal" tabindex="-1" aria-labelledby="changePasswordModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form id="changePasswordForm" method="POST" action="change_password_handler.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
                    <div class="modal-header">
                        <h5 class="modal-title" id="changePasswordModalLabel">
                            <i class="fas fa-key me-2"></i>Change Password
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="newPassword" class="form-label-modern">
                                <i class="fas fa-lock me-1"></i>New Password
                            </label>
                            <input type="password" 
                                   class="form-control form-control-modern" 
                                   id="newPassword" 
                                   name="new_password" 
                                   required
                                   minlength="8"
                                   placeholder="Enter new password (min. 8 characters)">
                            <div class="form-text">Password must be at least 8 characters long.</div>
                        </div>
                        <div class="mb-3">
                            <label for="confirmPassword" class="form-label-modern">
                                <i class="fas fa-lock me-1"></i>Confirm Password
                            </label>
                            <input type="password" 
                                   class="form-control form-control-modern" 
                                   id="confirmPassword" 
                                   name="confirm_password" 
                                   required
                                   placeholder="Confirm new password">
                            <div id="passwordMatch" class="form-text"></div>
                        </div>
                        <input type="hidden" name="user_id" id="userIdInput">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save me-1"></i>Change Password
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
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

    <script>
        let dataTable;
        
        $(document).ready(function () {
            // Initialize DataTable with advanced features
            dataTable = $('#usersTable').DataTable({
                "paging": true,
                "pageLength": 25,
                "lengthMenu": [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                "searching": true,
                "ordering": true,
                "info": true,
                "autoWidth": false,
                "responsive": true,
                "order": [[0, "asc"]],
                "dom": '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>rt<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
                "language": {
                    "search": "",
                    "searchPlaceholder": "Search users...",
                    "lengthMenu": "Show _MENU_ entries",
                    "info": "Showing _START_ to _END_ of _TOTAL_ users",
                    "infoEmpty": "No users found",
                    "infoFiltered": "(filtered from _MAX_ total users)",
                    "zeroRecords": "No matching users found"
                },
                "drawCallback": function(settings) {
                    // Add animations
                    $(this.api().table().body()).find('tr').each(function() {
                        $(this).css('opacity', '0');
                        setTimeout(() => $(this).css('opacity', '1'), 50);
                    });
                }
            });

            // Add search input styling
            $('.dataTables_filter input').addClass('form-control form-control-modern');
            $('.dataTables_length select').addClass('form-select form-control-modern');

            // Event delegation for Change Password buttons
            $('#usersTable tbody').on('click', '.change-password-btn', function () {
                const userId = $(this).data('user-id');
                const username = $(this).data('username');
                $('#changePasswordModalLabel').html(`<i class="fas fa-key me-2"></i>Change Password for <strong>${username}</strong>`);
                $('#userIdInput').val(userId);
                $('#newPassword').val('');
                $('#confirmPassword').val('');
                $('#passwordMatch').text('').removeClass('text-success text-danger');
                $('#changePasswordModal').modal('show');
            });

            // Password confirmation validation
            $('#confirmPassword').on('input', function() {
                const newPassword = $('#newPassword').val();
                const confirmPassword = $(this).val();
                const matchDiv = $('#passwordMatch');
                
                if (confirmPassword === '') {
                    matchDiv.text('').removeClass('text-success text-danger');
                } else if (newPassword === confirmPassword) {
                    matchDiv.html('<i class="fas fa-check-circle me-1"></i>Passwords match').addClass('text-success').removeClass('text-danger');
                } else {
                    matchDiv.html('<i class="fas fa-times-circle me-1"></i>Passwords do not match').addClass('text-danger').removeClass('text-success');
                }
            });

            // Form submission with validation
            $('#changePasswordForm').on('submit', function(e) {
                const newPassword = $('#newPassword').val();
                const confirmPassword = $('#confirmPassword').val();
                
                if (newPassword.length < 8) {
                    e.preventDefault();
                    alert('Password must be at least 8 characters long.');
                    return false;
                }
                
                if (newPassword !== confirmPassword) {
                    e.preventDefault();
                    alert('Passwords do not match.');
                    return false;
                }

                // Show loading state
                const submitBtn = $(this).find('button[type="submit"]');
                const originalHtml = submitBtn.html();
                submitBtn.html('<span class="loading-spinner me-2"></span>Changing Password...').prop('disabled', true);
                
                // Reset after 5 seconds if still loading (fallback)
                setTimeout(() => {
                    submitBtn.html(originalHtml).prop('disabled', false);
                }, 5000);
            });
        });

        function confirmDelete(username) {
            return confirm(`Are you sure you want to delete user "${username}"?\n\nThis action cannot be undone.`);
        }

        // Keyboard shortcuts
        $(document).on('keydown', function(e) {
            // Ctrl/Cmd + K for search
            if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
                e.preventDefault();
                $('.dataTables_filter input').focus();
            }
        });

        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            $('.alert').fadeOut('slow', function() {
                $(this).remove();
            });
        }, 5000);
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
