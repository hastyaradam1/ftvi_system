<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
include 'db_connection.php';

if (!$conn) {
    die("Database connection failed: " . mysqli_connect_error());
}

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");
if (!$departments) {
    die("Department query error: " . $conn->error);
}

$department_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : (isset($_GET['department_id']) ? intval($_GET['department_id']) : 0);
$start_year = isset($_POST['start_year']) ? intval($_POST['start_year']) : (isset($_GET['start_year']) ? intval($_GET['start_year']) : intval(date('Y')));

$students = $courses_by_semester = [];
$total_ects_by_semester = [];

if ($department_id > 0) {
    $stmt = $conn->prepare("SELECT * FROM students WHERE department_id = ? AND year = ? ORDER BY full_name ASC");
    $start_year_str = (string)$start_year;
    $stmt->bind_param("is", $department_id, $start_year_str);
    $stmt->execute();
    $students_result = $stmt->get_result();
    while ($row = $students_result->fetch_assoc()) $students[] = $row;
    $stmt->close();

    $end_year = (string)($start_year + 2);
    $stmt2 = $conn->prepare("SELECT * FROM courses WHERE department_id = ? AND year >= ? AND year <= ? ORDER BY year, semester");
    $stmt2->bind_param("iss", $department_id, $start_year_str, $end_year);
    $stmt2->execute();
    $result = $stmt2->get_result();
    while ($row = $result->fetch_assoc()) {
        $key = $row['year'] . '_S' . $row['semester'];
        $courses_by_semester[$key][] = $row;
        $total_ects_by_semester[$key] = ($total_ects_by_semester[$key] ?? 0) + $row['ects'];
    }
    $stmt2->close();
}

include 'header.php';
include 'navbar.php';
?>

<div class="container mt-5">
    <h2 class="text-center mb-4">Final Board (All 4 Semesters)</h2>

    <form method="POST" class="mb-4">
        <div class="row">
            <div class="col-md-6">
                <label class="form-label">Select Department</label>
                <select name="department_id" class="form-control" required>
                    <option value="">-- Select Department --</option>
                    <?php while ($dept = $departments->fetch_assoc()): ?>
                        <option value="<?= $dept['department_id'] ?>" <?= ($dept['department_id'] == $department_id) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dept['department_name']) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">Starting Year</label>
                <input type="number" name="start_year" class="form-control" value="<?= $start_year ?>" required>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary mt-4">Show Final Board</button>
            </div>
        </div>
    </form>

    <?php if ($department_id && !empty($students) && !empty($courses_by_semester)): ?>
    <div class="table-responsive">
        <table class="table table-bordered">
            <thead>
                <tr>
                    <th rowspan="2">Student ID</th>
                    <th rowspan="2">Student Name</th>
                    <?php foreach ($courses_by_semester as $sem => $courses): ?>
                        <th colspan="<?= count($courses) ?>"><?= $sem ?></th>
                    <?php endforeach; ?>
                </tr>
                <tr>
                    <?php foreach ($courses_by_semester as $courses): ?>
                        <?php foreach ($courses as $c): ?>
                            <th><?= htmlspecialchars($c['course_name']) ?></th>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($students as $student): ?>
                <!-- First Attempt -->
                <tr>
                    <td><?= $student['student_id'] ?></td>
                    <td><?= htmlspecialchars($student['full_name']) ?> (1st)</td>
                    <?php foreach ($courses_by_semester as $courses): ?>
                        <?php foreach ($courses as $c): 
                            $cid = $c['course_id'];
                            $g1 = $conn->query("SELECT SUM(g.grade) AS total FROM grades g 
                                JOIN grade_categories gc ON g.category_id = gc.category_id 
                                WHERE g.student_id = '{$student['student_id']}' AND g.course_id = '$cid' AND gc.category_name != 'attempt'")
                                ->fetch_assoc()['total'] ?? 0;
                        ?>
                        <td <?= ($g1 < 50) ? 'style="background:red;color:white;"' : '' ?>><?= $g1 ?></td>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tr>

                <!-- Second Attempt -->
                <?php
                $second_attempt_needed = false;
                $g2_values = [];
                foreach ($courses_by_semester as $courses) {
                    foreach ($courses as $c) {
                        $cid = $c['course_id'];
                        $g1 = $conn->query("SELECT SUM(g.grade) AS total FROM grades g 
                            JOIN grade_categories gc ON g.category_id = gc.category_id 
                            WHERE g.student_id = '{$student['student_id']}' AND g.course_id = '$cid' AND gc.category_name != 'attempt'")
                            ->fetch_assoc()['total'] ?? 0;

                        $g2 = '';
                        if ($g1 < 50) {
                            $attempt_grade = $conn->query("SELECT grade FROM grades g 
                                JOIN grade_categories gc ON g.category_id = gc.category_id 
                                WHERE g.student_id = '{$student['student_id']}' AND g.course_id = '$cid' AND gc.category_name = 'attempt'")
                                ->fetch_assoc()['grade'] ?? null;

                            if ($attempt_grade !== null) {
                                $second_attempt_needed = true;
                                $prefinal = $conn->query("SELECT SUM(g.grade) AS prefinal FROM grades g 
                                    JOIN grade_categories gc ON g.category_id = gc.category_id 
                                    WHERE g.student_id = '{$student['student_id']}' AND g.course_id = '$cid' AND gc.category_name IN ('daily activities', 'midterm')")
                                    ->fetch_assoc()['prefinal'] ?? 0;

                                if ($attempt_grade == -1) {
                                    $g2 = "Absent";
                                } else {
                                    $g2 = $prefinal + $attempt_grade;
                                }
                            }
                        }
                        $g2_values[$cid] = $g2;
                    }
                }
                ?>

                <?php if ($second_attempt_needed): ?>
                <tr>
                    <td></td>
                    <td><?= htmlspecialchars($student['full_name']) ?> (2nd)</td>
                    <?php foreach ($courses_by_semester as $courses): ?>
                        <?php foreach ($courses as $c): 
                            $g2 = $g2_values[$c['course_id']] ?? '-';
                            $fail = (is_numeric($g2) && $g2 < 50) || $g2 === "Absent";
                        ?>
                        <td <?= $fail ? 'style="background:red;color:white;"' : '' ?>>
                            <?= $g2 ?>
                        </td>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php include 'footer.php'; ?>
