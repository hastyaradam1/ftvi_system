<?php
session_start();
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    http_response_code(403);
    die("Unauthorized access.");
}
require_once('tcpdf/tcpdf.php');
require_once('db_connection.php');

$year = $_POST['year'] ?? '2025-2026';
$semester = isset($_POST['semester']) ? (int) $_POST['semester'] : 1;
$attempt_filter = $_POST['attempt'] ?? '1st';
$stage = isset($_POST['stage']) ? (int) $_POST['stage'] : 1;

if (!in_array($attempt_filter, ['1st', '2nd'], true)) {
    die("Invalid attempt filter.");
}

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
    $stmt = $conn->prepare("SELECT student_id, full_name FROM students WHERE student_id IN ($placeholders) ORDER BY full_name ASC");
    if ($stmt) {
        $types = str_repeat('i', count($student_ids));
        $stmt->bind_param($types, ...$student_ids);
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
    $stmt = $conn->prepare("
        SELECT COALESCE(SUM(g.grade), 0) AS total
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name != 'Final Exam 2nd Attempt'
    ");
    $total = 0.0;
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
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(g.absent_1st), 0) AS absent_1st
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name != 'Final Exam 2nd Attempt'
    ");
    $absent = false;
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
    $stmt = $conn->prepare("
        SELECT g.grade
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name = 'Final Exam 2nd Attempt'
        LIMIT 1
    ");
    $grade = null;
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
    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(g.absent_2nd), 0) AS absent_2nd
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name = 'Final Exam 2nd Attempt'
    ");
    $absent = false;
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
    $stmt = $conn->prepare("
        SELECT COALESCE(SUM(g.grade), 0) AS prefinal
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ?
          AND g.course_id = ?
          AND gc.category_name IN ('daily activities', 'midterm')
    ");
    $prefinal = 0.0;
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

$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Passing Rates Report");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 10);
$pdf->AddPage();
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 10, "Passing Rates Report - Academic Year {$year} | Semester {$semester} | Stage {$stage} | Attempt: " . ucfirst($attempt_filter), 0, 1, 'C');
$pdf->Ln(5);

$pdf->SetFont('helvetica', '', 9);
$html = '<style>
table { width:100%; border-collapse:collapse; table-layout:fixed; }
th, td { border: 1px solid #000; padding: 4px; vertical-align: top; }
th { background: #f2f2f2; }
h4 { background: #eee; padding: 4px; }
</style>';

$departments = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
$content_added = false;

while ($dept = $departments->fetch_assoc()) {
    $department_id = (int) $dept['department_id'];
    $department_name = htmlspecialchars($dept['department_name']);
    $courses = getCoursesForDepartment($conn, $department_id, $year, $semester);
    $student_ids_with_grades = getStudentIdsWithGrades($conn, $department_id, $year, $semester);
    $students = getStudentsByIds($conn, $student_ids_with_grades);

    if (empty($courses) || empty($students)) {
        continue;
    }

    $content_added = true;
    $html .= "<h4>{$department_name}</h4>";
    $html .= '<table cellpadding="3"><thead><tr><th>#</th><th>Module</th><th>Failed in ' . htmlspecialchars(ucfirst($attempt_filter)) . ' Attempt</th></tr></thead><tbody>';

    $i = 1;
    $dept_failed = 0;
    $module_failed_students = [];

    foreach ($courses as $course) {
        $cid = (int) $course['course_id'];
        $course_name = htmlspecialchars($course['course_name']);
        $students_failed_1st = [];
        $students_failed_2nd = [];

        foreach ($students as $student) {
            $sid = (int) $student['student_id'];
            $sname = htmlspecialchars($student['full_name']);
            $g1 = getFirstAttemptTotal($conn, $sid, $cid);
            $absent_1st = isAbsentFirstAttempt($conn, $sid, $cid);

            if ($absent_1st || $g1 < 50) {
                $students_failed_1st[] = $absent_1st ? ($sname . ' (Absent 1st)') : $sname;

                $attempt = getSecondAttemptGrade($conn, $sid, $cid);
                $absent_2nd = isAbsentSecondAttempt($conn, $sid, $cid);
                if ($attempt !== null) {
                    $prefinal = getPrefinalTotal($conn, $sid, $cid);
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
        $html .= "<tr><td>{$i}</td><td>{$course_name}</td><td>{$fail_count}</td></tr>";
        $i++;
    }

    $html .= "<tr><td colspan='2' align='right'><b>Total Failed in Department</b></td><td><b>{$dept_failed}</b></td></tr>";
    $html .= '</tbody></table>';

    if ($dept_failed > 0) {
        $html .= '<h5>Module-Specific Failed Students List</h5>';
        foreach ($module_failed_students as $mod) {
            $html .= "<p><strong>{$mod['name']}</strong><br>Failed Students: " . count($mod['students']);
            if (!empty($mod['students'])) {
                $html .= "<ul>";
                foreach ($mod['students'] as $name) {
                    $html .= "<li>" . htmlspecialchars($name) . "</li>";
                }
                $html .= "</ul>";
            } else {
                $html .= " : None<br>";
            }
            $html .= "</p>";
        }
    } else {
        $html .= '<p><strong>All students passed. No failures in any module.</strong></p>';
    }
}

if (!$content_added) {
    $html .= '<p><strong>No failed students were found for the selected stage, semester, and attempt filters.</strong></p>';
}

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Passing_Rates_Report_{$year}_Sem{$semester}.pdf", 'I');
