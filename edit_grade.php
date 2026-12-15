<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Validate GET parameters
if (!isset($_GET['course_id'], $_GET['student_id'])) {
    header("Location: manage_grades.php");
    exit();
}

$course_id = intval($_GET['course_id']);
$student_id = intval($_GET['student_id']);
$stage = isset($_GET['stage']) ? intval($_GET['stage']) : null;
$return_url = isset($_GET['return_url']) ? urldecode($_GET['return_url']) : null;

// Fetch student, course, and department details
$student_name = "";
$course_name = "";
$department_name = "";

$details_stmt = $conn->prepare("
    SELECT 
        s.full_name AS student_name, 
        c.course_name, 
        d.department_name 
    FROM students s 
    JOIN courses c ON c.department_id = s.department_id 
    JOIN department d ON d.department_id = c.department_id 
    WHERE s.student_id = ? AND c.course_id = ?
");
$details_stmt->bind_param("ii", $student_id, $course_id);
$details_stmt->execute();
$details_result = $details_stmt->get_result();
if ($details_result->num_rows > 0) {
    $details_row = $details_result->fetch_assoc();
    $student_name = $details_row['student_name'];
    $course_name = $details_row['course_name'];
    $department_name = $details_row['department_name'];
}
$details_stmt->close();

// Fetch course categories
$categories = [];
$category_stmt = $conn->prepare("
    SELECT category_id, category_name, percentage 
    FROM grade_categories 
    WHERE course_id = ?
");
$category_stmt->bind_param("i", $course_id);
$category_stmt->execute();
$category_result = $category_stmt->get_result();
while ($row = $category_result->fetch_assoc()) {
    $categories[] = $row;
}
$category_stmt->close();

// Remove 'Final' and related retry/final-exam categories from the edit form (case-insensitive)
$categories = array_values(array_filter($categories, function($c) {
    $name = strtolower(trim($c['category_name'] ?? ''));
    if ($name === '') return false;
    if (strpos($name, 'final') !== false) return false;
    if (preg_match('/\b2nd\b/i', $name)) return false;
    if (strpos($name, 'second') !== false) return false;
    if (strpos($name, 'resit') !== false) return false;
    if (preg_match('/re[-\s]?exam/', $name)) return false;
    if (strpos($name, 'makeup') !== false) return false;
    return true;
}));

// Fetch grades for the student in the course
$grades = [];
$grade_stmt = $conn->prepare("
    SELECT category_id, grade 
    FROM grades 
    WHERE student_id = ? AND course_id = ?
");
$grade_stmt->bind_param("ii", $student_id, $course_id);
$grade_stmt->execute();
$grade_result = $grade_stmt->get_result();
while ($row = $grade_result->fetch_assoc()) {
    $grades[$row['category_id']] = $row['grade'];
}
$grade_stmt->close();

include 'header.php';
include 'navbar.php'; 

?>

    <div class="container mt-5">
        <h1 class="text-center mb-4">Grades</h1>

        <!-- Display Student and Course Details -->
        <h3 class="text-center">
            <?php echo htmlspecialchars($student_name); ?> - 
            <?php echo htmlspecialchars($course_name); ?> 
            (<?php echo htmlspecialchars($department_name); ?>)
        </h3>

        <table class="table table-bordered">
            <thead>
                <tr>
                    <th>Category</th>
                    <th>Max Percentage</th>
                    <th>Grade</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($categories as $category): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($category['category_name']); ?></td>
                        <td><?php echo htmlspecialchars($category['percentage']); ?>%</td>
                        <td><?php echo htmlspecialchars($grades[$category['category_id']] ?? 0); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div class="d-flex justify-content-start">
            <?php
            // Build return URL with both course_id and stage
            if ($return_url) {
                $back_url = $return_url;
            } else {
                $back_url = "manage_grades.php?course_id=" . $course_id;
                if ($stage) {
                    $back_url .= "&stage=" . $stage;
                }
            }
            ?>
            <a href="<?php echo htmlspecialchars($back_url); ?>" class="btn btn-secondary">Return to Manage Grades</a>
        </div>
    </div>

<?php include 'footer.php'; ?>

