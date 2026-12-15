<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Get parameters from URL
if (!isset($_GET['student_id'], $_GET['department_id'], $_GET['year'], $_GET['semester'])) {
    die("Invalid request.");
}

$student_id = intval($_GET['student_id']);
$department_id = intval($_GET['department_id']);
$year = intval($_GET['year']);
$semester = intval($_GET['semester']);

// Fetch student name
$student_stmt = $conn->prepare("SELECT full_name FROM students WHERE student_id = ?");
$student_stmt->bind_param("i", $student_id);
$student_stmt->execute();
$student_result = $student_stmt->get_result();
$student = $student_result->fetch_assoc();
$student_stmt->close();

if (!$student) {
    die("Student not found.");
}

// Fetch courses
$course_stmt = $conn->prepare("SELECT course_id, course_name, ects FROM courses WHERE department_id = ? AND semester = ?");
$course_stmt->bind_param("ii", $department_id, $semester);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
$courses = [];
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Convert score to grade
function convertToGrade($score) {
    if ($score >= 95) return "A+";
    if ($score >= 90) return "A";
    if ($score >= 85) return "B+";
    if ($score >= 80) return "B";
    if ($score >= 75) return "C+";
    if ($score >= 70) return "C";
    if ($score >= 65) return "D+";
    if ($score >= 60) return "D";
    if ($score >= 55) return "E+";
    if ($score >= 50) return "E";
    return "F";
}

// Set CSV headers
$filename = "Certificate_" . str_replace(" ", "_", $student['full_name']) . ".csv";
header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$output = fopen('php://output', 'w');
fputcsv($output, ['Student Name:', $student['full_name']]);
fputcsv($output, ['Course Name', 'Midterm', 'Daily Activities', 'Final', 'Total Score', 'ECTS', 'Weighted Score', 'Grade']);

$total_weighted_score = 0;
$total_ects = 0;

foreach ($courses as $course) {
    $midterm = $daily_activities = $final_grade = 0;

    // Fetch grades
    $stmt = $conn->prepare("SELECT category_name, grade FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE g.student_id = ? AND g.course_id = ?");
    $stmt->bind_param("ii", $student_id, $course['course_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        if ($row['category_name'] == 'Midterm') $midterm = $row['grade'];
        if ($row['category_name'] == 'Daily Activities') $daily_activities = $row['grade'];
        if ($row['category_name'] == 'Final') $final_grade = $row['grade'];
    }
    $stmt->close();

    $total_score = $midterm + $daily_activities + $final_grade;
    $weighted_score = $total_score * $course['ects'];
    $total_weighted_score += $weighted_score;
    $total_ects += $course['ects'];

    fputcsv($output, [
        $course['course_name'],
        $midterm,
        $daily_activities,
        $final_grade,
        $total_score,
        $course['ects'],
        $weighted_score,
        convertToGrade($total_score)
    ]);
}

// Calculate and write the average weighted score
$average_weighted_score = ($total_ects > 0) ? round($total_weighted_score / $total_ects, 2) : 'N/A';
fputcsv($output, ['Average Weighted Score', '', '', '', '', '', $average_weighted_score]);

fclose($output);
?>
