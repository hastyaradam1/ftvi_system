<?php
// Error reporting settings
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start session
session_start();

// Check if the user is logged in and has the appropriate role (Admin or Grades Admin)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Validate POST data
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['user_id']) || !isset($_POST['new_password'])) {
        header("Location: manage_users.php?message=Invalid request.&type=error");
        exit();
    }

    $user_id = intval($_POST['user_id']);
    $new_password = trim($_POST['new_password']);

    // Prevent privilege escalation: check target user's role
    $target_stmt = $conn->prepare("SELECT role_id FROM users WHERE user_id = ?");
    $target_stmt->bind_param("i", $user_id);
    $target_stmt->execute();
    $target_stmt->bind_result($target_role_id);
    if (!$target_stmt->fetch()) {
        $target_stmt->close();
        header("Location: manage_users.php?message=User not found.&type=error");
        exit();
    }
    $target_stmt->close();

    // Only Super Admin (role_id 1) can modify an Admin account (role_id 1)
    if ((int)$_SESSION['role_id'] !== 1 && (int)$target_role_id === 1) {
        header("Location: manage_users.php?message=Permission denied. You cannot modify administrator accounts.&type=error");
        exit();
    }

    // Validate password length
    if (strlen($new_password) < 6) {
        header("Location: manage_users.php?message=Password must be at least 6 characters long.&type=error");
        exit();
    }

    // Hash the new password
    $hashed_password = password_hash($new_password, PASSWORD_BCRYPT);

    // Update the password in the database
    $update_stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
    $update_stmt->bind_param("si", $hashed_password, $user_id);

    if ($update_stmt->execute()) {
        header("Location: manage_users.php?message=Password updated successfully.&type=success");
    } else {
        header("Location: manage_users.php?message=Failed to update the password.&type=error");
    }
    $update_stmt->close();
    exit();
} else {
    header("Location: manage_users.php?message=Invalid request method.&type=error");
    exit();
}
?>
