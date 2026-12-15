<?php

require_once('tcpdf/tcpdf.php');

session_start();

include 'db_connection.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

// Get filter parameters from POST (same as conditioned_pass.php)
$department_id = $_POST['department_id'] ?? $_GET['department_id'] ?? '';
$year_input    = $_POST['data_year'] ?? $_GET['data_year'] ?? date('Y');  // Use year from page selection
$semester      = $_POST['semester'] ?? $_GET['semester'] ?? 1;
$academic_year_text = trim($_POST['academic_year_text'] ?? $_GET['academic_year_text'] ?? '');  // Only for PDF header

// Validate required parameters
if (!$department_id) {
    die("Error: Department ID is required.");
}

// Validate required parameters
if (!$department_id) {
    die("Error: Department ID is required.");
}

// Normalize score function (same as conditioned_pass.php)
function normScore($v)
{
    return round((float)$v, 2);
}

function hasThirdOrFourthAttempt($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $cid = (int)$course['course_id'];

        $attempt_data = $conn->query(" 
            SELECT 1
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
              AND LOWER(gc.category_name) LIKE '%final%'
              AND (
                    LOWER(gc.category_name) LIKE '%3rd%'
                 OR LOWER(gc.category_name) LIKE '%third%'
                 OR LOWER(gc.category_name) LIKE '%4th%'
                 OR LOWER(gc.category_name) LIKE '%fourth%'
              )
            LIMIT 1
        ");

        if ($attempt_data && $attempt_data->num_rows > 0) {
            return true;
        }
    }

    return false;
}

// Fetch department info
$dept_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
$dept_stmt->bind_param("i", $department_id);
$dept_stmt->execute();
$dept_result = $dept_stmt->get_result()->fetch_assoc();
$department_name = $dept_result['department_name'] ?? "Unknown";
$dept_stmt->close();

// Format year for database query (e.g., "2024-2025")
$year = $year_input . '-' . ($year_input + 1);
$year_display = $year;

// Cutoff for past failures: before the selected year
$year_cutoff = intval($year_input);

function failedSecondTrial($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $cid = (int)$course['course_id'];

        $first_attempt_data = $conn->query(" 
            SELECT 
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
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
        ")->fetch_assoc();

        $g1 = normScore($first_attempt_data['total'] ?? 0);
        $absent_1st = (int)($first_attempt_data['absent_1st'] ?? 0);
        $failed_first = ($absent_1st || $g1 < 50);

        if (!$failed_first) {
            continue;
        }

        $attempt_data = $conn->query(" 
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
              AND gc.category_name = 'Final Exam 2nd Attempt'
        ")->fetch_assoc();

        if (!$attempt_data) {
            continue;
        }

        $attempt = $attempt_data['grade'];
        $absent_2nd = (int)($attempt_data['absent_2nd'] ?? 0);

        if ($absent_2nd) {
            return true;
        }

        $prefinal = $conn->query(" 
            SELECT SUM(g.grade) AS prefinal
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
              AND (
                     (LOWER(gc.category_name) LIKE '%midterm%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                  OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) NOT LIKE '%2%')
              )
        ")->fetch_assoc()['prefinal'] ?? 0;

        $second_total = normScore($prefinal + (float)$attempt);
        if ($second_total < 50) {
            return true;
        }
    }

    return false;
}

// Fetch courses
$courses = [];
$total_ects = 0.0;
$course_stmt = $conn->prepare("SELECT * FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
$course_stmt->bind_param("isi", $department_id, $year, $semester);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $total_ects += (float)$row['ects'];
    $courses[] = $row;
}
$course_stmt->close();

// Fetch conditioned students
$students = [];

// First, get students with past failures before the selected year
$candidate_student_ids = [];
$past_sql = "
    SELECT DISTINCT s.student_id
    FROM students s
    JOIN grades g ON s.student_id = g.student_id
    JOIN grade_categories gc ON g.category_id = gc.category_id
    JOIN courses c ON g.course_id = c.course_id
        WHERE s.department_id = '$department_id'
            AND CAST(LEFT(c.year,4) AS UNSIGNED) = $year_cutoff
            AND c.semester = '$semester'
    GROUP BY s.student_id, c.course_id
    HAVING (MAX(g.absent_1st) = 1) OR (SUM(CASE WHEN LOWER(gc.category_name) NOT LIKE '%attempt%' THEN COALESCE(g.grade, 0) ELSE 0 END) < 50)
";
$past_result = $conn->query($past_sql);
while ($row = $past_result->fetch_assoc()) {
    $candidate_student_ids[] = (int)$row['student_id'];
}

// Also include students who already have 3rd/4th-attempt records for the selected year/semester.
$attempt_sql = "
    SELECT DISTINCT s.student_id
    FROM students s
    JOIN grades g ON s.student_id = g.student_id
    JOIN grade_categories gc ON g.category_id = gc.category_id
    JOIN courses c ON g.course_id = c.course_id
    WHERE s.department_id = '$department_id'
      AND c.year = '$year'
      AND c.semester = '$semester'
      AND LOWER(gc.category_name) LIKE '%final%'
      AND (
            LOWER(gc.category_name) LIKE '%3rd%'
         OR LOWER(gc.category_name) LIKE '%third%'
         OR LOWER(gc.category_name) LIKE '%4th%'
         OR LOWER(gc.category_name) LIKE '%fourth%'
      )
      AND (COALESCE(g.grade, 0) <> 0 OR COALESCE(g.absent_1st, 0) = 1 OR COALESCE(g.absent_2nd, 0) = 1)
";
$attempt_result = $conn->query($attempt_sql);
while ($row = $attempt_result->fetch_assoc()) {
    $candidate_student_ids[] = (int)$row['student_id'];
}

$candidate_student_ids = array_values(array_unique($candidate_student_ids));

if (!empty($candidate_student_ids)) {
    $student_ids_str = implode(',', $candidate_student_ids);

    // Fetch all students who failed in past years for selected department
    $students_result = $conn->query("
        SELECT DISTINCT s.*
        FROM students s
        WHERE s.student_id IN ($student_ids_str)
          AND s.department_id = '$department_id'
        ORDER BY s.full_name ASC
    ");
} else {
    $students_result = null;
}

if ($students_result) {
    while ($row = $students_result->fetch_assoc()) {
        $students[] = $row;
    }

    $students = array_values(array_filter($students, function ($student) use ($conn, $courses) {
        return failedSecondTrial($conn, $student['student_id'], $courses)
            || hasThirdOrFourthAttempt($conn, $student['student_id'], $courses);
    }));
}

// ---- Examination Committee (latest available from DB) ----
$committee = [];
$committee_meta = null;

$latest_same_semester_stmt = $conn->prepare("
    SELECT year, semester
    FROM examination_committee
    WHERE semester = ?
    ORDER BY year DESC
    LIMIT 1
");
$latest_same_semester_stmt->bind_param("i", $semester);
$latest_same_semester_stmt->execute();
$latest_same_semester = $latest_same_semester_stmt->get_result()->fetch_assoc();
$latest_same_semester_stmt->close();

if ($latest_same_semester) {
    $committee_meta = $latest_same_semester;
} else {
    $latest_committee_stmt = $conn->prepare("
        SELECT year, semester
        FROM examination_committee
        ORDER BY year DESC, semester DESC
        LIMIT 1
    ");
    $latest_committee_stmt->execute();
    $committee_meta = $latest_committee_stmt->get_result()->fetch_assoc();
    $latest_committee_stmt->close();
}

if ($committee_meta) {
    $committee_year = (string)$committee_meta['year'];
    $committee_semester = (int)$committee_meta['semester'];

    $cm_stmt = $conn->prepare("
        SELECT name, position
        FROM examination_committee
        WHERE year = ? AND semester = ?
        ORDER BY (position = 'Head of Committee') DESC, name ASC
    ");
    $cm_stmt->bind_param("si", $committee_year, $committee_semester);
    $cm_stmt->execute();
    $cm_res = $cm_stmt->get_result();
    while ($r = $cm_res->fetch_assoc()) {
        $committee[] = $r;
    }
    $cm_stmt->close();
}

// Initialize PDF
$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);

// Disable the default header and header line
$pdf->setPrintHeader(false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Conditioned Pass Report");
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
// Use modal value for header year text; fallback to computed default
$year_display = $academic_year_text !== '' ? $academic_year_text : $year;
$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 10, "Conditioned Pass Board – $department_name – Year $year_display – Semester $semester", 0, 1, 'C');

// ======== COLUMN WIDTHS (PERCENTAGES) ========
// Goal: make Student Name big, and Rank + Student ID + every grade + Total + Average smaller
$course_count = max(1, count($courses)); // avoid division by zero

// Baseline targets (feel free to tweak these numbers)
$w_rank   = 5.0;
$w_sid    = 10.0;
$w_total  = 7.0;
$w_avg    = 7.0;
$w_name_target = 30.0;     // desired big name column
$w_grade_min   = 4.0;      // minimum per-grade width
$w_grade_max   = 7.0;      // maximum per-grade width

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
    $reduce_sid = max(0.0, $w_sid - 7.0);
    $w_sid -= $reduce_sid;
    $w_name += $reduce_sid;

    // If still too small, nibble a little from total/avg equally (to min 6 each)
    if ($w_name < 18.0) {
        $reduce_total = max(0.0, $w_total - 6.0);
        $reduce_avg   = max(0.0, $w_avg   - 6.0);
        $delta = min($reduce_total + $reduce_avg, 18.0 - $w_name);
        // split reduction between total & avg
        $take_total = min($reduce_total, $delta / 2.0);
        $take_avg   = min($reduce_avg,   $delta - $take_total);
        $w_total -= $take_total;
        $w_avg   -= $take_avg;
        $w_name  += ($take_total + $take_avg);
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
.red { background-color: #dc3545; color: white; }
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
        . htmlspecialchars($c['course_name']) . '<br/>(ECTS: ' . (int)$c['ects'] . ')</th>';
}
$html .= '<th class="center small" style="width:' . $fmt($w_total) . '">Total</th>';
$html .= '<th class="center small" style="width:' . $fmt($w_avg) . '">Average</th>';
$html .= '</tr></thead><tbody>';

// Rank logic
$student_ranks   = [];
$fail_any_1st    = 0;
$fail_any_2nd    = 0;
$pass_all        = 0;
$class_averages  = [];

foreach ($students as $student) {
    $sum_weighted    = 0.0;
    $grades          = [];   // 2nd attempt per course (normalized)
    $extra_attempt_grades_3rd = [];
    $extra_attempt_grades_4th = [];
    $extra_3rd_sum_weighted = 0.0;
    $extra_4th_sum_weighted = 0.0;
    $has_failed_1st  = false;
    $has_failed_2nd  = false;
    $second_attempt  = false;
    $show_3rd_row = false;
    $show_4th_row = false;
    $extra_3rd_failed = false;
    $extra_4th_failed = false;

    foreach ($courses as $course) {
        $cid  = $course['course_id'];
        $ects = (float)$course['ects'];

        // First attempt total (midterm + daily + final)
        $first_attempt_data = $conn->query("
            SELECT 
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '{$student['student_id']}'
              AND g.course_id   = '$cid'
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
        ")->fetch_assoc();

        $g1 = $first_attempt_data['total'] ?? 0;
        $absent_1st = $first_attempt_data['absent_1st'] ?? 0;
        $g1 = normScore($g1);

        if ($absent_1st) {
            $has_failed_1st = true;
        } else {
            if ($g1 < 50) {
                $has_failed_1st = true;
            }
        }

        // Attempt grade and absent status
        $attempt_data = $conn->query("
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '{$student['student_id']}'
              AND g.course_id   = '$cid'
              AND gc.category_name = 'Final Exam 2nd Attempt'
        ")->fetch_assoc();

        $attempt = $attempt_data['grade'] ?? null;
        $absent_2nd = $attempt_data['absent_2nd'] ?? 0;

        $grade_to_use = $absent_1st ? 0 : (is_numeric($g1) ? $g1 : 0);

        $failed_first = ($absent_1st || (is_numeric($g1) && $g1 < 50));

        if ($failed_first && $attempt !== null) {
            $second_attempt = true;

            $prefinal = $conn->query("
                SELECT SUM(g.grade) AS prefinal
                FROM grades g
                JOIN grade_categories gc ON g.category_id = gc.category_id
                WHERE g.student_id = '{$student['student_id']}'
                  AND g.course_id   = '$cid'
                  AND (
                         (LOWER(gc.category_name) LIKE '%midterm%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                      OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                  )
            ")->fetch_assoc()['prefinal'] ?? 0;

            $prefinal = normScore($prefinal);

            if ($absent_2nd) {
                // Absent in 2nd attempt
                $grade_to_use = 0;
                $grades[$cid] = 'Absent';
                $has_failed_2nd = true;
            } else {
                $grade_to_use = normScore($prefinal + (float)$attempt);
                $grades[$cid] = $grade_to_use;
                if ($grade_to_use < 50) $has_failed_2nd = true;
            }
        } else {
            // No second attempt, use first attempt
            $grades[$cid] = $absent_1st ? "Absent" : $g1;
        }

        $sum_weighted += (is_numeric($grade_to_use) ? $grade_to_use : 0) * $ects;

        $extra_attempt_data = $conn->query(" 
            SELECT
                SUM(CASE
                    WHEN LOWER(gc.category_name) LIKE '%midterm2%'
                    THEN COALESCE(g.grade, 0)
                    ELSE 0
                END) AS midterm2,
                SUM(CASE
                    WHEN LOWER(gc.category_name) LIKE '%daily activities2%'
                      OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%')
                    THEN COALESCE(g.grade, 0)
                    ELSE 0
                END) AS daily2,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%')
                    THEN g.grade
                END) AS final3rd,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%')
                    THEN g.absent_1st
                END) AS absent3rd,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%')
                    THEN g.grade
                END) AS final4th,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%')
                    THEN g.absent_2nd
                END) AS absent4th
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '{$student['student_id']}'
              AND g.course_id   = '$cid'
        ")->fetch_assoc();

        if ($extra_attempt_data) {
            $prefinal2 = normScore((float)($extra_attempt_data['midterm2'] ?? 0) + (float)($extra_attempt_data['daily2'] ?? 0));

            if ((int)($extra_attempt_data['absent3rd'] ?? 0) === 1 || $extra_attempt_data['final3rd'] !== null) {
                $show_3rd_row = true;
                if ((int)($extra_attempt_data['absent3rd'] ?? 0) === 1) {
                    $extra_attempt_grades_3rd[$cid] = 'Absent';
                    $extra_3rd_failed = true;
                } else {
                    $val3 = normScore($prefinal2 + (float)$extra_attempt_data['final3rd']);
                    $extra_attempt_grades_3rd[$cid] = $val3;
                    if ($val3 < 50) $extra_3rd_failed = true;
                }
                $extra_3rd_sum_weighted += (is_numeric($extra_attempt_grades_3rd[$cid]) ? $extra_attempt_grades_3rd[$cid] : 0) * $ects;
            }

            if ((int)($extra_attempt_data['absent4th'] ?? 0) === 1 || $extra_attempt_data['final4th'] !== null) {
                $show_4th_row = true;
                if ((int)($extra_attempt_data['absent4th'] ?? 0) === 1) {
                    $extra_attempt_grades_4th[$cid] = 'Absent';
                    $extra_4th_failed = true;
                } else {
                    $val4 = normScore($prefinal2 + (float)$extra_attempt_data['final4th']);
                    $extra_attempt_grades_4th[$cid] = $val4;
                    if ($val4 < 50) $extra_4th_failed = true;
                }
                $extra_4th_sum_weighted += (is_numeric($extra_attempt_grades_4th[$cid]) ? $extra_attempt_grades_4th[$cid] : 0) * $ects;
            }
        }
    }

    $average = $total_ects > 0 ? normScore($sum_weighted / $total_ects) : 0.00;
    $class_averages[] = $average;

    if (!$has_failed_1st) $pass_all++;
    if ($has_failed_1st)  $fail_any_1st++;
    if ($has_failed_1st && $has_failed_2nd) $fail_any_2nd++;

    $entry = [
        'student'        => $student,
        'grades'         => $grades,
        'total'          => normScore($sum_weighted),
        'average'        => $average,
        'second_attempt' => $second_attempt,
        'failed_both'    => $has_failed_1st && $has_failed_2nd,
    ];

    if ($show_3rd_row) {
        $entry['extra_row_3rd'] = [
            'grades'  => $extra_attempt_grades_3rd,
            'failed'  => $extra_3rd_failed,
        ];
    }
    if ($show_4th_row) {
        $entry['extra_row_4th'] = [
            'grades'  => $extra_attempt_grades_4th,
            'failed'  => $extra_4th_failed,
        ];
    }

    $student_ranks[] = $entry;
}

usort($student_ranks, fn($a, $b) => $b['average'] <=> $a['average']);
$rank = 1;

foreach ($student_ranks as $entry) {
    $student      = $entry['student'];
    $grades       = $entry['grades'];
    $total        = $entry['total'];
    $average      = $entry['average'];
    $failed_both  = $entry['failed_both'];
    $row_style = ($failed_both ? ' class="red"' : '');

    // Row: 2nd Attempt
    $html .= '<tr>';
    $html .= '<td class="center small" style="width:' . $fmt($w_rank) . '">-</td>';
    $html .= '<td class="center small" style="width:' . $fmt($w_sid) . '">' . htmlspecialchars($student['student_id']) . '</td>';
    $html .= '<td class="small" style="width:' . $fmt($w_name) . '">' . htmlspecialchars($student['full_name']) . ' (2nd)</td>';

    foreach ($courses as $c) {
        $v = $grades[$c['course_id']] ?? 0.0;
        $fail = (is_numeric($v) && $v < 50) || $v === "Absent";
        $html .= '<td class="center small' . ($fail ? ' red' : '') . '" style="width:' . $fmt($w_grade) . '">' 
            . (is_numeric($v) ? number_format($v, 2) : $v) . '</td>';
    }
    $html .= '<td' . $row_style . ' class="center small" style="width:' . $fmt($w_total) . '"><b>' . number_format($total, 2) . '</b></td>';
    $html .= '<td' . $row_style . ' class="center small" style="width:' . $fmt($w_avg) . '"><b>' . number_format($average, 2) . '</b></td>';
    $html .= '</tr>';

    if (!empty($entry['extra_row_3rd'])) {
        $html .= '<tr>';
        $html .= '<td class="center small" style="width:' . $fmt($w_rank) . '">-</td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_sid) . '">' . htmlspecialchars($student['student_id']) . '</td>';
        $html .= '<td class="small" style="width:' . $fmt($w_name) . '">' . htmlspecialchars($student['full_name']) . ' (3rd)</td>';

        foreach ($courses as $c) {
            $v = $entry['extra_row_3rd']['grades'][$c['course_id']] ?? '';
            $fail = (is_numeric($v) && $v < 50) || $v === "Absent";
            $cell = $v === '' ? '-' : (is_numeric($v) ? number_format($v, 2) : $v);
            $html .= '<td class="center small' . ($fail ? ' red' : '') . '" style="width:' . $fmt($w_grade) . '">' . $cell . '</td>';
        }
        $html .= '<td class="center small" style="width:' . $fmt($w_total) . '"><b>-</b></td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_avg) . '"><b>-</b></td>';
        $html .= '</tr>';
    }

    if (!empty($entry['extra_row_4th'])) {
        $html .= '<tr>';
        $html .= '<td class="center small" style="width:' . $fmt($w_rank) . '">-</td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_sid) . '">' . htmlspecialchars($student['student_id']) . '</td>';
        $html .= '<td class="small" style="width:' . $fmt($w_name) . '">' . htmlspecialchars($student['full_name']) . ' (4th)</td>';

        foreach ($courses as $c) {
            $v = $entry['extra_row_4th']['grades'][$c['course_id']] ?? '';
            $fail = (is_numeric($v) && $v < 50) || $v === "Absent";
            $cell = $v === '' ? '-' : (is_numeric($v) ? number_format($v, 2) : $v);
            $html .= '<td class="center small' . ($fail ? ' red' : '') . '" style="width:' . $fmt($w_grade) . '">' . $cell . '</td>';
        }
        $html .= '<td class="center small" style="width:' . $fmt($w_total) . '"><b>-</b></td>';
        $html .= '<td class="center small" style="width:' . $fmt($w_avg) . '"><b>-</b></td>';
        $html .= '</tr>';
    }

    $rank++;
}

$html .= '</tbody></table><br><br>';

// Stats
$total_students = count($students);
$avg            = $total_students ? normScore(array_sum($class_averages) / $total_students) : 0.00;
$pass_ratio     = $total_students > 0 ? normScore(($pass_all / $total_students) * 100) : 0.00;
$fail1_ratio    = $total_students > 0 ? normScore(($fail_any_1st / $total_students) * 100) : 0.00;
$fail2_ratio    = $total_students > 0 ? normScore(($fail_any_2nd / $total_students) * 100) : 0.00;
$max_avg        = $class_averages ? max($class_averages) : 0.00;
$min_avg        = $class_averages ? min($class_averages) : 0.00;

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
        . htmlspecialchars((string)$year_input) . ' – Semester ' . htmlspecialchars((string)$semester) . '.</td></tr>';
}

$committee_heading = 'Examination Committee';
if ($committee_meta) {
    $committee_heading .= ' (' . htmlspecialchars((string)$committee_meta['year']) . ' - Semester ' . htmlspecialchars((string)$committee_meta['semester']) . ')';
}

$html .= <<<EOT
<h4>{$committee_heading}</h4>
<table border="1" cellpadding="4" style="width:100%; table-layout:fixed;">
<tr><th style="width:60%">Name</th><th style="width:25%">Role</th><th style="width:15%">Signature</th></tr>
$committee_rows
</table>
EOT;

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Conditioned_Pass_$department_name.pdf", 'I');

?>
