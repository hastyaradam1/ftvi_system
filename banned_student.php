<?php
session_start();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || !in_array((int) $_SESSION['role_id'], [4, 6], true)) {
    header('Location: index.php');
    exit();
}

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

    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $result = $stmt->get_result();
    $cache[$key] = $result && $result->num_rows > 0;
    $stmt->close();

    return $cache[$key];
}

function render_banned_students_results($filter_dept, $filter_semester, $incomplete_students) {
    ob_start();

    if (empty($filter_dept) || empty($filter_semester)) {
        ?>
        <div class="bg-white rounded-2xl shadow-xl p-12 text-center">
            <h2 class="text-2xl font-bold text-yellow-600">تکایە بەش و سەمستەر هەڵبژێرە</h2>
            <p class="text-gray-600">ئەم لاپەڕەیە داتاکان نیشاندەدات تەنها کاتێک هەردوو فلتەر هەڵبژێرن.</p>
        </div>
        <?php
    } elseif (!empty($incomplete_students)) {
        ?>
        <div class="space-y-4">
            <?php foreach ($incomplete_students as $idx => $student): ?>
                <div class="bg-white rounded-xl shadow-lg p-6 border-r-4 border-red-500 hover:shadow-xl transition">
                    <div class="flex justify-between items-start mb-4">
                        <div class="flex items-center gap-3">
                            <span class="bg-red-100 text-red-700 px-3 py-1 rounded-full text-sm">#<?= $idx + 1 ?></span>
                        </div>
                        <div class="text-right">
                            <h3 class="text-xl font-bold text-gray-800"><?= htmlspecialchars($student['fullname']) ?></h3>
                            <p class="text-sm text-gray-500">@<?= htmlspecialchars($student['username']) ?></p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                        <div class="bg-gray-50 p-4 rounded-lg text-right">
                            <p class="text-gray-600 text-sm">بەش</p>
                            <p class="font-bold text-gray-800"><?= htmlspecialchars($student['department_name']) ?></p>
                        </div>
                        <div class="bg-blue-50 p-4 rounded-lg text-right">
                            <p class="text-gray-600 text-sm">ڕێژەی ناردن</p>
                            <p class="font-bold text-blue-700"><?= $student['submitted_count'] ?> / <?= $student['required_count'] ?></p>
                        </div>
                    </div>

                    <?php if (!empty($student['missing_modules'])): ?>
                        <div class="bg-red-50 border border-red-200 rounded-lg p-4 text-right">
                            <p class="font-semibold text-gray-700 mb-2">وانە تەواونەکراوەکان:</p>
                            <div class="flex flex-wrap gap-2 justify-end">
                                <?php foreach ($student['missing_modules'] as $module): ?>
                                    <span class="bg-white border border-red-300 text-red-700 px-3 py-1 rounded-lg text-sm">
                                        <?= htmlspecialchars($module) ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    } else {
        ?>
        <div class="bg-white rounded-2xl shadow-xl p-12 text-center">
            <h2 class="text-2xl font-bold text-green-600">هیچ کێشەیەک نییە!</h2>
            <p class="text-gray-600">هەموو خوێندکاران لە بەشی دیاریکراو و سەمێستەری هەڵبژێردراو فیدباکەکانیان تەواو کردووە.</p>
        </div>
        <?php
    }

    return ob_get_clean();
}

$departments = [];
$dres = $conn->query("SELECT department_id AS id, department_name AS name FROM department ORDER BY department_name ASC");
if ($dres) {
    while ($r = $dres->fetch_assoc()) {
        $departments[$r['id']] = $r['name'];
    }
}

$all_modules = [];
$semesters = [1, 2, 3, 4];
$courses_has_year = column_exists($conn, 'courses', 'year');
$courses_has_state = column_exists($conn, 'courses', 'state');

if ($courses_has_year && $courses_has_state) {
    $courses_sql = "
        SELECT c.department_id, c.course_id, c.course_name AS name, c.semester
        FROM courses c
        INNER JOIN (
            SELECT department_id, semester, MAX(year) AS latest_year
            FROM courses
            WHERE course_name IS NOT NULL
              AND state = 1
            GROUP BY department_id, semester
        ) latest
            ON latest.department_id = c.department_id
           AND latest.semester = c.semester
           AND latest.latest_year = c.year
        WHERE c.course_name IS NOT NULL
          AND c.state = 1
        GROUP BY c.department_id, c.semester, c.course_id
        ORDER BY c.department_id ASC, c.semester ASC, c.course_name ASC
    ";
} else {
    $courses_sql = "
        SELECT department_id, course_id, course_name AS name, semester
        FROM courses
        WHERE course_name IS NOT NULL
        ORDER BY department_id ASC, semester ASC, course_name ASC
    ";
}

$cres = $conn->query($courses_sql);
if ($cres) {
    while ($r = $cres->fetch_assoc()) {
        $dept = $r['department_id'];
        $course_id = (int) $r['course_id'];
        $name = trim((string) ($r['name'] ?? ''));
        $sem = isset($r['semester']) ? $r['semester'] : null;

        if ($dept === null) {
            continue;
        }

        if (!isset($all_modules[$dept])) {
            $all_modules[$dept] = [];
        }
        if (!isset($all_modules[$dept][$sem])) {
            $all_modules[$dept][$sem] = [];
        }

        $all_modules[$dept][$sem][$course_id] = $name;

    }
}

$student_submissions = [];
$feedback_has_student_id = column_exists($conn, 'feedback', 'student_id');
$feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
$feedback_sql = $feedback_has_student_id
    ? ($feedback_has_fullname
        ? "SELECT student_id, course_id, fullname FROM feedback"
        : "SELECT student_id, course_id FROM feedback")
    : ($feedback_has_fullname
        ? "SELECT fullname, course_id FROM feedback"
        : "SELECT course_id FROM feedback");
$fres = $conn->query($feedback_sql);

if ($fres) {
    while ($r = $fres->fetch_assoc()) {
        if ($feedback_has_student_id) {
            $submission_key = !empty($r['student_id'])
                ? 'student:' . (int) $r['student_id']
                : 'name:' . trim((string) ($r['fullname'] ?? ''));
        } else {
            $submission_key = 'name:' . trim((string) ($r['fullname'] ?? ''));
        }

        $safe_course_id = (int) ($r['course_id'] ?? 0);
        if ($safe_course_id > 0) {
            $student_submissions[$submission_key][] = $safe_course_id;
        }
    }
}

$filter_dept = $_GET['filter_dept'] ?? '';
$filter_semester = $_GET['filter_semester'] ?? '';
$students = [];
$incomplete_students = [];
$total_filtered_students = 0;
$total_banned_students = 0;

if (!empty($filter_dept) && !empty($filter_semester)) {
    $sql = "SELECT u.user_id AS id, s.student_id, COALESCE(s.full_name, u.username) AS fullname, u.username, s.department_id AS department
            FROM users u
            LEFT JOIN students s ON s.user_id = u.user_id
            WHERE u.role_id = 2
              AND (s.status IS NULL OR s.status = 'active')";

    $params = [];

    if ($filter_dept !== 'all') {
        $sql .= " AND s.department_id = ?";
        $params[] = (int) $filter_dept;
    }

    $stage_from_sem = null;
    if ($filter_semester !== 'all') {
        $sem_int = (int) $filter_semester;
        if (in_array($sem_int, [1, 2], true)) {
            $stage_from_sem = 1;
        } elseif (in_array($sem_int, [3, 4], true)) {
            $stage_from_sem = 2;
        }
    }

    if ($stage_from_sem !== null) {
        $sql .= " AND s.stage = ?";
        $params[] = $stage_from_sem;
    }

    $sql .= " ORDER BY fullname ASC";

    if (!empty($params)) {
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $types = str_repeat('i', count($params));
            $bind_params = [$types];
            foreach ($params as $key => $value) {
                $bind_params[] = &$params[$key];
            }

            call_user_func_array([$stmt, 'bind_param'], $bind_params);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res) {
                $students = $res->fetch_all(MYSQLI_ASSOC);
            }
            $stmt->close();
        }
    } else {
        $res = $conn->query($sql);
        if ($res) {
            $students = $res->fetch_all(MYSQLI_ASSOC);
        }
    }

    foreach ($students as $student) {
        $student_name = trim((string) ($student['fullname'] ?? ''));
        $student_feedback_key = !empty($student['student_id'])
            ? 'student:' . (int) $student['student_id']
            : 'name:' . $student_name;
        $dept_id = $student['department'];

        if (empty($dept_id) || !isset($all_modules[$dept_id])) {
            continue;
        }

        $required_module_ids = array_keys($all_modules[$dept_id][$filter_semester] ?? []);
        $required_module_names = $all_modules[$dept_id][$filter_semester] ?? [];

        $submitted_module_ids = array_values(array_unique($student_submissions[$student_feedback_key] ?? []));
        $missing_module_ids = array_values(array_diff($required_module_ids, $submitted_module_ids));

        if (!empty($missing_module_ids)) {
            $missing_names = [];
            foreach ($missing_module_ids as $id) {
                $missing_names[] = $required_module_names[$id] ?? "Unknown Module ($id)";
            }

            $incomplete_students[] = [
                'fullname' => $student['fullname'],
                'username' => $student['username'],
                'department_name' => $departments[$dept_id] ?? 'Unknown',
                'submitted_count' => count(array_intersect($required_module_ids, $submitted_module_ids)),
                'required_count' => count($required_module_ids),
                'missing_modules' => $missing_names,
            ];
        }
    }

    $total_filtered_students = count($students);
    $total_banned_students = count($incomplete_students);
}

$results_html = render_banned_students_results($filter_dept, $filter_semester, $incomplete_students);

if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'total_filtered_students' => $total_filtered_students,
        'total_banned_students' => $total_banned_students,
        'results_html' => $results_html,
        'show_reset' => !empty($filter_dept) && $filter_dept !== 'all',
    ], JSON_UNESCAPED_UNICODE);
    exit();
}
?>
<!DOCTYPE html>
<html lang="ckb" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>خوێندکارانی بەربەست</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gradient-to-br from-red-50 to-orange-50 min-h-screen font-sans">

<div class="max-w-7xl mx-auto mt-10 p-6">
    <div class="bg-white rounded-2xl shadow-xl p-8 mb-6">
        <div class="flex justify-between items-center mb-4">
            <a href="view_feedback.php" class="bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 transition">
                ← گەڕانەوە
            </a>
            <div class="text-right">
                <h1 class="text-3xl font-bold text-red-600 mb-2">خوێندکارانی بەربەست</h1>
                <p class="text-gray-600">بەدواداچوون بۆ ئەو خوێندکارانەی فیدباکیان تەواو نەکردووە</p>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-6">
            <div class="bg-red-100 border-2 border-red-300 rounded-xl p-4 text-center">
                <p class="text-red-600 text-sm mb-1">خوێندکاری ناتەواو</p>
                <p id="banned-students-count" class="text-3xl font-bold text-red-700"><?= $total_banned_students ?></p>
            </div>
            <div class="bg-emerald-100 border-2 border-emerald-300 rounded-xl p-4 text-center">
                <p class="text-emerald-600 text-sm mb-1">کۆی خوێندکاران</p>
                <p id="total-students-count" class="text-3xl font-bold text-emerald-700"><?= $total_filtered_students ?></p>
            </div>
        </div>

        <form method="GET" class="mt-6" id="banned-student-filter-form">
            <div class="flex gap-4 items-end">
                <div class="flex-1">
                    <label class="block text-gray-700 font-semibold mb-2 text-right">فلتەر بە پێی بەش</label>
                    <select id="filter_dept" name="filter_dept" class="w-full border-2 border-gray-300 rounded-lg p-3">
                        <option value="">بەشێک هەڵبژێرە</option>
                        <?php foreach ($departments as $id => $name): ?>
                            <option value="<?= $id ?>" <?= ((string) $filter_dept === (string) $id) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($name) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="w-48">
                    <label class="block text-gray-700 font-semibold mb-2 text-right">فلتەر بە سەمستەر</label>
                    <select id="filter_semester" name="filter_semester" class="w-full border-2 border-gray-300 rounded-lg p-3">
                        <option value="">سەمستەرێک هەڵبژێرە</option>
                        <?php foreach ($semesters as $sem): ?>
                            <option value="<?= htmlspecialchars($sem) ?>" <?= ((string) $filter_semester === (string) $sem) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sem) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <a id="reset-filters-link" href="?" class="bg-gray-500 text-white px-4 py-3 rounded-lg hover:bg-gray-600 <?= ($filter_dept && $filter_dept !== 'all') ? '' : 'hidden' ?>">سڕینەوە</a>
            </div>
        </form>
    </div>

    <div id="banned-student-results">
        <?= $results_html ?>
    </div>
</div>

<script>
const filterForm = document.getElementById('banned-student-filter-form');
const departmentSelect = document.getElementById('filter_dept');
const semesterSelect = document.getElementById('filter_semester');
const resultsContainer = document.getElementById('banned-student-results');
const bannedCount = document.getElementById('banned-students-count');
const totalCount = document.getElementById('total-students-count');
const resetLink = document.getElementById('reset-filters-link');

async function updateBannedStudents() {
    const params = new URLSearchParams(new FormData(filterForm));
    params.set('ajax', '1');
    resultsContainer.classList.add('opacity-60', 'pointer-events-none');

    try {
        const response = await fetch('banned_student.php?' + params.toString(), {
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        });

        if (!response.ok) {
            throw new Error('Request failed');
        }

        const data = await response.json();
        bannedCount.textContent = data.total_banned_students ?? 0;
        totalCount.textContent = data.total_filtered_students ?? 0;
        resultsContainer.innerHTML = data.results_html ?? '';
        resetLink.classList.toggle('hidden', !data.show_reset);

        const newUrl = new URL(window.location.href);
        const selectedDept = departmentSelect.value;
        const selectedSemester = semesterSelect.value;

        if (selectedDept) {
            newUrl.searchParams.set('filter_dept', selectedDept);
        } else {
            newUrl.searchParams.delete('filter_dept');
        }

        if (selectedSemester) {
            newUrl.searchParams.set('filter_semester', selectedSemester);
        } else {
            newUrl.searchParams.delete('filter_semester');
        }

        newUrl.searchParams.delete('ajax');
        window.history.replaceState({}, '', newUrl);
    } catch (error) {
        console.error(error);
    } finally {
        resultsContainer.classList.remove('opacity-60', 'pointer-events-none');
    }
}

departmentSelect.addEventListener('change', updateBannedStudents);
semesterSelect.addEventListener('change', updateBannedStudents);
</script>

</body>
</html>
