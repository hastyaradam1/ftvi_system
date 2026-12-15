<?php
// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Determine dashboard link and name based on role
$role_id = $_SESSION['role_id'];
$dashboard_name = "";
$dashboard_link = "";

switch ($role_id) {
    case 1: // Main Admin
        $dashboard_name = "Admin Dashboard";
        $dashboard_link = "admin_dashboard.php";
        break;
    case 3: // Teacher
        $dashboard_name = "Teacher Dashboard";
        $dashboard_link = "teacher_dashboard.php";
        break;
    case 4: // Supervisor
        $dashboard_name = "Supervisor Dashboard";
        $dashboard_link = "supervisor_dashboard.php";
        break;
    case 2: // Student
        $dashboard_name = "Student Dashboard";
        $dashboard_link = "student_dashboard.php";
        break;
    default: // Default case
        $dashboard_name = "Dashboard";
        $dashboard_link = "dashboard.php";
        break;
}

// Initialize variables
$success = "";
$error = "";

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_password = trim($_POST['current_password']);
    $new_password = trim($_POST['new_password']);
    $confirm_password = trim($_POST['confirm_password']);

    if (!empty($current_password) && !empty($new_password) && !empty($confirm_password)) {
        if ($new_password === $confirm_password) {
            $user_id = $_SESSION['user_id'];

            // Fetch current password hash from the database
            $stmt = $conn->prepare("SELECT password_hash FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->bind_result($password_hash);
            $stmt->fetch();
            $stmt->close();

            // Verify current password
            if (password_verify($current_password, $password_hash)) {
                // Hash the new password
                $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);

                // Update password in the database
                $update_stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
                $update_stmt->bind_param("si", $new_password_hash, $user_id);
                if ($update_stmt->execute()) {
                    $success = "Password updated successfully.";
                } else {
                    $error = "Failed to update password. Please try again later.";
                }
                $update_stmt->close();
            } else {
                $error = "Current password is incorrect.";
            }
        } else {
            $error = "New password and confirmation do not match.";
        }
    } else {
        $error = "All fields are required.";
    }
}

include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Change Password</h2>
        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <?php echo $success; ?>
            </div>
        <?php elseif ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>
        <form method="POST" action="">
            <div class="mb-3">
                <label for="current_password" class="form-label">Current Password</label>
                <input type="password" class="form-control" id="current_password" name="current_password" required>
            </div>
            <div class="mb-3">
                <label for="new_password" class="form-label">New Password</label>
                <input type="password" class="form-control" id="new_password" name="new_password" required>
            </div>
            <div class="mb-3">
                <label for="confirm_password" class="form-label">Confirm New Password</label>
                <input type="password" class="form-control" id="confirm_password" name="confirm_password" required>
            </div>
            <button type="submit" class="btn btn-primary">Change Password</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
