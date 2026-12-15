<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the appropriate role (Supervisor)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$courses = [];
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : null;

// Fetch courses from the database
$stmt = $conn->prepare("
    SELECT 
        c.course_id, 
        c.course_name, 
        c.year, 
        c.semester, 
        d.department_name 
    FROM courses c
    JOIN department d ON c.department_id = d.department_id
    ORDER BY d.department_name, c.year, c.semester, c.course_name
");
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $courses[] = $row;
}
$stmt->close();

// Fetch grades if a course is selected
$grades = [];
if ($selected_course_id) {
    $grade_stmt = $conn->prepare("
        SELECT 
            g.grade_id, 
            s.student_id, 
            s.full_name AS student_name, 
            gc.category_name, 
            g.grade, 
            g.is_confirmed
        FROM grades g
        JOIN students s ON g.student_id = s.student_id
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.course_id = ?
        ORDER BY s.student_id, gc.category_name
    ");
    $grade_stmt->bind_param("i", $selected_course_id);
    $grade_stmt->execute();
    $grade_result = $grade_stmt->get_result();
    while ($row = $grade_result->fetch_assoc()) {
        $grades[] = $row;
    }
    $grade_stmt->close();
}

// Handle Confirm/Reject actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $grade_id = intval($_POST['grade_id']);
    $action = $_POST['action']; // confirm or reject

    $is_confirmed = ($action === 'confirm') ? 1 : 0;

    $update_stmt = $conn->prepare("UPDATE grades SET is_confirmed = ? WHERE grade_id = ?");
    $update_stmt->bind_param("ii", $is_confirmed, $grade_id);
    $update_stmt->execute();
    $update_stmt->close();

    // Refresh the page after the action
    header("Location: review_grades.php?course_id=$selected_course_id");
    exit();
}
include 'header.php';
include 'navbar.php';
?>

    <div class="container mt-5">
        <h1 class="text-center mb-4">Review Grades</h1>

        <!-- Course Selection -->
        <form method="GET" action="review_grades.php">
            <div class="mb-3">
                <label for="course_id" class="form-label">Select a Course</label>
                <select id="course_id" name="course_id" class="form-select searchable-select" required>
                    <option value="" disabled selected>Select a course</option>
                    <?php foreach ($courses as $course): ?>
                        <option value="<?php echo $course['course_id']; ?>" <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['department_name'] . " - " . $course['course_name'] . " (Year: " . $course['year'] . ", Semester: " . $course['semester'] . ")"); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">View Grades</button>
        </form>

        <!-- Display Grades -->
        <?php if ($selected_course_id && !empty($grades)): ?>
            <h2 class="mt-4">Grades for Selected Course</h2>
            <table class="table table-bordered table-striped mt-3">
                <thead>
                    <tr>
                        <th rowspan="2">Student Name</th>
                        <th colspan="3" class="text-center">Category Details</th>
                        <th rowspan="2">Action</th>
                    </tr>
                    <tr>
                        <th>Category</th>
                        <th>Grade</th>
                        <th>Decision</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $current_student_id = null;
                    $rowspan = 0;

                    foreach ($grades as $index => $grade):
                        $is_new_student = $current_student_id !== $grade['student_id'];
                        if ($is_new_student) {
                            $rowspan = count(array_filter($grades, fn($g) => $g['student_id'] === $grade['student_id']));
                            $current_student_id = $grade['student_id'];
                        }
                    ?>
                        <tr>
                            <?php if ($is_new_student): ?>
                                <td rowspan="<?php echo $rowspan; ?>"><?php echo htmlspecialchars($grade['student_name']); ?></td>
                            <?php endif; ?>
                            <td><?php echo htmlspecialchars($grade['category_name']); ?></td>
                            <td><?php echo htmlspecialchars($grade['grade']); ?></td>
                            <td>
                                <?php
                                if ($grade['is_confirmed'] === null) {
                                    echo "Not Reviewed";
                                } elseif ($grade['is_confirmed'] == 1) {
                                    echo "Confirmed";
                                } else {
                                    echo "Rejected";
                                }
                                ?>
                            </td>
                            <td>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="grade_id" value="<?php echo $grade['grade_id']; ?>">
                                    <button type="submit" name="action" value="confirm" class="btn btn-success btn-sm">Confirm</button>
                                </form>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="grade_id" value="<?php echo $grade['grade_id']; ?>">
                                    <button type="submit" name="action" value="reject" class="btn btn-danger btn-sm">Reject</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php elseif ($selected_course_id): ?>
            <p class="text-center mt-4">No grades found for this course.</p>
        <?php endif; ?>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <!-- Select2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

    <script>
        $(document).ready(function() {
            // Initialize Select2
            $('.searchable-select').select2({
                placeholder: "Select a course",
                allowClear: true
            });
        });
    </script>
<?php include 'footer.php'; ?>
