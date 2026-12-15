<?php
session_start();
include 'db_connection.php';

$department_id = $_GET['department_id'] ?? '';
$year = $_GET['year'] ?? '';
$semester = $_GET['semester'] ?? '';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !in_array((int)($_SESSION['role_id'] ?? 0), [1, 3], true)) {
    echo json_encode([]);
    exit;
}

$role_id = (int)$_SESSION['role_id'];
$user_id = (int)$_SESSION['user_id'];
$is_admin = ($role_id === 1);

if ($department_id && $year && $semester) {
    if (!$is_admin) {
        $head_stmt = $conn->prepare("
            SELECT department_id
            FROM department
            WHERE head_user_id = ? AND department_id = ?
        ");
        $head_stmt->bind_param("ii", $user_id, $department_id);
        $head_stmt->execute();
        $allowed = $head_stmt->get_result()->fetch_assoc();
        $head_stmt->close();

        if (!$allowed) {
            echo json_encode([]);
            exit;
        }
    }

    $stmt = $conn->prepare("
        SELECT course_id, course_name 
        FROM courses 
        WHERE department_id = ? AND year = ? AND semester = ?
        ORDER BY course_name
    ");
    $stmt->bind_param("iii", $department_id, $year, $semester);
    $stmt->execute();
    $result = $stmt->get_result();

    $courses = [];
    while ($row = $result->fetch_assoc()) {
        $courses[] = $row;
    }

    echo json_encode($courses);
} else {
    echo json_encode([]);
}
