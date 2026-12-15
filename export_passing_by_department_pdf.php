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
$department_filter = $_POST['department_id'] ?? 'all';
$stage_filter = isset($_POST['stage']) ? (int) $_POST['stage'] : 1;

if (!in_array($attempt_filter, ['1st', '2nd'], true)) {
    die("Invalid attempt filter.");
}

function normScorePdf($value): float
{
    return round((float) $value, 2);
}

function getStudentIdsWithGradesPdf(mysqli $conn, int $department_id, string $year, int $semester): array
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

function getStudentsByIdsPdf(mysqli $conn, array $student_ids): array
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

function getCoursesForDepartmentPdf(mysqli $conn, int $department_id, string $year, int $semester): array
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

function getFirstAttemptTotalPdf(mysqli $conn, int $student_id, int $course_id): float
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
        $total = normScorePdf($row['total'] ?? 0);
        $stmt->close();
    }
    return $total;
}

function isAbsentFirstAttemptPdf(mysqli $conn, int $student_id, int $course_id): bool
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

function getSecondAttemptGradePdf(mysqli $conn, int $student_id, int $course_id): ?float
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
            $grade = normScorePdf($row['grade']);
        }
        $stmt->close();
    }
    return $grade;
}

function isAbsentSecondAttemptPdf(mysqli $conn, int $student_id, int $course_id): bool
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

function getPrefinalTotalPdf(mysqli $conn, int $student_id, int $course_id): float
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
        $prefinal = normScorePdf($row['prefinal'] ?? 0);
        $stmt->close();
    }
    return $prefinal;
}

$dept_title_suffix = 'All Departments';
if ($department_filter === 'all') {
    $departments_rs = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
} else {
    $dept_id = (int) $department_filter;
    $one = $conn->query("SELECT department_id, department_name FROM department WHERE department_id = {$dept_id} LIMIT 1");
    if ($one && $one->num_rows) {
        $row = $one->fetch_assoc();
        $dept_title_suffix = $row['department_name'];
        $departments_rs = $conn->query("SELECT department_id, department_name FROM department WHERE department_id = {$dept_id} ORDER BY department_name ASC");
    } else {
        die("Invalid department filter.");
    }
}

$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Passing Rates Report");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 10);
$pdf->AddPage();
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 10, "Passing Rates Report - Academic Year {$year} | Semester {$semester} | Attempt: " . ucfirst($attempt_filter), 0, 1, 'C');
$pdf->Cell(0, 10, "Stage: {$stage_filter}", 0, 1, 'C');
$pdf->Cell(0, 10, "Department: {$dept_title_suffix}", 0, 1, 'C');
$pdf->Ln(5);

$pdf->SetFont('helvetica', '', 9);
$html = '<style>
table { width:100%; border-collapse:collapse; table-layout:fixed; }
th, td { border: 1px solid #000; padding: 4px; vertical-align: top; }
th { background: #f2f2f2; }
h4 { background: #eee; padding: 4px; }
.center { text-align:center; }
.right { text-align:right; }
.wrap { word-wrap: break-word; white-space: normal; }
</style>';

if (!$departments_rs || !$departments_rs->num_rows) {
    $html .= '<p><strong>No departments found for the selected filter.</strong></p>';
    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output("Passing_Rates_Report_{$year}_Sem{$semester}.pdf", 'I');
    exit;
}

$content_added = false;
while ($dept = $departments_rs->fetch_assoc()) {
    $department_id = (int) $dept['department_id'];
    $department_name = htmlspecialchars($dept['department_name']);
    $courses = getCoursesForDepartmentPdf($conn, $department_id, $year, $semester);
    $student_ids_with_grades = getStudentIdsWithGradesPdf($conn, $department_id, $year, $semester);
    $students = getStudentsByIdsPdf($conn, $student_ids_with_grades);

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
            $g1 = getFirstAttemptTotalPdf($conn, $sid, $cid);
            $absent_1st = isAbsentFirstAttemptPdf($conn, $sid, $cid);

            if ($absent_1st || $g1 < 50) {
                $students_failed_1st[] = $absent_1st ? ($sname . ' (Absent 1st)') : $sname;

                $attempt = getSecondAttemptGradePdf($conn, $sid, $cid);
                $absent_2nd = isAbsentSecondAttemptPdf($conn, $sid, $cid);
                if ($attempt !== null) {
                    $prefinal = getPrefinalTotalPdf($conn, $sid, $cid);
                    $g2 = ($attempt == -1.0) ? $prefinal : normScorePdf($prefinal + $attempt);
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

        $html .= "<tr><td class='center'>{$i}</td><td class='wrap'>{$course_name}</td><td class='center'>{$fail_count}</td></tr>";
        $i++;
    }

    $html .= "<tr><td></td><td class='right'><b>Total Failed in Department</b></td><td class='center'><b>{$dept_failed}</b></td></tr>";
    $html .= '</tbody></table>';

    if ($dept_failed > 0) {
        $html .= '<h5>Module-Specific Failed Students List</h5>';
        $html .= '<table cellpadding="3"><thead><tr><th style="width:6%">#</th><th style="width:40%">Module</th><th style="width:10%">Failed</th><th style="width:44%">Student Names</th></tr></thead><tbody>';
        $rowNo = 1;
        foreach ($module_failed_students as $mod) {
            $namesHtml = '<em>None</em>';
            if (!empty($mod['students'])) {
                $namesHtml = '<ol style="margin:0; padding-left:18px;">';
                foreach ($mod['students'] as $nm) {
                    $namesHtml .= '<li class="wrap">' . htmlspecialchars($nm) . '</li>';
                }
                $namesHtml .= '</ol>';
            }
            $html .= '<tr>'
                . '<td class="center">' . $rowNo . '</td>'
                . '<td class="wrap">' . htmlspecialchars($mod['name']) . '</td>'
                . '<td class="center">' . (int) $mod['fail_count'] . '</td>'
                . '<td>' . $namesHtml . '</td>'
                . '</tr>';
            $rowNo++;
        }
        $html .= '</tbody></table>';
    } else {
        $html .= '<p><strong>All students passed. No failures in any module.</strong></p>';
    }

    $html .= '<br><br>';
}

if (!$content_added) {
    $html .= '<p><strong>No failed students were found for the selected stage, semester, and attempt filters.</strong></p>';
}

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Passing_Rates_Report_{$year}_Sem{$semester}.pdf", 'I');
