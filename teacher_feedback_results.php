<?php
session_start();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || (int) $_SESSION['role_id'] !== 3) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$user_id = (int) $_SESSION['user_id'];
$is_teacher_show_feedback = 0;

$settings_stmt = $conn->prepare("SELECT is_teacher_show_feedback FROM settings LIMIT 1");
if ($settings_stmt) {
    $settings_stmt->execute();
    $settings_row = $settings_stmt->get_result()->fetch_assoc();
    $is_teacher_show_feedback = isset($settings_row['is_teacher_show_feedback']) ? (int) $settings_row['is_teacher_show_feedback'] : 0;
    $settings_stmt->close();
}

if ($is_teacher_show_feedback !== 1) {
    header("Location: teacher_dashboard.php");
    exit();
}

$teacher = null;
$teacher_stmt = $conn->prepare("
    SELECT t.teacher_id, t.full_name, u.username, u.email
    FROM teachers t
    JOIN users u ON t.user_id = u.user_id
    WHERE t.user_id = ?
    LIMIT 1
");

if ($teacher_stmt) {
    $teacher_stmt->bind_param("i", $user_id);
    $teacher_stmt->execute();
    $teacher = $teacher_stmt->get_result()->fetch_assoc();
    $teacher_stmt->close();
}

if (!$teacher) {
    die("Teacher profile not found.");
}

$teacher_id = (int) $teacher['teacher_id'];
$teacher_name = !empty($teacher['full_name']) ? $teacher['full_name'] : $teacher['username'];

$selected_course_id = isset($_GET['course_id']) ? (int) $_GET['course_id'] : 0;
$selected_stage = isset($_GET['stage']) ? trim($_GET['stage']) : '';
$selected_semester = isset($_GET['semester']) ? trim($_GET['semester']) : '';
$selected_year = isset($_GET['year']) ? trim($_GET['year']) : '';
$selected_department = isset($_GET['department']) ? (int) $_GET['department'] : 0;
$has_all_filters = $selected_course_id > 0
    && $selected_stage !== ''
    && $selected_semester !== ''
    && $selected_year !== ''
    && $selected_department > 0;

function get_stage_semesters($stage) {
    if ((string) $stage === '1') {
        return [1, 2];
    }
    if ((string) $stage === '2') {
        return [3, 4];
    }
    return [];
}

function get_semester_label($semester) {
    $labels = [
        1 => 'Semester 1',
        2 => 'Semester 2',
        3 => 'Semester 3',
        4 => 'Semester 4'
    ];
    return $labels[(int) $semester] ?? ('Semester ' . $semester);
}

$available_years = [];
$year_stmt = $conn->prepare("
    SELECT DISTINCT c.year
    FROM assign_teachers_courses atc
    JOIN courses c ON c.course_id = atc.course_id
    WHERE atc.teacher_id = ? AND c.year IS NOT NULL AND c.year <> ''
    ORDER BY c.year DESC
");
if ($year_stmt) {
    $year_stmt->bind_param("i", $teacher_id);
    $year_stmt->execute();
    $year_res = $year_stmt->get_result();
    while ($row = $year_res->fetch_assoc()) {
        $available_years[] = $row['year'];
    }
    $year_stmt->close();
}

$all_courses = [];
$all_courses_stmt = $conn->prepare("
    SELECT DISTINCT c.course_id, c.course_name, c.semester, c.department_id, c.year, d.department_name
    FROM assign_teachers_courses atc
    JOIN courses c ON c.course_id = atc.course_id
    LEFT JOIN department d ON d.department_id = c.department_id
    WHERE atc.teacher_id = ?
    ORDER BY c.course_name ASC, c.year DESC, c.department_id ASC, c.semester ASC
");
if ($all_courses_stmt) {
    $all_courses_stmt->bind_param("i", $teacher_id);
    $all_courses_stmt->execute();
    $all_courses_res = $all_courses_stmt->get_result();
    while ($row = $all_courses_res->fetch_assoc()) {
        $all_courses[] = $row;
    }
    $all_courses_stmt->close();
}

$courses = [];
$course_filters = ["atc.teacher_id = ?", "c.state = 1"];
$course_params = [$teacher_id];
$course_types = "i";

if ($selected_department > 0) {
    $course_filters[] = "c.department_id = ?";
    $course_params[] = $selected_department;
    $course_types .= "i";
}
if ($selected_year !== '') {
    $course_filters[] = "c.year = ?";
    $course_params[] = $selected_year;
    $course_types .= "s";
}
if ($selected_semester !== '') {
    $course_filters[] = "c.semester = ?";
    $course_params[] = (int) $selected_semester;
    $course_types .= "i";
} else {
    $stage_semesters = get_stage_semesters($selected_stage);
    if (!empty($stage_semesters)) {
        $placeholders = implode(',', array_fill(0, count($stage_semesters), '?'));
        $course_filters[] = "c.semester IN ($placeholders)";
        foreach ($stage_semesters as $stage_semester) {
            $course_params[] = $stage_semester;
            $course_types .= "i";
        }
    }
}

$course_sql = "
    SELECT DISTINCT c.course_id, c.course_name, c.semester, c.department_id, c.year, d.department_name
    FROM assign_teachers_courses atc
    JOIN courses c ON c.course_id = atc.course_id
    LEFT JOIN department d ON d.department_id = c.department_id
    WHERE " . implode(' AND ', $course_filters) . "
    ORDER BY c.course_name ASC, c.year DESC, c.department_id ASC, c.semester ASC
";
$course_stmt = $conn->prepare($course_sql);
if ($course_stmt) {
    bind_dynamic_params($course_stmt, $course_types, $course_params);
    $course_stmt->execute();
    $course_res = $course_stmt->get_result();
    while ($row = $course_res->fetch_assoc()) {
        $courses[] = $row;
    }
    $course_stmt->close();
}

$where = ["f.teacher_id = ?"];
$params = [$teacher_id];
$types = "i";

if ($has_all_filters && $selected_course_id > 0) {
    $where[] = "c.course_id = ?";
    $params[] = $selected_course_id;
    $types .= "i";
}
if ($has_all_filters && $selected_stage !== '') {
    $where[] = "f.stage = ?";
    $params[] = (int) $selected_stage;
    $types .= "i";
}
if ($has_all_filters && $selected_semester !== '') {
    $where[] = "f.semester = ?";
    $params[] = (int) $selected_semester;
    $types .= "i";
}
if ($has_all_filters && $selected_department > 0) {
    $where[] = "f.department = ?";
    $params[] = $selected_department;
    $types .= "i";
}

$where_sql = implode(" AND ", $where);

function bind_dynamic_params($stmt, $types, &$params) {
    $bind = [$types];
    foreach ($params as $key => $value) {
        $bind[] = &$params[$key];
    }
    call_user_func_array([$stmt, 'bind_param'], $bind);
}

$overview = [
    'total_feedback' => 0,
    'avg_rating' => 0,
    'courses_count' => 0
];

$overview_sql = "
    SELECT
        COUNT(*) AS total_feedback,
        ROUND(AVG(f.average_rating), 2) AS avg_rating,
        COUNT(DISTINCT f.course_id) AS courses_count
    FROM feedback f
    LEFT JOIN courses c ON c.course_id = f.course_id
    WHERE $where_sql
";
$overview_stmt = $conn->prepare($overview_sql);
if ($has_all_filters && $overview_stmt) {
    bind_dynamic_params($overview_stmt, $types, $params);
    $overview_stmt->execute();
    $result = $overview_stmt->get_result()->fetch_assoc();
    if ($result) {
        $overview = [
            'total_feedback' => (int) ($result['total_feedback'] ?? 0),
            'avg_rating' => (float) ($result['avg_rating'] ?? 0),
            'courses_count' => (int) ($result['courses_count'] ?? 0)
        ];
    }
    $overview_stmt->close();
}

$question_averages = array_fill(0, 12, 0);
$question_sql = "
    SELECT
        ROUND(AVG(f.q0), 2) AS q0, ROUND(AVG(f.q1), 2) AS q1, ROUND(AVG(f.q2), 2) AS q2,
        ROUND(AVG(f.q3), 2) AS q3, ROUND(AVG(f.q4), 2) AS q4, ROUND(AVG(f.q5), 2) AS q5,
        ROUND(AVG(f.q6), 2) AS q6, ROUND(AVG(f.q7), 2) AS q7, ROUND(AVG(f.q8), 2) AS q8,
        ROUND(AVG(f.q9), 2) AS q9, ROUND(AVG(f.q10), 2) AS q10, ROUND(AVG(f.q11), 2) AS q11
    FROM feedback f
    LEFT JOIN courses c ON c.course_id = f.course_id
    WHERE $where_sql
";
$question_stmt = $conn->prepare($question_sql);
if ($has_all_filters && $question_stmt) {
    bind_dynamic_params($question_stmt, $types, $params);
    $question_stmt->execute();
    $row = $question_stmt->get_result()->fetch_assoc();
    if ($row) {
        for ($i = 0; $i < 12; $i++) {
            $question_averages[$i] = (float) ($row['q' . $i] ?? 0);
        }
    }
    $question_stmt->close();
}

$course_breakdown = [];
$course_sql = "
    SELECT
        c.course_name AS module,
        MIN(d.department_name) AS department_name,
        MIN(f.stage) AS stage,
        MIN(f.semester) AS semester,
        COUNT(*) AS feedback_count,
        ROUND(AVG(f.average_rating), 2) AS avg_rating,
        MAX(f.submission_date) AS latest_feedback
    FROM feedback f
    LEFT JOIN courses c ON c.course_id = f.course_id
    LEFT JOIN department d ON d.department_id = f.department
    WHERE $where_sql
    GROUP BY f.course_id
    ORDER BY avg_rating DESC, feedback_count DESC, module ASC
";
$course_breakdown_stmt = $conn->prepare($course_sql);
if ($has_all_filters && $course_breakdown_stmt) {
    bind_dynamic_params($course_breakdown_stmt, $types, $params);
    $course_breakdown_stmt->execute();
    $course_res = $course_breakdown_stmt->get_result();
    while ($row = $course_res->fetch_assoc()) {
        $course_breakdown[] = $row;
    }
    $course_breakdown_stmt->close();
}

$questions = [
    "Course goals were clear",
    "Content was useful and relevant",
    "Teacher was well prepared",
    "Teacher explained clearly",
    "Teacher respected lecture time",
    "Activities and assessment felt fair",
    "Teacher treated students respectfully",
    "Questions were welcomed and answered",
    "Student feedback was taken seriously",
    "Materials were uploaded to Moodle",
    "Exams matched the course content",
    "Learning resources were up to date"
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Feedback Results</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body class="bg-[radial-gradient(circle_at_top,_#fef3c7,_#f8fafc_40%,_#e0f2fe_100%)] text-slate-800">
<div class="min-h-screen">
    <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
        <nav class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-[22px] border border-white/70 bg-white/80 px-5 py-4 shadow-lg shadow-slate-200/60 backdrop-blur">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.25em] text-slate-400">Teacher Portal</p>
                <p class="text-lg font-bold text-slate-900"><?= htmlspecialchars($teacher_name) ?></p>
            </div>
            <div class="flex flex-wrap gap-3">
                <a href="teacher_dashboard.php" class="rounded-full border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-600 transition hover:border-slate-400 hover:bg-slate-50">Dashboard</a>
                <a href="logout.php" class="rounded-full bg-rose-50 px-4 py-2 text-sm font-semibold text-rose-600 transition hover:bg-rose-100">Logout</a>
            </div>
        </nav>

        <section class="relative overflow-hidden rounded-[28px] border border-white/60 bg-slate-900 px-6 py-8 text-white shadow-2xl shadow-slate-300/40">
            <div class="absolute inset-0 bg-[linear-gradient(135deg,rgba(245,158,11,0.25),rgba(14,165,233,0.18),rgba(15,23,42,0.95))]"></div>
            <div class="absolute -right-16 -top-20 h-64 w-64 rounded-full bg-amber-300/20 blur-3xl"></div>
            <div class="absolute -left-10 bottom-0 h-56 w-56 rounded-full bg-sky-400/20 blur-3xl"></div>
            <div class="relative grid gap-6 lg:grid-cols-[1.6fr_0.8fr] lg:items-end">
                <div>
                    <p class="mb-3 inline-flex rounded-full border border-white/20 bg-white/10 px-3 py-1 text-xs font-semibold uppercase tracking-[0.25em] text-amber-200">Teacher Feedback Center</p>
                    <h1 class="max-w-3xl text-3xl font-black tracking-tight sm:text-4xl">See how students experience your teaching, course by course.</h1>
                    <p class="mt-3 max-w-2xl text-sm leading-6 text-slate-200 sm:text-base">A clean snapshot of ratings, comments, and question-level trends so you can quickly spot strengths and improvement areas.</p>
                </div>
                <div class="grid gap-3 rounded-3xl border border-white/15 bg-white/10 p-5 backdrop-blur">
                    <div>
                        <p class="text-xs uppercase tracking-[0.25em] text-slate-300">Teacher</p>
                        <p class="mt-1 text-2xl font-bold"><?= htmlspecialchars($teacher_name) ?></p>
                    </div>
                    <div class="flex flex-wrap gap-2 text-sm text-slate-200">
                        <span class="rounded-full bg-white/10 px-3 py-1"><?= htmlspecialchars($teacher['email']) ?></span>
                        <span class="rounded-full bg-white/10 px-3 py-1"><?= date('F j, Y') ?></span>
                    </div>
                </div>
            </div>
        </section>

        <section class="mt-8 rounded-[26px] border border-slate-200/80 bg-white/90 p-6 shadow-xl shadow-slate-200/60 backdrop-blur">
            <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-xl font-bold text-slate-900">Filter Results</h2>
                    <p class="text-sm text-slate-500">Focus on one course, semester, stage, or department.</p>
                </div>
                <a href="teacher_feedback_results.php" class="rounded-full border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-600 transition hover:border-slate-400 hover:bg-slate-50">Clear filters</a>
            </div>
            <form method="GET" class="grid gap-4 md:grid-cols-2 xl:grid-cols-5">
                <div>
                    <label for="stage" class="mb-2 block text-sm font-semibold text-slate-700">Stage</label>
                    <select id="stage" name="stage" class="w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm outline-none transition focus:border-amber-400 focus:bg-white">
                        <option value="">Select stage</option>
                        <option value="1" <?= $selected_stage === '1' ? 'selected' : '' ?>>Stage 1</option>
                        <option value="2" <?= $selected_stage === '2' ? 'selected' : '' ?>>Stage 2</option>
                    </select>
                </div>
                <div>
                    <label for="semester" class="mb-2 block text-sm font-semibold text-slate-700">Semester</label>
                    <select id="semester" name="semester" class="w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm outline-none transition focus:border-amber-400 focus:bg-white">
                        <option value="">Select semester</option>
                        <option value="1" <?= $selected_semester === '1' ? 'selected' : '' ?>>Semester 1</option>
                        <option value="2" <?= $selected_semester === '2' ? 'selected' : '' ?>>Semester 2</option>
                        <option value="3" <?= $selected_semester === '3' ? 'selected' : '' ?>>Semester 3</option>
                        <option value="4" <?= $selected_semester === '4' ? 'selected' : '' ?>>Semester 4</option>
                    </select>
                </div>
                <div>
                    <label for="year" class="mb-2 block text-sm font-semibold text-slate-700">Academic year</label>
                    <select id="year" name="year" class="w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm outline-none transition focus:border-amber-400 focus:bg-white">
                        <option value="">Select year</option>
                        <?php foreach ($available_years as $year): ?>
                            <option value="<?= htmlspecialchars($year) ?>" <?= $selected_year === $year ? 'selected' : '' ?>>
                                <?= htmlspecialchars($year) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="department" class="mb-2 block text-sm font-semibold text-slate-700">Department</label>
                    <select id="department" name="department" class="w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm outline-none transition focus:border-amber-400 focus:bg-white">
                        <option value="0">Select department</option>
                        <?php
                        $seen_departments = [];
                        foreach ($all_courses as $course):
                            $department_id = (int) $course['department_id'];
                            if ($department_id <= 0 || isset($seen_departments[$department_id])) {
                                continue;
                            }
                            $seen_departments[$department_id] = true;
                        ?>
                            <option value="<?= $department_id ?>" <?= $selected_department === $department_id ? 'selected' : '' ?>>
                                <?= htmlspecialchars($course['department_name'] ?: ('Department ' . $department_id)) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="course_id" class="mb-2 block text-sm font-semibold text-slate-700">Course</label>
                    <select id="course_id" name="course_id" class="w-full rounded-2xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm outline-none transition focus:border-amber-400 focus:bg-white">
                        <option value="0">Select course</option>
                        <?php foreach ($all_courses as $course): ?>
                            <option value="<?= (int) $course['course_id'] ?>" <?= $selected_course_id === (int) $course['course_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($course['course_name']) ?>
                                <?= htmlspecialchars(' - ' . ($course['department_name'] ?: ('Department ' . $course['department_id']))) ?>
                                <?= htmlspecialchars(' - ' . get_semester_label($course['semester'])) ?>
                                <?= !empty($course['year']) ? htmlspecialchars(' - ' . $course['year']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="md:col-span-2 xl:col-span-5 flex flex-wrap justify-end gap-3 pt-2">
                    <a href="teacher_dashboard.php" class="rounded-full border border-slate-300 px-5 py-3 text-sm font-semibold text-slate-600 transition hover:border-slate-400 hover:bg-slate-50">Back to dashboard</a>
                    <button type="submit" class="rounded-full bg-slate-900 px-6 py-3 text-sm font-semibold text-white shadow-lg shadow-slate-300 transition hover:-translate-y-0.5 hover:bg-slate-800">Apply filters</button>
                </div>
            </form>
        </section>

        <?php if (!$has_all_filters): ?>
        <section class="mt-8 rounded-[28px] border border-dashed border-slate-300 bg-white/80 p-10 text-center shadow-lg shadow-slate-200/50">
            <h2 class="text-2xl font-bold text-slate-900">Choose All Filters First</h2>
            <p class="mt-3 text-sm text-slate-500">Select stage, semester, academic year, department, and course to load your feedback results.</p>
        </section>
        <?php else: ?>
        <section class="mt-8 grid gap-4 md:grid-cols-3 xl:grid-cols-3">
            <div class="rounded-[24px] border border-amber-200 bg-gradient-to-br from-amber-50 to-white p-6 shadow-lg shadow-amber-100/70">
                <p class="text-sm font-semibold text-amber-700">Total feedback</p>
                <p class="mt-3 text-4xl font-black text-slate-900"><?= number_format($overview['total_feedback']) ?></p>
                <p class="mt-2 text-sm text-slate-500">Student submissions included in this view.</p>
            </div>
            <div class="rounded-[24px] border border-sky-200 bg-gradient-to-br from-sky-50 to-white p-6 shadow-lg shadow-sky-100/70">
                <p class="text-sm font-semibold text-sky-700">Average score</p>
                <p class="mt-3 text-4xl font-black text-slate-900"><?= number_format($overview['avg_rating'], 2) ?><span class="ml-1 text-lg font-semibold text-slate-400">/ 5</span></p>
                <p class="mt-2 text-sm text-slate-500">Overall teaching rating in the current filter.</p>
            </div>
            <div class="rounded-[24px] border border-emerald-200 bg-gradient-to-br from-emerald-50 to-white p-6 shadow-lg shadow-emerald-100/70">
                <p class="text-sm font-semibold text-emerald-700">Courses covered</p>
                <p class="mt-3 text-4xl font-black text-slate-900"><?= number_format($overview['courses_count']) ?></p>
                <p class="mt-2 text-sm text-slate-500">Distinct course targets represented here.</p>
            </div>
        </section>

        <section class="mt-8 grid gap-6 xl:grid-cols-[1.25fr_0.95fr]">
            <div class="rounded-[28px] border border-slate-200/80 bg-white p-6 shadow-xl shadow-slate-200/60">
                <div class="mb-6 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-bold text-slate-900">Question-by-Question View</h2>
                        <p class="text-sm text-slate-500">A quick scan of where students scored each area.</p>
                    </div>
                    <div class="rounded-full bg-slate-100 px-4 py-2 text-sm font-semibold text-slate-600">12 questions</div>
                </div>
                <?php if ($overview['total_feedback'] > 0): ?>
                    <div class="h-[360px]">
                        <canvas id="questionsChart"></canvas>
                    </div>
                <?php else: ?>
                    <div class="rounded-3xl border border-dashed border-slate-300 bg-slate-50 p-10 text-center text-slate-500">
                        No feedback found for the current filters.
                    </div>
                <?php endif; ?>
            </div>

            <div class="rounded-[28px] border border-slate-200/80 bg-white p-6 shadow-xl shadow-slate-200/60">
                <div class="mb-6 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-bold text-slate-900">Score Guide</h2>
                        <p class="text-sm text-slate-500">Simple interpretation to help you read the results.</p>
                    </div>
                </div>
                <div class="space-y-4">
                    <div class="rounded-3xl border border-emerald-200 bg-emerald-50 p-4">
                        <p class="font-bold text-emerald-800">4.00 - 5.00</p>
                        <p class="mt-1 text-sm text-emerald-700">Strong performance. Students are consistently positive here.</p>
                    </div>
                    <div class="rounded-3xl border border-amber-200 bg-amber-50 p-4">
                        <p class="font-bold text-amber-800">3.00 - 3.99</p>
                        <p class="mt-1 text-sm text-amber-700">Stable but with room to improve or clarify expectations.</p>
                    </div>
                    <div class="rounded-3xl border border-rose-200 bg-rose-50 p-4">
                        <p class="font-bold text-rose-800">Below 3.00</p>
                        <p class="mt-1 text-sm text-rose-700">Priority area. Worth reviewing comments and course context closely.</p>
                    </div>
                </div>
                <div class="mt-6 rounded-3xl bg-slate-900 p-5 text-white">
                    <p class="text-xs uppercase tracking-[0.25em] text-slate-400">Current snapshot</p>
                    <p class="mt-2 text-3xl font-black"><?= number_format($overview['avg_rating'], 2) ?><span class="ml-1 text-base font-semibold text-slate-400">/ 5</span></p>
                    <p class="mt-2 text-sm text-slate-300">Your current overall average across the active filter selection.</p>
                </div>
            </div>
        </section>

        <section class="mt-8">
            <div class="rounded-[28px] border border-slate-200/80 bg-white p-6 shadow-xl shadow-slate-200/60">
                <div class="mb-6 flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-xl font-bold text-slate-900">Course Performance</h2>
                        <p class="text-sm text-slate-500">See how each course is trending in this filtered view.</p>
                    </div>
                    <div class="rounded-full bg-slate-100 px-4 py-2 text-sm font-semibold text-slate-600"><?= count($course_breakdown) ?> course rows</div>
                </div>
                <?php if (!empty($course_breakdown)): ?>
                    <div class="space-y-4">
                        <?php foreach ($course_breakdown as $row): ?>
                            <?php
                            $avg = (float) $row['avg_rating'];
                            $bar_color = $avg >= 4 ? 'bg-emerald-500' : ($avg >= 3 ? 'bg-amber-400' : 'bg-rose-500');
                            $width = max(0, min(100, ($avg / 5) * 100));
                            ?>
                            <div class="rounded-[24px] border border-slate-200 bg-slate-50/80 p-5 transition hover:border-slate-300 hover:bg-white">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h3 class="text-lg font-bold text-slate-900"><?= htmlspecialchars($row['module']) ?></h3>
                                        <p class="mt-1 text-sm text-slate-500">
                                            <?= htmlspecialchars($row['department_name'] ?: 'Department not set') ?>
                                            • Stage <?= htmlspecialchars($row['stage'] ?? '-') ?>
                                            • Semester <?= htmlspecialchars($row['semester'] ?? '-') ?>
                                        </p>
                                    </div>
                                    <div class="rounded-2xl bg-white px-4 py-3 text-right shadow-sm">
                                        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-slate-400">Average</p>
                                        <p class="text-2xl font-black text-slate-900"><?= number_format($avg, 2) ?><span class="ml-1 text-sm font-semibold text-slate-400">/ 5</span></p>
                                    </div>
                                </div>
                                <div class="mt-4 h-3 overflow-hidden rounded-full bg-slate-200">
                                    <div class="<?= $bar_color ?> h-full rounded-full" style="width: <?= $width ?>%"></div>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-sm text-slate-500">
                                    <span><?= number_format((int) $row['feedback_count']) ?> submissions</span>
                                    <span>Latest: <?= htmlspecialchars(date('M j, Y', strtotime($row['latest_feedback']))) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="rounded-3xl border border-dashed border-slate-300 bg-slate-50 p-10 text-center text-slate-500">
                        No course-level results matched your filters.
                    </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
</div>

<?php if ($has_all_filters && $overview['total_feedback'] > 0): ?>
<script>
const questionLabels = <?= json_encode($questions) ?>;
const questionAverages = <?= json_encode($question_averages) ?>;

const ctx = document.getElementById('questionsChart');
if (ctx) {
    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: questionLabels,
            datasets: [{
                label: 'Average score',
                data: questionAverages,
                backgroundColor: [
                    '#f59e0b', '#fbbf24', '#fcd34d', '#38bdf8',
                    '#0ea5e9', '#2563eb', '#22c55e', '#10b981',
                    '#14b8a6', '#6366f1', '#8b5cf6', '#ec4899'
                ],
                borderRadius: 10,
                borderSkipped: false
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    display: false
                },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            return 'Average: ' + context.raw + ' / 5';
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    max: 5,
                    grid: {
                        color: 'rgba(148, 163, 184, 0.18)'
                    },
                    ticks: {
                        stepSize: 1
                    }
                },
                x: {
                    ticks: {
                        maxRotation: 0,
                        minRotation: 0,
                        autoSkip: false,
                        callback: function(value, index) {
                            return 'Q' + (index + 1);
                        }
                    },
                    grid: {
                        display: false
                    }
                }
            }
        }
    });
}
</script>
<?php endif; ?>
<script>
const allCourses = <?= json_encode($all_courses, JSON_UNESCAPED_UNICODE) ?>;
const selectedCourseId = <?= json_encode((string) $selected_course_id) ?>;

function stageSemesters(stage) {
    if (String(stage) === '1') return ['1', '2'];
    if (String(stage) === '2') return ['3', '4'];
    return [];
}

function courseLabel(course) {
    const departmentName = course.department_name || ('Department ' + course.department_id);
    const semesterMap = {
        1: 'Semester 1',
        2: 'Semester 2',
        3: 'Semester 3',
        4: 'Semester 4'
    };
    const semesterLabel = semesterMap[Number(course.semester)] || ('Semester ' + course.semester);
    let label = `${course.course_name} - ${departmentName} - ${semesterLabel}`;
    if (course.year) {
        label += ` - ${course.year}`;
    }
    return label;
}

function updateDepartmentOptions() {
    const deptSelect = document.getElementById('department');
    const stageSelect = document.getElementById('stage');
    const semesterSelect = document.getElementById('semester');
    const yearSelect = document.getElementById('year');

    if (!deptSelect || !stageSelect || !semesterSelect || !yearSelect) return;

    const stageValue = stageSelect.value;
    const semesterValue = semesterSelect.value;
    const yearValue = yearSelect.value;

    let filtered = allCourses.filter((course) => {
        if (yearValue && String(course.year || '') !== yearValue) return false;
        if (semesterValue) return String(course.semester) === semesterValue;
        if (stageValue) return stageSemesters(stageValue).includes(String(course.semester));
        return true;
    });

    const seenDepts = new Set();
    const currentDeptVal = deptSelect.value;
    deptSelect.innerHTML = '';
    const defOpt = document.createElement('option');
    defOpt.value = '0';
    defOpt.textContent = 'Select department';
    deptSelect.appendChild(defOpt);

    filtered.forEach((course) => {
        const deptId = String(course.department_id);
        if (seenDepts.has(deptId)) return;
        seenDepts.add(deptId);
        const opt = document.createElement('option');
        opt.value = deptId;
        opt.textContent = course.department_name || ('Department ' + deptId);
        if (deptId === currentDeptVal) opt.selected = true;
        deptSelect.appendChild(opt);
    });

    if (![...deptSelect.options].some((o) => o.value === currentDeptVal)) {
        deptSelect.value = '0';
    }
}

function updateCourseOptions() {
    const courseSelect = document.getElementById('course_id');
    const stageSelect = document.getElementById('stage');
    const semesterSelect = document.getElementById('semester');
    const yearSelect = document.getElementById('year');
    const departmentSelect = document.getElementById('department');

    if (!courseSelect || !stageSelect || !semesterSelect || !yearSelect || !departmentSelect) {
        return;
    }

    const currentValue = courseSelect.value || selectedCourseId || '0';
    const stageValue = stageSelect.value;
    const semesterValue = semesterSelect.value;
    const yearValue = yearSelect.value;
    const departmentValue = departmentSelect.value;

    let filteredCourses = allCourses.filter((course) => {
        if (departmentValue && departmentValue !== '0' && String(course.department_id) !== departmentValue) {
            return false;
        }
        if (yearValue && String(course.year || '') !== yearValue) {
            return false;
        }
        if (semesterValue) {
            return String(course.semester) === semesterValue;
        }
        if (stageValue) {
            return stageSemesters(stageValue).includes(String(course.semester));
        }
        return true;
    });

    const seen = new Set();
    filteredCourses = filteredCourses.filter((course) => {
        const key = String(course.course_id);
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
    });

    courseSelect.innerHTML = '';
    const defaultOption = document.createElement('option');
    defaultOption.value = '0';
    defaultOption.textContent = filteredCourses.length ? 'Select course' : 'No courses found';
    courseSelect.appendChild(defaultOption);

    filteredCourses.forEach((course) => {
        const option = document.createElement('option');
        option.value = String(course.course_id);
        option.textContent = courseLabel(course);
        if (String(course.course_id) === currentValue) {
            option.selected = true;
        }
        courseSelect.appendChild(option);
    });

    if (![...courseSelect.options].some((option) => option.value === currentValue)) {
        courseSelect.value = '0';
    }
}

['stage', 'semester', 'year'].forEach((id) => {
    const element = document.getElementById(id);
    if (element) {
        element.addEventListener('change', function() {
            updateDepartmentOptions();
            updateCourseOptions();
        });
    }
});

document.getElementById('department').addEventListener('change', updateCourseOptions);

updateDepartmentOptions();
updateCourseOptions();
</script>
</body>
</html>
