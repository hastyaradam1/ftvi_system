<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$selected_department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : '';
$selected_year = isset($_GET['year']) ? intval($_GET['year']) : 2025;
$selected_semester = isset($_GET['semester']) ? intval($_GET['semester']) : '';
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : '';

$courses = [];
$students = [];
$grades = [];
$category_ids = [];

if ($selected_course_id) {
    // Fetch students
    $student_stmt = $conn->prepare("SELECT s.student_id, s.full_name FROM students s JOIN courses c ON c.department_id = s.department_id WHERE c.course_id = ?");
    $student_stmt->bind_param("i", $selected_course_id);
    $student_stmt->execute();
    $student_result = $student_stmt->get_result();
    while ($row = $student_result->fetch_assoc()) {
        $students[] = $row;
    }
    $student_stmt->close();

    // Fetch categories
    $category_stmt = $conn->prepare("SELECT category_id, category_name FROM grade_categories WHERE course_id = ?");
    $category_stmt->bind_param("i", $selected_course_id);
    $category_stmt->execute();
    $category_result = $category_stmt->get_result();
    while ($row = $category_result->fetch_assoc()) {
        $category_ids[strtolower(trim($row['category_name']))] = $row['category_id'];
    }
    $category_stmt->close();

    // Fetch grades
    $grade_stmt = $conn->prepare("SELECT g.student_id, g.category_id, g.grade, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ?");
    $grade_stmt->bind_param("i", $selected_course_id);
    $grade_stmt->execute();
    $grade_result = $grade_stmt->get_result();
    while ($row = $grade_result->fetch_assoc()) {
        $student_id = $row['student_id'];
        $category_name = strtolower(trim($row['category_name']));
        $grades[$student_id][$category_name] = $row['grade'];
    }
    $grade_stmt->close();
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['grades'])) {
    foreach ($_POST['grades'] as $student_id => $student_grades) {
        foreach ($student_grades as $category_name => $grade) {
            $category_name = strtolower(trim($category_name));
            $grade = is_numeric($grade) ? floatval($grade) : 0;
            if (!isset($category_ids[$category_name])) continue;
            $category_id = $category_ids[$category_name];

            $check_stmt = $conn->prepare("SELECT COUNT(*) FROM grades WHERE student_id = ? AND category_id = ?");
            $check_stmt->bind_param("ii", $student_id, $category_id);
            $check_stmt->execute();
            $check_stmt->bind_result($grade_exists);
            $check_stmt->fetch();
            $check_stmt->close();

            if ($grade_exists > 0) {
                $update_stmt = $conn->prepare("UPDATE grades SET grade = ? WHERE student_id = ? AND category_id = ?");
                $update_stmt->bind_param("dii", $grade, $student_id, $category_id);
                $update_stmt->execute();
                $update_stmt->close();
            } else {
                $insert_stmt = $conn->prepare("INSERT INTO grades (student_id, category_id, course_id, grade) VALUES (?, ?, ?, ?)");
                $insert_stmt->bind_param("iiid", $student_id, $category_id, $selected_course_id, $grade);
                $insert_stmt->execute();
                $insert_stmt->close();
            }
        }
    }
    header("Location: review_edit_Grades.php?department_id=$selected_department_id&year=$selected_year&semester=$selected_semester&course_id=$selected_course_id&success=1");
    exit();
}

include 'header.php';
include 'navbar.php';
?>

<div class="container mt-5">
    <h1 class="text-center mb-4">Review & Edit Grades (Admin)</h1>

    <?php if (isset($_GET['success']) && $_GET['success'] == 1): ?>
        <div class="alert alert-success">Grades updated successfully!</div>
    <?php endif; ?>

    <!-- Filter Form -->
    <form method="GET" class="mb-4" id="filterForm">
        <div class="row">
            <div class="col-md-3">
                <label for="department_id" class="form-label">Select Department</label>
                <select class="form-select" id="department_id" name="department_id" required>
                    <option value="" disabled selected>Select a department</option>
                    <?php
                    $dept_result = $conn->query("SELECT * FROM department ORDER BY department_name ASC");
                    while ($dept = $dept_result->fetch_assoc()):
                    ?>
                        <option value="<?php echo $dept['department_id']; ?>" <?php echo ($selected_department_id == $dept['department_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($dept['department_name']); ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>

            <div class="col-md-2">
                <label for="year" class="form-label">Year</label>
                <input type="number" class="form-control" name="year" id="year" value="<?php echo htmlspecialchars($selected_year); ?>" required>
            </div>

            <div class="col-md-2">
                <label for="semester" class="form-label">Semester</label>
                <select class="form-select" name="semester" id="semester" required>
                    <?php for ($i = 1; $i <= 4; $i++): ?>
                        <option value="<?php echo $i; ?>" <?php echo ($selected_semester == $i) ? 'selected' : ''; ?>><?php echo $i; ?></option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="col-md-3">
                <label for="course_id" class="form-label">Select Course</label>
                <select class="form-select" id="course_id" name="course_id" required <?php echo (!$selected_course_id ? 'disabled' : ''); ?>>
                    <option value="" disabled selected>Select a course</option>
                    <?php if (!empty($selected_course_id)): ?>
                        <?php
                        $stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
                        $stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_semester);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        while ($row = $result->fetch_assoc()):
                        ?>
                            <option value="<?php echo $row['course_id']; ?>" <?php echo ($selected_course_id == $row['course_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($row['course_name']); ?>
                            </option>
                        <?php endwhile; $stmt->close(); ?>
                    <?php endif; ?>
                </select>
            </div>

            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100">Generate</button>
            </div>
        </div>
    </form>

    <?php if ($selected_course_id): ?>
        <form method="POST">
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Student Name</th>
                        <th>Midterm (20%)</th>
                        <th>Daily Activities (30%)</th>
                        <th>Prefinal (50%)</th>
                        <th>Final (50%)</th>
                        <th>Total (100%)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($students as $student): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                            <td><input type="number" class="form-control" name="grades[<?php echo $student['student_id']; ?>][midterm]" value="<?php echo $grades[$student['student_id']]['midterm'] ?? ''; ?>" step="any"></td>
                            <td><input type="number" class="form-control" name="grades[<?php echo $student['student_id']; ?>][daily activities]" value="<?php echo $grades[$student['student_id']]['daily activities'] ?? ''; ?>" step="any"></td>
                            <td><b><?php echo ($grades[$student['student_id']]['midterm'] ?? 0) + ($grades[$student['student_id']]['daily activities'] ?? 0); ?></b></td>
                            <td><input type="number" class="form-control" name="grades[<?php echo $student['student_id']; ?>][final]" value="<?php echo $grades[$student['student_id']]['final'] ?? ''; ?>" step="any"></td>
                            <td><b><?php echo ($grades[$student['student_id']]['midterm'] ?? 0) + ($grades[$student['student_id']]['daily activities'] ?? 0) + ($grades[$student['student_id']]['final'] ?? 0); ?></b></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <button type="submit" class="btn btn-success mt-3">Save Grades</button>
        </form>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const dept = document.getElementById('department_id');
    const year = document.getElementById('year');
    const semester = document.getElementById('semester');
    const course = document.getElementById('course_id');

    function fetchCourses() {
        const deptVal = dept.value;
        const yearVal = year.value;
        const semVal = semester.value;

        if (deptVal && yearVal && semVal) {
            course.innerHTML = '<option disabled selected>Loading...</option>';
            course.disabled = true;

            fetch(`fetch_courses.php?department_id=${deptVal}&year=${yearVal}&semester=${semVal}`)
                .then(response => response.json())
                .then(data => {
                    course.innerHTML = '<option disabled selected>Select a course</option>';
                    data.forEach(c => {
                        const opt = document.createElement('option');
                        opt.value = c.course_id;
                        opt.textContent = c.course_name;
                        course.appendChild(opt);
                    });
                    course.disabled = false;
                });
        } else {
            course.innerHTML = '<option disabled selected>Select a course</option>';
            course.disabled = true;
        }
    }

    dept.addEventListener('change', fetchCourses);
    year.addEventListener('input', fetchCourses);
    semester.addEventListener('change', fetchCourses);
});
</script>

<?php include 'footer.php'; ?>
