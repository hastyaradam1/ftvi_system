<?php
require_once 'tcpdf/tcpdf.php';

session_start();

if (!isset($_SESSION['user_id']) || !in_array((int) $_SESSION['role_id'], [1, 6], true)) {
    header('Location: index.php');
    exit();
}

include 'db_connection.php';

function norm_report_pdf_score($value)
{
    return round((float) $value, 2);
}

function get_conditioned_courses_report_pdf($conn, $student_id, $courses)
{
    $conditioned_courses = [];
    $failed_first_count = 0;
    $failed_second_count = 0;
    $weighted_sum = 0.0;
    $ects_sum = 0.0;

    foreach ($courses as $course) {
        $course_id = (int) $course['course_id'];
        $ects = (float) ($course['ects'] ?? 0);

        $first_attempt_data = $conn->query("
            SELECT
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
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

        $first_total = norm_report_pdf_score($first_attempt_data['total'] ?? 0);
        $absent_first = (int) ($first_attempt_data['absent_1st'] ?? 0);
        $failed_first = $absent_first || $first_total < 50;

        if ($failed_first) {
            $failed_first_count++;
        }

        $attempt_data = $conn->query("
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
              AND gc.category_name = 'Final Exam 2nd Attempt'
        ")->fetch_assoc();

        $second_attempt_grade = $attempt_data['grade'] ?? null;
        $absent_second = (int) ($attempt_data['absent_2nd'] ?? 0);
        $final_grade = $absent_first ? 0 : $first_total;
        $failed_second = false;

        if ($failed_first && $second_attempt_grade !== null) {
            $prefinal = $conn->query("
                SELECT SUM(g.grade) AS prefinal
                FROM grades g
                JOIN grade_categories gc ON g.category_id = gc.category_id
                WHERE g.student_id = '$student_id'
                  AND g.course_id = '$course_id'
                  AND (
                        (LOWER(gc.category_name) LIKE '%midterm%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                     OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                  )
            ")->fetch_assoc()['prefinal'] ?? 0;

            if ($absent_second) {
                $final_grade = 0;
                $failed_second = true;
            } else {
                $final_grade = norm_report_pdf_score($prefinal + (float) $second_attempt_grade);
                $failed_second = $final_grade < 50;
            }
        }

        $extra_passed = false;
        $has_failed_extra = false;
        $extra_data = $conn->query("
            SELECT
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm2%' THEN g.grade ELSE 0 END), 0) AS midterm2,
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily activities2%' OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%') THEN g.grade ELSE 0 END), 0) AS daily2,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.grade END) AS final3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.absent_1st END) AS absent3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.grade END) AS final4th,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.absent_2nd END) AS absent4th
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
        ")->fetch_assoc();

        if ($extra_data) {
            $prefinal2 = norm_report_pdf_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th) {
                if ((int) ($extra_data['absent4th'] ?? 0) === 1) {
                    $has_failed_extra = true;
                } else {
                    $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
                    if ($extra_total < 50) {
                        $has_failed_extra = true;
                    } else {
                        $extra_passed = true;
                    }
                }
            } elseif ($has_3rd) {
                if ((int) ($extra_data['absent3rd'] ?? 0) === 1) {
                    $has_failed_extra = true;
                } else {
                    $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
                    if ($extra_total < 50) {
                        $has_failed_extra = true;
                    } else {
                        $extra_passed = true;
                    }
                }
            }
        }

        if ($failed_second) {
            $failed_second_count++;
        }

        if (!$extra_passed && ($failed_second || $has_failed_extra)) {
            $conditioned_courses[] = [
                'course_name' => $course['course_name'],
                'course_id' => $course_id,
                'failed_first' => $failed_first,
                'failed_second' => $failed_second,
                'first_total' => $absent_first ? 'Absent' : $first_total,
                'second_total' => $failed_first
                    ? ($absent_second ? 'Absent' : ($second_attempt_grade !== null ? $final_grade : '-'))
                    : '-',
                'extra_attempt' => $has_failed_extra ? 'Yes' : 'No',
                'ects' => $ects,
            ];
        }

        $weighted_sum += (is_numeric($final_grade) ? (float) $final_grade : 0.0) * $ects;
        $ects_sum += $ects;
    }

    $average = $ects_sum > 0 ? round($weighted_sum / $ects_sum, 2) : 0;

    return [
        'courses' => $conditioned_courses,
        'failed_first_count' => $failed_first_count,
        'failed_second_count' => $failed_second_count,
        'average' => $average,
    ];
}

function student_failed_second_trial_report_pdf($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $course_id = (int) $course['course_id'];

        $first_attempt_data = $conn->query("
            SELECT
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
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

        $first_total = norm_report_pdf_score($first_attempt_data['total'] ?? 0);
        $absent_first = (int) ($first_attempt_data['absent_1st'] ?? 0);
        $failed_first = $absent_first || $first_total < 50;

        if (!$failed_first) {
            continue;
        }

        $attempt_data = $conn->query("
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
              AND gc.category_name = 'Final Exam 2nd Attempt'
        ")->fetch_assoc();

        if (!$attempt_data) {
            continue;
        }

        $absent_second = (int) ($attempt_data['absent_2nd'] ?? 0);

        $extra_data = $conn->query("
            SELECT
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm2%' THEN g.grade ELSE 0 END), 0) AS midterm2,
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily activities2%' OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%') THEN g.grade ELSE 0 END), 0) AS daily2,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.grade END) AS final3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.absent_1st END) AS absent3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.grade END) AS final4th,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.absent_2nd END) AS absent4th
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
        ")->fetch_assoc();

        $extra_passed = false;
        if ($extra_data) {
            $prefinal2 = norm_report_pdf_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th && (int) ($extra_data['absent4th'] ?? 0) !== 1) {
                $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
                if ($extra_total >= 50) {
                    $extra_passed = true;
                }
            } elseif ($has_3rd && (int) ($extra_data['absent3rd'] ?? 0) !== 1) {
                $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
                if ($extra_total >= 50) {
                    $extra_passed = true;
                }
            }
        }

        if ($extra_passed) {
            continue;
        }

        if ($absent_second) {
            return true;
        }

        $prefinal = $conn->query("
            SELECT SUM(g.grade) AS prefinal
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
              AND (
                    (LOWER(gc.category_name) LIKE '%midterm%' AND LOWER(gc.category_name) NOT LIKE '%2%')
                 OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) NOT LIKE '%2%')
              )
        ")->fetch_assoc()['prefinal'] ?? 0;

        $second_total = norm_report_pdf_score($prefinal + (float) $attempt_data['grade']);
        if ($second_total < 50) {
            return true;
        }
    }

    return false;
}

function student_has_third_or_fourth_attempt_report_pdf($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $course_id = (int) $course['course_id'];

        $extra_data = $conn->query("
            SELECT
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm2%' THEN g.grade ELSE 0 END), 0) AS midterm2,
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily activities2%' OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%') THEN g.grade ELSE 0 END), 0) AS daily2,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.grade END) AS final3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN g.absent_1st END) AS absent3rd,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.grade END) AS final4th,
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN g.absent_2nd END) AS absent4th
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$course_id'
        ")->fetch_assoc();

        if ($extra_data) {
            $prefinal2 = norm_report_pdf_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th) {
                if ((int) ($extra_data['absent4th'] ?? 0) === 1) {
                    return true;
                }
                $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
                if ($extra_total < 50) {
                    return true;
                }
            } elseif ($has_3rd) {
                if ((int) ($extra_data['absent3rd'] ?? 0) === 1) {
                    return true;
                }
                $extra_total = norm_report_pdf_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
                if ($extra_total < 50) {
                    return true;
                }
            }
        }
    }

    return false;
}

$department_id = $_GET['department_id'] ?? $_POST['department_id'] ?? '';
$year_input = (int) ($_GET['year'] ?? $_POST['year'] ?? date('Y'));
$semester = (int) ($_GET['semester'] ?? $_POST['semester'] ?? 1);
$year = $year_input . '-' . ($year_input + 1);
$year_cutoff = $year_input;

if ($department_id === '') {
    die('Department is required.');
}

$department_name = '';
$courses = [];
$students = [];
$report_rows = [];
$module_summary = [];

$dept_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
$dept_stmt->bind_param("i", $department_id);
$dept_stmt->execute();
$dept_stmt->bind_result($department_name);
$dept_stmt->fetch();
$dept_stmt->close();

if ($department_name === '') {
    die('Department not found.');
}

$courses_result = $conn->query("SELECT * FROM courses WHERE department_id = '" . (int) $department_id . "' AND year = '" . $conn->real_escape_string($year) . "' AND semester = '" . (int) $semester . "'");
while ($row = $courses_result->fetch_assoc()) {
    $courses[] = $row;
}

$candidate_student_ids = [];

$past_sql = "
    SELECT DISTINCT s.student_id
    FROM students s
    JOIN grades g ON s.student_id = g.student_id
    JOIN grade_categories gc ON g.category_id = gc.category_id
    JOIN courses c ON g.course_id = c.course_id
    WHERE s.department_id = '" . (int) $department_id . "'
      AND CAST(LEFT(c.year,4) AS UNSIGNED) = " . (int) $year_cutoff . "
      AND c.semester = '" . (int) $semester . "'
    GROUP BY s.student_id, c.course_id
    HAVING (MAX(g.absent_1st) = 1)
       OR (SUM(CASE
                WHEN LOWER(gc.category_name) NOT LIKE '%2nd%'
                 AND LOWER(gc.category_name) NOT LIKE '%second%'
                 AND LOWER(gc.category_name) NOT LIKE '%attempt%'
                 AND LOWER(gc.category_name) NOT LIKE '%3rd%'
                 AND LOWER(gc.category_name) NOT LIKE '%third%'
                 AND LOWER(gc.category_name) NOT LIKE '%4th%'
                 AND LOWER(gc.category_name) NOT LIKE '%fourth%'
                 AND LOWER(gc.category_name) NOT LIKE '%midterm2%'
                 AND LOWER(gc.category_name) NOT LIKE '%daily activities2%'
                 AND NOT (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%')
                THEN COALESCE(g.grade, 0)
                ELSE 0
           END) < 50)
";
$past_result = $conn->query($past_sql);
while ($row = $past_result->fetch_assoc()) {
    $candidate_student_ids[] = (int) $row['student_id'];
}

$attempt_sql = "
    SELECT DISTINCT s.student_id
    FROM students s
    JOIN grades g ON s.student_id = g.student_id
    JOIN grade_categories gc ON g.category_id = gc.category_id
    JOIN courses c ON g.course_id = c.course_id
    WHERE s.department_id = '" . (int) $department_id . "'
      AND c.year = '" . $conn->real_escape_string($year) . "'
      AND c.semester = '" . (int) $semester . "'
      AND LOWER(gc.category_name) LIKE '%final%'
      AND (
            LOWER(gc.category_name) LIKE '%3rd%'
         OR LOWER(gc.category_name) LIKE '%third%'
         OR LOWER(gc.category_name) LIKE '%4th%'
         OR LOWER(gc.category_name) LIKE '%fourth%'
      )
       AND (g.grade IS NOT NULL OR g.absent_1st = 1 OR g.absent_2nd = 1)
";
$attempt_result = $conn->query($attempt_sql);
while ($row = $attempt_result->fetch_assoc()) {
    $candidate_student_ids[] = (int) $row['student_id'];
}

$candidate_student_ids = array_values(array_unique($candidate_student_ids));

if (!empty($candidate_student_ids)) {
    $student_ids_str = implode(',', $candidate_student_ids);
    $students_result = $conn->query("
        SELECT DISTINCT s.*
        FROM students s
        WHERE s.student_id IN ($student_ids_str)
          AND s.department_id = '" . (int) $department_id . "'
        ORDER BY s.full_name ASC
    ");

    while ($row = $students_result->fetch_assoc()) {
        $students[] = $row;
    }

    $students = array_values(array_filter($students, function ($student) use ($conn, $courses) {
        return student_failed_second_trial_report_pdf($conn, $student['student_id'], $courses)
            || student_has_third_or_fourth_attempt_report_pdf($conn, $student['student_id'], $courses);
    }));

    foreach ($students as $student) {
        $summary = get_conditioned_courses_report_pdf($conn, $student['student_id'], $courses);
        $report_rows[] = [
            'student_id' => $student['student_id'],
            'full_name' => $student['full_name'],
            'conditioned_count' => count($summary['courses']),
            'failed_first_count' => $summary['failed_first_count'],
            'failed_second_count' => $summary['failed_second_count'],
            'average' => $summary['average'],
            'conditioned_courses' => implode(', ', array_map(function ($course) {
                return $course['course_name'];
            }, $summary['courses'])),
        ];

        foreach ($summary['courses'] as $course_summary) {
            $course_key = (int) $course_summary['course_id'];

            if (!isset($module_summary[$course_key])) {
                $module_summary[$course_key] = [
                    'course_name' => $course_summary['course_name'],
                    'conditioned_count' => 0,
                    'students' => [],
                ];
            }

            $module_summary[$course_key]['conditioned_count']++;
            $module_summary[$course_key]['students'][] = [
                'student_id' => $student['student_id'],
                'full_name' => $student['full_name'],
            ];
        }
    }
}

uasort($module_summary, function ($left, $right) {
    return strcasecmp($left['course_name'], $right['course_name']);
});

$total_students = count($report_rows);
$total_failed_in_department = array_sum(array_column($module_summary, 'conditioned_count'));

$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle('Conditioned Pass Report');
$pdf->SetMargins(8, 8, 8);
$pdf->SetAutoPageBreak(true, 8);
$pdf->AddPage();

$pdf->SetFont('helvetica', 'B', 14);
$pdf->Cell(0, 7, 'Conditioned Pass Report', 0, 1, 'C');
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(0, 5, $department_name . ' | ' . $year . ' | Semester ' . $semester, 0, 1, 'C');
$pdf->Ln(3);

function report_pdf_ensure_space($pdf, $needed_height)
{
    $bottom_limit = $pdf->getPageHeight() - $pdf->getBreakMargin();
    if (($pdf->GetY() + $needed_height) > $bottom_limit) {
        $pdf->AddPage();
    }
}

function report_pdf_draw_section_title($pdf, $title)
{
    report_pdf_ensure_space($pdf, 10);
    $pdf->Ln(1);
    $pdf->SetFillColor(30, 64, 175);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 9.5);
    $pdf->Cell(0, 6, $title, 0, 1, 'L', true);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Ln(1);
}

function report_pdf_draw_metric_card($pdf, $x, $y, $w, $h, $label, $value, $fillColor)
{
    [$r, $g, $b] = $fillColor;
    $pdf->SetFillColor($r, $g, $b);
    $pdf->SetDrawColor(203, 213, 225);
    $pdf->RoundedRect($x, $y, $w, $h, 2.5, '1111', 'DF');
    $pdf->SetXY($x + 3, $y + 2);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell($w - 6, 4, $label, 0, 1, 'L', false);
    $pdf->SetXY($x + 3, $y + 7);
    $pdf->SetFont('helvetica', 'B', 15);
    $pdf->SetTextColor(15, 23, 42);
    $pdf->Cell($w - 6, 6, (string) $value, 0, 1, 'L', false);
    $pdf->SetTextColor(0, 0, 0);
}

function report_pdf_draw_summary_table($pdf, $module_summary, $total_failed_in_department)
{
    $left = 8;
    $widths = [14, 180, 55];

    report_pdf_draw_section_title($pdf, 'Per Module Conditioned Summary');
    report_pdf_ensure_space($pdf, 16);

    $pdf->SetFont('helvetica', 'B', 8.5);
    $pdf->SetFillColor(241, 245, 249);
    $pdf->SetDrawColor(203, 213, 225);
    $pdf->SetTextColor(31, 41, 55);
    $pdf->SetX($left);
    $pdf->Cell($widths[0], 7, '#', 1, 0, 'C', true);
    $pdf->Cell($widths[1], 7, 'Module Name', 1, 0, 'L', true);
    $pdf->Cell($widths[2], 7, 'Conditioned Students', 1, 1, 'C', true);

    $pdf->SetFont('helvetica', '', 8.5);
    $index = 1;
    foreach ($module_summary as $module) {
        report_pdf_ensure_space($pdf, 7);
        $rowY = $pdf->GetY();
        $moduleName = $module['course_name'];
        $nameHeight = max(7, $pdf->getStringHeight($widths[1], $moduleName, false, true, '', 1));

        $pdf->SetX($left);
        $pdf->Cell($widths[0], $nameHeight, (string) $index++, 1, 0, 'C', false);
        $pdf->MultiCell($widths[1], $nameHeight, $moduleName, 1, 'L', false, 0, '', '', true, 0, false, true, $nameHeight, 'M');
        $pdf->Cell($widths[2], $nameHeight, (string) ((int) $module['conditioned_count']), 1, 1, 'C', false);

        if ($pdf->GetY() < $rowY + $nameHeight) {
            $pdf->SetY($rowY + $nameHeight);
        }
    }

    $pdf->SetFont('helvetica', 'B', 8.5);
    $pdf->SetFillColor(248, 250, 252);
    $pdf->SetX($left);
    $pdf->Cell($widths[0] + $widths[1], 7, 'Total Conditioned', 1, 0, 'R', true);
    $pdf->Cell($widths[2], 7, (string) ((int) $total_failed_in_department), 1, 1, 'C', true);
}

function report_pdf_estimate_module_box_height($pdf, $module, $columnWidth)
{
    $titleHeight = max(5, $pdf->getStringHeight($columnWidth - 6, $module['course_name'], false, true, '', 1));
    $studentLines = max(1, count($module['students']));
    return 6 + $titleHeight + 5 + ($studentLines * 4.5) + 4;
}

function report_pdf_draw_student_module_box($pdf, $module, $x, $y, $w)
{
    $padding = 3;
    $height = report_pdf_estimate_module_box_height($pdf, $module, $w);

    $pdf->SetDrawColor(203, 213, 225);
    $pdf->SetFillColor(255, 255, 255);
    $pdf->RoundedRect($x, $y, $w, $height, 2, '1111', 'DF');

    $pdf->SetXY($x + $padding, $y + 2);
    $pdf->SetFont('helvetica', 'B', 8.5);
    $pdf->SetTextColor(17, 24, 39);
    $pdf->MultiCell($w - ($padding * 2), 4, $module['course_name'], 0, 'L', false, 1);

    $pdf->SetX($x + $padding);
    $pdf->SetFont('helvetica', '', 7.5);
    $pdf->SetTextColor(71, 85, 105);
    $pdf->Cell($w - ($padding * 2), 4, 'Conditioned Students: ' . (int) $module['conditioned_count'], 0, 1, 'L', false);

    $pdf->SetFont('helvetica', '', 7.8);
    $pdf->SetTextColor(15, 23, 42);

    if (empty($module['students'])) {
        $pdf->SetX($x + $padding);
        $pdf->Cell($w - ($padding * 2), 4, 'No conditioned students for this module.', 0, 1, 'L', false);
        return $height;
    }

    $studentIndex = 1;
    foreach ($module['students'] as $student) {
        $pdf->SetX($x + $padding);
        $line = $studentIndex++ . '. ' . $student['full_name'];
        $pdf->MultiCell($w - ($padding * 2), 4, $line, 0, 'L', false, 1);
    }

    return $height;
}

function report_pdf_draw_student_modules_compact($pdf, $module_summary)
{
    report_pdf_draw_section_title($pdf, 'Module-Specific Conditioned Students List');

    $leftMargin = 8;
    $gap = 4;
    $columnWidth = 136;
    $leftX = $leftMargin;
    $rightX = $leftMargin + $columnWidth + $gap;
    $currentColumn = 'left';
    $colY = $pdf->GetY();

    foreach ($module_summary as $module) {
        $boxHeight = report_pdf_estimate_module_box_height($pdf, $module, $columnWidth);
        $neededHeight = $boxHeight + 2;
        $bottomLimit = $pdf->getPageHeight() - $pdf->getBreakMargin();

        if ($currentColumn === 'left') {
            if ($colY + $neededHeight > $bottomLimit) {
                $pdf->AddPage();
                $colY = $pdf->GetY();
            }
            report_pdf_draw_student_module_box($pdf, $module, $leftX, $colY, $columnWidth);
            $leftBottom = $colY + $boxHeight + 2;
            $currentColumn = 'right';
            $pendingBottom = $leftBottom;
        } else {
            $currentMaxY = max($colY, $pendingBottom);
            if ($currentMaxY + $neededHeight > $bottomLimit) {
                $pdf->AddPage();
                $colY = $pdf->GetY();
                $currentColumn = 'left';
                $pendingBottom = $colY;
                $leftBottom = $colY;
                // Draw as left column on the new page
                report_pdf_draw_student_module_box($pdf, $module, $leftX, $colY, $columnWidth);
                $leftBottom = $colY + $boxHeight + 2;
                $currentColumn = 'right';
                $pendingBottom = $leftBottom;
            } else {
                report_pdf_draw_student_module_box($pdf, $module, $rightX, $colY, $columnWidth);
                $rightBottom = $colY + $boxHeight + 2;
                $colY = max($pendingBottom, $rightBottom);
                $pdf->SetY($colY);
                $currentColumn = 'left';
            }
        }
    }
}

$cardY = $pdf->GetY();
report_pdf_draw_metric_card($pdf, 8, $cardY, 135, 16, 'Conditioned Students', $total_students, [239, 246, 255]);
report_pdf_draw_metric_card($pdf, 152, $cardY, 135, 16, 'Total Conditioned (All Modules)', $total_failed_in_department, [255, 247, 237]);
$pdf->SetY($cardY + 20);

if (empty($courses)) {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->SetTextColor(146, 64, 14);
    $pdf->MultiCell(0, 6, 'No courses were found for the selected filters.', 0, 'L', false, 1);
} elseif (empty($report_rows)) {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->SetTextColor(22, 101, 52);
    $pdf->MultiCell(0, 6, 'No conditioned-pass students were found for the selected filters.', 0, 'L', false, 1);
} else {
    report_pdf_draw_summary_table($pdf, $module_summary, $total_failed_in_department);
    report_pdf_draw_student_modules_compact($pdf, $module_summary);
}

$safe_department_name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $department_name);
$pdf->Output('Conditioned_Pass_Report_' . $safe_department_name . '_' . $year_input . '_S' . $semester . '.pdf', 'I');
exit();
