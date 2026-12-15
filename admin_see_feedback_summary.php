<?php
session_start();

// Security Check: Ensure only logged-in users with role 4 or 6 can access
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || !in_array(intval($_SESSION['role_id']), [4,6], true)) {
    header("Location: index.php");
    exit();
}

// Include database connection (uses mysqli)
include 'db_connection.php';

// Fetch Statistics (mysqli-safe)
$stats = [
    'total_feedbacks' => 0,
    'total_students' => 0,
    'total_departments' => 0,
    'total_modules' => 0,
    'avg_rating' => 0
];

$top_modules = [];

if (!isset($conn) || ($conn instanceof mysqli && $conn->connect_error)) {
    error_log('admin_feedback: database connection not available');
} else {
    // Total Feedbacks
    $res = $conn->query("SELECT COUNT(*) as total FROM feedback");
    $row = $res ? $res->fetch_assoc() : null;
    $stats['total_feedbacks'] = $row ? (int)$row['total'] : 0;

    // Total Students (role_id = 2 for students)
    $res = $conn->query("SELECT COUNT(*) as total FROM users WHERE role_id = 2");
    $row = $res ? $res->fetch_assoc() : null;
    $stats['total_students'] = $row ? (int)$row['total'] : 0;

    // Total Departments
    $res = $conn->query("SELECT COUNT(*) as total FROM department");
    $row = $res ? $res->fetch_assoc() : null;
    $stats['total_departments'] = $row ? (int)$row['total'] : 0;

    // Total Modules (courses table used as 'modules')
    $res = $conn->query("SELECT COUNT(*) as total FROM courses");
    $row = $res ? $res->fetch_assoc() : null;
    $stats['total_modules'] = $row ? (int)$row['total'] : 0;

    // Average Rating Across All Feedbacks
    $res = $conn->query("SELECT AVG(average_rating) as avg_rating FROM feedback");
    $row = $res ? $res->fetch_assoc() : null;
    $avg_result = $row ? $row['avg_rating'] : null;
    $stats['avg_rating'] = $avg_result !== null ? round((float)$avg_result, 2) : 0;

    // Top 5 Highest Rated Modules
    $sql = "
        SELECT c.course_name AS module, COUNT(*) as feedback_count, AVG(f.average_rating) as avg_rating
        FROM feedback f
        JOIN courses c ON c.course_id = f.course_id
        GROUP BY f.course_id
        HAVING feedback_count > 0
        ORDER BY avg_rating DESC
        LIMIT 5
    ";
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $top_modules[] = $r;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="ckb" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داشبۆردی سەرەکی</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 min-h-screen font-sans">

<div class="max-w-5xl mx-auto mt-6 px-4 sm:px-6 lg:px-8">
    
    <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-6 mb-8 flex justify-between items-center">
        <div class="flex items-center gap-4">
            <div class="bg-indigo-600 text-white w-12 h-12 rounded-full flex items-center justify-center font-bold text-xl shadow-md">
                A
            </div>
            <div>
                <h1 class="text-2xl font-extrabold text-slate-800">بەخێربێیت، بەڕێوەبەر</h1>
                <p class="text-sm font-medium text-slate-500">سیستەمی بەڕێوەبردنی فیدباکی خوێندکاران</p>
            </div>
        </div>
        <a href="logout.php" class="bg-rose-50 text-rose-600 border border-rose-200 px-5 py-2.5 rounded-xl hover:bg-rose-100 transition font-bold flex items-center gap-2">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/></svg>
            چوونەدەرەوە
        </a>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-6 mb-8">
        <div class="bg-white rounded-2xl p-6 shadow-sm border border-slate-200 border-b-4 border-b-indigo-500 hover:shadow-md transition">
            <p class="text-slate-500 text-sm font-bold mb-1">کۆی فیدباکەکان</p>
            <p class="text-3xl font-extrabold text-slate-800"><?= number_format($stats['total_feedbacks']) ?></p>
        </div>
        
        <div class="bg-white rounded-2xl p-6 shadow-sm border border-slate-200 border-b-4 border-b-blue-500 hover:shadow-md transition">
            <p class="text-slate-500 text-sm font-bold mb-1">خوێندکاران</p>
            <p class="text-3xl font-extrabold text-slate-800"><?= number_format($stats['total_students']) ?></p>
        </div>
        
        <div class="bg-white rounded-2xl p-6 shadow-sm border border-slate-200 border-b-4 border-b-emerald-500 hover:shadow-md transition">
            <p class="text-slate-500 text-sm font-bold mb-1">بەشەکان</p>
            <p class="text-3xl font-extrabold text-slate-800"><?= number_format($stats['total_departments']) ?></p>
        </div>
        
        <div class="bg-white rounded-2xl p-6 shadow-sm border border-slate-200 border-b-4 border-b-purple-500 hover:shadow-md transition">
            <p class="text-slate-500 text-sm font-bold mb-1">مۆدیولەکان (بابەت)</p>
            <p class="text-3xl font-extrabold text-slate-800"><?= number_format($stats['total_modules']) ?></p>
        </div>

        <div class="bg-white rounded-2xl p-6 shadow-sm border border-slate-200 border-b-4 border-b-amber-500 hover:shadow-md transition">
            <p class="text-slate-500 text-sm font-bold mb-1">تێکڕای هەڵسەنگاندن</p>
            <div class="flex items-end gap-1">
                <p class="text-3xl font-extrabold text-slate-800"><?= $stats['avg_rating'] ?></p>
                <p class="text-sm font-bold text-slate-400 mb-1">/ 5</p>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
        <div class="lg:col-span-2 bg-white rounded-2xl shadow-sm border border-slate-200 p-8">
            <h2 class="text-xl font-bold text-slate-800 mb-6 border-b pb-3">خزمەتگوزارییەکان (بەشەکان)</h2>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                
                <a href="view_feedback.php" class="group flex items-center p-5 rounded-xl border border-slate-200 hover:border-indigo-400 hover:bg-indigo-50 transition">
                    <div class="bg-indigo-100 p-3 rounded-lg group-hover:bg-indigo-600 group-hover:text-white transition text-indigo-600 ml-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800 text-lg">شیکاری فیدباکەکان</h3>
                        <p class="text-sm text-slate-500 font-medium">بینین و شیکردنەوەی پێشکەوتووی فیدباک</p>
                    </div>
                </a>

                <a href="teacher_evaluation.php" class="group flex items-center p-5 rounded-xl border border-slate-200 hover:border-purple-400 hover:bg-purple-50 transition">
                    <div class="bg-purple-100 p-3 rounded-lg group-hover:bg-purple-600 group-hover:text-white transition text-purple-600 ml-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800 text-lg">هەڵسەنگاندنی مامۆستا</h3>
                        <p class="text-sm text-slate-500 font-medium">ئاستی مامۆستاکان بەپێی بابەتەکان</p>
                    </div>
                </a>

                <a href="banned_student.php" class="group flex items-center p-5 rounded-xl border border-slate-200 hover:border-rose-400 hover:bg-rose-50 transition">
                    <div class="bg-rose-100 p-3 rounded-lg group-hover:bg-rose-600 group-hover:text-white transition text-rose-600 ml-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                    </div>
                    <div>
                        <h3 class="font-bold text-slate-800 text-lg">خوێندکارانی بەربەست</h3>
                        <p class="text-sm text-slate-500 font-medium">پشکنینی ئەوانەی فیدباکیان نەناردووە</p>
                    </div>
                </a>

            </div>
        </div>

        <div class="bg-white rounded-2xl shadow-sm border border-slate-200 p-8">
            <h2 class="text-xl font-bold text-slate-800 mb-6 border-b pb-3 flex items-center gap-2">
                <svg class="w-6 h-6 text-amber-500" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg>
                باشترین مۆدیولەکان
            </h2>
            <div class="space-y-4">
                <?php if (!empty($top_modules)): ?>
                    <?php foreach ($top_modules as $idx => $mod): ?>
                        <div class="bg-slate-50 border border-slate-100 rounded-xl p-4 flex items-center justify-between hover:bg-amber-50 transition">
                            <div class="flex items-center gap-3">
                                <div class="bg-gradient-to-br from-amber-400 to-orange-500 text-white w-8 h-8 rounded-full flex items-center justify-center font-bold text-sm shadow-sm">
                                    <?= $idx + 1 ?>
                                </div>
                                <div class="text-right">
                                    <h4 class="font-bold text-slate-800 text-sm"><?= htmlspecialchars($mod['module']) ?></h4>
                                    <p class="text-xs text-slate-500 font-medium"><?= $mod['feedback_count'] ?> فیدباک</p>
                                </div>
                            </div>
                            <div class="bg-white px-3 py-1 rounded-lg border border-amber-200 shadow-sm">
                                <span class="font-extrabold text-amber-600"><?= round($mod['avg_rating'], 2) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="text-center text-slate-500 py-8 font-medium">هیچ مۆدیولێک داتا و هەڵسەنگاندنی نییە</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<footer class="text-center text-sm text-slate-500 mt-10 mb-6 font-medium">
    &copy; <?= date("Y") ?> - سیستەمی شیکاری فیدباکی خوێندکاران
</footer>

</body>
</html>