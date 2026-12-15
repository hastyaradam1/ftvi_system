<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in as a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Validate form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $teacher_id = $_SESSION['user_id'];
    $course_id = isset($_POST['course_id']) ? intval($_POST['course_id']) : 0;
    $date = isset($_POST['date']) ? $_POST['date'] : '';
    $time_from = isset($_POST['time_from']) ? $_POST['time_from'] : '';
    $time_to = isset($_POST['time_to']) ? $_POST['time_to'] : '';
    $attendance_data = isset($_POST['attendance']) ? $_POST['attendance'] : [];

    // Validate required fields
    if ($course_id == 0 || empty($date) || empty($time_from) || empty($time_to) || empty($attendance_data)) {
        header("Location: take_attendance.php?error=Invalid+course+or+date+selection.");
        exit();
    }

    // Get teacher_id from user_id
    $teacher_stmt = $conn->prepare("SELECT teacher_id FROM teachers WHERE user_id = ?");
    $teacher_stmt->bind_param("i", $teacher_id);
    $teacher_stmt->execute();
    $teacher_result = $teacher_stmt->get_result();
    $teacher_row = $teacher_result->fetch_assoc();
    $teacher_stmt->close();

    if (!$teacher_row) {
        header("Location: take_attendance.php?error=Teacher+not+found.");
        exit();
    }

    $teacher_id = $teacher_row['teacher_id'];

    // Insert attendance records
    $insert_stmt = $conn->prepare("
        INSERT INTO attendance (student_id, course_id, attendance_date, time_from, time_to, status, teacher_id) 
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($attendance_data as $student_id => $status) {
        $student_id = intval($student_id);
        $insert_stmt->bind_param("iissssi", $student_id, $course_id, $date, $time_from, $time_to, $status, $teacher_id);
        $insert_stmt->execute();
    }

    $insert_stmt->close();
    $conn->close();

    // Redirect with success message
    header("Location: take_attendance.php?success=Attendance+submitted+successfully.");
    exit();
} else {
    header("Location: take_attendance.php?error=Invalid+request.");
    exit();
}
