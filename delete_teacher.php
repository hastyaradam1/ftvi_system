<?php
// Error reporting settings
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || (!in_array($_SESSION['role_id'], [1, 4, 6]))) {
    header("Location: index.php");
    exit();
}

// Validate CSRF token
$token = $_POST['token'] ?? $_GET['token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    die("Security check failed: Invalid or missing CSRF token.");
}

// Include database connection
include 'db_connection.php';

// Check if teacher_id is provided
if (!isset($_GET['teacher_id'])) {
    header("Location: manage_teachers.php");
    exit();
}

$teacher_id = intval($_GET['teacher_id']);

// Begin transaction
$conn->begin_transaction();

try {
    // Get the user_id associated with the teacher
    $stmt = $conn->prepare("SELECT user_id FROM teachers WHERE teacher_id = ?");
    $stmt->bind_param("i", $teacher_id);
    $stmt->execute();
    $stmt->bind_result($user_id);
    $stmt->fetch();
    $stmt->close();

    if (!$user_id) {
        throw new Exception("Teacher not found.");
    }

    // Delete attendance records for this teacher
    $att_stmt = $conn->prepare("DELETE FROM attendance WHERE teacher_id = ?");
    $att_stmt->bind_param("i", $teacher_id);
    $att_stmt->execute();
    $att_stmt->close();

    // Delete attendance sessions for this teacher
    $att_sess_stmt = $conn->prepare("DELETE FROM attendance_sessions WHERE teacher_id = ?");
    $att_sess_stmt->bind_param("i", $teacher_id);
    $att_sess_stmt->execute();
    $att_sess_stmt->close();

    // Delete teacher's documents
    $doc_stmt = $conn->prepare("DELETE FROM teachers_documents WHERE teacher_id = ?");
    $doc_stmt->bind_param("i", $teacher_id);
    $doc_stmt->execute();
    $doc_stmt->close();

    // Delete teacher from the teachers table
    $teacher_stmt = $conn->prepare("DELETE FROM teachers WHERE teacher_id = ?");
    $teacher_stmt->bind_param("i", $teacher_id);
    $teacher_stmt->execute();
    $teacher_stmt->close();

    // Delete the user from the users table
    $user_stmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
    $user_stmt->bind_param("i", $user_id);
    $user_stmt->execute();
    $user_stmt->close();

    // Commit transaction
    $conn->commit();

    // Redirect to manage_teachers.php with success message
    header("Location: manage_teachers.php?success=Teacher deleted successfully.");
    exit();
} catch (Exception $e) {
    // Rollback transaction in case of error
    $conn->rollback();

    // Redirect to manage_teachers.php with error message
    header("Location: manage_teachers.php?error=" . urlencode("Failed to delete teacher: " . $e->getMessage()));
    exit();
}
?>
