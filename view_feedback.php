<?php
session_start();

// Security Check: Ensure only logged-in users with role 4 or 6 can access
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || !in_array(intval($_SESSION['role_id']), [4,6], true)) {
    header("Location: index.php");
    exit();
}

// Include database connection (mysqli)
include 'db_connection.php';

// Helper to run prepared statements with dynamic params and return mysqli_result or false
function run_prepared($conn, $sql, $params = []) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) return false;
    if (!empty($params)) {
        $types = '';
        foreach ($params as $p) {
            if (is_int($p)) $types .= 'i';
            elseif (is_float($p) || is_double($p)) $types .= 'd';
            else $types .= 's';
        }
        $bind_names = [];
        $bind_names[] = $types;
        for ($i = 0; $i < count($params); $i++) {
            $bind_names[] = &$params[$i];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind_names);
    }
    $stmt->execute();
    return $stmt->get_result();
}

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

// Fetch all departments (table `department`)
$departments = [];
$res = $conn->query("SELECT department_id AS id, department_name AS name FROM department ORDER BY department_name ASC");
if ($res) $departments = $res->fetch_all(MYSQLI_ASSOC);

// Fetch ALL courses (used as modules) to pass to JavaScript for the dynamic dropdown
// Use a detection routine so installations with different column names won't break.
$all_modules_for_js = [];

// Get columns present in `courses` so we can adapt to different schemas
$cols = [];
$colRes = $conn->query("SHOW COLUMNS FROM courses");
if ($colRes) {
    while ($c = $colRes->fetch_assoc()) {
        $cols[] = $c['Field'];
    }
}

// Candidate names for important fields
$deptCandidates = ['department_id','department','dept_id','departmentId','deptid'];
$nameCandidates = ['course_name','name','course','title','module_name'];
$stageCandidates = ['stage','course_stage'];
$semesterCandidates = ['semester','course_semester'];

$deptCol = null; $nameCol = null; $stageCol = null; $semesterCol = null;
foreach ($deptCandidates as $c) { if (in_array($c, $cols, true)) { $deptCol = $c; break; } }
foreach ($nameCandidates as $c) { if (in_array($c, $cols, true)) { $nameCol = $c; break; } }
foreach ($stageCandidates as $c) { if (in_array($c, $cols, true)) { $stageCol = $c; break; } }
foreach ($semesterCandidates as $c) { if (in_array($c, $cols, true)) { $semesterCol = $c; break; } }

if ($nameCol) {
    $selectParts = [];
    if (in_array('course_id', $cols, true)) $selectParts[] = "course_id";
    if ($deptCol) $selectParts[] = "$deptCol AS department_id";
    else $selectParts[] = "NULL AS department_id";
    $selectParts[] = "$nameCol AS name";
    if ($stageCol) $selectParts[] = "$stageCol AS stage";
    else $selectParts[] = "NULL AS stage";
    if ($semesterCol) $selectParts[] = "$semesterCol AS semester";
    else $selectParts[] = "NULL AS semester";

    $sql = "SELECT " . implode(', ', $selectParts) . " FROM courses WHERE $nameCol IS NOT NULL";
    if (in_array('state', $cols, true)) {
        $sql .= " AND state = 1";
    }
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $all_modules_for_js[] = [
                'course_id' => $r['course_id'] ?? null,
                'department_id' => $r['department_id'] ?? null,
                'name' => $r['name'] ?? null,
                'stage' => isset($r['stage']) ? $r['stage'] : null,
                'semester' => isset($r['semester']) ? $r['semester'] : null
            ];
        }
    }
} else {
    // No recognizable course-name column; keep $all_modules_for_js empty.
}

// Get selected filters
$selected_dept = $_GET['department'] ?? '';
$selected_module = $_GET['module'] ?? '';
$selected_stage = $_GET['stage'] ?? '';
$selected_semester = $_GET['semester'] ?? '';
$from_date = $_GET['from_date'] ?? '';
$to_date = $_GET['to_date'] ?? '';
$selected_student_id = isset($_GET['student_id']) ? (int) $_GET['student_id'] : 0;
$selected_student_name = trim($_GET['student_name'] ?? '');
$selected_student = $selected_student_name;
$feedback_has_student_id = column_exists($conn, 'feedback', 'student_id');
$feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
$student_name_expr = $feedback_has_student_id
    ? ($feedback_has_fullname
        ? "COALESCE(NULLIF(s.full_name, ''), f.fullname)"
        : "COALESCE(NULLIF(s.full_name, ''), '')")
    : ($feedback_has_fullname ? "f.fullname" : "''");
$student_join_sql = $feedback_has_student_id
    ? " LEFT JOIN students s ON s.student_id = f.student_id "
    : " ";

// Get department name if selected
$dept_name = '';
if ($selected_dept) {
    $dept_name = '';
    $r = run_prepared($conn, "SELECT department_name AS name FROM department WHERE department_id = ?", [$selected_dept]);
    if ($r) {
        $drow = $r->fetch_assoc();
        $dept_name = $drow['name'] ?? '';
    }
}

// Initialize variables for the advanced overview
$students = [];
$teacher_name = '';
$module_average = 0;
$question_averages = [];

if ($selected_dept && $selected_module) {
    // Get module name and teacher name
    $module_name_display = '';
    $course_info_res = run_prepared($conn, "SELECT course_name FROM courses WHERE course_id = ?", [$selected_module]);
    if ($course_info_res) {
        $ci_row = $course_info_res->fetch_assoc();
        $module_name_display = $ci_row['course_name'] ?? '';
    }

    $teacher_name = '';
    $teacher_sql = "SELECT COALESCE(NULLIF(t.full_name, ''), u.username) AS teacher_name
            FROM feedback f
            LEFT JOIN teachers t ON f.teacher_id = t.teacher_id
            LEFT JOIN users u ON t.user_id = u.user_id
            WHERE f.department = ? AND f.course_id = ? AND f.teacher_id IS NOT NULL";
    $teacher_params = [$selected_dept, $selected_module];
    
    if ($selected_stage !== '') { $teacher_sql .= " AND f.stage = ?"; $teacher_params[] = $selected_stage; }
    if ($selected_semester !== '') { $teacher_sql .= " AND f.semester = ?"; $teacher_params[] = $selected_semester; }
    
    $teacher_sql .= " ORDER BY f.submission_date DESC LIMIT 1";
    $r_teacher = run_prepared($conn, $teacher_sql, $teacher_params);
    if ($r_teacher) {
        $mrow = $r_teacher->fetch_assoc();
        $teacher_name = $mrow['teacher_name'] ?? '';
    }

    
    // Build dynamic query base
    $base_conditions = "f.department = ? AND f.course_id = ? AND NULLIF($student_name_expr, '') IS NOT NULL";
    $params = [$selected_dept, $selected_module];
    
    if ($selected_stage !== '') { $base_conditions .= " AND f.stage = ?"; $params[] = $selected_stage; }
    if ($selected_semester !== '') { $base_conditions .= " AND f.semester = ?"; $params[] = $selected_semester; }
    if ($from_date) { $base_conditions .= " AND DATE(f.submission_date) >= ?"; $params[] = $from_date; }
    if ($to_date) { $base_conditions .= " AND DATE(f.submission_date) <= ?"; $params[] = $to_date; }
    
    // Get distinct students
    $query = "SELECT DISTINCT " .
        ($feedback_has_student_id ? "COALESCE(f.student_id, 0)" : "0") .
        " AS student_id, $student_name_expr AS fullname
        FROM feedback f
        $student_join_sql
        WHERE $base_conditions
        ORDER BY fullname ASC";
    $r = run_prepared($conn, $query, $params);
    $students = [];
    if ($r) $students = $r->fetch_all(MYSQLI_ASSOC);
    
    // Calculate module total average AND individual question averages for the Chart
    if (!empty($students)) {
        $avg_query = "SELECT 
            AVG(average_rating) as module_avg,
            AVG(q0) as q0, AVG(q1) as q1, AVG(q2) as q2, AVG(q3) as q3,
            AVG(q4) as q4, AVG(q5) as q5, AVG(q6) as q6, AVG(q7) as q7,
            AVG(q8) as q8, AVG(q9) as q9, AVG(q10) as q10, AVG(q11) as q11
            FROM feedback f
            $student_join_sql
            WHERE $base_conditions";
            
        $stmt_res = run_prepared($conn, $avg_query, $params);
        $avg_result = $stmt_res ? $stmt_res->fetch_assoc() : null;
        
        $module_average = $avg_result['module_avg'] ? round($avg_result['module_avg'], 2) : 0;
        
        // Store question averages for the advanced chart
        for ($i = 0; $i <= 11; $i++) {
            $question_averages["q$i"] = $avg_result["q$i"] ? round($avg_result["q$i"], 2) : 0;
        }
    }
}

// Get selected student's feedback with filters
$student_feedbacks = [];
if ($selected_student_id > 0 || $selected_student_name !== '') {
    if ($feedback_has_student_id && $selected_student_id > 0) {
        $base_conditions = "f.student_id = ?";
        $params = [$selected_student_id];
    } elseif ($feedback_has_fullname) {
        $base_conditions = "f.fullname = ?";
        $params = [$selected_student_name];
    } else {
        $base_conditions = "1 = 0";
        $params = [];
    }
    
    if ($selected_dept) { $base_conditions .= " AND f.department = ?"; $params[] = $selected_dept; }
    if ($selected_module) { $base_conditions .= " AND f.course_id = ?"; $params[] = $selected_module; }
    if ($selected_stage !== '') { $base_conditions .= " AND f.stage = ?"; $params[] = $selected_stage; }
    if ($selected_semester !== '') { $base_conditions .= " AND f.semester = ?"; $params[] = $selected_semester; }
    if ($from_date) { $base_conditions .= " AND DATE(f.submission_date) >= ?"; $params[] = $from_date; }
    if ($to_date) { $base_conditions .= " AND DATE(f.submission_date) <= ?"; $params[] = $to_date; }
    
    $query = "SELECT f.*, $student_name_expr AS student_display_name
              FROM feedback f
              $student_join_sql
              WHERE $base_conditions
              ORDER BY f.submission_date DESC";
    $r = run_prepared($conn, $query, $params);
    $student_feedbacks = [];
    if ($r) $student_feedbacks = $r->fetch_all(MYSQLI_ASSOC);
    if (!$selected_student && !empty($student_feedbacks)) {
        $selected_student = $student_feedbacks[0]['student_display_name'] ?? $selected_student_name;
    }
}

// Question labels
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

// Helper to get initials for avatars
function getInitials($name) {
    $words = explode(" ", $name);
    $initials = "";
    foreach ($words as $w) {
        $initials .= mb_substr($w, 0, 1, 'UTF-8');
    }
    return mb_substr($initials, 0, 2, 'UTF-8');
}
?>

<!DOCTYPE html>
<html lang="ckb" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>شیکاری پێشکەوتووی فیدباک</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        @media print {
            .no-print { display: none !important; }
            .print-break { page-break-before: always; }
            body { background: white; }
            .shadow-xl { shadow: none; border: 1px solid #eee; }
        }
    </style>
</head>
<body class="bg-gradient-to-br from-slate-50 to-indigo-50 min-h-screen font-sans">

<div class="max-w-7xl mx-auto mt-10 p-6">
    <div class="bg-white rounded-2xl shadow-xl p-8 mb-6 no-print">
        <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
            <div class="flex gap-3">
                <a href="admin_see_feedback_summary.php" class="bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition flex items-center gap-2 shadow-sm">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/></svg>
                    داشبۆرد
                </a>
                <a href="banned_students.php" class="bg-red-500 text-white px-4 py-2 rounded-lg hover:bg-red-600 transition flex items-center gap-2 shadow-sm">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    خوێندکارانی بەربەست
                </a>
                <button onclick="window.print()" class="bg-slate-800 text-white px-4 py-2 rounded-lg hover:bg-slate-900 transition flex items-center gap-2 shadow-sm">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                    چاپکردن
                </button>
            </div>
            <div class="text-right">
                <h1 class="text-3xl font-extrabold text-transparent bg-clip-text bg-gradient-to-r from-indigo-600 to-purple-600 mb-2">شیکاری فیدباکی خوێندکاران</h1>
                <p class="text-gray-500 font-medium">زانیارییەکان فلتەر بکە بۆ بینینی وردەکارییەکان</p>
            </div>
        </div>

        <form method="GET" class="space-y-4 bg-slate-50 p-6 rounded-xl border border-slate-200">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
                
                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">بەش هەڵبژێرە</label>
                    <select id="deptSelect" name="department" required class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none transition shadow-sm bg-white">
                        <option value="">هەڵبژاردنی بەش...</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['id'] ?>" <?= ($selected_dept == $d['id']) ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">قۆناغ</label>
                    <select id="stageSelect" name="stage" class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none shadow-sm bg-white">
                        <option value="">هەموو قۆناغەکان</option>
                        <option value="1" <?= ($selected_stage == '1') ? 'selected' : '' ?>>یەکەم</option>
                        <option value="2" <?= ($selected_stage == '2') ? 'selected' : '' ?>>دووەم</option>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">سێمەستەر</label>
                    <select id="semesterSelect" name="semester" class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none shadow-sm bg-white">
                        <option value="">هەموو سێمەستەرەکان</option>
                        <option value="1" <?= ($selected_semester == '1') ? 'selected' : '' ?>>یەکەم</option>
                        <option value="2" <?= ($selected_semester == '2') ? 'selected' : '' ?>>دووەم</option>
                        <option value="3" <?= ($selected_semester == '3') ? 'selected' : '' ?>>سێیەم</option>
                        <option value="4" <?= ($selected_semester == '4') ? 'selected' : '' ?>>چوارەم</option>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">مۆدیول هەڵبژێرە</label>
                    <select id="moduleSelect" name="module" required disabled class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none transition shadow-sm bg-slate-100 cursor-not-allowed">
                        <option value="">پێشتر بەش هەڵبژێرە...</option>
                    </select>
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">لە بەروار</label>
                    <input type="date" name="from_date" value="<?= htmlspecialchars($from_date) ?>" class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none shadow-sm bg-white">
                </div>

                <div>
                    <label class="block text-slate-700 font-bold mb-2 text-right text-sm">بۆ بەروار</label>
                    <input type="date" name="to_date" value="<?= htmlspecialchars($to_date) ?>" class="w-full border border-slate-300 rounded-lg p-3 focus:ring-2 focus:ring-indigo-500 outline-none shadow-sm bg-white">
                </div>
            </div>

            <div class="flex justify-end gap-3 mt-4 border-t pt-4">
                <?php if ($selected_dept || $selected_module || $selected_stage !== '' || $selected_semester !== '' || $from_date || $to_date): ?>
                    <a href="view_feedback.php" class="bg-white text-slate-700 border border-slate-300 px-6 py-2.5 rounded-lg hover:bg-slate-50 transition font-bold">پاشگەزبوونەوە</a>
                <?php endif; ?>
                <button type="submit" class="bg-gradient-to-r from-indigo-600 to-purple-600 text-white px-10 py-2.5 rounded-lg hover:shadow-lg transition font-bold text-lg">گەڕان / جێبەجێکردن</button>
            </div>
        </form>
    </div>

    <?php if ($selected_dept && $selected_module && !empty($students) && !$selected_student_id && $selected_student_name === ''): ?>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
            <div class="bg-gradient-to-br from-indigo-600 to-purple-700 rounded-2xl shadow-xl p-8 text-white flex flex-col justify-center relative overflow-hidden">
                <div class="absolute -right-10 -top-10 opacity-10">
                    <svg class="w-40 h-40" fill="currentColor" viewBox="0 0 20 20"><path d="M9 2a1 1 0 000 2h2a1 1 0 100-2H9z"/><path fill-rule="evenodd" d="M4 5a2 2 0 012-2 3 3 0 003 3h2a3 3 0 003-3 2 2 0 012 2v11a2 2 0 01-2 2H6a2 2 0 01-2-2V5zm3 4a1 1 0 000 2h.01a1 1 0 100-2H7zm3 0a1 1 0 000 2h3a1 1 0 100-2h-3zm-3 4a1 1 0 100 2h.01a1 1 0 100-2H7zm3 0a1 1 0 100 2h3a1 1 0 100-2h-3z" clip-rule="evenodd"/></svg>
                </div>
                <h3 class="text-2xl font-bold mb-4 text-right z-10"><?= htmlspecialchars($module_name_display) ?></h3>
                <div class="space-y-4 text-right z-10">
                    <div class="bg-white/20 p-3 rounded-lg backdrop-blur-sm">
                        <span class="text-indigo-100 text-sm block">مامۆستای بابەت:</span>
                        <span class="font-bold text-lg"><?= htmlspecialchars($teacher_name) ?></span>
                    </div>
                    <div class="bg-white/20 p-3 rounded-lg backdrop-blur-sm">
                        <span class="text-indigo-100 text-sm block">کۆی خوێندکاران:</span>
                        <span class="font-bold text-lg"><?= count($students) ?> خوێندکار</span>
                    </div>
                    <div class="bg-white text-indigo-900 p-4 rounded-lg shadow-inner mt-2 text-center">
                        <span class="text-indigo-800 text-sm block font-bold mb-1">تێکڕای گشتی مۆدیول</span>
                        <span class="font-extrabold text-4xl"><?= $module_average ?> <span class="text-lg text-indigo-400">/ 5</span></span>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-2xl shadow-xl p-6 col-span-1 lg:col-span-2">
                <h3 class="text-lg font-bold text-slate-800 mb-4 text-center">ئاستی مۆدیولەکە بەپێی پرسیارەکان</h3>
                <div class="relative h-64 w-full flex justify-center">
                    <canvas id="moduleRadarChart"></canvas>
                </div>
            </div>
        </div>

        <script>
            // Initialize Radar Chart for Advanced Analysis
            document.addEventListener("DOMContentLoaded", function() {
                const ctx = document.getElementById('moduleRadarChart').getContext('2d');
                new Chart(ctx, {
                    type: 'bar',
                    data: {
                        labels: [<?= implode(',', array_map(function($q) { return "'$q'"; }, array_values($questions))) ?>],
                        datasets: [{
                            label: 'تێکڕای نمرەی پرسیار',
                            data: [<?= implode(',', array_values($question_averages)) ?>],
                            backgroundColor: 'rgba(79, 70, 229, 0.7)',
                            borderColor: 'rgba(67, 56, 202, 1)',
                            borderWidth: 1,
                            borderRadius: 4
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: {
                            y: { beginAtZero: true, max: 5 }
                        },
                        plugins: {
                            legend: { display: false }
                        }
                    }
                });
            });
        </script>
    <?php endif; ?>

    <?php if ($selected_dept && $selected_module && !$selected_student_id && $selected_student_name === ''): ?>
        <?php if (!empty($students)): ?>
            <div class="bg-white rounded-2xl shadow-xl p-8">
                <h3 class="text-xl font-bold text-slate-800 mb-6 text-right border-b pb-4">لیستی خوێندکارانی بەشداربوو</h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
                    <?php foreach ($students as $s): ?>
                        <?php
                        $url_params = [
                            'department' => $selected_dept, 'module' => $selected_module,
                            'stage' => $selected_stage, 'semester' => $selected_semester,
                            'from_date' => $from_date, 'to_date' => $to_date
                        ];
                        if (!empty($s['student_id'])) {
                            $url_params['student_id'] = (int) $s['student_id'];
                            $url_params['student_name'] = $s['fullname'];
                        } else {
                            $url_params['student_name'] = $s['fullname'];
                        }
                        $url_params = http_build_query($url_params);
                        $initials = getInitials($s['fullname']);
                        ?>
                        <a href="?<?= $url_params ?>" class="group block p-4 border rounded-xl transition-all duration-300 hover:shadow-md hover:border-indigo-400 bg-slate-50 hover:bg-white text-right">
                            <div class="flex items-center justify-end gap-3 mb-2">
                                <span class="font-bold text-slate-800 group-hover:text-indigo-600 transition"><?= htmlspecialchars($s['fullname']) ?></span>
                                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-indigo-100 to-purple-200 text-indigo-800 font-bold flex items-center justify-center text-sm shadow-sm">
                                    <?= htmlspecialchars($initials) ?>
                                </div>
                            </div>
                            <div class="flex justify-between items-center mt-3">
                                <span class="text-indigo-600 bg-indigo-50 px-2 py-1 rounded text-xs font-bold opacity-0 group-hover:opacity-100 transition">بینینی فیدباک ←</span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php elseif (empty($students)): ?>
            <div class="bg-yellow-50 border-2 border-yellow-200 rounded-2xl p-10 text-center shadow-sm">
                <svg class="w-16 h-16 text-yellow-400 mx-auto mb-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.172 16.172a4 4 0 015.656 0M9 10h.01M15 10h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <p class="text-xl font-bold text-yellow-800 mb-2">هیچ فیدباکێک نەدۆزرایەوە!</p>
                <p class="text-yellow-600">تکایە فلتەرەکانت بگۆڕە بۆ بینینی داتاکان.</p>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (($selected_student_id > 0 || $selected_student_name !== '') && !empty($student_feedbacks)): ?>
        <div class="bg-white rounded-2xl shadow-xl p-8 print-break">
            <div class="flex flex-col md:flex-row justify-between items-center mb-8 pb-4 border-b gap-4">
                <?php
                $back_params = http_build_query([
                    'department' => $selected_dept, 'module' => $selected_module,
                    'stage' => $selected_stage, 'semester' => $selected_semester,
                    'from_date' => $from_date, 'to_date' => $to_date
                ]);
                ?>
                <a href="?<?= $back_params ?>" class="text-indigo-600 hover:text-indigo-800 font-bold bg-indigo-50 px-4 py-2 rounded-lg transition no-print">
                    ← گەڕانەوە بۆ لیست
                </a>
                <div class="text-right flex items-center gap-4">
                    <div>
                        <h2 class="text-2xl font-extrabold text-slate-800"><?= htmlspecialchars($selected_student) ?></h2>
                        <p class="text-slate-500 font-medium">کۆی فیدباکەکان: <?= count($student_feedbacks) ?></p>
                    </div>
                    <div class="w-16 h-16 rounded-full bg-gradient-to-br from-indigo-500 to-purple-600 text-white font-bold flex items-center justify-center text-2xl shadow-md">
                        <?= htmlspecialchars(getInitials($selected_student)) ?>
                    </div>
                </div>
            </div>

            <div class="space-y-8">
                <?php foreach ($student_feedbacks as $idx => $f): ?>
                    <div class="border border-slate-200 rounded-2xl p-6 bg-slate-50 relative overflow-hidden group hover:border-indigo-300 transition">
                        <div class="absolute top-0 right-0 bg-indigo-600 text-white px-4 py-1 rounded-bl-xl font-bold text-sm shadow-sm">
                            فیدباکی ژمارە <?= $idx + 1 ?>
                        </div>

                        <p class="text-slate-500 text-sm mb-6 mt-2 text-left absolute top-4 left-6 font-mono bg-white px-2 py-1 rounded border shadow-sm"><?= $f['submission_date'] ?></p>

                        <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6 mt-8">
                            <div class="bg-white p-4 rounded-xl border border-slate-100 shadow-sm text-right">
                                <p class="text-slate-500 text-xs font-bold mb-1 uppercase">بەش</p>
                                <p class="font-bold text-slate-800">
                                    <?php
                                    $dept_row = null;
                                    $r = run_prepared($conn, "SELECT department_name AS name FROM department WHERE department_id = ?", [$f['department']]);
                                    if ($r) $dept_row = $r->fetch_assoc();
                                    echo htmlspecialchars($dept_row['name'] ?? $f['department']);
                                    ?>
                                </p>
                            </div>
                            <div class="bg-white p-4 rounded-xl border border-slate-100 shadow-sm text-right">
                                <p class="text-slate-500 text-xs font-bold mb-1 uppercase">قۆناغ و سێمەستەر</p>
                                <p class="font-bold text-slate-800">قۆناغی <?= htmlspecialchars($f['stage']) ?> - سێمەستەری <?= htmlspecialchars($f['semester'] ?? '-') ?></p>
                            </div>
                            <div class="bg-white p-4 rounded-xl border border-slate-100 shadow-sm text-right">
                                <p class="text-slate-500 text-xs font-bold mb-1 uppercase">مۆدیول</p>
                                <p class="font-bold text-slate-800">
                                    <?php
                                    $m_name = '-';
                                    if (!empty($f['course_id'])) {
                                        $mr = run_prepared($conn, "SELECT course_name FROM courses WHERE course_id = ?", [$f['course_id']]);
                                        if ($mr) {
                                            $mrow = $mr->fetch_assoc();
                                            $m_name = $mrow['course_name'] ?? '-';
                                        }
                                    }
                                    echo htmlspecialchars($m_name);
                                    ?>
                                </p>
                            </div>
                            <div class="bg-white p-4 rounded-xl border border-slate-100 shadow-sm text-right">
                                <p class="text-slate-500 text-xs font-bold mb-1 uppercase">مامۆستا</p>
                                <p class="font-bold text-slate-800">
                                    <?php
                                    $t_name = '-';
                                    if (!empty($f['teacher_id'])) {
                                        $tr = run_prepared($conn, "SELECT COALESCE(NULLIF(t.full_name, ''), u.username) AS name FROM teachers t LEFT JOIN users u ON t.user_id = u.user_id WHERE t.teacher_id = ?", [$f['teacher_id']]);
                                        if ($tr) {
                                            $trow = $tr->fetch_assoc();
                                            $t_name = $trow['name'] ?? '-';
                                        }
                                    }
                                    echo htmlspecialchars($t_name);
                                    ?>
                                </p>
                            </div>
                            <div class="bg-indigo-600 p-4 rounded-xl shadow-md text-white text-center flex flex-col justify-center">
                                <p class="text-indigo-200 text-xs font-bold mb-1">نمرەی گشتی</p>
                                <p class="font-extrabold text-3xl"><?= $f['average_rating'] ?> <span class="text-sm font-normal text-indigo-300">/ 5</span></p>
                            </div>

                        </div>

                        <h3 class="font-bold text-slate-700 mb-4 text-right border-b pb-2">هەڵسەنگاندنی پرسیارەکان:</h3>
                        <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-4">
                            <?php foreach ($questions as $key => $label): ?>
                                <?php 
                                    $score = $f[$key]; 
                                    $percentage = ($score / 5) * 100;
                                    $colorClass = $score >= 4 ? 'bg-green-500' : ($score >= 3 ? 'bg-yellow-400' : 'bg-red-500');
                                ?>
                                <div class="bg-white p-4 rounded-xl border border-slate-100 shadow-sm relative overflow-hidden group-hover:shadow-md transition">
                                    <div class="text-right mb-2">
                                        <p class="text-slate-600 text-xs font-bold truncate" title="<?= $label ?>"><?= $label ?></p>
                                    </div>
                                    <div class="flex justify-between items-end mb-1">
                                        <span class="font-extrabold text-xl text-slate-800"><?= $score ?></span>
                                        <span class="text-[10px] text-slate-400">لە 5</span>
                                    </div>
                                    <div class="w-full bg-slate-100 rounded-full h-1.5 mt-2">
                                        <div class="<?= $colorClass ?> h-1.5 rounded-full transition-all duration-500" style="width: <?= $percentage ?>%"></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if (!empty($f['comment'])): ?>
                            <div class="mt-6 bg-amber-50 border border-amber-200 rounded-xl p-5 relative">
                                <svg class="w-8 h-8 text-amber-200 absolute top-4 right-4" fill="currentColor" viewBox="0 0 24 24"><path d="M14.017 21v-7.391c0-5.704 3.731-9.57 8.983-10.609l.995 2.151c-2.432.917-3.995 3.638-3.995 5.849h4v10h-9.983zm-14.017 0v-7.391c0-5.704 3.748-9.57 9-10.609l.996 2.151c-2.433.917-3.996 3.638-3.996 5.849h3.983v10h-9.983z"/></svg>
                                <p class="text-slate-500 text-sm font-bold mb-2 text-right relative z-10 pr-10">لێدوانی خوێندکار:</p>
                                <p class="text-slate-800 text-right font-medium relative z-10 pr-10 leading-relaxed"><?= nl2br(htmlspecialchars($f['comment'])) ?></p>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<footer class="text-center text-sm text-slate-500 mt-10 mb-6 font-medium no-print">
    &copy; <?= date("Y") ?> - سیستەمی شیکاری فیدباکی خوێندکاران
</footer>

<script>
document.addEventListener("DOMContentLoaded", function() {
    // 1. Get ALL modules from PHP (Securely JSON encoded)
    const allModules = <?= json_encode($all_modules_for_js) ?>;
    
    // 2. Get the HTML elements
    const deptSelect = document.getElementById('deptSelect');
    const stageSelect = document.getElementById('stageSelect');
    const semesterSelect = document.getElementById('semesterSelect');
    const moduleSelect = document.getElementById('moduleSelect');
    
    // Get the currently selected module from PHP so we don't lose it on page reload
    const currentSelectedModule = <?= json_encode($selected_module) ?>;

    // 3. The Function that updates the modules dropdown
    function updateModulesDropdown() {
        const deptId = deptSelect.value;
        const stageId = stageSelect.value;
        const semesterId = semesterSelect.value;
        
        // Reset the module dropdown
        moduleSelect.innerHTML = '<option value="">هەڵبژاردنی مۆدیول...</option>';
        
        // If no department is selected, disable the module dropdown
        if (!deptId) {
            moduleSelect.disabled = true;
            moduleSelect.classList.add('bg-slate-100', 'cursor-not-allowed');
            moduleSelect.classList.remove('bg-white');
            return;
        }
        
        // Enable it!
        moduleSelect.disabled = false;
        moduleSelect.classList.remove('bg-slate-100', 'cursor-not-allowed');
        moduleSelect.classList.add('bg-white');
        
        // 4. Update semester dropdown according to stage selection
        const prevSemester = semesterSelect.value;
        semesterSelect.innerHTML = '<option value="">هەموو سێمەستەرەکان</option>';
        if (stageId === '1') {
            const o1 = document.createElement('option'); o1.value = '1'; o1.textContent = 'یەکەم';
            const o2 = document.createElement('option'); o2.value = '2'; o2.textContent = 'دووەم';
            semesterSelect.appendChild(o1); semesterSelect.appendChild(o2);
        } else if (stageId === '2') {
            const o3 = document.createElement('option'); o3.value = '3'; o3.textContent = 'سێیەم';
            const o4 = document.createElement('option'); o4.value = '4'; o4.textContent = 'چوارەم';
            semesterSelect.appendChild(o3); semesterSelect.appendChild(o4);
        } else {
            // no stage selected -> show all semesters
            ['1','2','3','4'].forEach(v => {
                const opt = document.createElement('option'); opt.value = v;
                opt.textContent = v === '1' ? 'یەکەم' : (v === '2' ? 'دووەم' : (v === '3' ? 'سێیەم' : 'چوارەم'));
                semesterSelect.appendChild(opt);
            });
        }
        // restore previous semester selection if still available
        if ([...semesterSelect.options].some(o => o.value === prevSemester)) {
            semesterSelect.value = prevSemester;
        } else {
            semesterSelect.value = '';
        }

        // 5. Filter the modules based on Department and Semester (map stage->semesters)
        let filteredModules = allModules.filter(m => m.department_id == deptId);
        // If a specific semester is chosen, use it. Otherwise, if stage is chosen, map to its semesters.
        if (semesterId) {
            filteredModules = filteredModules.filter(m => m.semester == semesterId);
        } else if (stageId) {
            const allowed = (stageId === '1') ? ['1','2',1,2] : ['3','4',3,4];
            filteredModules = filteredModules.filter(m => allowed.includes(m.semester));
        }
        
        // 6. Add the filtered modules into the dropdown
        if (filteredModules.length === 0) {
            moduleSelect.innerHTML = '<option value="">هیچ مۆدیولێک نییە بۆ ئەم فلتەرە</option>';
            moduleSelect.disabled = true;
            moduleSelect.classList.add('bg-slate-100', 'cursor-not-allowed');
            moduleSelect.classList.remove('bg-white');
        } else {
            filteredModules.forEach(m => {
                const opt = document.createElement('option');
                opt.value = m.course_id;
                opt.textContent = m.name;
                
                // If this module was selected before the page loaded, keep it selected!
                if (String(m.course_id) === String(currentSelectedModule)) {
                    opt.selected = true;
                }
                
                moduleSelect.appendChild(opt);
            });
        }
    }

    // 7. Listen for changes in Department, Stage, or Semester
    deptSelect.addEventListener('change', updateModulesDropdown);
    stageSelect.addEventListener('change', updateModulesDropdown);
    semesterSelect.addEventListener('change', updateModulesDropdown);
    
    // 8. Run it once when the page loads to populate modules if a department is already selected!
    updateModulesDropdown();
});
</script>

</body>
</html>
