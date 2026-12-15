<?php
// =====================================================
// logout.php - Logout handler for all users
// =====================================================

// Start session
session_start();

// Destroy all session data
$_SESSION = array();

// Destroy the session cookie
if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', time()-3600, '/');
}

// Destroy the session
session_destroy();

// Redirect to parent directory (login page)
header("Location: ../");
exit();
?>
