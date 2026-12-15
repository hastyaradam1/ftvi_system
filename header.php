<?php

// Fetch the admin's username and role-based dashboard title
$user_id = $_SESSION['user_id'];
$role_id = $_SESSION['role_id'];

$admin_name = "Admin"; // Default name
$dashboard_title = "Dashboard"; // Default title

$stmt = $conn->prepare("SELECT username, role_name, link FROM users u JOIN roles r ON u.role_id = r.role_id WHERE u.user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($admin_name, $dashboard_title, $dashboard_link);
$stmt->fetch();
$stmt->close();
