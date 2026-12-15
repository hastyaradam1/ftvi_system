<?php

require_once('tcpdf/tcpdf.php');

session_start();

include 'db_connection.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

// Get filter parameters from POST (same as board_grades.php)
$department_id = intval($_POST['department_id'] ?? $_GET['department_id'] ?? 0);
$year = intval($_POST['year'] ?? date('Y'));
$stage = (isset($_POST['stage']) && $_POST['stage'] !== '') ? intval($_POST['stage']) : ((isset($_GET['stage']) && $_GET['stage'] !== '') ? intval($_GET['stage']) : '');
$semester = intval($_POST['semester'] ?? 1);

// Validate required parameters
if (!$department_id) {
    die("Error: Department ID is required.");
}

// Normalize score function (same as board_grades.php)
function normScore($v)
{
    return round((float) $v, 2);
}

// Fetch department info
$dept_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
$dept_stmt->bind_param("i", $department_id);
$dept_stmt->execute();
$dept_result = $dept_stmt->get_result()->fetch_assoc();
$department_name = $dept_result['department_name'] ?? "Unknown";
$dept_stmt->close();

// Fetch courses
$courses = [];
$total_ects = 0.0;
$course_stmt = $conn->prepare("SELECT * FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
$course_stmt->bind_param("iii", $department_id, $year, $semester);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $total_ects += (float) $row['ects'];
    $courses[] = $row;
}
$course_stmt->close();

// IMPORTANT: Only get students who have grades for courses in the selected year and semester
// This is the SAME filtering logic as board_grades.php
$students = [];

if (!empty($courses)) {
    $course_ids = array_map(function ($c) {
        return $c['course_id'];
    }, $courses);
    $course_ids_str = implode(',', array_map('intval', $course_ids));

    $stage_filter = '';
    if ($stage && is_numeric($stage)) {
        $stage = intval($stage);
        $stage_filter = " AND s.stage = '$stage'";
    }

    // KEY FILTER: Only students with grades for the selected courses
    $students_result = $conn->query("
        SELECT DISTINCT s.*
        FROM students s
        INNER JOIN grades g ON s.student_id = g.student_id
        WHERE s.department_id = '$department_id'
          AND g.course_id IN ($course_ids_str)
          $stage_filter
        ORDER BY s.full_name ASC
    ");
} else {
    // Fallback: If no courses, get students from department (with optional stage filter)
    $stage_filter = '';
    if ($stage && is_numeric($stage)) {
        $stage = intval($stage);
        $stage_filter = " AND stage = '$stage'";
    }
    $students_result = $conn->query("SELECT * FROM students WHERE department_id = '$department_id' $stage_filter ORDER BY full_name ASC");
}

while ($row = $students_result->fetch_assoc()) {
    $students[] = $row;
}

// ---- Examination Committee (from DB) ----
$committee = [];
$cm_stmt = $conn->prepare("
    SELECT name, position
    FROM examination_committee
    WHERE year = ? AND semester = ?
    ORDER BY (position = 'Head of Committee') DESC, name ASC
");
$cm_stmt->bind_param("ii", $year, $semester);
$cm_stmt->execute();
$cm_res = $cm_stmt->get_result();
while ($r = $cm_res->fetch_assoc()) {
    $committee[] = $r;
}
$cm_stmt->close();

// Initialize PDF
$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);

// Disable the default header and header line
$pdf->setPrintHeader(false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Board Grades Report");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 10);
$pdf->AddPage();

// Add logo
$logo_url = 'https://re.ftvi.edu.iq/assets/FAM.png';
$pdf->Image($logo_url, 120, 10, 50, '', 'PNG', '', 'T', false, 300, '', false, false, 0, true, false, false);
$pdf->Ln(28);

// Add vertical spacing (new line)
$pdf->Ln(14);

// Institute name under logo
$pdf->SetFont('helvetica', 'B', 12);
$pdf->Cell(0, 8, "Fam Technical & Vocational Institute", 0, 1, 'C');

// Header
// Handle year range (e.g., "2025-2026") or single year
$year_display = $year;
if (strpos($year, '-') !== false) {
    // It's a range like "2025-2026", use as-is
    $year_display = $year;
} else {
    // It's a single year, compute the range
    $year2 = $year - 1;
    $year_display = "$year2-$year";
}
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 10, "Board Grades Report – $department_name – Year $year_display – Semester $semester", 0, 1, 'C');

// Print date
$pdf->SetFont('helvetica', 'I', 9);
$pdf->Cell(0, 6, 'Printed on: ' . date('F j, Y \a\t g:i A'), 0, 1, 'R');

// ======== COLUMN WIDTHS (PERCENTAGES) ========
// Goal: make Student Name big, and Rank + Student ID + every grade + Total + Average smaller
$course_count = max(1, count($courses)); // avoid division by zero

// Baseline targets (feel free to tweak these numbers)
$w_rank = 5.0;
$w_sid = 10.0;
$w_total = 7.0;
$w_avg = 7.0;
$w_name_target = 30.0;     // desired big name column
$w_grade_min = 4.0;      // minimum per-grade width
$w_grade_max = 7.0;      // maximum per-grade width

// First try to give name its target; compute grade width from remaining space
$remaining_for_grades = 100.0 - ($w_rank + $w_sid + $w_total + $w_avg + $w_name_target);
$w_grade = $remaining_for_grades / $course_count;

// Clamp grade width to [min, max]
if ($w_grade < $w_grade_min) {
    $w_grade = $w_grade_min;
}
if ($w_grade > $w_grade_max) {
    $w_grade = $w_grade_max;
}

// Now recompute actual name width with the clamped grade width
$w_name = 100.0 - ($w_rank + $w_sid + ($w_grade * $course_count) + $w_total + $w_avg);

// Ensure name is not too small (fallback lower bound)
if ($w_name < 18.0) {
    // If too small, reduce SID a bit (to minimum 7) and push to name
    $w_sid -= max(0.0, $w_sid - 7.0);
    $w_name = 100.0 - ($w_rank + $w_sid + ($w_grade * $course_count) + $w_total + $w_avg);

    // If still too small, nibble a little from total/avg equally (to min 6 each)
    if ($w_name < 18.0) {
        $reduce_total = max(0.0, $w_total - 6.0);
        $reduce_avg = max(0.0, $w_avg - 6.0);
        $delta = min($reduce_total + $reduce_avg, 18.0 - $w_name);
        // split reduction between total & avg
        $take_total = min($reduce_total, $delta / 2.0);
        $take_avg = min($reduce_avg, $delta - $take_total);
        $w_total -= $take_total;
        $w_avg -= $take_avg;
        $w_name += ($take_total + $take_avg);
    }
}

// Utility to format %
$fmt = fn($v) => number_format($v, 3) . '%';

// Table
$pdf->SetFont('helvetica', '', 9);
$html = '<style>
table { width:100%; border-collapse:collapse; table-layout:fixed; }
th, td { border: 1px solid #000; padding: 3px; word-wrap: break-word; }
th { font-weight: bold; text-align: middle; }
.red { background-color: #f99; }
.small { font-size: 9px; }
.center { text-align:center; }
</style>';

// Build THEAD with widths applied
$html .= '<table cellpadding="3"><thead><tr>';
$html .= '<th class="center small" style="width:' . $fmt($w_rank) . '">Rank</th>';
$html .= '<th class="center small" style="width:' . $fmt($w_sid) . '">Student ID</th>';
$html .= '<th class="center small" style="width:' . $fmt($w_name) . '">Student Name</th>';
foreach ($courses as $c) {
    $html .= '<th class="center small" style="width:' . $fmt($w_grade) . '">'
        . htmlspecialchars($c['course_name']) . '<br/>(ECTS: ' . (int) $c['ects'] . ')</th>';
}
$html .= '<th class="center small" style="width:' . $fmt($w_total) . '">Total</th>';
$html .= '<th class="center small" style="width:' . $fmt($w_avg) . '">Average</th>';
$html .= '</tr></thead><tbody>';

// ------- Batch-fetch all grade data in 3 queries -------

$student_ids = array_map(fn($s) => (int) $s['student_id'], $students);
$course_ids = array_map(fn($c) => (int) $c['course_id'], $courses);
$sid_str = implode(',', $student_ids);
$cid_str = implode(',', $course_ids);

// 1) First-attempt totals (excludes 2nd-attempt categories)
$first_grades = [];
$q1 = $conn->query("
    SELECT g.student_id, g.course_id,
           SUM(g.grade) AS total,
           MAX(g.absent_1st) AS absent_1st
    FROM grades g
    JOIN grade_categories gc ON g.category_id = gc.category_id
    WHERE g.student_id IN ($sid_str)
      AND g.course_id   IN ($cid_str)
      AND LOWER(gc.category_name) NOT LIKE '%2nd%'
      AND LOWER(gc.category_name) NOT LIKE '%second%'
      AND LOWER(gc.category_name) NOT LIKE '%attempt%'
      AND LOWER(gc.category_name) NOT LIKE '%3rd%'
      AND LOWER(gc.category_name) NOT LIKE '%third%'
      AND LOWER(gc.category_name) NOT LIKE '%4th%'
      AND LOWER(gc.category_name) NOT LIKE '%fourth%'
      AND LOWER(gc.category_name) NOT LIKE '%midterm2%'
      AND LOWER(gc.category_name) NOT LIKE '%daily activities2%'
      AND NOT (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%')
    GROUP BY g.student_id, g.course_id
");
while ($r = $q1->fetch_assoc()) {
    $first_grades[$r['student_id']][$r['course_id']] = $r;
}

// 2) Second-attempt (Final Exam 2nd Attempt) grades
$second_grades = [];
$q2 = $conn->query("
    SELECT g.student_id, g.course_id, g.grade, g.absent_2nd
    FROM grades g
    JOIN grade_categories gc ON g.category_id = gc.category_id
    WHERE g.student_id IN ($sid_str)
      AND g.course_id   IN ($cid_str)
      AND gc.category_name = 'Final Exam 2nd Attempt'
");
while ($r = $q2->fetch_assoc()) {
    $second_grades[$r['student_id']][$r['course_id']] = $r;
}

// 3) Prefinal (midterm + daily, excluding 2nd-attempt categories)
$prefinal_grades = [];
$q3 = $conn->query("
    SELECT g.student_id, g.course_id, SUM(g.grade) AS prefinal
    FROM grades g
    JOIN grade_categories gc ON g.category_id = gc.category_id
    WHERE g.student_id IN ($sid_str)
      AND g.course_id   IN ($cid_str)
      AND (
           (LOWER(gc.category_name) LIKE '%midterm%' AND LOWER(gc.category_name) NOT LIKE '%2%')
        OR (LOWER(gc.category_name) LIKE '%daily%'   AND LOWER(gc.category_name) NOT LIKE '%2%')
      )
    GROUP BY g.student_id, g.course_id
");
while ($r = $q3->fetch_assoc()) {
    $prefinal_grades[$r['student_id']][$r['course_id']] = (float) $r['prefinal'];
}

// ------- End batch fetch -------

$student_ranks = [];
$fail_any_1st = 0;
$fail_any_2nd = 0;
$pass_all = 0;
$class_averages = [];

foreach ($students as $student) {
    $sid = $student['student_id'];
    $sum_weighted = 0.0;
    $grades = [];
    $g2 = [];
    $has_failed_1st = false;
    $has_failed_2nd = false;
    $second_attempt = false;

    foreach ($courses as $course) {
        $cid = $course['course_id'];
        $ects = (float) $course['ects'];

        // First attempt (from batch)
        $fad = $first_grades[$sid][$cid] ?? null;
        $g1 = $fad ? normScore($fad['total']) : 0;
        $absent_1st = $fad ? (int) ($fad['absent_1st'] ?? 0) : 0;

        if ($absent_1st) {
            $grades[$cid] = "Absent";
            $has_failed_1st = true;
        } else {
            $grades[$cid] = $g1;
            if ($g1 < 50)
                $has_failed_1st = true;
        }

        // Second attempt (from batch)
        $sad = $second_grades[$sid][$cid] ?? null;
        $attempt = $sad ? $sad['grade'] : null;
        $absent_2nd = $sad ? (int) ($sad['absent_2nd'] ?? 0) : 0;

        $grade_to_use = $absent_1st ? 0 : (is_numeric($g1) ? $g1 : 0);
        $failed_first = ($absent_1st || (is_numeric($g1) && $g1 < 50));

        if ($failed_first && $attempt !== null) {
            $second_attempt = true;

            $prefinal = $prefinal_grades[$sid][$cid] ?? 0;
            $prefinal = normScore($prefinal);

            if ($absent_2nd) {
                $grade_to_use = 0;
                $g2[$cid] = 'Absent';
                $has_failed_2nd = true;
            } else {
                $grade_to_use = normScore($prefinal + (float) $attempt);
                $g2[$cid] = $grade_to_use;
                if ($grade_to_use < 50)
                    $has_failed_2nd = true;
            }
        }

        $sum_weighted += (is_numeric($grade_to_use) ? $grade_to_use : 0) * $ects;
    }

    $average = $total_ects > 0 ? normScore($sum_weighted / $total_ects) : 0.00;
    $class_averages[] = $average;

    if (!$has_failed_1st)
        $pass_all++;
    if ($has_failed_1st)
        $fail_any_1st++;
    if ($has_failed_1st && $has_failed_2nd)
        $fail_any_2nd++;

    $student_ranks[] = [
        'student' => $student,
        'grades1' => $grades,
        'grades2' => $g2,
        'total' => normScore($sum_weighted),
        'average' => $average,
        'second_attempt' => $second_attempt,
        'failed_both' => $has_failed_1st && $has_failed_2nd
    ];
}

usort($student_ranks, fn($a, $b) => $b['average'] <=> $a['average']);
$rank = 1;

foreach ($student_ranks as $entry) {
    $student = $entry['student'];
    $g1 = $entry['grades1'];
    $g2 = $entry['grades2'];
    $second = $entry['second_attempt'];
    $total = $entry['total'];
    $average = $entry['average'];
    $failed_both = $entry['failed_both'];

    $row_style = $failed_both ? ' class="red"' : '';

    // Row 1: 1st Attempt
    $html .= '<tr>';
    $html .= '<td class="center small" style="width:' . $fmt($w_rank) . '">' . $rank . '</td>';
    $html .= '<td class="center small" style="width:' . $fmt($w_sid) . '">' . htmlspecialchars($student['student_id']) . '</td>';
    $html .= '<td class="small" style="width:' . $fmt($w_name) . '">' . htmlspecialchars($student['full_name']) . ' (1st Attempt)</td>';

    foreach ($courses as $c) {
        $v = $g1[$c['course_id']] ?? 0.0;
        $fail = (is_numeric($v) && $v < 50) || $v === "Absent";
        $html .= '<td class="center small' . ($fail ? ' red' : '') . '" style="width:' . $fmt($w_grade) . '">'
            . (is_numeric($v) ? number_format($v, 2) : $v) . '</td>';
    }
    $html .= '<td' . $row_style . ' class="center small" style="width:' . $fmt($w_total) . '"><b>' . number_format($total, 2) . '</b></td>';
    $html .= '<td' . $row_style . ' class="center small" style="width:' . $fmt($w_avg) . '"><b>' . number_format($average, 2) . '</b></td>';
    $html .= '</tr>';

    // Row 2: 2nd Attempt (if exists)
    if ($second) {
        $html .= '<tr>';
        $html .= '<td class="center small" style="width:' . $fmt($w_rank) . '"></td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_sid) . '"></td>';
        $html .= '<td class="small" style="width:' . $fmt($w_name) . '">' . htmlspecialchars($student['full_name']) . ' (2nd Attempt)</td>';
        foreach ($courses as $c) {
            $v = $g2[$c['course_id']] ?? '-';
            $fail = (is_numeric($v) && $v < 50) || $v === "Absent";
            $html .= '<td class="center small' . ($fail ? ' red' : '') . '" style="width:' . $fmt($w_grade) . '">'
                . (is_numeric($v) ? number_format($v, 2) : $v) . '</td>';
        }
        $html .= '<td class="center small" style="width:' . $fmt($w_total) . '">–</td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_avg) . '">–</td>';
        $html .= '</tr>';
    }
    $rank++;
}

$html .= '</tbody></table><br><br>';

// Stats
$total_students = count($students);
$avg = $total_students ? normScore(array_sum($class_averages) / $total_students) : 0.00;
$pass_ratio = $total_students > 0 ? normScore(($pass_all / $total_students) * 100) : 0.00;
$fail1_ratio = $total_students > 0 ? normScore(($fail_any_1st / $total_students) * 100) : 0.00;
$fail2_ratio = $total_students > 0 ? normScore(($fail_any_2nd / $total_students) * 100) : 0.00;
$max_avg = $class_averages ? max($class_averages) : 0.00;
$min_avg = $class_averages ? min($class_averages) : 0.00;

$html .= "<h4>Class Statistics</h4><ul>
<li><b>Total Students:</b> $total_students</li>
<li><b>Passed All Courses (1st Attempt):</b> $pass_all (" . number_format($pass_ratio, 2) . "%)</li>
<li><b>Failed Any Course (1st Attempt):</b> $fail_any_1st (" . number_format($fail1_ratio, 2) . "%)</li>
<li><b>Failed Any Course (2nd Attempt):</b> $fail_any_2nd (" . number_format($fail2_ratio, 2) . "%)</li>
<li><b>Class Average:</b> " . number_format($avg, 2) . "</li>
<li><b>Highest Average:</b> " . number_format($max_avg, 2) . "</li>
<li><b>Lowest Average:</b> " . number_format($min_avg, 2) . "</li>
</ul>";

// Committee
$committee_rows = '';
if (!empty($committee)) {
    foreach ($committee as $m) {
        $committee_rows .= '<tr><td>' .
            htmlspecialchars($m['name']) . '</td><td>' .
            htmlspecialchars($m['position']) . '</td><td></td></tr>';
    }
} else {
    $committee_rows .= '<tr><td colspan="3" style="text-align:center;">No committee defined for '
        . htmlspecialchars((string) $year) . ' – Semester ' . htmlspecialchars((string) $semester) . '.</td></tr>';
}

$html .= <<<EOT
<h4>Examination Committee</h4>
<table border="1" cellpadding="4" style="width:100%; table-layout:fixed;">
<tr><th style="width:60%">Name</th><th style="width:25%">Role</th><th style="width:15%">Signature</th></tr>
$committee_rows
</table>
EOT;

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Board_Grades_$department_name.pdf", 'I');
