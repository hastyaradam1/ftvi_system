<?php
session_start();
include 'db_connection.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

$year_input = $_POST['year'] ?? '2025-2026';
$year = $year_input;
$semester = isset($_POST['semester']) ? (int) $_POST['semester'] : 1;
$attempt_filter = $_POST['attempt'] ?? '1st';
$stage = isset($_POST['stage']) ? (int) $_POST['stage'] : 1;

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

function normScore($value): float
{
    return round((float) $value, 2);
}

function getStudentIdsWithGrades(mysqli $conn, int $department_id, string $year, int $semester): array
{
    $student_ids = [];
    $stmt = $conn->prepare("
        SELECT DISTINCT g.student_id
        FROM grades g
        JOIN courses c ON g.course_id = c.course_id
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
    ");

    if ($stmt) {
        $stmt->bind_param("isi", $department_id, $year, $semester);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $student_ids[] = (int) $row['student_id'];
        }

        $stmt->close();
    }

    return $student_ids;
}

function getStudentsByIds(mysqli $conn, array $student_ids): array
{
    if (empty($student_ids)) {
        return [];
    }

    $students = [];
    $placeholders = implode(',', array_fill(0, count($student_ids), '?'));
    $sql = "SELECT student_id, full_name, stage FROM students WHERE student_id IN ($placeholders) ORDER BY full_name ASC";

    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $types = str_repeat('i', count($student_ids));
        $params = $student_ids;
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $students[] = $row;
        }

        $stmt->close();
    }

    return $students;
}

function getCoursesForDepartment(mysqli $conn, int $department_id, string $year, int $semester): array
{
    $courses = [];
    $stmt = $conn->prepare("
        SELECT course_id, course_name
        FROM courses
        WHERE department_id = ? AND year = ? AND semester = ?
        ORDER BY course_name ASC
    ");

    if ($stmt) {
        $stmt->bind_param("isi", $department_id, $year, $semester);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $courses[] = $row;
        }

        $stmt->close();
    }

    return $courses;
}

function getFirstAttemptTotal(mysqli $conn, int $student_id, int $course_id): float
{
    $total = 0.0;
    $stmt = $conn->prepare("
        SELECT COALESCE(SUM(g.grade), 0) AS total
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name != 'Final Exam 2nd Attempt'
    ");

    if ($stmt) {
        $stmt->bind_param("ii", $student_id, $course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $total = normScore($row['total'] ?? 0);
        $stmt->close();
    }

    return $total;
}

function isAbsentFirstAttempt(mysqli $conn, int $student_id, int $course_id): bool
{
    $absent = false;
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(g.absent_1st), 0) AS absent_1st
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name != 'Final Exam 2nd Attempt'
    ");

    if ($stmt) {
        $stmt->bind_param("ii", $student_id, $course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $absent = (int) ($row['absent_1st'] ?? 0) === 1;
        $stmt->close();
    }

    return $absent;
}

function getSecondAttemptGrade(mysqli $conn, int $student_id, int $course_id): ?float
{
    $grade = null;
    $stmt = $conn->prepare("
        SELECT g.grade
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name = 'Final Exam 2nd Attempt'
        LIMIT 1
    ");

    if ($stmt) {
        $stmt->bind_param("ii", $student_id, $course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        if ($row !== null && $row['grade'] !== null) {
            $grade = normScore($row['grade']);
        }
        $stmt->close();
    }

    return $grade;
}

function isAbsentSecondAttempt(mysqli $conn, int $student_id, int $course_id): bool
{
    $absent = false;
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(g.absent_2nd), 0) AS absent_2nd
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name = 'Final Exam 2nd Attempt'
    ");

    if ($stmt) {
        $stmt->bind_param("ii", $student_id, $course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $absent = (int) ($row['absent_2nd'] ?? 0) === 1;
        $stmt->close();
    }

    return $absent;
}

function getPrefinalTotal(mysqli $conn, int $student_id, int $course_id): float
{
    $prefinal = 0.0;
    $stmt = $conn->prepare("
        SELECT COALESCE(SUM(g.grade), 0) AS prefinal
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name IN ('daily activities', 'midterm')
    ");

    if ($stmt) {
        $stmt->bind_param("ii", $student_id, $course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $prefinal = normScore($row['prefinal'] ?? 0);
        $stmt->close();
    }

    return $prefinal;
}

include 'header.php';
include 'navbar.php';
?>

<div class="container mt-5">
    <h2 class="text-center mb-4">Passing Rates Report - Academic Year <?= htmlspecialchars($year) ?> | Semester <?= htmlspecialchars((string) $semester) ?> | Stage <?= htmlspecialchars((string) $stage) ?> | Attempt: <?= htmlspecialchars(ucfirst($attempt_filter)) ?> Attempt</h2>

    <form method="POST" class="mb-4">
        <div class="row">
            <div class="col-md-2">
                <label class="form-label">Academic Year</label>
                <select name="year" class="form-control" required>
                    <?php for ($y = 2024; $y <= 2029; $y++):
                        $opt_value = $y . '-' . ($y + 1);
                    ?>
                        <option value="<?= $opt_value ?>" <?= $year_input === $opt_value ? 'selected' : '' ?>><?= $opt_value ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Stage</label>
                <select id="stage" name="stage" class="form-control" required>
                    <option value="1" <?= $stage === 1 ? 'selected' : '' ?>>1</option>
                    <option value="2" <?= $stage === 2 ? 'selected' : '' ?>>2</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Semester</label>
                <select id="semester" name="semester" class="form-control" required>
                    <?php
                    $sem_start = ($stage === 2) ? 3 : 1;
                    $sem_end = ($stage === 2) ? 4 : 2;
                    for ($i = $sem_start; $i <= $sem_end; $i++):
                    ?>
                        <option value="<?= $i ?>" <?= $semester === $i ? 'selected' : '' ?>><?= $i ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Attempt</label>
                <select name="attempt" class="form-control" required>
                    <option value="1st" <?= $attempt_filter === '1st' ? 'selected' : '' ?>>1st Attempt Only</option>
                    <option value="2nd" <?= $attempt_filter === '2nd' ? 'selected' : '' ?>>2nd Attempt Only</option>
                </select>
            </div>
            <div class="col-md-4 align-self-end">
                <button type="submit" class="btn btn-primary">Show Report</button>
            </div>
        </div>
    </form>

    <form method="POST" action="export_passing_pdf.php" target="_blank">
        <input type="hidden" name="year" value="<?= htmlspecialchars($year_input) ?>">
        <input type="hidden" name="semester" value="<?= htmlspecialchars((string) $semester) ?>">
        <input type="hidden" name="attempt" value="<?= htmlspecialchars($attempt_filter) ?>">
        <input type="hidden" name="stage" value="<?= htmlspecialchars((string) $stage) ?>">
        <button type="submit" class="btn btn-danger">Export the Report as PDF</button>
    </form>

<script>
document.getElementById('stage').addEventListener('change', function() {
    var stage = this.value;
    var semesterSelect = document.getElementById('semester');
    semesterSelect.innerHTML = '';
    if (stage == '1') {
        semesterSelect.innerHTML = '<option value="1">1</option><option value="2">2</option>';
    } else if (stage == '2') {
        semesterSelect.innerHTML = '<option value="3">3</option><option value="4">4</option>';
    }
});
</script>

<?php
$has_results = false;

while ($dept = $departments->fetch_assoc()):
    $department_id = (int) $dept['department_id'];
    $department_name = htmlspecialchars($dept['department_name']);
    $courses = getCoursesForDepartment($conn, $department_id, $year, $semester);
    $student_ids_with_grades = getStudentIdsWithGrades($conn, $department_id, $year, $semester);
    // Use the selected semester/course set as the historical source of truth.
    // A student's current stage may already be promoted, which would hide old failures.
    $students = getStudentsByIds($conn, $student_ids_with_grades);

    if (empty($courses) || empty($students)) {
        continue;
    }

    $has_results = true;
?>

<div class="card mb-4">
    <div class="card-header bg-dark text-white">
        <h5 class="mb-0"><?= $department_name ?></h5>
    </div>
    <div class="card-body">
        <h6>Per Module Failure Summary</h6>
        <table class="table table-bordered mb-4">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Module Name</th>
                    <th>Failed in <?= htmlspecialchars(ucfirst($attempt_filter)) ?> Attempt</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $i = 1;
            $dept_failed = 0;
            $module_failed_students = [];

            foreach ($courses as $course):
                $cid = (int) $course['course_id'];
                $course_name = htmlspecialchars($course['course_name']);
                $students_failed_1st = [];
                $students_failed_2nd = [];

                foreach ($students as $student) {
                    $sid = (int) $student['student_id'];
                    $sname = htmlspecialchars($student['full_name']);
                    $g1 = normScore(getFirstAttemptTotal($conn, $sid, $cid));
                    $absent_1st = isAbsentFirstAttempt($conn, $sid, $cid);

                    if ($absent_1st || $g1 < 50) {
                        $students_failed_1st[] = $absent_1st ? ($sname . ' (Absent 1st)') : $sname;

                        $attempt = getSecondAttemptGrade($conn, $sid, $cid);
                        $absent_2nd = isAbsentSecondAttempt($conn, $sid, $cid);
                        if ($attempt !== null) {
                            $prefinal = normScore(getPrefinalTotal($conn, $sid, $cid));
                            $g2 = ($attempt == -1.0) ? $prefinal : normScore($prefinal + $attempt);
                            if ($absent_2nd || $g2 < 50) {
                                $students_failed_2nd[] = $absent_2nd ? ($sname . ' (Absent 2nd)') : $sname;
                            }
                        } elseif ($attempt_filter === '2nd') {
                            $students_failed_2nd[] = $sname . ' (No 2nd Attempt)';
                        }
                    }
                }

                $selected_failed_students = $attempt_filter === '1st' ? $students_failed_1st : $students_failed_2nd;
                $fail_count = count($selected_failed_students);
                $dept_failed += $fail_count;

                $module_failed_students[] = [
                    'name' => $course_name,
                    'fail_count' => $fail_count,
                    'students' => $selected_failed_students,
                ];
            ?>
            <tr>
                <td><?= $i++ ?></td>
                <td><?= $course_name ?></td>
                <td class="<?= $fail_count > 0 ? 'text-danger fw-bold' : 'text-success' ?>"><?= $fail_count ?></td>
            </tr>
            <?php endforeach; ?>
            <tr class="table-secondary fw-bold">
                <td colspan="2" class="text-end">Total Failed in Department</td>
                <td><?= $dept_failed ?></td>
            </tr>
            </tbody>
        </table>

        <?php if ($dept_failed > 0): ?>
        <h6>Module-Specific Failed Students List</h6>
        <?php foreach ($module_failed_students as $mod): ?>
            <p><strong><?= $mod['name'] ?></strong><br>
            Failed Students: <?= count($mod['students']) ?>
            <?php if (count($mod['students']) > 0): ?>
                <ul class="mb-3">
                    <?php foreach ($mod['students'] as $fs): ?>
                        <li><?= $fs ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>: None<br><?php endif; ?>
            </p>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
<?php endwhile; ?>

<?php if (!$has_results): ?>
    <div class="alert alert-warning mt-4">
        No failed students were found for the selected stage, semester, and attempt filters.
    </div>
<?php endif; ?>
</div>

<?php include 'footer.php'; ?>
