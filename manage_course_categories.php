<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";

// Fetch teacher's assigned courses with department names (excluding suspended ones)
$user_id = $_SESSION['user_id'];
$courses = [];
$course_stmt = $conn->prepare("
    SELECT c.course_id, c.course_name, d.department_name 
    FROM assign_teachers_courses a 
    JOIN courses c ON a.course_id = c.course_id 
    JOIN teachers t ON a.teacher_id = t.teacher_id 
    JOIN department d ON c.department_id = d.department_id 
    WHERE t.user_id = ? AND a.suspended = 0
");
$course_stmt->bind_param("i", $user_id);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Handle category addition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_category'])) {
    $course_id = intval($_POST['course_id']);
    $category_name = trim($_POST['category_name']);
    $percentage = floatval($_POST['percentage']);

    // Validate total percentage
    $total_percentage_stmt = $conn->prepare("
        SELECT SUM(percentage) as total_percentage 
        FROM grade_categories 
        WHERE course_id = ?
    ");
    $total_percentage_stmt->bind_param("i", $course_id);
    $total_percentage_stmt->execute();
    $total_percentage_result = $total_percentage_stmt->get_result();
    $total_percentage_row = $total_percentage_result->fetch_assoc();
    $total_percentage_stmt->close();

    $current_total = $total_percentage_row['total_percentage'] ?? 0;
    if ($current_total + $percentage > 100) {
        $error = "Total percentage exceeds 100%. Please adjust other categories.";
    } else {
        // Insert new category
        $insert_stmt = $conn->prepare("
            INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) 
            VALUES (?, ?, ?, 0)
        ");
        $insert_stmt->bind_param("isi", $course_id, $category_name, $percentage);
        if ($insert_stmt->execute()) {
            $success = "Category added successfully.";
        } else {
            $error = "Failed to add category.";
        }
        $insert_stmt->close();
    }
}

// Fetch categories for a selected course
$categories = [];
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['course_id'])) {
    $course_id = intval($_GET['course_id']);
    $category_stmt = $conn->prepare("
        SELECT category_id, category_name, percentage, is_fixed 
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
}
include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Manage Course Grading Categories</h1>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>

        <!-- Select Course -->
        <form method="GET" class="mb-4">
            <div class="mb-3">
                <label for="course_id" class="form-label">Select Course</label>
                <select class="form-select" id="course_id" name="course_id" required>
                    <option value="" disabled selected>Select a course</option>
                    <?php foreach ($courses as $course): ?>
                        <option value="<?php echo $course['course_id']; ?>" <?php echo (isset($_GET['course_id']) && $_GET['course_id'] == $course['course_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_name']); ?> (<?php echo htmlspecialchars($course['department_name']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">View Categories</button>
        </form>

        <!-- Add Category -->
        <?php if (!empty($_GET['course_id'])): ?>
            <form method="POST" class="mb-4">
                <input type="hidden" name="course_id" value="<?php echo htmlspecialchars($_GET['course_id']); ?>">
                <div class="mb-3">
                    <label for="category_name" class="form-label">Category Name</label>
                    <input type="text" class="form-control" id="category_name" name="category_name" required>
                </div>
                <div class="mb-3">
                    <label for="percentage" class="form-label">Percentage</label>
                    <input type="number" class="form-control" id="percentage" name="percentage" step="0.01" required>
                </div>
                <button type="submit" name="add_category" class="btn btn-success">Add Category</button>
            </form>
        <?php endif; ?>

        <!-- Display Categories -->
        <?php if (!empty($categories)): ?>
            <h3>Categories</h3>
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Category Name</th>
                        <th>Percentage</th>
                        <th>Fixed</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categories as $category): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($category['category_name']); ?></td>
                            <td><?php echo htmlspecialchars($category['percentage']); ?>%</td>
                            <td><?php echo $category['is_fixed'] ? 'Yes' : 'No'; ?></td>
                            <td>
                                <?php if (!$category['is_fixed']): ?>
                                    <a href="edit_category.php?category_id=<?php echo $category['category_id']; ?>" class="btn btn-warning btn-sm">Edit</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

<?php include 'footer.php'; ?>
