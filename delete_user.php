<?php
// Start session
session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Validate CSRF token
$token = $_POST['token'] ?? $_GET['token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    header("Location: manage_users.php?error=Security check failed (Invalid or missing CSRF token).");
    exit();
}

// Get the user ID from the request
$user_id = isset($_POST['user_id']) ? (int)$_POST['user_id'] : (isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0);

if ($user_id <= 0) {
    header("Location: manage_users.php");
    exit();
}

// Prevent user from deleting their own account
if ($user_id === (int)$_SESSION['user_id']) {
    header("Location: manage_users.php?error=You cannot delete your own account.");
    exit();
}

// Delete the user from the database
$stmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);

if ($stmt->execute()) {
    // Redirect back to manage_users.php with a success message
    header("Location: manage_users.php?success=User deleted successfully.");
} else {
    // Redirect back to manage_users.php with an error message
    header("Location: manage_users.php?error=Failed to delete user. Please try again.");
}

$stmt->close();
?>
