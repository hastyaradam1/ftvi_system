<?php
session_start();

// Security Check: Ensure only logged-in users with role 4 or 6 can access
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || !in_array(intval($_SESSION['role_id']), [4,6], true)) {
    header("Location: index.php");
    exit();
}

// Include database connection (mysqli)
include 'db_connection.php';

function column_exists($conn, $table, $column) {
    static $cache = [];

    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $stmt = $conn->prepare("
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    if (!$stmt) {
        $cache[$key] = false;
        return false;
    }

    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    $result = $stmt->get_result();
    $cache[$key] = $result && $result->num_rows > 0;
    $stmt->close();

    return $cache[$key];
}

function bind_and_execute($stmt, $params) {
    if (!$stmt) {
        return false;
    }

    if (!empty($params)) {
        $types = '';
        foreach ($params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } else {
                $types .= 's';
            }
        }
        $stmt->bind_param($types, ...$params);
    }

    $stmt->execute();
    return $stmt->get_result();
}

// Fetch all departments
$departments = [];
$deptRes = $conn->query("SELECT department_id AS id, department_name AS name FROM department ORDER BY department_name ASC");
if ($deptRes) {
    $departments = $deptRes->fetch_all(MYSQLI_ASSOC);
}

// Fetch academic years from courses
$academic_years = [];
$yearRes = $conn->query("SELECT DISTINCT year FROM courses WHERE year IS NOT NULL AND year <> '' ORDER BY year DESC");
if ($yearRes) {
    while ($row = $yearRes->fetch_assoc()) {
        $academic_years[] = $row['year'];
    }
}

// Fetch feedback modules for the dynamic module dropdown
$all_modules_for_js = [];
// Keep course schema detection for teacher detail queries later in the file.
$cols = [];
$colRes = $conn->query("SHOW COLUMNS FROM courses");
if ($colRes) {
    while ($c = $colRes->fetch_assoc()) {
        $cols[] = $c['Field'];
    }
}

$deptCandidates = ['department_id', 'department', 'dept_id', 'departmentId', 'deptid'];
$nameCandidates = ['course_name', 'name', 'course', 'title', 'module_name'];
$stageCandidates = ['stage', 'course_stage'];
$semesterCandidates = ['semester', 'course_semester'];

$deptCol = null;
$nameCol = null;
$stageCol = null;
$semesterCol = null;
foreach ($deptCandidates as $candidate) {
    if (in_array($candidate, $cols, true)) {
        $deptCol = $candidate;
        break;
    }
}
foreach ($nameCandidates as $candidate) {
    if (in_array($candidate, $cols, true)) {
        $nameCol = $candidate;
        break;
    }
}
foreach ($stageCandidates as $candidate) {
    if (in_array($candidate, $cols, true)) {
        $stageCol = $candidate;
        break;
    }
}
foreach ($semesterCandidates as $candidate) {
    if (in_array($candidate, $cols, true)) {
        $semesterCol = $candidate;
        break;
    }
}

$modulesSql = "SELECT DISTINCT
                    f.teacher_id,
                    f.department,
                    f.stage,
                    f.semester,
                    f.course_id AS module_id,
                    c.course_name AS module,
                    c.year AS academic_year
               FROM feedback f
               JOIN assign_teachers_courses a ON a.teacher_id = f.teacher_id
               JOIN courses c ON c.course_id = a.course_id
               WHERE f.teacher_id IS NOT NULL
                 AND f.course_id = c.course_id
                 AND c.department_id = f.department
                 AND c.semester = f.semester";
$modulesRes = $conn->query($modulesSql);
if ($modulesRes) {
    while ($row = $modulesRes->fetch_assoc()) {
        $all_modules_for_js[] = [
            'teacher_id' => $row['teacher_id'] ?? null,
            'department_id' => $row['department'] ?? null,
            'course_id' => $row['module_id'] ?? null,
            'name' => $row['module'] ?? null,
            'stage' => $row['stage'] ?? null,
            'semester' => $row['semester'] ?? null,
            'academic_year' => $row['academic_year'] ?? null,
        ];
    }
}

// Get inputs
$selected_teacher = isset($_GET['teacher']) ? intval($_GET['teacher']) : 0;
$selected_dept = $_GET['department'] ?? '';
$selected_academic_year = trim($_GET['academic_year'] ?? '');
$selected_stage = $_GET['stage'] ?? '';
$selected_semester = $_GET['semester'] ?? '';
$selected_module = isset($_GET['module']) ? intval($_GET['module']) : 0;

$feedback_has_student_id = column_exists($conn, 'feedback', 'student_id');
$feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
$students_has_full_name = column_exists($conn, 'students', 'full_name');

$student_join_sql = ($feedback_has_student_id && $students_has_full_name)
    ? " LEFT JOIN students s ON s.student_id = f.student_id "
    : "";

if ($feedback_has_student_id && $feedback_has_fullname && $students_has_full_name) {
    $student_name_expr = "COALESCE(NULLIF(s.full_name, ''), NULLIF(f.fullname, ''), 'Unknown')";
    $unique_students_expr = "COUNT(DISTINCT CASE
        WHEN f.student_id IS NOT NULL THEN CONCAT('id:', f.student_id)
        WHEN NULLIF(f.fullname, '') IS NOT NULL THEN CONCAT('name:', f.fullname)
        ELSE NULL
    END)";
} elseif ($feedback_has_student_id && $students_has_full_name) {
    $student_name_expr = "COALESCE(NULLIF(s.full_name, ''), 'Unknown')";
    $unique_students_expr = "COUNT(DISTINCT CASE
        WHEN f.student_id IS NOT NULL THEN CONCAT('id:', f.student_id)
        ELSE NULL
    END)";
} elseif ($feedback_has_fullname) {
    $student_name_expr = "COALESCE(NULLIF(f.fullname, ''), 'Unknown')";
    $unique_students_expr = "COUNT(DISTINCT NULLIF(f.fullname, ''))";
} else {
    $student_name_expr = "'Unknown'";
    $unique_students_expr = "0";
}

// Prepare containers
$all_teachers = [];
$all_teachers_for_js = [];
$teacher_modules = [];
$teacher_feedbacks = [];
$teacher_stats = null;
$comments = [];
$module_details = null;

// Fetch teachers from feedback filtered by department and semester
$teacher_feedback_filter_sql = '';
$teacher_feedback_params = [];
if ($selected_dept !== '') {
    $teacher_feedback_filter_sql .= ' AND f.department = ?';
    $teacher_feedback_params[] = (int) $selected_dept;
}
if ($selected_stage !== '') {
    $teacher_feedback_filter_sql .= ' AND f.stage = ?';
    $teacher_feedback_params[] = (int) $selected_stage;
}
if ($selected_semester !== '') {
    $teacher_feedback_filter_sql .= ' AND f.semester = ?';
    $teacher_feedback_params[] = (int) $selected_semester;
}

$teacher_year_exists_sql = " AND EXISTS (
    SELECT 1
    FROM assign_teachers_courses a2
    JOIN courses c2 ON c2.course_id = a2.course_id
    WHERE a2.teacher_id = t.teacher_id
      AND c2.course_id = f.course_id
      AND c2.department_id = f.department
      AND c2.semester = f.semester";
if ($selected_academic_year !== '') {
    $teacher_year_exists_sql .= " AND c2.year = ?";
}
$teacher_year_exists_sql .= ")";

$tSql = "SELECT DISTINCT t.teacher_id, COALESCE(NULLIF(t.full_name, ''), u.username) AS teacher_name
         FROM teachers t
         JOIN feedback f ON t.teacher_id = f.teacher_id
         LEFT JOIN users u ON t.user_id = u.user_id
         WHERE ((t.full_name IS NOT NULL AND t.full_name != '') OR (u.username IS NOT NULL AND u.username != ''))
         $teacher_feedback_filter_sql
         $teacher_year_exists_sql
         ORDER BY teacher_name ASC";
$stmt = $conn->prepare($tSql);
$teacherListParams = $teacher_feedback_params;
if ($selected_academic_year !== '') {
    $teacherListParams[] = $selected_academic_year;
}
$tRes = bind_and_execute($stmt, $teacherListParams);
if ($tRes) {
    while ($r = $tRes->fetch_assoc()) {
        $all_teachers[] = $r;
    }
}

$teachersForJsSql = "SELECT DISTINCT
            t.teacher_id,
            COALESCE(NULLIF(t.full_name, ''), u.username) AS teacher_name,
            f.department AS department_id,
            f.stage AS stage,
            f.semester AS semester,
            c.year AS academic_year
         FROM teachers t
         JOIN feedback f ON t.teacher_id = f.teacher_id
         JOIN assign_teachers_courses a ON a.teacher_id = t.teacher_id
         JOIN courses c ON c.course_id = a.course_id
         LEFT JOIN users u ON t.user_id = u.user_id
         WHERE ((t.full_name IS NOT NULL AND t.full_name != '') OR (u.username IS NOT NULL AND u.username != ''))
           AND c.course_id = f.course_id
           AND c.department_id = f.department
           AND c.semester = f.semester
         ORDER BY teacher_name ASC";
$teachersForJsRes = $conn->query($teachersForJsSql);
if ($teachersForJsRes) {
    while ($row = $teachersForJsRes->fetch_assoc()) {
        $all_teachers_for_js[] = [
            'teacher_id' => $row['teacher_id'] ?? null,
            'teacher_name' => $row['teacher_name'] ?? null,
            'department_id' => $row['department_id'] ?? null,
            'stage' => $row['stage'] ?? null,
            'semester' => $row['semester'] ?? null,
            'academic_year' => $row['academic_year'] ?? null,
        ];
    }
}

function getTeacherNameById($teachers, $id) {
    foreach ($teachers as $t) {
        if ((int)$t['teacher_id'] === (int)$id) return $t['teacher_name'];
    }
    return null;
}

$selected_teacher_name = $selected_teacher ? getTeacherNameById($all_teachers, $selected_teacher) : '';
if ($selected_teacher && $selected_teacher_name === null) {
    $selected_teacher = 0;
    $selected_teacher_name = '';
}

if ($selected_teacher) {
    $assignment_match_params = [$selected_teacher];
    if ($selected_academic_year !== '') {
        $assignment_match_params[] = $selected_academic_year;
    }

    $teacher_assignment_match_sql = "EXISTS (
        SELECT 1 FROM courses c
        JOIN assign_teachers_courses a ON a.course_id = c.course_id
        WHERE c.course_id = f.course_id
          AND c.department_id = f.department
          AND c.semester = f.semester
          AND a.teacher_id = ?";
    if ($selected_academic_year !== '') {
        $teacher_assignment_match_sql .= "
          AND c.year = ?";
    }
    $teacher_assignment_match_sql .= "
    )";

    $course_name_col = $nameCol ?: 'course_name';
    $course_semester_col = $semesterCol ?: 'semester';

    $feedback_filter_sql = "";
    $feedback_filter_params = [];
    if ($selected_dept !== '') {
        $feedback_filter_sql .= " AND f.department = ?";
        $feedback_filter_params[] = (int) $selected_dept;
    }
    if ($selected_academic_year !== '') {
        $feedback_filter_sql .= " AND EXISTS (
            SELECT 1
            FROM assign_teachers_courses ay
            JOIN courses cy ON cy.course_id = ay.course_id
            WHERE ay.teacher_id = ?
              AND cy.course_id = f.course_id
              AND cy.department_id = f.department
              AND cy.semester = f.semester
              AND cy.year = ?
        )";
        $feedback_filter_params[] = $selected_teacher;
        $feedback_filter_params[] = $selected_academic_year;
    }
    if ($selected_stage !== '') {
        $feedback_filter_sql .= " AND f.stage = ?";
        $feedback_filter_params[] = (int) $selected_stage;
    }
    if ($selected_semester !== '') {
        $feedback_filter_sql .= " AND f.semester = ?";
        $feedback_filter_params[] = (int) $selected_semester;
    }
    if ($selected_module !== 0) {
        $feedback_filter_sql .= " AND f.course_id = ?";
        $feedback_filter_params[] = $selected_module;
    }

    $course_filter_sql = "";
    $course_filter_params = [];
    if ($selected_dept !== '') {
        $course_filter_sql .= " AND c.department_id = ?";
        $course_filter_params[] = (int) $selected_dept;
    }
    if ($selected_academic_year !== '') {
        $course_filter_sql .= " AND c.year = ?";
        $course_filter_params[] = $selected_academic_year;
    }
    if ($selected_stage !== '') {
        if ($stageCol) {
            $course_filter_sql .= " AND c.$stageCol = ?";
            $course_filter_params[] = (int) $selected_stage;
        } elseif ($semesterCol) {
            if ($selected_stage === '1') {
                $course_filter_sql .= " AND c.$semesterCol IN (1, 2)";
            } elseif ($selected_stage === '2') {
                $course_filter_sql .= " AND c.$semesterCol IN (3, 4)";
            }
        }
    }
    if ($selected_semester !== '') {
        $course_filter_sql .= " AND c.$course_semester_col = ?";
        $course_filter_params[] = (int) $selected_semester;
    }
    if ($selected_module !== 0) {
        $course_filter_sql .= " AND c.course_id = ?";
        $course_filter_params[] = $selected_module;
    }

    // Modules assigned to this teacher
    $mSql = "SELECT c.course_id, c.$course_name_col AS name, c.$course_semester_col AS semester, d.department_name
             FROM assign_teachers_courses a
             JOIN courses c ON a.course_id = c.course_id
             LEFT JOIN department d ON c.department_id = d.department_id
             WHERE a.teacher_id = ?
             $course_filter_sql
             ORDER BY c.$course_name_col ASC";
    $stmt = $conn->prepare($mSql);
    $res = bind_and_execute($stmt, array_merge([$selected_teacher], $course_filter_params));
    if ($res) $teacher_modules = $res->fetch_all(MYSQLI_ASSOC);

    // Overall stats across teacher's courses
    $statsSql = "SELECT
            COUNT(f.id) AS total_feedbacks,
            AVG(f.average_rating) AS avg_rating,
            AVG(f.q0) AS avg_q0, AVG(f.q1) AS avg_q1, AVG(f.q2) AS avg_q2, AVG(f.q3) AS avg_q3,
            AVG(f.q4) AS avg_q4, AVG(f.q5) AS avg_q5, AVG(f.q6) AS avg_q6, AVG(f.q7) AS avg_q7,
            AVG(f.q8) AS avg_q8, AVG(f.q9) AS avg_q9, AVG(f.q10) AS avg_q10, AVG(f.q11) AS avg_q11,
            $unique_students_expr AS unique_students
        FROM feedback f
        $student_join_sql
        WHERE (
            f.teacher_id = ?
            OR (f.teacher_id IS NULL AND $teacher_assignment_match_sql)
        ) $feedback_filter_sql";
    $stmt = $conn->prepare($statsSql);
    $r = bind_and_execute($stmt, array_merge([$selected_teacher], $assignment_match_params, $feedback_filter_params));
    $teacher_stats = $r ? $r->fetch_assoc() : null;

    // Feedback summary by module
    $fbSql = "SELECT c.course_name AS module, f.course_id, COUNT(f.id) AS feedback_count, AVG(f.average_rating) AS avg_rating,
                     MAX(f.average_rating) AS max_rating, MIN(f.average_rating) AS min_rating
              FROM feedback f
              JOIN courses c ON c.course_id = f.course_id
              WHERE (
                  f.teacher_id = ?
                  OR (f.teacher_id IS NULL AND $teacher_assignment_match_sql)
              ) $feedback_filter_sql
              GROUP BY f.course_id
              ORDER BY avg_rating DESC";
    $stmt = $conn->prepare($fbSql);
    $res = bind_and_execute($stmt, array_merge([$selected_teacher], $assignment_match_params, $feedback_filter_params));
    if ($res) $teacher_feedbacks = $res->fetch_all(MYSQLI_ASSOC);

    // Comments
    $cSql = "SELECT f.id, $student_name_expr AS fullname, c.course_name AS module, f.comment, f.average_rating, f.submission_date, d.department_name
             FROM feedback f
             $student_join_sql
             JOIN courses c ON c.course_id = f.course_id
             LEFT JOIN department d ON f.department = d.department_id
             WHERE (f.comment IS NOT NULL AND f.comment != '')
             AND (
                 f.teacher_id = ?
                 OR (f.teacher_id IS NULL AND $teacher_assignment_match_sql)
             ) $feedback_filter_sql
             ORDER BY f.submission_date DESC";
    $stmt = $conn->prepare($cSql);
    $res = bind_and_execute($stmt, array_merge([$selected_teacher], $assignment_match_params, $feedback_filter_params));
    if ($res) $comments = $res->fetch_all(MYSQLI_ASSOC);

    // Module-specific details
    if ($selected_module !== 0) {
        $module_filter_sql = "";
        $module_filter_params = [];
        if ($selected_dept !== '') {
            $module_filter_sql .= " AND f.department = ?";
            $module_filter_params[] = (int) $selected_dept;
        }
        if ($selected_academic_year !== '') {
            $module_filter_sql .= " AND EXISTS (
                SELECT 1
                FROM assign_teachers_courses ay
                JOIN courses cy ON cy.course_id = ay.course_id
                WHERE ay.teacher_id = ?
                  AND cy.course_id = f.course_id
                  AND cy.department_id = f.department
                  AND cy.semester = f.semester
                  AND cy.year = ?
            )";
            $module_filter_params[] = $selected_teacher;
            $module_filter_params[] = $selected_academic_year;
        }
        if ($selected_stage !== '') {
            $module_filter_sql .= " AND f.stage = ?";
            $module_filter_params[] = (int) $selected_stage;
        }
        if ($selected_semester !== '') {
            $module_filter_sql .= " AND f.semester = ?";
            $module_filter_params[] = (int) $selected_semester;
        }

        $modSql = "SELECT
                COUNT(f.id) as total_feedbacks,
                AVG(f.average_rating) as avg_rating,
                AVG(f.q0) as avg_q0, AVG(f.q1) as avg_q1, AVG(f.q2) as avg_q2, AVG(f.q3) as avg_q3,
                AVG(f.q4) as avg_q4, AVG(f.q5) as avg_q5, AVG(f.q6) as avg_q6, AVG(f.q7) as avg_q7,
                AVG(f.q8) as avg_q8, AVG(f.q9) as avg_q9, AVG(f.q10) as avg_q10, AVG(f.q11) as avg_q11,
                $unique_students_expr as unique_students,
                MAX(f.average_rating) as max_rating, MIN(f.average_rating) as min_rating
            FROM feedback f
            $student_join_sql
            WHERE f.course_id = ?
            AND (
                f.teacher_id = ?
                OR (f.teacher_id IS NULL AND $teacher_assignment_match_sql)
            ) $module_filter_sql";
        $stmt = $conn->prepare($modSql);
        $res = bind_and_execute($stmt, array_merge([$selected_module, $selected_teacher], $assignment_match_params, $module_filter_params));
        $module_details = $res ? $res->fetch_assoc() : null;
    }
}

// Questions labels
$questions = [
    'q0' => 'تایبەتمەندیە کەسایەتییەکان',
    'q1' => 'شارەزایی لە بابەتەکە',
    'q2' => 'ڕوونکردنەوەی باش',
    'q3' => 'بەکارهێنانی نموونە',
    'q4' => 'پەیوەندی لەگەڵ خوێندکاران',
    'q5' => 'بەڕێوەبردنی کات',
    'q6' => 'بەرزکردنەوەی ئاستی خوێندن',
    'q7' => 'هانی خوێندکاران دەدات',
    'q8' => 'دابینکردنی سەرچاوە',
    'q9' => 'هەڵسەنگاندنی دادپەروەرانە',
    'q10' => 'وەڵامدانەوەی خێرا',
    'q11' => 'ڕێزگرتن لە خوێندکاران'
];

function getInitials($name) {
    $words = preg_split('/\s+/', trim($name));
    $initials = '';
    foreach ($words as $w) {
        $initials .= mb_substr($w, 0, 1, 'UTF-8');
        if (mb_strlen($initials) >= 2) break;
    }
    return mb_substr($initials, 0, 2, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="ckb" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>هەڵسەنگاندنی مامۆستاکان</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        @media print {
            .no-print { display: none !important; }
            .print-break { page-break-before: always; }
            body {
                background: white !important;
                color: #000 !important;
                margin: 0 !important;
                padding: 0.1in !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
                font-size: 9pt !important;
            }
            .max-w-7xl {
                max-width: 100% !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            /* Reduce spacing for print layout */
            .mb-8, .mb-6 { margin-bottom: 0.25rem !important; }
            .mt-10 { margin-top: 0 !important; }
            .p-8 { padding: 0.5rem !important; }
            .p-6 { padding: 0.35rem !important; }
            .p-5 { padding: 0.35rem !important; }
            
            /* Keep grids clean on print */
            .grid {
                display: grid !important;
                gap: 0.5rem !important;
            }
            .md\:grid-cols-3 {
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important;
            }
            .lg\:grid-cols-2 {
                grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            }
            .md\:grid-cols-2 {
                grid-template-columns: repeat(3, minmax(0, 1fr)) !important; /* Render modules in 3 columns */
            }
            /* Header card sizing on print */
            .bg-gradient-to-br.from-indigo-600.to-purple-700 {
                padding: 0.75rem !important;
            }
            .bg-gradient-to-br.from-indigo-600.to-purple-700 h2 {
                font-size: 1.3rem !important;
                margin-bottom: 0.15rem !important;
            }
            /* Stats cards */
            .text-3xl { font-size: 1.3rem !important; }
            .text-sm { font-size: 0.7rem !important; }
            
            /* Question list adjustments */
            .space-y-5 {
                margin-top: 0 !important;
            }
            .space-y-5 > * {
                margin-top: 0.15rem !important;
                margin-bottom: 0.15rem !important;
            }
            .space-y-5 div.flex {
                margin-bottom: 0.05rem !important;
            }
            .text-lg.font-extrabold {
                font-size: 0.8rem !important;
            }
            .font-bold.text-slate-600.text-sm {
                font-size: 0.7rem !important;
            }
            .w-full.bg-slate-100.rounded-full.h-2 {
                height: 0.3rem !important;
            }
            .h-2 {
                height: 0.3rem !important;
            }
            
            /* Modules list adjustments on print */
            .bg-white.rounded-2xl.p-8.mb-8 a {
                padding: 0.35rem !important;
            }
            .bg-white.rounded-2xl.p-8.mb-8 .text-xl {
                font-size: 0.95rem !important;
            }
            .bg-white.rounded-2xl.p-8.mb-8 h4 {
                font-size: 0.8rem !important;
            }
            .bg-white.rounded-2xl.p-8.mb-8 span.text-\[10px\] {
                font-size: 8px !important;
            }
            .bg-white.rounded-lg.p-3 {
                padding: 0.25rem !important;
                min-width: 50px !important;
            }
            
            /* Cards and page break settings */
            .bg-white, .bg-gradient-to-br, .bg-indigo-50, .bg-slate-50, .bg-amber-50, .border {
                page-break-inside: avoid;
                break-inside: avoid;
                box-shadow: none !important;
            }
            /* Prevent charts from growing too large */
            canvas {
                max-width: 100% !important;
                height: auto !important;
                max-height: 160px !important;
            }
            .min-h-\[300px\] {
                min-height: 160px !important;
            }
        }
    </style>
</head>
<body class="bg-gradient-to-br from-slate-50 to-indigo-50 min-h-screen font-sans">

<div class="max-w-7xl mx-auto mt-10 p-6">
    <div class="bg-white rounded-2xl shadow-xl p-8 mb-6 no-print">
        <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
            <div class="flex gap-3">
                <a href="index.php" class="bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition flex items-center gap-2 shadow-sm">داشبۆرد</a>
                <button onclick="window.print()" class="bg-slate-800 text-white px-4 py-2 rounded-lg">چاپکردن</button>
            </div>
            <div class="text-right">
                <h1 class="text-3xl font-extrabold text-transparent bg-clip-text bg-gradient-to-r from-indigo-600 to-purple-600 mb-2">هەڵسەنگاندنی مامۆستاکان</h1>
                <p class="text-slate-500 font-medium">بینین و شیکردنەوەی فیدباکی مامۆستاکان بەپێی بابەتەکان</p>
            </div>
        </div>

        <form method="GET" class="space-y-4 bg-slate-50 p-6 rounded-xl border border-slate-200">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">بەش هەڵبژێرە</label>
                    <select id="deptSelect" name="department" class="w-full border border-slate-300 rounded-lg p-3 bg-white">
                        <option value="">All Departments / هەموو بەشەکان</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= ($selected_dept == $d['id']) ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">Academic Year</label>
                    <select id="academicYearSelect" name="academic_year" class="w-full border border-slate-300 rounded-lg p-3 bg-white">
                        <option value="">Select an academic year...</option>
                        <?php foreach ($academic_years as $year): ?>
                            <option value="<?= htmlspecialchars($year) ?>" <?= ($selected_academic_year === $year) ? 'selected' : '' ?>><?= htmlspecialchars($year) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">قۆناغ</label>
                    <select id="stageSelect" name="stage" class="w-full border border-slate-300 rounded-lg p-3 bg-white">
                        <option value="">All Stages / هەموو قۆناغەکان</option>
                        <option value="1" <?= ($selected_stage == '1') ? 'selected' : '' ?>>یەکەم</option>
                        <option value="2" <?= ($selected_stage == '2') ? 'selected' : '' ?>>دووەم</option>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">سێمەستەر</label>
                    <select id="semesterSelect" name="semester" class="w-full border border-slate-300 rounded-lg p-3 bg-white">
                        <option value="">All Semesters / هەموو سێمەستەرەکان</option>
                        <option value="1" <?= ($selected_semester == '1') ? 'selected' : '' ?>>یەکەم</option>
                        <option value="2" <?= ($selected_semester == '2') ? 'selected' : '' ?>>دووەم</option>
                        <option value="3" <?= ($selected_semester == '3') ? 'selected' : '' ?>>سێیەم</option>
                        <option value="4" <?= ($selected_semester == '4') ? 'selected' : '' ?>>چوارەم</option>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">هەڵبژاردنی مامۆستا</label>
                    <select id="teacherSelect" name="teacher" class="w-full border border-slate-300 rounded-lg p-3 bg-white">
                        <option value="">Select a teacher...</option>
                        <?php foreach ($all_teachers as $t): ?>
                            <option value="<?= (int)$t['teacher_id'] ?>" <?= ((int)$t['teacher_id'] === (int)$selected_teacher) ? 'selected' : '' ?>><?= htmlspecialchars($t['teacher_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">مۆدیول هەڵبژێرە</label>
                    <select id="moduleSelect" name="module" <?= $selected_teacher === 0 ? 'disabled' : '' ?> class="w-full border border-slate-300 rounded-lg p-3 outline-none transition shadow-sm <?= $selected_teacher === 0 ? 'bg-slate-100 cursor-not-allowed' : 'bg-white' ?>">
                        <option value="">All Modules / هەموو مۆدیولەکان</option>
                    </select>
                </div>
            </div>

            <div class="flex justify-end gap-3 mt-4 border-t pt-4">
                <?php if ($selected_teacher || $selected_dept || $selected_academic_year !== '' || $selected_stage !== '' || $selected_module || $selected_semester !== ''): ?>
                    <a href="teacher_evaluation.php" class="bg-white text-slate-700 border border-slate-300 px-6 py-2.5 rounded-lg hover:bg-slate-50 transition font-bold">پاشگەزبوونەوە</a>
                <?php endif; ?>
                <button type="submit" class="bg-gradient-to-r from-indigo-600 to-purple-600 text-white px-10 py-2.5 rounded-lg hover:shadow-lg transition font-bold text-lg">گەڕان / جێبەجێکردن</button>
            </div>
        </form>
    </div>

    <?php if ($selected_teacher && $teacher_stats && $teacher_stats['total_feedbacks'] > 0): ?>

        <div class="bg-gradient-to-br from-indigo-600 to-purple-700 rounded-2xl shadow-xl p-8 mb-8 text-white relative overflow-hidden">
            <div class="flex flex-col md:flex-row justify-between items-center relative z-10 gap-6">
                <div class="text-right w-full">
                    <h2 class="text-3xl font-extrabold mb-2"><?= htmlspecialchars($selected_teacher_name) ?></h2>
                    <div class="space-y-1 text-indigo-100 font-medium">
                        <p>مامۆستا لە <?= count($teacher_feedbacks) ?> مۆدیولی جیاواز</p>
                    </div>
                </div>
                <div class="bg-white/20 p-6 rounded-2xl text-center min-w-[200px]">
                    <p class="text-indigo-100 text-sm font-bold mb-1">نمرەی گشتی</p>
                    <div class="text-5xl font-extrabold mb-2"><?= round($teacher_stats['avg_rating'], 2) ?></div>
                    <div class="flex justify-center gap-1">
                        <?php for($i=1;$i<=5;$i++): ?>
                            <svg class="w-5 h-5 <?= $i <= round($teacher_stats['avg_rating']) ? 'text-yellow-400' : 'text-indigo-300' ?>" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                        <?php endfor; ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-6 mb-8">
            <div class="bg-white rounded-2xl shadow-sm border p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-3xl font-extrabold text-slate-800"><?= $teacher_stats['total_feedbacks'] ?></p>
                        <p class="text-sm font-bold text-slate-500 mt-1">کۆی فیدباکەکان</p>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-3xl font-extrabold text-slate-800"><?= count($teacher_feedbacks) ?></p>
                        <p class="text-sm font-bold text-slate-500 mt-1">کۆی بابەتەکان (مۆدیول)</p>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border p-6">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-3xl font-extrabold text-slate-800"><?= $teacher_stats['unique_students'] ?></p>
                        <p class="text-sm font-bold text-slate-500 mt-1">خوێندکاری بەشداربوو</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 mb-8">
            <div class="bg-white rounded-2xl p-8">
                <h3 class="text-xl font-bold mb-6 text-right border-b pb-3">شیکردنەوەی گشتی پرسیارەکان</h3>
                <div class="space-y-5">
                    <?php foreach ($questions as $qkey => $qlabel):
                        $avg = round($teacher_stats['avg_' . $qkey] ?? 0, 2);
                        $percentage = ($avg / 5) * 100;
                        $colorClass = $avg >= 4 ? 'bg-emerald-500' : ($avg >= 3 ? 'bg-amber-400' : 'bg-rose-500');
                        $textClass = $avg >= 4 ? 'text-emerald-700' : ($avg >= 3 ? 'text-amber-600' : 'text-rose-600');
                    ?>
                        <div>
                            <div class="flex justify-between items-end mb-1">
                                <span class="text-lg font-extrabold <?= $textClass ?>"><?= $avg ?></span>
                                <span class="font-bold text-slate-600 text-sm"><?= $qlabel ?></span>
                            </div>
                            <div class="w-full bg-slate-100 rounded-full h-2">
                                <div class="<?= $colorClass ?> h-2 rounded-full" style="width: <?= $percentage ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="bg-white rounded-2xl p-8">
                <h3 class="text-xl font-bold mb-6 text-center border-b pb-3">هێڵکاری ئاستی مامۆستا</h3>
                <div class="relative w-full min-h-[300px]">
                    <canvas id="teacherRadarChart"></canvas>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-8 mb-8">
                <h3 class="text-xl font-bold mb-6 text-right border-b pb-3">بابەتەکان (مۆدیولەکان)</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <?php foreach ($teacher_feedbacks as $mod): ?>
                    <?php $moduleQuery = http_build_query([
                        'teacher' => $selected_teacher,
                        'department' => $selected_dept,
                        'academic_year' => $selected_academic_year,
                        'stage' => $selected_stage,
                        'semester' => $selected_semester,
                        'module' => $mod['module']
                    ]); ?>
                    <a href="?<?= $moduleQuery ?>" class="block border rounded-xl p-5 bg-slate-50 <?= ($selected_module === $mod['module']) ? 'ring-2 ring-indigo-500 bg-indigo-50' : '' ?>">
                        <div class="flex justify-between items-center">
                            <div class="bg-white rounded-lg p-3 shadow-sm min-w-[70px] text-center">
                                <span class="block text-xl font-bold text-indigo-600"><?= round($mod['avg_rating'], 2) ?></span>
                                <span class="block text-[10px] text-slate-400 font-bold mt-1">لە 5</span>
                            </div>
                            <div class="text-right">
                                <h4 class="font-bold text-slate-800 text-lg mb-1"><?= htmlspecialchars($mod['module']) ?></h4>
                                <span class="bg-slate-200 text-slate-700 px-2 py-1 rounded text-xs font-bold"><?= $mod['feedback_count'] ?> فیدباک</span>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if ($selected_module && $module_details): ?>
            <div class="bg-indigo-50 rounded-2xl border-indigo-200 p-8 mb-8">
                <h3 class="text-2xl font-extrabold mb-6 text-right">وردەکاری مۆدیولی: <?= htmlspecialchars($selected_module) ?></h3>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8">
                    <div class="bg-white p-4 rounded-xl text-center border"> <p class="text-xs">نمرەی مۆدیول</p><p class="text-2xl font-extrabold text-indigo-600"><?= round($module_details['avg_rating'],2) ?></p></div>
                    <div class="bg-white p-4 rounded-xl text-center border"> <p class="text-xs">بەشداربووان</p><p class="text-2xl font-extrabold"><?= $module_details['unique_students'] ?></p></div>
                    <div class="bg-white p-4 rounded-xl text-center border"> <p class="text-xs">بەرزترین نمرە</p><p class="text-2xl font-extrabold text-emerald-600"><?= round($module_details['max_rating'],2) ?></p></div>
                    <div class="bg-white p-4 rounded-xl text-center border"> <p class="text-xs">نزمترین نمرە</p><p class="text-2xl font-extrabold text-rose-600"><?= round($module_details['min_rating'],2) ?></p></div>
                </div>
                <div class="bg-white p-6 rounded-xl">
                    <canvas id="moduleRadarChart"></canvas>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($comments)): ?>
            <div class="bg-white rounded-2xl p-8 no-print">
                <h3 class="text-xl font-bold mb-6 text-right border-b pb-3">لێدوانی خوێندکاران</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <?php foreach ($comments as $comment): ?>
                        <div class="bg-amber-50 rounded-xl p-5 border"> 
                            <div class="flex justify-between mb-3">
                                <span class="bg-amber-200 text-amber-800 text-xs px-2 py-1 rounded"><?= round($comment['average_rating'],1) ?> / 5</span>
                                <div class="text-right">
                                    <h4 class="font-bold text-slate-800 text-sm"><?= htmlspecialchars($comment['fullname']) ?></h4>
                                    <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars($comment['module']) ?> - <?= htmlspecialchars($comment['department_name']) ?></p>
                                </div>
                            </div>
                            <p class="text-slate-700 text-sm">"<?= nl2br(htmlspecialchars($comment['comment'])) ?>"</p>
                            <p class="text-left text-[10px] text-slate-400 mt-3 font-mono"><?= $comment['submission_date'] ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

    <?php elseif ($selected_teacher): ?>
        <div class="bg-white rounded-2xl border-2 border-yellow-200 p-12 text-center">
            <h3 class="text-xl font-bold text-slate-800 mb-2">هیچ داتایەک نەدۆزرایەوە</h3>
            <p class="text-slate-500 font-medium">هیچ فیدباکێک بۆ مامۆستا (<?= htmlspecialchars($selected_teacher_name) ?>) تۆمار نەکراوە.</p>
        </div>
    <?php endif; ?>
</div>

<footer class="text-center text-sm text-slate-500 mt-10 mb-6 font-medium no-print">&copy; <?= date('Y') ?> - سیستەمی شیکاری فیدباکی خوێندکاران</footer>

<script>
document.addEventListener('DOMContentLoaded', function(){
    Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";

    const allModules = <?= json_encode($all_modules_for_js) ?>;
    const allTeachers = <?= json_encode($all_teachers_for_js) ?>;
    const deptSelect = document.getElementById('deptSelect');
    const academicYearSelect = document.getElementById('academicYearSelect');
    const stageSelect = document.getElementById('stageSelect');
    const semesterSelect = document.getElementById('semesterSelect');
    const teacherSelect = document.getElementById('teacherSelect');
    const moduleSelect = document.getElementById('moduleSelect');
    const currentSelectedAcademicYear = <?= json_encode($selected_academic_year) ?>;
    const currentSelectedTeacher = <?= json_encode((string) $selected_teacher) ?>;
    const currentSelectedModule = <?= json_encode($selected_module) ?>;

    function updateSemesterDropdown() {
        if (!stageSelect || !semesterSelect) {
            return;
        }

        const previousSemester = semesterSelect.value || <?= json_encode((string) $selected_semester) ?>;
        const stageId = stageSelect.value;
        semesterSelect.innerHTML = '<option value="">All Semesters / هەموو سێمەستەرەکان</option>';

        let options = ['1', '2', '3', '4'];
        if (stageId === '1') {
            options = ['1', '2'];
        } else if (stageId === '2') {
            options = ['3', '4'];
        }

        options.forEach(v => {
            const opt = document.createElement('option');
            opt.value = v;
            opt.textContent = v === '1' ? 'یەکەم' : (v === '2' ? 'دووەم' : (v === '3' ? 'سێیەم' : 'چوارەم'));
            if (v === String(previousSemester)) {
                opt.selected = true;
            }
            semesterSelect.appendChild(opt);
        });
    }

    function updateTeachersDropdown() {
        if (!deptSelect || !academicYearSelect || !stageSelect || !semesterSelect || !teacherSelect) {
            return;
        }

        const deptId = deptSelect.value;
        const academicYear = academicYearSelect.value || currentSelectedAcademicYear;
        const stageId = stageSelect.value;
        const semesterId = semesterSelect.value;
        const previousTeacher = teacherSelect.value || currentSelectedTeacher;

        teacherSelect.innerHTML = '<option value="">Select a teacher...</option>';

        let filteredTeachers = allTeachers;
        if (deptId) {
            filteredTeachers = filteredTeachers.filter(t => t.department_id == deptId);
        }
        if (academicYear) {
            filteredTeachers = filteredTeachers.filter(t => t.academic_year == academicYear);
        }
        if (stageId) {
            filteredTeachers = filteredTeachers.filter(t => t.stage == stageId);
        }
        if (semesterId) {
            filteredTeachers = filteredTeachers.filter(t => t.semester == semesterId);
        }

        const uniqueTeachers = [];
        const seenTeacherIds = new Set();
        filteredTeachers.forEach(teacher => {
            if (!teacher.teacher_id || seenTeacherIds.has(String(teacher.teacher_id))) {
                return;
            }
            seenTeacherIds.add(String(teacher.teacher_id));
            uniqueTeachers.push(teacher);
        });

        uniqueTeachers.forEach(teacher => {
            const opt = document.createElement('option');
            opt.value = teacher.teacher_id;
            opt.textContent = teacher.teacher_name;
            if (String(teacher.teacher_id) === String(previousTeacher)) {
                opt.selected = true;
            }
            teacherSelect.appendChild(opt);
        });
    }

    function updateModulesDropdown() {
        if (!deptSelect || !academicYearSelect || !stageSelect || !semesterSelect || !teacherSelect || !moduleSelect) {
            return;
        }

        const deptId = deptSelect.value;
        const academicYear = academicYearSelect.value || currentSelectedAcademicYear;
        const stageId = stageSelect.value;
        const semesterId = semesterSelect.value;
        const teacherId = teacherSelect.value;

        moduleSelect.innerHTML = '<option value="">All Modules / هەموو مۆدیولەکان</option>';

        if (!teacherId) {
            moduleSelect.disabled = true;
            moduleSelect.classList.add('bg-slate-100', 'cursor-not-allowed');
            moduleSelect.classList.remove('bg-white');
            return;
        }

        moduleSelect.disabled = false;
        moduleSelect.classList.remove('bg-slate-100', 'cursor-not-allowed');
        moduleSelect.classList.add('bg-white');

        let filteredModules = allModules.filter(m => m.teacher_id == teacherId);
        if (deptId) {
            filteredModules = filteredModules.filter(m => m.department_id == deptId);
        }
        if (academicYear) {
            filteredModules = filteredModules.filter(m => m.academic_year == academicYear);
        }
        if (stageId) {
            filteredModules = filteredModules.filter(m => m.stage == stageId);
        }
        if (semesterId) {
            filteredModules = filteredModules.filter(m => m.semester == semesterId);
        }

        if (filteredModules.length === 0) {
            moduleSelect.innerHTML = '<option value="">All Modules / هەموو مۆدیولەکان</option>';
            moduleSelect.disabled = true;
            moduleSelect.classList.add('bg-slate-100', 'cursor-not-allowed');
            moduleSelect.classList.remove('bg-white');
            return;
        }

        filteredModules.forEach(m => {
            const opt = document.createElement('option');
            opt.value = m.course_id;
            opt.textContent = m.name;
            if (String(m.course_id) === String(currentSelectedModule)) {
                opt.selected = true;
            }
            moduleSelect.appendChild(opt);
        });
    }

    if (deptSelect && academicYearSelect && stageSelect && semesterSelect && teacherSelect && moduleSelect) {
        deptSelect.addEventListener('change', function() {
            updateTeachersDropdown();
            updateModulesDropdown();
        });
        academicYearSelect.addEventListener('change', function() {
            updateTeachersDropdown();
            updateModulesDropdown();
        });
        stageSelect.addEventListener('change', function() {
            updateSemesterDropdown();
            updateTeachersDropdown();
            updateModulesDropdown();
        });
        semesterSelect.addEventListener('change', function() {
            updateTeachersDropdown();
            updateModulesDropdown();
        });
        teacherSelect.addEventListener('change', updateModulesDropdown);
        updateSemesterDropdown();
        updateTeachersDropdown();
        updateModulesDropdown();
    }

    <?php if ($selected_teacher && $teacher_stats): ?>
    const ctxTeacher = document.getElementById('teacherRadarChart').getContext('2d');
    new Chart(ctxTeacher, {
        type: 'radar',
        data: {
            labels: [<?= implode(',', array_map(function($q){ return "'".addslashes($q)."'"; }, array_values($questions))) ?>],
            datasets: [{
                label: 'ئاستی گشتی مامۆستا',
                data: [<?= round($teacher_stats['avg_q0'],2) ?>,<?= round($teacher_stats['avg_q1'],2) ?>,<?= round($teacher_stats['avg_q2'],2) ?>,<?= round($teacher_stats['avg_q3'],2) ?>,<?= round($teacher_stats['avg_q4'],2) ?>,<?= round($teacher_stats['avg_q5'],2) ?>,<?= round($teacher_stats['avg_q6'],2) ?>,<?= round($teacher_stats['avg_q7'],2) ?>,<?= round($teacher_stats['avg_q8'],2) ?>,<?= round($teacher_stats['avg_q9'],2) ?>,<?= round($teacher_stats['avg_q10'],2) ?>,<?= round($teacher_stats['avg_q11'],2) ?>],
                backgroundColor: 'rgba(79,70,229,0.4)', borderColor:'rgba(67,56,202,1)', borderWidth:2
            }]
        },
        options:{ responsive:true, maintainAspectRatio:false, scales:{ r:{ min:0, max:5, ticks:{ stepSize:1 } } }, plugins:{ legend:{ display:false } } }
    });
    <?php endif; ?>

    <?php if ($selected_module && $module_details): ?>
    const ctxModule = document.getElementById('moduleRadarChart').getContext('2d');
    new Chart(ctxModule, {
        type: 'bar',
        data: {
            labels: [<?= implode(',', array_map(function($q){ return "'".addslashes($q)."'"; }, array_values($questions))) ?>],
            datasets: [{ label: 'نمرەی پرسیار', data: [<?= round($module_details['avg_q0'],2) ?>,<?= round($module_details['avg_q1'],2) ?>,<?= round($module_details['avg_q2'],2) ?>,<?= round($module_details['avg_q3'],2) ?>,<?= round($module_details['avg_q4'],2) ?>,<?= round($module_details['avg_q5'],2) ?>,<?= round($module_details['avg_q6'],2) ?>,<?= round($module_details['avg_q7'],2) ?>,<?= round($module_details['avg_q8'],2) ?>,<?= round($module_details['avg_q9'],2) ?>,<?= round($module_details['avg_q10'],2) ?>,<?= round($module_details['avg_q11'],2) ?>], backgroundColor:'rgba(99,102,241,0.8)', borderRadius:4 }]
        },
        options:{ responsive:true, scales:{ y:{ min:0, max:5 } }, plugins:{ legend:{ display:false } } }
    });
    <?php endif; ?>
});
</script>
</body>
</html>
