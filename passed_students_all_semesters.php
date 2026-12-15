<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    header("Location: index.php");
    exit();
}
include 'db_connection.php';

$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($username);
$stmt->fetch();
$stmt->close();

include 'header.php';
include 'navbar.php';

function normScore($v)
{
    return round((float) $v, 2);
}

function getGraduationAcademicYear($year)
{
    $year = trim($year);
    if (empty($year))
        return 'All Years';

    if (preg_match('/^(\d{4})\s*[\-–\/]\s*(\d{4})$/', $year, $matches)) {
        $y1 = (int) $matches[1] + 1;
        $y2 = (int) $matches[2] + 1;
        return $y1 . '-' . $y2;
    }

    if (preg_match('/^(\d{4})$/', $year, $matches)) {
        return (string) ((int) $matches[1] + 1);
    }

    return $year;
}

function getEnglishGrade($avg)
{
    if ($avg >= 90)
        return 'Excellent';
    if ($avg >= 80)
        return 'Very Good';
    if ($avg >= 70)
        return 'Good';
    if ($avg >= 60)
        return 'Medium';
    if ($avg >= 50)
        return 'Pass';
    return 'Fail';
}

function getKurdishGrade($avg)
{
    if ($avg >= 90)
        return 'نایاب';
    if ($avg >= 80)
        return 'زۆر باش';
    if ($avg >= 70)
        return 'باش';
    if ($avg >= 60)
        return 'ناوەند';
    if ($avg >= 50)
        return 'پەسەند';
    return 'کەوتوو';
}

function getKurdishGradeBadgeClass($avg)
{
    if ($avg >= 90)
        return 'badge-grade-here-bash';
    if ($avg >= 80)
        return 'badge-grade-zor-bash';
    if ($avg >= 70)
        return 'badge-grade-bash';
    if ($avg >= 60)
        return 'badge-grade-nawandi';
    if ($avg >= 50)
        return 'badge-grade-pesand';
    return 'badge-fail';
}

$view_type = isset($_GET['view_type']) ? $_GET['view_type'] : 'internal';
if (!in_array($view_type, ['internal', 'ministry'])) {
    $view_type = 'internal';
}

$selected_dept = isset($_GET['department_id']) ? (int) $_GET['department_id'] : 0;
$selected_year = isset($_GET['year']) ? $_GET['year'] : '';
$selected_status = isset($_GET['status']) ? $_GET['status'] : 'passed';
if (!in_array($selected_status, ['passed', 'failed', 'all'])) {
    $selected_status = 'passed';
}

$selected_round = isset($_GET['round']) ? $_GET['round'] : 'all';
if (!in_array($selected_round, ['all', '1', '2'])) {
    $selected_round = 'all';
}

$show_results = $selected_dept > 0 || $selected_year !== '';

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

$years_res = $conn->query("SELECT DISTINCT year FROM students WHERE year IS NOT NULL AND year != '' ORDER BY year DESC");
$available_years = [];
while ($yr = $years_res->fetch_assoc()) {
    $available_years[] = $yr['year'];
}
?>

<!-- Font Awesome -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        display: flex;
        flex-direction: column;
    }

    .page-container {
        flex: 1 0 auto;
        padding: 2rem 2rem;
        max-width: 100%;
    }

    .page-header {
        text-align: center;
        margin-bottom: 1.5rem;
        padding: 1.25rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 14px;
        color: white;
        box-shadow: 0 8px 25px rgba(102, 126, 234, 0.25);
    }

    .page-header h2 {
        font-size: 1.6rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.35rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .page-header p {
        color: rgba(255, 255, 255, 0.9);
        font-size: 0.92rem;
        margin: 0;
    }

    /* Mode Selection Switcher Buttons */
    .mode-switch-wrapper {
        display: flex;
        justify-content: center;
        gap: 0.75rem;
        margin-bottom: 1.5rem;
        flex-wrap: wrap;
    }

    .mode-switch-btn {
        padding: 0.55rem 1.25rem;
        border-radius: 10px;
        border: 1.5px solid #e2e8f0;
        background: #ffffff;
        color: #475569;
        text-decoration: none;
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.04);
        transition: all 0.25s ease;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.6rem;
        font-size: 0.95rem;
        font-weight: 600;
        direction: rtl;
        cursor: pointer;
    }

    .mode-switch-btn i {
        font-size: 1.05rem;
        transition: transform 0.25s ease;
    }

    .mode-switch-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        color: #4f46e5;
        border-color: #cbd5e1;
    }

    .mode-switch-btn:hover i {
        transform: scale(1.1);
    }

    .mode-switch-btn.active {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: #ffffff;
        border-color: #667eea;
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.35);
    }

    .mode-switch-btn.active i {
        color: #ffffff;
    }

    .filter-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .filter-card .form-label {
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.75rem;
        font-size: 0.95rem;
    }

    .filter-card .form-select {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.75rem 1rem;
        font-size: 0.95rem;
        transition: all 0.3s ease;
        background-color: #ffffff;
    }

    .filter-card .form-select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .btn-primary {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        border-radius: 8px;
        padding: 0.75rem 2rem;
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }

    .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
    }

    .table-container {
        background: #ffffff;
        border-radius: 16px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        overflow-x: auto;
    }

    .table-container table {
        width: 100%;
        border-collapse: collapse;
    }

    .table-container thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .table-container thead th {
        padding: 1rem 0.75rem;
        text-align: center;
        font-weight: 600;
        border: 1px solid rgba(255, 255, 255, 0.2);
        white-space: nowrap;
    }

    .table-container tbody td {
        padding: 0.875rem 0.75rem;
        text-align: center;
        border: 1px solid #e0e0e0;
        vertical-align: middle;
    }

    .table-container tbody tr:nth-child(even) {
        background-color: #f8f9fa;
    }

    .table-container tbody tr:hover {
        background-color: #e9ecef;
    }

    .badge-pass {
        background-color: #28a745;
        color: white;
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-conditional {
        background-color: #ff9800;
        color: white;
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-fail {
        background-color: #dc3545;
        color: white;
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-grade-here-bash {
        background-color: #059669;
        color: white;
        padding: 0.25rem 0.65rem;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-grade-zor-bash {
        background-color: #2563eb;
        color: white;
        padding: 0.25rem 0.65rem;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-grade-bash {
        background-color: #0891b2;
        color: white;
        padding: 0.25rem 0.65rem;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-grade-nawandi {
        background-color: #d97706;
        color: white;
        padding: 0.25rem 0.65rem;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 600;
        display: inline-block;
    }

    .badge-grade-pesand {
        background-color: #64748b;
        color: white;
        padding: 0.25rem 0.65rem;
        border-radius: 14px;
        font-size: 0.82rem;
        font-weight: 600;
        display: inline-block;
    }

    .department-badge {
        background-color: #6f42c1;
        color: white;
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 500;
        display: inline-block;
    }

    .empty-alert {
        background: #fff3cd;
        border: 1px solid #ffc107;
        border-radius: 12px;
        padding: 2rem;
        text-align: center;
        max-width: 600px;
        margin: 2rem auto;
    }

    .empty-alert h4 {
        color: #856404;
        margin-bottom: 0.5rem;
    }

    .empty-alert p {
        color: #856404;
        margin: 0;
    }

    @media (max-width: 768px) {
        .page-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .page-header h2 {
            font-size: 1.75rem;
        }

        .page-container {
            padding: 1.5rem 0.75rem;
        }

        .filter-card {
            padding: 1.25rem;
        }

        .table-container {
            padding: 1rem;
        }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h2>
            <?php if ($view_type === 'ministry'): ?>
                Passed Students List (Ministry Report)
            <?php else: ?>
                <?= $selected_status === 'failed' ? 'Failed Students' : ($selected_status === 'all' ? 'Students' : 'Passed Students') ?>
                (All 4 Semesters)
            <?php endif; ?>
        </h2>
        <p>
            <?php if ($view_type === 'ministry'): ?>
                Official list of graduated students for the Ministry of Higher Education &amp; Scientific Research
            <?php elseif ($selected_status === 'failed'): ?>
                List of students who failed at least one course in semesters 1, 2, 3, or 4, showing which courses and
                semesters they failed.
            <?php elseif ($selected_status === 'all'): ?>
                List of all students in semesters 1, 2, 3, and 4 with their pass/fail status.
            <?php else: ?>
                List of students who passed semesters 1, 2, 3, and 4 (Direct Pass &amp; Conditional Pass)
            <?php endif; ?>
        </p>
    </div>

    <!-- 2 Main Selection Buttons -->
    <div class="mode-switch-wrapper">
        <a href="passed_students_all_semesters.php?view_type=internal<?= $selected_dept ? '&department_id=' . $selected_dept : '' ?><?= $selected_year !== '' ? '&year=' . urlencode($selected_year) : '' ?><?= '&status=' . urlencode($selected_status) ?>"
            class="mode-switch-btn <?= $view_type === 'internal' ? 'active' : '' ?>">
            <i class="fa-solid fa-graduation-cap"></i>
            <span>لیستی ناوی دەرچووان بۆ زانیاری خۆمان</span>
        </a>

        <a href="passed_students_all_semesters.php?view_type=ministry<?= $selected_dept ? '&department_id=' . $selected_dept : '' ?><?= $selected_year !== '' ? '&year=' . urlencode($selected_year) : '' ?><?= '&status=' . urlencode($selected_status) ?>"
            class="mode-switch-btn <?= $view_type === 'ministry' ? 'active' : '' ?>">
            <i class="fa-solid fa-building-columns"></i>
            <span>لیستی ناوی دەرچووان بۆ وەزارەت</span>
        </a>
    </div>

    <?php if ($view_type === 'internal'): ?>

        <div class="filter-card">
            <form method="GET">
                <input type="hidden" name="view_type" value="internal">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label">Department</label>
                        <select name="department_id" class="form-select">
                            <option value="0">All Departments</option>
                            <?php
                            $departments->data_seek(0);
                            while ($dept = $departments->fetch_assoc()):
                                $sel = $selected_dept === (int) $dept['department_id'] ? 'selected' : '';
                                ?>
                                <option value="<?= $dept['department_id'] ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($dept['department_name']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Academic Year</label>
                        <select name="year" class="form-select">
                            <option value="">All Years</option>
                            <?php foreach ($available_years as $yr):
                                $sel = $selected_year === $yr ? 'selected' : '';
                                ?>
                                <option value="<?= htmlspecialchars($yr) ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($yr) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Status</label>
                        <select name="status" class="form-select">
                            <option value="passed" <?= $selected_status === 'passed' ? 'selected' : '' ?>>Passed All</option>
                            <option value="failed" <?= $selected_status === 'failed' ? 'selected' : '' ?>>Failed</option>
                            <option value="all" <?= $selected_status === 'all' ? 'selected' : '' ?>>All</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100">Show Results</button>
                    </div>
                    <div class="col-md-1">
                        <?php if ($show_results): ?>
                            <a href="export_passed_students_pdf.php?department_id=<?= urlencode((string) $selected_dept) ?>&year=<?= urlencode($selected_year) ?>&status=<?= urlencode($selected_status) ?>"
                                class="btn btn-danger w-100" target="_blank">PDF</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php
        $all_students = [];
        $total_passed_all = 0;
        $total_failed = 0;

        if ($show_results):

            $departments->data_seek(0);
            while ($dept = $departments->fetch_assoc()):
                $dept_id = (int) $dept['department_id'];
                $dept_name = htmlspecialchars($dept['department_name']);

                if ($selected_dept > 0 && $selected_dept !== $dept_id)
                    continue;

                $dept_year_cond = '';
                $params = [$dept_id];
                $types = 'i';

                if ($selected_year !== '') {
                    $dept_year_cond = ' AND s.year = ?';
                    $params[] = $selected_year;
                    $types .= 's';
                }

                $sql = "SELECT DISTINCT s.student_id, s.full_name, s.stage
                FROM students s
                JOIN grades g ON s.student_id = g.student_id
                JOIN courses c ON g.course_id = c.course_id
                WHERE c.department_id = ? $dept_year_cond
                ORDER BY s.full_name ASC";

                $students_res = $conn->prepare($sql);
                $students_res->bind_param($types, ...$params);
                $students_res->execute();
                $students = $students_res->get_result();
                $students_res->close();

                $student_ids = [];
                $student_map = [];
                while ($st = $students->fetch_assoc()) {
                    $student_ids[] = (int) $st['student_id'];
                    $student_map[(int) $st['student_id']] = $st;
                }

                if (empty($student_ids))
                    continue;

                $ids_str = implode(',', $student_ids);

                $grade_data = $conn->query("
            SELECT g.student_id, g.course_id, gc.category_name, g.grade, g.absent_1st, g.absent_2nd, c.semester, c.course_name
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            JOIN courses c ON g.course_id = c.course_id
            WHERE g.student_id IN ($ids_str)
            ORDER BY g.student_id, c.semester, gc.category_name
        ");

                $student_grades = [];
                $student_courses = [];
                while ($row = $grade_data->fetch_assoc()) {
                    $sid = (int) $row['student_id'];
                    $cid = (int) $row['course_id'];
                    $student_grades[$sid][$cid][] = $row;
                    $student_courses[$sid][$cid] = [
                        'semester' => (int) $row['semester'],
                        'course_name' => $row['course_name']
                    ];
                }

                foreach ($student_ids as $sid):
                    $courses_by_sem = [];
                    foreach ($student_courses[$sid] ?? [] as $cid => $info) {
                        $sem = $info['semester'];
                        $courses_by_sem[$sem][] = ['course_id' => $cid, 'course_name' => $info['course_name']];
                    }

                    $has_all_four = isset($courses_by_sem[1]) && isset($courses_by_sem[2])
                        && isset($courses_by_sem[3]) && isset($courses_by_sem[4]);

                    if (!$has_all_four)
                        continue;

                    $failed_courses_count = 0;
                    $failed_courses_list = [];

                    foreach ($courses_by_sem as $sem => $sem_courses) {
                        foreach ($sem_courses as $course) {
                            $cid = $course['course_id'];
                            $grades = $student_grades[$sid][$cid] ?? [];

                            // 1st Attempt Check
                            $first_total = 0;
                            $absent_1st = 0;
                            foreach ($grades as $g) {
                                $cat = strtolower($g['category_name']);
                                if (
                                    strpos($cat, '2nd') !== false || strpos($cat, 'second') !== false || strpos($cat, 'attempt') !== false ||
                                    strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false ||
                                    strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false
                                ) {
                                    continue;
                                }
                                $first_total += (float) $g['grade'];
                                if ((int) $g['absent_1st'] === 1)
                                    $absent_1st = 1;
                            }

                            if (!$absent_1st && $first_total >= 50)
                                continue;

                            // 2nd Attempt Check
                            $second_grade = null;
                            $absent_2nd = 0;
                            $prefinal = 0;

                            foreach ($grades as $g) {
                                $cat = strtolower($g['category_name']);
                                if ($cat === 'final exam 2nd attempt' || strpos($cat, '2nd attempt') !== false) {
                                    $second_grade = $g['grade'];
                                    $absent_2nd = (int) $g['absent_2nd'];
                                }
                                if (
                                    (strpos($cat, 'midterm') !== false && strpos($cat, '2') === false) ||
                                    (strpos($cat, 'daily') !== false && strpos($cat, '2') === false)
                                ) {
                                    $prefinal += (float) $g['grade'];
                                }
                            }

                            if ($second_grade !== null && !$absent_2nd) {
                                $second_total = normScore($prefinal + (float) $second_grade);
                                if ($second_total >= 50)
                                    continue;
                            }

                            // 3rd and 4th Attempt Check
                            $extra_passed = false;
                            $midterm2 = 0;
                            $daily2 = 0;
                            $final3rd = null;
                            $absent3rd = 0;
                            $final4th = null;
                            $absent4th = 0;

                            foreach ($grades as $g) {
                                $cat = strtolower($g['category_name']);
                                if (strpos($cat, 'midterm2') !== false)
                                    $midterm2 += (float) $g['grade'];
                                if (strpos($cat, 'daily activities2') !== false || (strpos($cat, 'daily') !== false && strpos($cat, '2') !== false))
                                    $daily2 += (float) $g['grade'];
                                if (strpos($cat, 'final') !== false && (strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false)) {
                                    $final3rd = $g['grade'];
                                    $absent3rd = (int) $g['absent_1st'];
                                }
                                if (strpos($cat, 'final') !== false && (strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false)) {
                                    $final4th = $g['grade'];
                                    $absent4th = (int) $g['absent_2nd'];
                                }
                            }

                            $prefinal2 = normScore($midterm2 + $daily2);
                            if ($prefinal2 == 0)
                                $prefinal2 = $prefinal;

                            if ($final4th !== null && !$absent4th) {
                                if (normScore($prefinal2 + (float) $final4th) >= 50)
                                    $extra_passed = true;
                            } elseif ($final3rd !== null && !$absent3rd) {
                                if (normScore($prefinal2 + (float) $final3rd) >= 50)
                                    $extra_passed = true;
                            }

                            if ($extra_passed)
                                continue;

                            // Failed this course
                            $failed_courses_count++;
                            $failed_courses_list[] = $course['course_name'] . ' (Sem ' . $sem . ')';
                        }
                    }

                    if ($failed_courses_count === 0) {
                        $status_key = 'passed';
                        $status_label = 'Passed All';
                        $badge_class = 'badge-pass';
                        $total_passed_all++;
                    } else {
                        $status_key = 'failed';
                        $status_label = 'Failed ' . $failed_courses_count . ($failed_courses_count === 1 ? ' Course' : ' Courses');
                        $badge_class = 'badge-fail';
                        $total_failed++;
                    }

                    $all_students[] = [
                        'id' => $sid,
                        'name' => htmlspecialchars($student_map[$sid]['full_name']),
                        'stage' => htmlspecialchars($student_map[$sid]['stage']),
                        'department' => $dept_name,
                        'status_key' => $status_key,
                        'status_label' => $status_label,
                        'badge_class' => $badge_class,
                        'failed_courses' => $failed_courses_list,
                    ];
                endforeach;
            endwhile;

            if ($selected_status === 'passed') {
                $all_students = array_values(array_filter($all_students, fn($s) => $s['status_key'] === 'passed'));
            } elseif ($selected_status === 'failed') {
                $all_students = array_values(array_filter($all_students, fn($s) => $s['status_key'] === 'failed'));
            }
        endif;
        ?>

        <?php if ($show_results && !empty($all_students)): ?>
            <div class="table-container">
                <table id="passedTable" class="table table-striped table-bordered">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student ID</th>
                            <th>Full Name</th>
                            <th>Department</th>
                            <th>Stage</th>
                            <th>Status</th>
                            <th>Failed Courses (Semester)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($all_students as $i => $s): ?>
                            <tr>
                                <td><?= $i + 1 ?></td>
                                <td><?= $s['id'] ?></td>
                                <td style="text-align:left;font-weight:500"><?= $s['name'] ?></td>
                                <td><span class="department-badge"><?= $s['department'] ?></span></td>
                                <td><?= $s['stage'] ?></td>
                                <td>
                                    <span class="<?= $s['badge_class'] ?>"><?= $s['status_label'] ?></span>
                                </td>
                                <td style="text-align:left;font-size:0.8rem;color:#dc3545;font-weight:600">
                                    <?php if (!empty($s['failed_courses'])): ?>
                                        <?= implode('<br>', array_map('htmlspecialchars', $s['failed_courses'])) ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div style="text-align:center;margin-bottom:2rem">
                <strong>Total Students Shown: <?= count($all_students) ?></strong>
                (Passed All: <?= $total_passed_all ?> | Failed: <?= $total_failed ?>)
            </div>
        <?php elseif ($show_results): ?>
            <div class="empty-alert">
                <h4>No Students Found</h4>
                <p>No students matching the selected filters were found.</p>
            </div>
        <?php else: ?>
            <div class="empty-alert" style="margin-top:0">
                <h4>Select Filters</h4>
                <p>Choose a department and/or academic year above, then click "Show Results".</p>
            </div>
        <?php endif; ?>

        <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
        <script>
            $(document).ready(function () {
                $('#passedTable').DataTable({
                    pageLength: 25,
                    order: [[0, 'asc']],
                    language: {
                        search: "Search students:"
                    }
                });
            });
        </script>

    <?php else: ?>

        <!-- Ministry Section -->
        <div class="filter-card">
            <form method="GET">
                <input type="hidden" name="view_type" value="ministry">
                <div class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label">Department</label>
                        <select name="department_id" class="form-select">
                            <option value="0">All Departments</option>
                            <?php
                            $departments->data_seek(0);
                            while ($dept = $departments->fetch_assoc()):
                                $sel = $selected_dept === (int) $dept['department_id'] ? 'selected' : '';
                                ?>
                                <option value="<?= $dept['department_id'] ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($dept['department_name']) ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Academic Year</label>
                        <select name="year" class="form-select">
                            <option value="">All Years</option>
                            <?php foreach ($available_years as $yr):
                                $sel = $selected_year === $yr ? 'selected' : '';
                                ?>
                                <option value="<?= htmlspecialchars($yr) ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($yr) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Round (Attempt)</label>
                        <select name="round" class="form-select">
                            <option value="all" <?= $selected_round === 'all' ? 'selected' : '' ?>>All Attempts</option>
                            <option value="1" <?= $selected_round === '1' ? 'selected' : '' ?>>1st Attempt</option>
                            <option value="2" <?= $selected_round === '2' ? 'selected' : '' ?>>2nd Attempt</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><i class="fas fa-search me-1"></i> Show
                            Results</button>
                    </div>
                    <div class="col-md-2">
                        <?php if ($show_results): ?>
                            <div class="d-flex gap-2">
                                <a href="export_ministry_passed_students_pdf.php?department_id=<?= urlencode((string) $selected_dept) ?>&year=<?= urlencode($selected_year) ?>&round=<?= urlencode($selected_round) ?>"
                                    class="btn btn-danger flex-fill text-nowrap" target="_blank" title="Export to PDF">
                                    <i class="fas fa-file-pdf me-1"></i> PDF
                                </a>
                                <a href="export_ministry_passed_students_excel.php?department_id=<?= urlencode((string) $selected_dept) ?>&year=<?= urlencode($selected_year) ?>&round=<?= urlencode($selected_round) ?>"
                                    class="btn btn-success flex-fill text-nowrap" target="_blank" title="Export to Excel">
                                    <i class="fas fa-file-excel me-1"></i> Excel
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php
        $ministry_students_by_dept = [];
        $total_ministry_passed = 0;

        if ($show_results):
            $departments->data_seek(0);
            while ($dept = $departments->fetch_assoc()):
                $dept_id = (int) $dept['department_id'];
                $dept_name = htmlspecialchars($dept['department_name']);

                if ($selected_dept > 0 && $selected_dept !== $dept_id)
                    continue;

                $dept_year_cond = '';
                $params = [$dept_id];
                $types = 'i';

                if ($selected_year !== '') {
                    $dept_year_cond = ' AND s.year = ?';
                    $params[] = $selected_year;
                    $types .= 's';
                }

                $sql = "SELECT DISTINCT s.student_id, s.full_name, s.stage, s.year
                    FROM students s
                    JOIN grades g ON s.student_id = g.student_id
                    JOIN courses c ON g.course_id = c.course_id
                    WHERE c.department_id = ? $dept_year_cond
                    ORDER BY s.full_name ASC";

                $stmt = $conn->prepare($sql);
                $stmt->bind_param($types, ...$params);
                $stmt->execute();
                $students_res = $stmt->get_result();
                $stmt->close();

                $student_ids = [];
                $student_map = [];
                while ($st = $students_res->fetch_assoc()) {
                    $student_ids[] = (int) $st['student_id'];
                    $student_map[(int) $st['student_id']] = $st;
                }

                if (empty($student_ids))
                    continue;

                $ids_str = implode(',', $student_ids);

                $grade_data = $conn->query("
                SELECT g.student_id, g.course_id, gc.category_name, g.grade, g.absent_1st, g.absent_2nd, c.semester, c.course_name, c.ects
                FROM grades g
                JOIN grade_categories gc ON g.category_id = gc.category_id
                JOIN courses c ON g.course_id = c.course_id
                WHERE g.student_id IN ($ids_str)
                ORDER BY g.student_id, c.semester, gc.category_name
            ");

                $student_grades = [];
                $student_courses = [];
                while ($row = $grade_data->fetch_assoc()) {
                    $sid = (int) $row['student_id'];
                    $cid = (int) $row['course_id'];
                    $student_grades[$sid][$cid][] = $row;
                    $student_courses[$sid][$cid] = [
                        'semester' => (int) $row['semester'],
                        'course_name' => $row['course_name'],
                        'ects' => (float) $row['ects']
                    ];
                }

                $dept_list = [];

                foreach ($student_ids as $sid):
                    $courses_by_stage = [1 => [], 2 => []];
                    $all_semesters = [];
                    foreach ($student_courses[$sid] ?? [] as $cid => $info) {
                        $sem = (int) $info['semester'];
                        $all_semesters[$sem] = true;
                        $stage = ($sem <= 2) ? 1 : 2;
                        $courses_by_stage[$stage][] = [
                            'course_id' => $cid,
                            'course_name' => $info['course_name'],
                            'ects' => $info['ects'],
                            'semester' => $sem
                        ];
                    }

                    if (!isset($all_semesters[1]) || !isset($all_semesters[2]) || !isset($all_semesters[3]) || !isset($all_semesters[4])) {
                        continue;
                    }

                    $failed_any = false;
                    $any_second_attempt = false;
                    $stage_averages = [];

                    for ($stg = 1; $stg <= 2; $stg++) {
                        $stage_courses = $courses_by_stage[$stg] ?? [];
                        $stg_score_ects = 0;
                        $stg_total_ects = 0;

                        foreach ($stage_courses as $course) {
                            $cid = $course['course_id'];
                            $grades = $student_grades[$sid][$cid] ?? [];

                            // 1st attempt
                            $first_total = 0;
                            $absent_1st = 0;
                            foreach ($grades as $g) {
                                $cat = strtolower($g['category_name']);
                                if (
                                    strpos($cat, '2nd') !== false || strpos($cat, 'second') !== false || strpos($cat, 'attempt') !== false ||
                                    strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false ||
                                    strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false
                                ) {
                                    continue;
                                }
                                $first_total += (float) $g['grade'];
                                if ((int) $g['absent_1st'] === 1)
                                    $absent_1st = 1;
                            }

                            $course_final = 0;
                            $used_attempt = 1;

                            if (!$absent_1st && $first_total >= 50) {
                                $course_final = $first_total;
                                $used_attempt = 1;
                            } else {
                                // 2nd attempt
                                $second_grade = null;
                                $absent_2nd = 0;
                                $prefinal = 0;

                                foreach ($grades as $g) {
                                    $cat = strtolower($g['category_name']);
                                    if ($cat === 'final exam 2nd attempt' || strpos($cat, '2nd attempt') !== false) {
                                        $second_grade = $g['grade'];
                                        $absent_2nd = (int) $g['absent_2nd'];
                                    }
                                    if (
                                        (strpos($cat, 'midterm') !== false && strpos($cat, '2') === false) ||
                                        (strpos($cat, 'daily') !== false && strpos($cat, '2') === false)
                                    ) {
                                        $prefinal += (float) $g['grade'];
                                    }
                                }

                                if ($second_grade !== null && !$absent_2nd) {
                                    $second_total = normScore($prefinal + (float) $second_grade);
                                    if ($second_total >= 50) {
                                        $course_final = $second_total;
                                        $used_attempt = 2;
                                    }
                                }

                                // 3rd & 4th attempt
                                $midterm2 = 0;
                                $daily2 = 0;
                                $final3rd = null;
                                $absent3rd = 0;
                                $final4th = null;
                                $absent4th = 0;

                                foreach ($grades as $g) {
                                    $cat = strtolower($g['category_name']);
                                    if (strpos($cat, 'midterm2') !== false)
                                        $midterm2 += (float) $g['grade'];
                                    if (strpos($cat, 'daily activities2') !== false || (strpos($cat, 'daily') !== false && strpos($cat, '2') !== false))
                                        $daily2 += (float) $g['grade'];
                                    if (strpos($cat, 'final') !== false && (strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false)) {
                                        $final3rd = $g['grade'];
                                        $absent3rd = (int) $g['absent_1st'];
                                    }
                                    if (strpos($cat, 'final') !== false && (strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false)) {
                                        $final4th = $g['grade'];
                                        $absent4th = (int) $g['absent_2nd'];
                                    }
                                }

                                $prefinal2 = normScore($midterm2 + $daily2);
                                if ($prefinal2 == 0)
                                    $prefinal2 = $prefinal;

                                if ($course_final < 50) {
                                    if ($final4th !== null && !$absent4th && normScore($prefinal2 + (float) $final4th) >= 50) {
                                        $course_final = normScore($prefinal2 + (float) $final4th);
                                        $used_attempt = 4;
                                    } elseif ($final3rd !== null && !$absent3rd && normScore($prefinal2 + (float) $final3rd) >= 50) {
                                        $course_final = normScore($prefinal2 + (float) $final3rd);
                                        $used_attempt = 3;
                                    }
                                }
                            }

                            if ($course_final < 50) {
                                $failed_any = true;
                            }

                            if ($used_attempt > 1) {
                                $any_second_attempt = true;
                            }

                            $ects = ($course['ects'] > 0) ? $course['ects'] : 1;
                            $stg_score_ects += ($course_final * $ects);
                            $stg_total_ects += $ects;
                        }

                        $stage_averages[$stg] = ($stg_total_ects > 0) ? ($stg_score_ects / $stg_total_ects) : 0;
                    }

                    if ($failed_any)
                        continue;

                    $round = $any_second_attempt ? 2 : 1;
                    if ($selected_round === '1' && $round !== 1)
                        continue;
                    if ($selected_round === '2' && $round !== 2)
                        continue;

                    $stage1 = $stage_averages[1] * 0.50;
                    $stage2 = $stage_averages[2] * 0.50;
                    $total_avg = $stage1 + $stage2;
                    $grade = getEnglishGrade($total_avg);
                    $badge_cls = getKurdishGradeBadgeClass($total_avg);

                    $dept_list[] = [
                        'id' => $sid,
                        'name' => htmlspecialchars($student_map[$sid]['full_name']),
                        'round' => $round,
                        'stage1' => $stage1,
                        'stage2' => $stage2,
                        'total' => $total_avg,
                        'grade' => $grade,
                        'badge_class' => $badge_cls,
                    ];
                    $total_ministry_passed++;
                endforeach;

                if (!empty($dept_list)) {
                    usort($dept_list, fn($a, $b) => $b['total'] <=> $a['total']);
                    $ministry_students_by_dept[$dept_name] = $dept_list;
                }
            endwhile;
        endif;
        ?>

        <?php if ($show_results && !empty($ministry_students_by_dept)): ?>
            <?php foreach ($ministry_students_by_dept as $dname => $slist): ?>
                <div class="table-container">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h5 style="font-weight: 700; color: #1e293b; margin: 0;">
                            Passed Students – Department of <?= htmlspecialchars($dname) ?> – Academic Year:
                            <?= htmlspecialchars(getGraduationAcademicYear($selected_year)) ?>
                            (<?= $selected_round === '1' ? '1st Attempt' : ($selected_round === '2' ? '2nd Attempt' : '1st & 2nd Attempt') ?>)
                        </h5>
                        <span class="badge bg-primary"
                            style="padding: 0.45rem 0.85rem; border-radius: 8px; font-size: 0.9rem;">Graduated Count:
                            <?= count($slist) ?></span>
                    </div>
                    <table class="table table-striped table-bordered ministryTable" style="width: 100%;">
                        <thead>
                            <tr>
                                <th style="width: 45px; text-align: center;">#</th>
                                <th style="text-align: left;">Student Full Name</th>
                                <th style="width: 70px; text-align: center;">Round</th>
                                <th style="text-align: center;">Stage 1 (50%)</th>
                                <th style="text-align: center;">Stage 2 (50%)</th>
                                <th style="text-align: center; font-weight: 700;">Total</th>
                                <th style="width: 110px; text-align: center;">Grade</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($slist as $i => $s): ?>
                                <tr>
                                    <td style="text-align: center; font-weight: 600;"><?= $i + 1 ?></td>
                                    <td style="text-align: left; font-weight: 600; color: #1e293b;"><?= $s['name'] ?></td>
                                    <td
                                        style="text-align: center; font-weight: 700; color: <?= $s['round'] == 1 ? '#059669' : '#d97706' ?>;">
                                        <?= $s['round'] ?>
                                    </td>
                                    <td style="text-align: center; font-family: monospace, sans-serif; font-size: 0.95rem;">
                                        <?= number_format($s['stage1'], 3) ?>
                                    </td>
                                    <td style="text-align: center; font-family: monospace, sans-serif; font-size: 0.95rem;">
                                        <?= number_format($s['stage2'], 3) ?>
                                    </td>
                                    <td
                                        style="text-align: center; font-weight: 800; font-size: 1rem; color: #4338ca; font-family: monospace, sans-serif;">
                                        <?= number_format($s['total'], 3) ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <span class="<?= $s['badge_class'] ?>"><?= $s['grade'] ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>

            <div style="text-align:center;margin-bottom:2rem;">
                <strong>Total Graduated Students Shown: <?= $total_ministry_passed ?></strong>
            </div>

            <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
            <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
            <script>
                $(document).ready(function () {
                    $('.ministryTable').DataTable({
                        pageLength: 50,
                        order: [[5, 'desc']],
                        language: {
                            search: "Search students:"
                        }
                    });
                });
            </script>
        <?php elseif ($show_results): ?>
            <div class="empty-alert">
                <h4>No Students Found</h4>
                <p>No graduated students found matching the selected filters.</p>
            </div>
        <?php else: ?>
            <div class="empty-alert" style="margin-top:0;">
                <h4>Select Filters</h4>
                <p>Please choose a department and/or academic year above, then click Show Results.</p>
            </div>
        <?php endif; ?>

    <?php endif; ?>
</div>

<?php include 'footer.php'; ?>