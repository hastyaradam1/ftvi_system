<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Ensure the user is logged in and has permission
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [4, 6])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized access"]);
    exit();
}

// Include database connection
include 'db_connection.php';

// Check if request is valid
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST['student_id']) && isset($_POST['action'])) {
        // Individual Student Update
        $student_id = intval($_POST['student_id']);
        $show_certificate = ($_POST['action'] === 'show') ? 1 : 0;

        $stmt = $conn->prepare("UPDATE students SET show_certificate = ? WHERE student_id = ?");
        $stmt->bind_param("ii", $show_certificate, $student_id);
        if ($stmt->execute()) {
            echo json_encode(["status" => "success"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Failed to update"]);
        }
        $stmt->close();

    } elseif (isset($_POST['student_ids']) && isset($_POST['action'])) {
        // Batch Update (Show/Hide selected students)
        $show_certificate = ($_POST['action'] === 'show') ? 1 : 0;
        $student_ids = $_POST['student_ids'];

        if (!is_array($student_ids) || empty($student_ids)) {
            echo json_encode(["status" => "error", "message" => "No students selected"]);
            exit();
        }

        $student_ids = array_values(array_filter(array_map('intval', $student_ids), function ($id) {
            return $id > 0;
        }));

        if (empty($student_ids)) {
            echo json_encode(["status" => "error", "message" => "Invalid students selected"]);
            exit();
        }

        $placeholders = implode(',', array_fill(0, count($student_ids), '?'));
        $types = 'i' . str_repeat('i', count($student_ids));
        $params = array_merge([$show_certificate], $student_ids);

        $stmt = $conn->prepare("UPDATE students SET show_certificate = ? WHERE student_id IN ($placeholders)");
        if (!$stmt) {
            echo json_encode(["status" => "error", "message" => "Failed to prepare batch update"]);
            exit();
        }

        $bind_params = [$types];
        foreach ($params as $index => $value) {
            $bind_params[] = &$params[$index];
        }

        call_user_func_array([$stmt, 'bind_param'], $bind_params);
        if ($stmt->execute()) {
            echo json_encode(["status" => "success"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Failed to update selected students"]);
        }
        $stmt->close();
    } elseif (isset($_POST['department_id']) && isset($_POST['action'])) {
        // Legacy batch update fallback
        $department_id = intval($_POST['department_id']);
        $show_certificate = ($_POST['action'] === 'show') ? 1 : 0;

        $stmt = $conn->prepare("UPDATE students SET show_certificate = ? WHERE department_id = ?");
        $stmt->bind_param("ii", $show_certificate, $department_id);
        if ($stmt->execute()) {
            echo json_encode(["status" => "success"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Failed to update all"]);
        }
        $stmt->close();
    } else {
        echo json_encode(["status" => "error", "message" => "Invalid request"]);
    }
}
?>
