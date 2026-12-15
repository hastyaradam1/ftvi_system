<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6 && $_SESSION['role_id'] != 4 )) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";

// Fetch course details
if (!isset($_GET['course_id'])) {
    header("Location: manage_courses.php");
    exit();
}

$course_id = intval($_GET['course_id']);
$stmt = $conn->prepare("
    SELECT c.*, d.department_name 
    FROM courses c 
    JOIN department d ON c.department_id = d.department_id 
    WHERE c.course_id = ?
");
$stmt->bind_param("i", $course_id);
$stmt->execute();
$course_result = $stmt->get_result();
$course = $course_result->fetch_assoc();
$stmt->close();

if (!$course) {
    header("Location: manage_courses.php");
    exit();
}

// Fetch departments
$departments = [];
$dept_result = $conn->query("SELECT department_id, department_name FROM department");
if ($dept_result && $dept_result->num_rows > 0) {
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $department_id = intval($_POST['department_id']);
    $course_name = trim($_POST['course_name']);
    $semester = intval($_POST['semester']);
    $ects = intval($_POST['ects']);
    $total_hours = intval($_POST['total_hours'] ?? 0);
    $course_code = trim($_POST['course_code']);
    $is_100_grade = isset($_POST['is_100_grade']) ? 1 : 0;
    $old_is_100_grade = isset($course['is_100_grade']) ? (int)$course['is_100_grade'] : 0;

    if ($department_id && !empty($course_name) && $semester > 0 && $ects > 0 && $total_hours > 0 && !empty($course_code)) {
        $update_stmt = $conn->prepare("
            UPDATE courses 
            SET department_id = ?, course_name = ?, semester = ?, ects = ?, total_hours = ?, course_code = ?, is_100_grade = ? 
            WHERE course_id = ?
        ");
        $update_stmt->bind_param("isiiisii", $department_id, $course_name, $semester, $ects, $total_hours, $course_code, $is_100_grade, $course_id);

        if ($update_stmt->execute()) {
            $success = "Course updated successfully.";
            
            // Sync categories if changed
            if ($is_100_grade !== $old_is_100_grade) {
                $conn->query("DELETE FROM grade_categories WHERE course_id = " . intval($course_id));
                if ($is_100_grade) {
                    $fixed_categories = [
                        ['category_name' => 'Final', 'percentage' => 100],
                    ];
                } else {
                    $fixed_categories = [
                        ['category_name' => 'Midterm', 'percentage' => 20],
                        ['category_name' => 'Daily Activities', 'percentage' => 30],
                        ['category_name' => 'Final', 'percentage' => 50],
                    ];
                }
                foreach ($fixed_categories as $category) {
                    $cat_stmt = $conn->prepare("INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) VALUES (?, ?, ?, 1)");
                    $cat_stmt->bind_param("isi", $course_id, $category['category_name'], $category['percentage']);
                    $cat_stmt->execute();
                    $cat_stmt->close();
                }
            }

            // Refresh the course data
            $course['department_id'] = $department_id;
            $course['course_name'] = $course_name;
            $course['semester'] = $semester;
            $course['ects'] = $ects;
            $course['total_hours'] = $total_hours;
            $course['course_code'] = $course_code;
            $course['is_100_grade'] = $is_100_grade;
        } else {
            $error = "Failed to update the course. Please try again.";
        }

        $update_stmt->close();
    } else {
        $error = "All fields are required.";
    }
}
include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Edit Course</h1>

        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php elseif ($error): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>

        <form method="POST" action="">
            <div class="mb-3">
                <label for="department_id" class="form-label">Department</label>
                <select name="department_id" id="department_id" class="form-select" required>
                    <option value="" disabled>Select Department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo $department['department_id']; ?>" <?php echo $department['department_id'] == $course['department_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($department['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label for="course_name" class="form-label">Course Name</label>
                <input type="text" class="form-control" id="course_name" name="course_name" value="<?php echo htmlspecialchars($course['course_name']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="semester" class="form-label">Semester</label>
                <input type="number" class="form-control" id="semester" name="semester" min="1" value="<?php echo htmlspecialchars($course['semester']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="ects" class="form-label">ECTS</label>
                <input type="number" class="form-control" id="ects" name="ects" min="1" value="<?php echo htmlspecialchars($course['ects']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="total_hours" class="form-label">Total Hours</label>
                <input type="number" class="form-control" id="total_hours" name="total_hours" min="1" value="<?php echo htmlspecialchars($course['total_hours'] ?? ''); ?>" required>
            </div>
            <div class="mb-3">
                <label for="course_code" class="form-label">Course Code</label>
                <input type="text" class="form-control" id="course_code" name="course_code" value="<?php echo htmlspecialchars($course['course_code']); ?>" required>
            </div>
            <div class="mb-3 form-check">
                <input type="checkbox" class="form-check-input" id="is_100_grade" name="is_100_grade" value="1" <?php echo (isset($course['is_100_grade']) && $course['is_100_grade']) ? 'checked' : ''; ?>>
                <label class="form-check-label" for="is_100_grade">This course is 100 grade</label>
            </div>
            <div class="d-flex justify-content-between">
                <a href="manage_courses.php" class="btn btn-secondary">Back to Manage Courses</a>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>

<?php include 'footer.php'; ?>
