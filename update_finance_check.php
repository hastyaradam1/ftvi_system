<?php
// Start session
session_start();

// Check if user is admin or finance
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 5])) {
    echo "unauthorized";
    exit();
}

// Include database connection
include 'db_connection.php';

// Validate POST data
if (isset($_POST['student_id']) && isset($_POST['finance_check'])) {
    $student_id = intval($_POST['student_id']);
    $finance_check = intval($_POST['finance_check']);

    // Update finance_check in the database
    $stmt = $conn->prepare("UPDATE students SET finance_check = ? WHERE student_id = ?");
    $stmt->bind_param("ii", $finance_check, $student_id);
    if ($stmt->execute()) {
        echo "success";
    } else {
        echo "error";
    }
    $stmt->close();
}
?>
