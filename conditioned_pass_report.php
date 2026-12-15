<?php
session_start();

if (!isset($_SESSION['user_id']) || (int) $_SESSION['role_id'] !== 6) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

function norm_report_score($value)
{
    return round((float) $value, 2);
}

function get_conditioned_courses_report($conn, $student_id, $courses)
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

        $first_total = norm_report_score($first_attempt_data['total'] ?? 0);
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
                $final_grade = norm_report_score($prefinal + (float) $second_attempt_grade);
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
            $prefinal2 = norm_report_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th) {
                if ((int) ($extra_data['absent4th'] ?? 0) === 1) {
                    $has_failed_extra = true;
                } else {
                    $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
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
                    $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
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

function student_failed_second_trial_report($conn, $student_id, $courses)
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

        $first_total = norm_report_score($first_attempt_data['total'] ?? 0);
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
            $prefinal2 = norm_report_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th && (int) ($extra_data['absent4th'] ?? 0) !== 1) {
                $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
                if ($extra_total >= 50) {
                    $extra_passed = true;
                }
            } elseif ($has_3rd && (int) ($extra_data['absent3rd'] ?? 0) !== 1) {
                $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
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

        $second_total = norm_report_score($prefinal + (float) $attempt_data['grade']);
        if ($second_total < 50) {
            return true;
        }
    }

    return false;
}

function student_has_third_or_fourth_attempt_report($conn, $student_id, $courses)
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
            $prefinal2 = norm_report_score((float) ($extra_data['midterm2'] ?? 0) + (float) ($extra_data['daily2'] ?? 0));

            $has_4th = $extra_data['final4th'] !== null || (int) ($extra_data['absent4th'] ?? 0) === 1;
            $has_3rd = $extra_data['final3rd'] !== null || (int) ($extra_data['absent3rd'] ?? 0) === 1;

            if ($has_4th) {
                if ((int) ($extra_data['absent4th'] ?? 0) === 1) {
                    return true;
                }
                $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final4th'] ?? 0));
                if ($extra_total < 50) {
                    return true;
                }
            } elseif ($has_3rd) {
                if ((int) ($extra_data['absent3rd'] ?? 0) === 1) {
                    return true;
                }
                $extra_total = norm_report_score($prefinal2 + (float) ($extra_data['final3rd'] ?? 0));
                if ($extra_total < 50) {
                    return true;
                }
            }
        }
    }

    return false;
}

$departments_result = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
$departments = [];
while ($row = $departments_result->fetch_assoc()) {
    $departments[] = $row;
}

$department_id = $_GET['department_id'] ?? $_POST['department_id'] ?? '';
$year_input = (int) ($_GET['year'] ?? $_POST['year'] ?? date('Y'));
$semester = (int) ($_GET['semester'] ?? $_POST['semester'] ?? 1);
$year = $year_input . '-' . ($year_input + 1);
$year_cutoff = $year_input;

$courses = [];
$students = [];
$report_rows = [];
$module_summary = [];
$department_name = '';

if ($department_id !== '') {
    $dept_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
    $dept_stmt->bind_param("i", $department_id);
    $dept_stmt->execute();
    $dept_stmt->bind_result($department_name);
    $dept_stmt->fetch();
    $dept_stmt->close();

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
            return student_failed_second_trial_report($conn, $student['student_id'], $courses)
                || student_has_third_or_fourth_attempt_report($conn, $student['student_id'], $courses);
        }));

        foreach ($students as $student) {
            $summary = get_conditioned_courses_report($conn, $student['student_id'], $courses);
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
}

uasort($module_summary, function ($left, $right) {
    return strcasecmp($left['course_name'], $right['course_name']);
});

$total_students = count($report_rows);
$multi_course_students = count(array_filter($report_rows, function ($row) {
    return $row['conditioned_count'] > 1;
}));
$total_failed_in_department = array_sum(array_column($module_summary, 'conditioned_count'));

include 'header.php';
include 'navbar.php';
?>

<style>
    body {
        background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
        min-height: 100vh;
    }

    .report-shell {
        max-width: 1400px;
        margin: 0 auto;
        padding: 32px 16px 48px;
    }

    .report-hero,
    .report-panel,
    .report-table-card {
        background: rgba(255, 255, 255, 0.96);
        border: 1px solid rgba(15, 23, 42, 0.08);
        border-radius: 24px;
        box-shadow: 0 18px 45px rgba(15, 23, 42, 0.08);
    }

    .report-hero {
        padding: 28px;
        margin-bottom: 20px;
        background:
            radial-gradient(circle at top right, rgba(249, 115, 22, 0.16), transparent 28%),
            radial-gradient(circle at bottom left, rgba(239, 68, 68, 0.12), transparent 34%),
            linear-gradient(135deg, #ffffff 0%, #fff7ed 100%);
    }

    .report-hero h1 {
        margin: 0 0 8px;
        font-size: clamp(2rem, 3vw, 2.6rem);
        font-weight: 800;
        color: #111827;
    }

    .report-hero p {
        margin: 0;
        color: #4b5563;
    }

    .report-panel {
        padding: 24px;
        margin-bottom: 20px;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 16px;
        margin-top: 20px;
    }

    .stat-card {
        border-radius: 18px;
        padding: 18px;
        text-align: center;
    }

    .stat-card h3 {
        font-size: 2rem;
        margin: 8px 0 0;
        font-weight: 800;
    }

    .stat-card p {
        margin: 0;
        color: #475569;
        font-weight: 700;
    }

    .stat-card.total {
        background: #eff6ff;
    }

    .stat-card.total h3 {
        color: #1d4ed8;
    }

    .stat-card.multi {
        background: #fff7ed;
    }

    .stat-card.multi h3 {
        color: #ea580c;
    }

    .stat-card.avg {
        background: #ecfdf5;
    }

    .stat-card.avg h3 {
        color: #047857;
    }

    .report-table-card {
        padding: 24px;
    }

    .report-section-title {
        font-size: 1.35rem;
        font-weight: 800;
        color: #111827;
        margin: 0 0 12px;
    }

    .report-table-card table {
        width: 100%;
        border-collapse: collapse;
    }

    .report-table-card th,
    .report-table-card td {
        padding: 14px 12px;
        border-bottom: 1px solid #e5e7eb;
        vertical-align: top;
    }

    .report-table-card th {
        background: #f8fafc;
        color: #334155;
        font-size: 0.92rem;
        font-weight: 800;
    }

    .report-table-card tbody tr:hover {
        background: #f8fafc;
    }

    .filter-actions {
        display: flex;
        gap: 12px;
        align-items: end;
        flex-wrap: wrap;
    }

    .filter-actions .btn {
        min-width: 160px;
    }

    .module-list-section {
        margin-top: 24px;
        padding-top: 20px;
        border-top: 1px solid #e5e7eb;
    }

    .module-block {
        margin-bottom: 22px;
    }

    .module-block h4 {
        margin: 0 0 4px;
        font-size: 1.2rem;
        font-weight: 800;
        color: #111827;
    }

    .module-meta {
        color: #374151;
        font-weight: 600;
        margin-bottom: 8px;
    }

    .module-students {
        margin: 0;
        padding-left: 24px;
    }

    .module-students li {
        margin-bottom: 4px;
    }
</style>

<div class="report-shell">
    <div class="report-hero">
        <h1>Conditioned Pass Report</h1>
        <p>Review conditioned-pass students by department, academic year, and semester.</p>
    </div>

    <div class="report-panel">
        <form method="GET">
            <div class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label">Department</label>
                    <select name="department_id" class="form-select" required>
                        <option value="">Select Department</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?= (int) $department['department_id'] ?>" <?= ((string) $department_id === (string) $department['department_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($department['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Academic Year</label>
                    <select name="year" class="form-select" required>
                        <?php for ($y = 2024; $y <= 2029; $y++): ?>
                            <option value="<?= $y ?>" <?= ($year_input === $y) ? 'selected' : '' ?>>
                                <?= $y . '-' . ($y + 1) ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Semester</label>
                    <select name="semester" class="form-select" required>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?= $i ?>" <?= ($semester === $i) ? 'selected' : '' ?>><?= $i ?></option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-3 filter-actions">
                    <button type="submit" class="btn btn-primary">Show Report</button>
                    <a href="conditioned_pass.php?department_id=<?= urlencode((string) $department_id) ?>&year=<?= urlencode((string) $year_input) ?>&semester=<?= urlencode((string) $semester) ?>"
                        class="btn btn-outline-secondary">Open Board</a>
                    <?php if ($department_id !== '' && !empty($courses) && !empty($report_rows)): ?>
                        <a href="export_conditioned_pass_report_pdf.php?department_id=<?= urlencode((string) $department_id) ?>&year=<?= urlencode((string) $year_input) ?>&semester=<?= urlencode((string) $semester) ?>"
                            class="btn btn-outline-danger" target="_blank" rel="noopener">
                            Export PDF
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <?php if ($department_id !== ''): ?>
            <div class="stats-grid">
                <div class="stat-card total">
                    <p>Conditioned Students</p>
                    <h3><?= $total_students ?></h3>
                </div>
                <div class="stat-card multi">
                    <p>Total Conditioned (All Modules)</p>
                    <h3><?= $total_failed_in_department ?></h3>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="report-table-card">
        <?php if ($department_id === ''): ?>
            <div class="alert alert-info mb-0">Select a department, academic year, and semester to generate the report.
            </div>
        <?php elseif (empty($courses)): ?>
            <div class="alert alert-warning mb-0">
                No courses were found for <?= htmlspecialchars($department_name ?: 'the selected department') ?> in
                <?= htmlspecialchars($year) ?> semester <?= (int) $semester ?>.
            </div>
        <?php elseif (empty($report_rows)): ?>
            <div class="alert alert-success mb-0">No conditioned-pass failed students were found for the selected filters.
            </div>
        <?php else: ?>
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div>
                    <h3 class="mb-1"><?= htmlspecialchars($department_name) ?></h3>
                    <div class="text-muted">
                        <?= htmlspecialchars($year) ?> | Semester <?= (int) $semester ?>
                    </div>
                </div>
            </div>

            <h3 class="report-section-title">Per Module Conditioned Summary</h3>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Module Name</th>
                            <th>Conditioned Students</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $module_index = 1; ?>
                        <?php foreach ($module_summary as $module): ?>
                            <tr>
                                <td><?= $module_index++ ?></td>
                                <td><?= htmlspecialchars($module['course_name']) ?></td>
                                <td style="color:#dc2626; font-weight:800;"><?= (int) $module['conditioned_count'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr style="background:#e5e7eb; font-weight:800;">
                            <td colspan="2" style="text-align:right;">Total Conditioned</td>
                            <td><?= (int) $total_failed_in_department ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="module-list-section">
                <h3 class="report-section-title">Module-Specific Conditioned Students List</h3>
                <?php if (empty($module_summary)): ?>
                    <div class="text-muted">No currently conditioned students found for any module.</div>
                <?php else: ?>
                    <?php foreach ($module_summary as $module): ?>
                        <div class="module-block">
                            <h4><?= htmlspecialchars($module['course_name']) ?></h4>
                            <div class="module-meta">Conditioned Students: <?= (int) $module['conditioned_count'] ?></div>
                            <?php if (!empty($module['students'])): ?>
                                <ul class="module-students">
                                    <?php foreach ($module['students'] as $student): ?>
                                        <li><?= htmlspecialchars($student['full_name']) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <div class="text-muted">No conditioned students for this module.</div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'footer.php'; ?>