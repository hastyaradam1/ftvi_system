<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the appropriate role (Supervisor)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 4) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch all departments
$departments = [];
$department_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
$department_stmt->execute();
$department_result = $department_stmt->get_result();
while ($row = $department_result->fetch_assoc()) {
    $departments[] = $row;
}
$department_stmt->close();

// Initialize filters and results
$selected_department_id = null;
$selected_semester = null;
$selected_year = null;
$categories_by_course = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['department_id'], $_GET['semester'], $_GET['year'])) {
    $selected_department_id = intval($_GET['department_id']);
    $selected_semester = intval($_GET['semester']);
    $selected_year = intval($_GET['year']);

    // Fetch courses and categories based on the filters
    $stmt = $conn->prepare("
        SELECT c.course_id, c.course_name, gc.category_id, gc.category_name, gc.percentage, gc.is_fixed
        FROM grade_categories gc
        JOIN courses c ON gc.course_id = c.course_id
        WHERE c.department_id = ? AND c.semester = ? AND c.year = ?
        ORDER BY c.course_name, gc.category_name
    ");
    $stmt->bind_param("iii", $selected_department_id, $selected_semester, $selected_year);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $course_name = $row['course_name'];

        // Organize categories by course
        if (!isset($categories_by_course[$course_name])) {
            $categories_by_course[$course_name] = [];
        }
        $categories_by_course[$course_name][] = $row;
    }
    $stmt->close();
}
include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Review Categories</h1>

        <!-- Filters -->
        <form method="GET" class="mb-4">
            <div class="row g-3">
                <div class="col-md-4">
                    <label for="department_id" class="form-label">Select Department</label>
                    <select class="form-select" id="department_id" name="department_id" required>
                        <option value="" disabled selected>Select a department</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?php echo $department['department_id']; ?>"
                                <?php echo ($selected_department_id == $department['department_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($department['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="semester" class="form-label">Select Semester</label>
                    <select class="form-select" id="semester" name="semester" required>
                        <option value="" disabled selected>Select a semester</option>
                        <?php for ($i = 1; $i <= 8; $i++): ?>
                            <option value="<?php echo $i; ?>"
                                <?php echo ($selected_semester == $i) ? 'selected' : ''; ?>>
                                Semester <?php echo $i; ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="year" class="form-label">Select Year</label>
                    <select class="form-select" id="year" name="year" required>
                        <option value="" disabled selected>Select a year</option>
                        <?php for ($year = date('Y'); $year >= 2000; $year--): ?>
                            <option value="<?php echo $year; ?>"
                                <?php echo ($selected_year == $year) ? 'selected' : ''; ?>>
                                <?php echo $year; ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
            </div>
            <div class="mt-3">
                <button type="submit" class="btn btn-primary">View Categories</button>
            </div>
        </form>

        <!-- Display Categories -->
        <?php if (!empty($categories_by_course)): ?>
            <?php foreach ($categories_by_course as $course_name => $categories): ?>
                <div class="mb-4">
                    <h5 class="text-secondary"><?php echo htmlspecialchars($course_name); ?></h5>
                    <table class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th>Category ID</th>
                                <th>Category Name</th>
                                <th>Percentage</th>
                                <th>Fixed</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($categories as $category): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($category['category_id']); ?></td>
                                    <td><?php echo htmlspecialchars($category['category_name']); ?></td>
                                    <td><?php echo htmlspecialchars($category['percentage']); ?>%</td>
                                    <td><?php echo $category['is_fixed'] ? 'Yes' : 'No'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>
        <?php elseif ($_SERVER['REQUEST_METHOD'] === 'GET'): ?>
            <p class="text-center">No categories found for the selected filters.</p>
        <?php endif; ?>
    </div>

<?php include 'footer.php'; ?>
