<?php
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function settings_column_exists(mysqli $conn, string $column_name): bool
{
    $escaped_column = $conn->real_escape_string($column_name);
    $check_result = $conn->query("SHOW COLUMNS FROM settings LIKE '{$escaped_column}'");
    if (!$check_result) {
        return false;
    }

    $column_exists = $check_result->num_rows > 0;
    $check_result->close();

    return $column_exists;
}

function student_certificate_column_exists(mysqli $conn, string $table_name, string $column_name): bool
{
    $escaped_table = $conn->real_escape_string($table_name);
    $escaped_column = $conn->real_escape_string($column_name);
    $result = $conn->query("
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = '{$escaped_table}'
          AND COLUMN_NAME = '{$escaped_column}'
        LIMIT 1
    ");

    if (!$result) {
        return false;
    }

    $exists = $result->num_rows > 0;
    $result->close();

    return $exists;
}

function student_certificate_feedback_identity_filter($use_student_id, $student_id, $full_name, $student_column = 'student_id', $name_column = 'fullname', $use_name_column = true): array
{
    if ($use_student_id && $student_id > 0) {
        if ($use_name_column && $full_name !== null && $full_name !== '') {
            return [
                'sql' => "((" . $student_column . " = ?) OR (" . $student_column . " IS NULL AND " . $name_column . " = ?))",
                'types' => 'is',
                'params' => [$student_id, $full_name]
            ];
        }

        return [
            'sql' => $student_column . " = ?",
            'types' => 'i',
            'params' => [$student_id]
        ];
    }

    if ($use_name_column && $full_name !== null && $full_name !== '') {
        return [
            'sql' => $name_column . " = ?",
            'types' => 's',
            'params' => [$full_name]
        ];
    }

    return [
        'sql' => '1 = 0',
        'types' => '',
        'params' => []
    ];
}

function student_certificate_bind_dynamic_params(mysqli_stmt $stmt, string $types, array &$params): void
{
    if ($types === '' || empty($params)) {
        return;
    }

    $bind = [$types];
    foreach ($params as $index => $value) {
        $bind[] = &$params[$index];
    }

    call_user_func_array([$stmt, 'bind_param'], $bind);
}

function student_feedback_completed_for_scope(mysqli $conn, int $student_id, string $full_name, int $department_id, int $stage_id, int $semester): bool
{
    $has_student_id = student_certificate_column_exists($conn, 'feedback_completion', 'student_id');
    $has_full_name = student_certificate_column_exists($conn, 'feedback_completion', 'fullname');

    $identity = student_certificate_feedback_identity_filter(
        $has_student_id,
        $student_id,
        $full_name,
        'student_id',
        'fullname',
        $has_full_name
    );

    $sql = "SELECT id
            FROM feedback_completion
            WHERE " . $identity['sql'] . "
              AND department_id = ?
              AND stage = ?
              AND semester = ?
            LIMIT 1";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return false;
    }

    $types = $identity['types'] . 'iii';
    $params = array_merge($identity['params'], [$department_id, $stage_id, $semester]);
    student_certificate_bind_dynamic_params($stmt, $types, $params);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return !empty($row);
}

$user_id = $_SESSION['user_id'];
$selected_semester = isset($_GET['semester']) ? (int)$_GET['semester'] : 3;
$student_certificate_stage_visibility = [
    1 => 1,
    2 => 1
];


try {
    $stmt = $conn->prepare("SELECT s.student_id, s.full_name, d.department_name, s.year, s.department_id, s.stage FROM students s JOIN department d ON s.department_id = d.department_id WHERE s.user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($student_id, $full_name, $department_name, $year, $department_id, $student_stage_id);
    $stmt->fetch();
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$student_stage_id = isset($student_stage_id) ? (int) $student_stage_id : 0;

try {
    $student_certificate_stage1_column = settings_column_exists($conn, 'student_certificate_stage1_visible')
        ? 'student_certificate_stage1_visible'
        : (settings_column_exists($conn, 'student_feedback_results_stage1_visible') ? 'student_feedback_results_stage1_visible' : null);
    $student_certificate_stage2_column = settings_column_exists($conn, 'student_certificate_stage2_visible')
        ? 'student_certificate_stage2_visible'
        : (settings_column_exists($conn, 'student_feedback_results_stage2_visible') ? 'student_feedback_results_stage2_visible' : null);

    $settings_sql = "SELECT "
        . ($student_certificate_stage1_column !== null ? $student_certificate_stage1_column : "1")
        . " AS student_certificate_stage1_visible, "
        . ($student_certificate_stage2_column !== null ? $student_certificate_stage2_column : "1")
        . " AS student_certificate_stage2_visible,
        show_rank_1st_attempt,
        show_rank_2nd_attempt
        FROM settings
        LIMIT 1";

    $settings_stmt = $conn->prepare($settings_sql);
    if ($settings_stmt) {
        $settings_stmt->execute();
        $settings_row = $settings_stmt->get_result()->fetch_assoc();
        if ($settings_row) {
            $student_certificate_stage_visibility[1] = isset($settings_row['student_certificate_stage1_visible']) ? (int) $settings_row['student_certificate_stage1_visible'] : 1;
            $student_certificate_stage_visibility[2] = isset($settings_row['student_certificate_stage2_visible']) ? (int) $settings_row['student_certificate_stage2_visible'] : 1;
            $show_rank_1st_attempt = isset($settings_row['show_rank_1st_attempt']) ? (int) $settings_row['show_rank_1st_attempt'] : 1;
            $show_rank_2nd_attempt = isset($settings_row['show_rank_2nd_attempt']) ? (int) $settings_row['show_rank_2nd_attempt'] : 1;
        }
        $settings_stmt->close();
    }
} catch (Exception $e) {
    $student_certificate_stage_visibility = [
        1 => 1,
        2 => 1
    ];
}

if (isset($student_certificate_stage_visibility[$student_stage_id]) && (int) $student_certificate_stage_visibility[$student_stage_id] !== 1) {
    header("Location: student_dashboard.php");
    exit();
}

$year = '2025-2026';

// Fetch the latest year and semester where the student has grades
$latest_year = $year; // default
$latest_semester = 3; // default
try {
    $stmt = $conn->prepare("
        SELECT MAX(c.year) AS latest_year, MAX(c.semester) AS latest_semester
        FROM grades g
        JOIN courses c ON g.course_id = c.course_id
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ? AND gc.category_name != 'Final Exam 2nd Attempt'
    ");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $stmt->bind_result($latest_year_result, $latest_semester_result);
    $stmt->fetch();
    if ($latest_year_result !== null) {
        $latest_year = $latest_year_result;
    }
    if ($latest_semester_result !== null) {
        $latest_semester = $latest_semester_result;
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$year = $latest_year;

$start_year = (int) explode('-', $year)[0];
$end_year = $start_year + 1;
$selected_semester = $latest_semester;

$student_name = htmlspecialchars($full_name);

// Fetch available semesters
$semesters = [];
try {
    $stmt = $conn->prepare("SELECT DISTINCT semester FROM courses WHERE department_id = ? AND year = ?");
    $stmt->bind_param("is", $department_id, $year);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $semesters[] = $row['semester'];
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

if (!$selected_semester && !empty($semesters)) {
    $selected_semester = $semesters[0];
}

$courses = [];
$total_weighted_score = 0;
$total_ects = 0;
$has_failed_course = false; // Flag to track if the student failed any course

try {
    $stmt = $conn->prepare("
        SELECT c.course_name, c.ects,
               COALESCE(SUM(CASE WHEN gc.category_name != 'Final Exam 2nd Attempt' THEN g.grade ELSE 0 END), 0) AS total_score,
               SUM(CASE WHEN gc.category_name IN ('daily activities','midterm') THEN g.grade ELSE 0 END) AS prefinal,
               MAX(CASE WHEN gc.category_name = 'Final Exam 2nd Attempt' THEN g.grade ELSE NULL END) AS second_attempt_exam,
               EXISTS(SELECT 1 FROM grades g2 JOIN grade_categories gc2 ON g2.category_id = gc2.category_id WHERE g2.student_id = ? AND g2.course_id = c.course_id AND gc2.category_name = 'Final') AS has_final,
               EXISTS(SELECT 1 FROM grades g3 JOIN grade_categories gc3 ON g3.category_id = gc3.category_id WHERE g3.student_id = ? AND g3.course_id = c.course_id AND gc3.category_name = 'Final Exam 2nd Attempt') AS has_second_attempt
        FROM courses c
        LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
        LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
        GROUP BY c.course_id
    ");
    $stmt->bind_param("iiiisi", $student_id, $student_id, $student_id, $department_id, $year, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $row['weighted_score'] = $row['total_score'] * $row['ects'];
        $row['grade_letter'] = convertToGrade($row['total_score']);

        // Determine display: show letters only if both final and second attempt exist for this course
        $hasFinal = (bool)$row['has_final'];
        $hasSecond = (bool)$row['has_second_attempt'];

        $row['second_attempt_display'] = '-';
        if ($hasSecond) {
            $second_total = (float)$row['prefinal'] + (float)$row['second_attempt_exam'];
            $row['second_attempt_display'] = convertToGrade($second_total);
        }

        if ($hasFinal || $hasSecond) {
            $row['display'] = $row['grade_letter'];
        } else {
            $row['display'] = number_format((float)$row['total_score'], 2);
        }

        // Check if this specific course is failed (based on letter grade)
        if ($row['grade_letter'] === 'F') {
            $has_failed_course = true;
        }

        $courses[] = $row;
        $total_weighted_score += $row['weighted_score'];
        $total_ects += $row['ects'];
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

// Calculate average grade
$average_grade = ($total_ects > 0) ? round($total_weighted_score / $total_ects, 2) : 0;

// Logic: If any course is failed, Average Grade is F. Otherwise, calculate based on score.
if ($has_failed_course) {
    $average_letter = 'F';
} else {
    $average_letter = convertToGrade($average_grade);
}

// Determine attempt: 1st or 2nd based on student's grade categories for the selected semester
$attempt_text = '';
try {
    $stmt = $conn->prepare("SELECT DISTINCT LOWER(TRIM(gc.category_name)) AS cname
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        JOIN courses c ON g.course_id = c.course_id
        WHERE g.student_id = ? AND c.department_id = ? AND c.year = ? AND c.semester = ?");
    $stmt->bind_param('iisi', $student_id, $department_id, $year, $selected_semester);
    $stmt->execute();
    $res = $stmt->get_result();
    $has_daily = false; $has_midterm = false; $has_final = false; $has_second_attempt = false;
    while ($r = $res->fetch_assoc()) {
        $cname = $r['cname'];
        if (strpos($cname, 'daily') !== false || strpos($cname, 'activity') !== false) $has_daily = true;
        if (strpos($cname, 'midterm') !== false || strpos($cname, 'mid term') !== false || strpos($cname, 'mid') === 0) $has_midterm = true;
        if (strpos($cname, 'final exam 2nd') !== false || strpos($cname, '2nd attempt') !== false || (strpos($cname,'final') !== false && (strpos($cname,'2nd') !== false || strpos($cname,'second') !== false))) $has_second_attempt = true;
        if (strpos($cname, 'final') !== false) $has_final = true;
    }
    $stmt->close();
    if ($has_second_attempt) {
        $attempt_text = '2nd Attempt';
    } elseif ($has_daily || $has_midterm || $has_final) {
        $attempt_text = '1st Attempt';
    }
} catch (Exception $e) {
    error_log($e->getMessage());
}

// Calculate department rank
$ranking = [];
try {
    $stmt = $conn->prepare("
        SELECT sub.student_id, SUM(sub.effective * c.ects) AS weighted_score, SUM(c.ects) AS total_ects
        FROM (
            SELECT s.student_id, c.course_id,
                CASE 
                    WHEN ft.first_total < 50 AND sf.second_final IS NOT NULL THEN pf.prefinal + sf.second_final
                    ELSE ft.first_total
                END as effective
            FROM students s
            JOIN courses c ON c.department_id = ? AND c.year = ? AND c.semester = ?
            LEFT JOIN (SELECT g.student_id, g.course_id, SUM(g.grade) as first_total FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.category_name != 'Final Exam 2nd Attempt' GROUP BY g.student_id, g.course_id) ft ON ft.student_id = s.student_id AND ft.course_id = c.course_id
            LEFT JOIN (SELECT g.student_id, g.course_id, SUM(g.grade) as prefinal FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.category_name IN ('daily activities','midterm') GROUP BY g.student_id, g.course_id) pf ON pf.student_id = s.student_id AND pf.course_id = c.course_id
            LEFT JOIN (SELECT g.student_id, g.course_id, MAX(g.grade) as second_final FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.category_name = 'Final Exam 2nd Attempt' GROUP BY g.student_id, g.course_id) sf ON sf.student_id = s.student_id AND sf.course_id = c.course_id
            WHERE s.department_id = ?
        ) as sub
        JOIN courses c ON sub.course_id = c.course_id
        GROUP BY sub.student_id
    ");
    $stmt->bind_param("isii", $department_id, $year, $selected_semester, $department_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $avg = ($row['total_ects'] > 0) ? round($row['weighted_score'] / $row['total_ects'], 2) : 0;
        $ranking[] = ['student_id' => $row['student_id'], 'avg' => $avg];
    }
    $stmt->close();

    usort($ranking, function($a, $b) {
        return $b['avg'] <=> $a['avg'];
    });

    $dept_rank = false;
    foreach ($ranking as $index => $entry) {
        if ($entry['student_id'] == $student_id) {
            $rank = $index + 1;
            if ($rank <= 10) {
                $dept_rank = $rank;
            }
            break;
        }
    }
} catch (Exception $e) {
    error_log($e->getMessage());
}

// Check if certificate can be shown
$can_show_certificate = false;
$feedback_completed = false;
$show_certificate = 0;
try {
    $stmt = $conn->prepare("SELECT show_certificate, finance_check FROM students WHERE student_id = ?");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $stmt->bind_result($show_certificate, $finance_check);
    $stmt->fetch();
    $stmt->close();

    if ($show_certificate != 0 && $finance_check != 0) {
        $can_show_certificate = true;
    }
} catch (Exception $e) {
    error_log($e->getMessage());
}

try {
    $feedback_completed = student_feedback_completed_for_scope(
        $conn,
        (int) $student_id,
        (string) $full_name,
        (int) $department_id,
        (int) $student_stage_id,
        (int) $selected_semester
    );
} catch (Exception $e) {
    error_log($e->getMessage());
}

function convertToGrade($score) {
    if ($score >= 95) return "A+";
    if ($score >= 90) return "A";
    if ($score >= 85) return "B+";
    if ($score >= 80) return "B";
    if ($score >= 75) return "C+";
    if ($score >= 70) return "C";
    if ($score >= 65) return "D+";
    if ($score >= 60) return "D";
    if ($score >= 55) return "E+";
    if ($score >= 50) return "E";
    return "F";
}

include 'header.php';
include 'navbar.php';
?>

<style>
@import url('https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700&family=Roboto:wght@300;400;500;700&display=swap');

body {
    font-family: 'Roboto', sans-serif;
    background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);
    margin: 0;
    padding: 0;
}

.page-shell {
    max-width: 1200px;
    margin: 0 auto;
    padding: 2.5rem 1rem 3rem;
}

.status-alert {
    position: relative;
    margin: 0 auto 2rem;
    padding: 1.5rem 1.5rem 1.5rem 4.5rem;
    border-radius: 20px;
    background: linear-gradient(135deg, #fff7ed 0%, #ffffff 100%);
    border: 1px solid #fdba74;
    box-shadow: 0 18px 38px rgba(180, 83, 9, 0.14);
    color: #7c2d12;
}

.status-alert::before {
    content: '!';
    position: absolute;
    left: 1.4rem;
    top: 1.45rem;
    width: 2.1rem;
    height: 2.1rem;
    border-radius: 999px;
    background: linear-gradient(135deg, #f97316 0%, #ea580c 100%);
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 1.2rem;
    box-shadow: 0 10px 18px rgba(234, 88, 12, 0.28);
}

.status-alert-title {
    margin: 0 0 0.4rem 0;
    font-size: 1.35rem;
    font-weight: 700;
    color: #9a3412;
}

.status-alert-text {
    margin: 0;
    font-size: 1rem;
    line-height: 1.7;
    color: #7c2d12;
}

.status-alert strong {
    color: #9a3412;
}

@media print {
    @page { size: A4 landscape; margin: 10mm; }
    body * { visibility: hidden; }
    #printableArea, #printableArea * { visibility: visible; }
    #printableArea { position: absolute; left: 0; top: 0; width: 100%; height: 100%; }
    .print-button, .semester-form { display: none !important; }
    body { background: white !important; }

    .certificate-container {
        max-width: none !important;
        margin: 0 !important;
        padding: 15px !important;
        border: none !important;
        box-shadow: none !important;
        border-radius: 0 !important;
        height: auto !important;
    }

    .certificate-container::before {
        display: none !important;
    }

    .header-section {
        margin-bottom: 15px !important;
        padding-bottom: 10px !important;
    }

    .institute-logo {
        width: 80px !important;
        height: auto !important;
    }

    .institute-name {
        font-size: 1.5rem !important;
        margin: 8px 0 5px 0 !important;
    }

    .student-info {
        flex-direction: row !important;
        justify-content: space-around !important;
        margin-bottom: 15px !important;
    }

    
    .summary-label {
        font-size: 0.7rem !important;
        margin-bottom: 3px !important;
    }

    .summary-value {
        font-size: 1rem !important;
    }

    .signature-section {
        margin: 20px 0 10px 0 !important;
    }

    .signature-line {
        width: 200px !important;
    }

    .signature-title {
        font-size: 0.9rem !important;
    }

    .notes-section {
        font-size: 0.65rem !important;
        padding: 8px !important;
        margin: 10px 0 !important;
    }

    .grading-section {
        margin-top: 20px !important;
    }

    .grading-title {
        font-size: 1.2rem !important;
        margin-bottom: 10px !important;
    }

    .grading-table {
        font-size: 0.7rem !important;
    }

    .grading-table th, .grading-table td {
        padding: 4px 6px !important;
    }
}

.certificate-container {
    background: white;
    border: 3px solid #1a365d;
    border-radius: 15px;
    padding: 30px;
    box-shadow: 0 10px 30px rgba(0,0,0,0.2);
    margin: 20px auto;
    max-width: 1200px;
    position: relative;
    overflow: hidden;
}

.certificate-container::before {
    content: '';
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    bottom: 0;
    background: url('data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><text fill="%23e2e8f0" font-size="20" y="50%">FAM</text></svg>') repeat;
    opacity: 0.05;
    pointer-events: none;
}

.header-section {
    text-align: center;
    margin-bottom: 30px;
    border-bottom: 2px solid #fbbf24;
    padding-bottom: 20px;
}

.institute-logo {
    width: 120px;
    height: auto;
    border-radius: 10px;
    box-shadow: 0 4px 8px rgba(0,0,0,0.1);
}

.institute-name {
    font-family: 'Playfair Display', serif;
    font-size: 2.5rem;
    font-weight: 700;
    color: #1a365d;
    margin: 15px 0 10px 0;
    text-transform: uppercase;
    letter-spacing: 2px;
}

.student-info {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 30px;
    flex-wrap: wrap;
}

.info-item {
    flex: 1;
    text-align: center;
    padding: 10px;
}

.info-label {
    font-weight: 500;
    color: #4a5568;
    font-size: 0.9rem;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.info-value {
    font-weight: 700;
    color: #1a365d;
    font-size: 1.2rem;
    margin-top: 5px;
}

.course-table {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 30px;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    border-radius: 8px;
    overflow: hidden;
}

.course-table th {
    background: linear-gradient(135deg, #1a365d 0%, #2d3748 100%);
    color: white;
    font-weight: 700;
    padding: 15px;
    text-align: left;
    font-size: 1rem;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.course-table td {
    padding: 12px 15px;
    border-bottom: 1px solid #e2e8f0;
    font-size: 0.95rem;
}

.course-table tr:nth-child(even) {
    background-color: #f8fafc;
}

.course-table tr:hover {
    background-color: #edf2f7;
}

.summary-section {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin: 30px 0;
    padding: 20px;
    background: linear-gradient(135deg, #fbbf24 0%, #f6ad55 100%);
    border-radius: 10px;
    color: #1a365d;
    flex-wrap: wrap;
}

.summary-item {
    text-align: center;
    flex: 1;
    padding: 10px;
}

.summary-label {
    font-weight: 500;
    font-size: 0.9rem;
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 5px;
}

.summary-value {
    font-weight: 700;
    font-size: 1.5rem;
}

.signature-section {
    text-align: center;
    margin: 40px 0 20px 0;
}

.signature-line {
    border-top: 2px solid #1a365d;
    width: 300px;
    margin: 0 auto 10px auto;
}

.signature-title {
    font-family: 'Playfair Display', serif;
    font-weight: 700;
    color: #1a365d;
    font-size: 1.1rem;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.notes-section {
    background-color: #f7fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 15px;
    margin: 20px 0;
    font-size: 0.85rem;
    color: #4a5568;
}

.grading-section {
    margin-top: 40px;
}

.grading-title {
    font-family: 'Playfair Display', serif;
    font-size: 1.8rem;
    font-weight: 700;
    color: #1a365d;
    text-align: center;
    margin-bottom: 20px;
    text-transform: uppercase;
    letter-spacing: 2px;
}

.grading-table {
    width: 100%;
    border-collapse: collapse;
    box-shadow: 0 4px 6px rgba(0,0,0,0.1);
    border-radius: 8px;
    overflow: hidden;
}

.grading-table th {
    background: linear-gradient(135deg, #38a169 0%, #2f855a 100%);
    color: white;
    font-weight: 700;
    padding: 12px;
    text-align: center;
    font-size: 0.9rem;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.grading-table td {
    padding: 10px 12px;
    text-align: center;
    border-bottom: 1px solid #e2e8f0;
    font-size: 0.85rem;
}

.grading-table tr:nth-child(even) {
    background-color: #f8fafc;
}

.grading-table tr:hover {
    background-color: #edf2f7;
}

.print-button {
    background: linear-gradient(135deg, #1a365d 0%, #2d3748 100%);
    border: none;
    padding: 12px 30px;
    border-radius: 25px;
    color: white;
    font-weight: 700;
    font-size: 1rem;
    cursor: pointer;
    box-shadow: 0 4px 8px rgba(0,0,0,0.2);
    transition: all 0.3s ease;
    text-transform: uppercase;
    letter-spacing: 1px;
}

.print-button:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 12px rgba(0,0,0,0.3);
}

/* Responsive Design */
@media (max-width: 768px) {
    .certificate-container {
        padding: 20px;
        margin: 10px;
    }

    .institute-name {
        font-size: 2rem;
    }

    .student-info {
        flex-direction: column;
        gap: 15px;
    }

    .summary-section {
        flex-direction: column;
        gap: 15px;
        padding: 15px;
    }

    .summary-value {
        font-size: 1.2rem;
    }

    .course-table, .grading-table {
        font-size: 0.8rem;
    }

    .course-table th, .course-table td {
        padding: 8px 10px;
    }

    .grading-table th, .grading-table td {
        padding: 6px 8px;
    }

    .signature-line {
        width: 200px;
    }
}

@media (max-width: 480px) {
    .institute-name {
        font-size: 1.5rem;
    }

    .info-value {
        font-size: 1rem;
    }

    .summary-value {
        font-size: 1rem;
    }

    .grading-title {
        font-size: 1.3rem;
    }

    .print-button {
        padding: 10px 20px;
        font-size: 0.9rem;
    }
}
</style>

<div class="page-shell">
    <?php if (!$feedback_completed && !$can_show_certificate): ?>
        <div class="status-alert">
            <h2 class="status-alert-title">Certificate Issue Needs Department Review</h2>
            <p class="status-alert-text">
                Your feedback for this semester is still <strong>not completed</strong>.
                Please visit the <strong>Science Department</strong> to review and fix the issue so your certificate can be released.
            </p>
        </div>
    <?php endif; ?>

    <?php if ($can_show_certificate): ?>
    <div class="text-center mb-4">
        <button class="print-button" onclick="printCertificate();">Print Certificate</button>
    </div>
    <?php endif; ?>

    <?php if ($can_show_certificate): ?>
    <div id="printableArea" class="certificate-container">
        <div class="header-section">
            <img src="https://re.ftvi.edu.iq/assets/FAM.png" alt="FAM Logo" class="institute-logo">
            <h1 class="institute-name">Fam Technical & Vocational Institute</h1>
        </div>

        <div class="student-info">
            <div class="info-item">
                <div class="info-label">Student Name</div>
                <div class="info-value"><?= $student_name ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Department</div>
                <div class="info-value"><?= htmlspecialchars($department_name) ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Academic Year</div>
                <div class="info-value"><?= $start_year ?>-<?= $end_year ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Semester</div>
                <div class="info-value"><?= htmlspecialchars($selected_semester) ?></div>
            </div>
            <div class="info-item">
                <div class="info-label">Issuance Date</div>
                <div class="info-value"><?php echo date('F j, Y'); ?></div>
            </div>
        </div>

        <table class="course-table">
            <thead>
                <tr>
                    <th>Course Name</th>
                    <th>1ST ATTEMPT</th>
                    <?php if (isset($has_second_attempt) && $has_second_attempt): ?>
                    <th>2nd Attempt</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($courses)): ?>
                    <?php foreach ($courses as $course): ?>
                        <tr>
                            <td><?= htmlspecialchars($course['course_name']) ?></td>
                            <?php $isFail = (isset($course['grade_letter']) && $course['grade_letter'] === 'F'); ?>
                            <td <?php echo $isFail ? 'style="color: red; font-weight: bold;"' : ''; ?>>
                                <?= htmlspecialchars($course['display']) ?>
                            </td>
                            <?php if (isset($has_second_attempt) && $has_second_attempt): ?>
                            <td>
                                <?= htmlspecialchars($course['second_attempt_display'] ?? '-') ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="2" style="text-align: center;">No grades available.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- <div class="summary-section">
            <div class="summary-item">
                <div class="summary-label">Average Grade</div>
                <div class="summary-value" <?php echo ($average_letter == 'F') ? 'style="color: red;"' : ''; ?>>
                    <?= htmlspecialchars($average_letter) ?>
                </div>
            </div>
        </div> -->
        
        <?php 
        $rank_visible = false;
        if ($attempt_text == '1st Attempt' && isset($show_rank_1st_attempt) && $show_rank_1st_attempt == 1) {
            $rank_visible = true;
        } elseif ($attempt_text == '2nd Attempt' && isset($show_rank_2nd_attempt) && $show_rank_2nd_attempt == 1) {
            $rank_visible = true;
        }
        
        if ($dept_rank && $rank_visible): ?>
        <div class="summary-section">
            <div class="summary-item">
                <div class="summary-label">Department Rank</div>
                <div class="summary-value">
                    <?= htmlspecialchars($dept_rank) ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="signature-section">
            <div class="signature-line"></div>
            <div class="signature-title">Head of Examination Committee</div>
        </div>

        <div class="notes-section">
            <p><strong>Important Notes:</strong></p>
            <p>🔹 This certificate is for informational purposes only and is not legally valid for official use.</p>
            <p>🔹 The student's rank is based on their first attempt and may change with future attempts.</p>
        </div>

        <div class="grading-section">
            <h2 class="grading-title">Grading Criteria</h2>
            <table class="grading-table">
                <thead>
                    <tr>
                        <th>Grade</th>
                        <th>Score Range</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td>A+</td><td>95 - 100</td><td>Outstanding</td></tr>
                    <tr><td>A</td><td>90 - 94</td><td>Excellent</td></tr>
                    <tr><td>B+</td><td>85 - 89</td><td>Very Good</td></tr>
                    <tr><td>B</td><td>80 - 84</td><td>Good</td></tr>
                    <tr><td>C+</td><td>75 - 79</td><td>Above Average</td></tr>
                    <tr><td>C</td><td>70 - 74</td><td>Average</td></tr>
                    <tr><td>D+</td><td>65 - 69</td><td>Below Average</td></tr>
                    <tr><td>D</td><td>60 - 64</td><td>Pass</td></tr>
                    <tr><td>E+</td><td>55 - 59</td><td>Weak</td></tr>
                    <tr><td>E</td><td>50 - 54</td><td>Very Weak</td></tr>
                    <tr style="color: red; font-weight: bold;">
                        <td>F</td><td>Below 50</td><td>Fail</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
function printCertificate() {
    setTimeout(() => {
        window.print();
    }, 500);
}
</script>

<?php include 'footer.php'; ?>
