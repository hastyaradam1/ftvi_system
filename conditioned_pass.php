<?php
session_start();

include 'db_connection.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

if (!$departments) {
    die("Error fetching departments: " . $conn->error);
}

$department_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : (isset($_GET['department_id']) ? intval($_GET['department_id']) : 0);
$year_input = intval($_POST['year'] ?? $_GET['year'] ?? date('Y'));
$semester = intval($_POST['semester'] ?? $_GET['semester'] ?? 1);

// Format year for database query (e.g., "2024-2025")
$year = $year_input . '-' . ($year_input + 1);
$year_display = $year;

// Determine whether the current user may edit grades (only role 6 allowed)
$can_edit = isset($_SESSION['role_id']) && $_SESSION['role_id'] == 6;

// Cutoff for past failures: before the selected year
$year_cutoff = intval($year_input);

function failedSecondTrial($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $cid = (int) $course['course_id'];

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
        $absent_1st = (int) ($first_attempt_data['absent_1st'] ?? 0);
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
        $absent_2nd = (int) ($attempt_data['absent_2nd'] ?? 0);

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

        $second_total = normScore($prefinal + (float) $attempt);
        if ($second_total < 50) {
            return true;
        }
    }

    return false;
}

function hasThirdOrFourthAttempt($conn, $student_id, $courses)
{
    foreach ($courses as $course) {
        $cid = (int) $course['course_id'];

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

$courses = $students = [];
$total_ects = 0;

if ($department_id) {
    $courses_result = $conn->query("SELECT * FROM courses WHERE department_id = '$department_id' AND year = '$year' AND semester = '$semester'");

    while ($row = $courses_result->fetch_assoc()) {
        $total_ects += (float) $row['ects'];
        $courses[] = $row;
    }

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
        $candidate_student_ids[] = (int) $row['student_id'];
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
        $candidate_student_ids[] = (int) $row['student_id'];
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
        // No past failures, no students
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
}

// --- Examination Committee for this year/semester ---
$committee = [];
$cm_stmt = $conn->prepare("
    SELECT name, position
    FROM examination_committee
    WHERE year = ? AND semester = ?
    ORDER BY (position = 'Head of Committee') DESC, name ASC
");
$cm_stmt->bind_param("ii", $year_input, $semester);
$cm_stmt->execute();
$cm_res = $cm_stmt->get_result();
while ($r = $cm_res->fetch_assoc()) {
    $committee[] = $r;
}
$cm_stmt->close();

include 'header.php';
include 'navbar.php';

// Calculate statistics for the new logic
$total_students = count($students);
$class_averages = [];
$pass_all = 0;
$fail_any_1st = 0;
$fail_any_2nd = 0;

// Pre-calculate student data for statistics
foreach ($students as $student) {
    $sum_weighted = 0.0;
    $has_failed_1st = false;
    $has_failed_2nd = false;

    foreach ($courses as $course) {
        $cid = $course['course_id'];
        $ects = (float) $course['ects'];

        // First attempt total
        $first_attempt_data = $conn->query("
            SELECT
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '{$student['student_id']}'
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
        ");

        if (!$first_attempt_data) {
            die("Database error in first attempt query: " . $conn->error);
        }

        $first_attempt_data = $first_attempt_data->fetch_assoc();

        $g1 = $first_attempt_data['total'] ?? 0;
        $absent_1st = $first_attempt_data['absent_1st'] ?? 0;
        $g1 = normScore($g1);

        if ($absent_1st || $g1 < 50) {
            $has_failed_1st = true;
        }

        // Check for second attempt
        $attempt_data = $conn->query("
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '{$student['student_id']}'
              AND g.course_id = '$cid'
              AND gc.category_name = 'Final Exam 2nd Attempt'
        ");

        if (!$attempt_data) {
            die("Database error in attempt query: " . $conn->error);
        }

        $attempt_data = $attempt_data->fetch_assoc();

        if ($attempt_data) {
            $attempt = $attempt_data['grade'] ?? null;
            $absent_2nd = $attempt_data['absent_2nd'] ?? 0;

            if ($absent_2nd || ($attempt !== null && normScore($attempt) < 50)) {
                $has_failed_2nd = true;
            }
        }

        $grade_to_use = $absent_1st ? 0 : (is_numeric($g1) ? $g1 : 0);
        $sum_weighted += $grade_to_use * $ects;
    }

    $average = $total_ects > 0 ? normScore($sum_weighted / $total_ects) : 0.00;
    $class_averages[] = $average;

    if (!$has_failed_1st)
        $pass_all++;
    if ($has_failed_1st)
        $fail_any_1st++;
    if ($has_failed_1st && $has_failed_2nd)
        $fail_any_2nd++;
}

$avg = $total_students ? normScore(array_sum($class_averages) / $total_students) : 0.00;
$pass_ratio = $total_students > 0 ? normScore(($pass_all / $total_students) * 100) : 0.00;
$fail1_ratio = $total_students > 0 ? normScore(($fail_any_1st / $total_students) * 100) : 0.00;
$fail2_ratio = $total_students > 0 ? normScore(($fail_any_2nd / $total_students) * 100) : 0.00;
$max_avg = $class_averages ? max($class_averages) : 0.00;
$min_avg = $class_averages ? min($class_averages) : 0.00;

function normScore($v)
{
    return round((float) $v, 2);
}
?>

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    .page-container {
        padding: 2rem 1rem;
        max-width: 1800px;
        margin: 0 auto;
    }

    .page-header {
        text-align: center;
        margin-bottom: 2.5rem;
        padding: 2rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
    }

    .page-header h2 {
        font-size: 2.25rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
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

    .filter-card .form-select,
    .filter-card .form-control {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.75rem 1rem;
        font-size: 0.95rem;
        transition: all 0.3s ease;
        background-color: #ffffff;
    }

    .filter-card .form-select:focus,
    .filter-card .form-control:focus {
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

    .grades-table-container {
        background: #ffffff;
        border-radius: 16px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .grades-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.9rem;
        min-width: 900px;
    }

    .grades-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .grades-table thead th {
        padding: 1rem 0.75rem;
        text-align: center;
        font-weight: 600;
        border: 1px solid rgba(255, 255, 255, 0.2);
        white-space: nowrap;
        position: sticky;
        top: 0;
        z-index: 10;
    }

    .grades-table tbody td {
        padding: 0.875rem 0.75rem;
        text-align: center;
        border: 1px solid #e0e0e0;
        vertical-align: middle;
    }

    .grades-table tbody tr:nth-child(even) {
        background-color: #f8f9fa;
    }

    .grades-table tbody tr:hover {
        background-color: #e9ecef;
        transition: background-color 0.2s ease;
    }

    .rank-cell {
        font-weight: 700;
        color: #667eea;
        font-size: 1rem;
    }

    .student-id-cell {
        font-family: 'Courier New', monospace;
        font-weight: 600;
        color: #2c3e50;
    }

    .student-name-cell {
        text-align: left !important;
        font-weight: 500;
        color: #2c3e50;
    }

    .grade-fail {
        background-color: #dc3545;
        color: #fff;
        border-radius: 6px;
        padding: 0.15rem 0.5rem;
        font-weight: 700;
        display: inline-block;
    }

    .stats-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .stats-card h4 {
        color: #2c3e50;
        font-weight: 700;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 3px solid #667eea;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .stats-list {
        list-style: none;
        padding: 0;
        margin: 0;
    }

    .stats-list li {
        padding: 1rem;
        margin-bottom: 0.75rem;
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border-radius: 8px;
        border-left: 4px solid #667eea;
        display: flex;
        justify-content: space-between;
        align-items: center;
        transition: all 0.3s ease;
    }

    .stats-list li:hover {
        transform: translateX(5px);
        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
    }

    .stats-list li strong {
        color: #2c3e50;
        font-weight: 600;
    }

    .stats-value {
        font-weight: 700;
        color: #667eea;
        font-size: 1.1rem;
    }

    .empty-alert {
        background: #fff3cd;
        border: 1px solid #ffc107;
        border-radius: 12px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        max-width: 800px;
        margin-left: auto;
        margin-right: auto;
    }

    .empty-alert h4,
    .empty-alert p {
        color: #856404;
    }

    @media (max-width: 1200px) {
        .page-header h2 {
            font-size: 2rem;
        }
    }

    @media (max-width: 992px) {
        .page-container {
            padding: 1.5rem 0.75rem;
        }

        .filter-card,
        .stats-card {
            padding: 1.5rem;
        }
    }

    @media (max-width: 768px) {
        .page-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .page-header h2 {
            font-size: 1.75rem;
        }

        .filter-card,
        .stats-card,
        .grades-table-container {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .grades-table {
            font-size: 0.8rem;
        }

        .grades-table thead th,
        .grades-table tbody td {
            padding: 0.75rem 0.5rem;
        }
    }

    @media (max-width: 576px) {
        .page-header h2 {
            font-size: 1.5rem;
        }

        .filter-card .row>div {
            margin-bottom: 1rem;
        }

        .btn-primary {
            width: 100%;
            margin-top: 0.5rem;
        }

        .grades-table {
            font-size: 0.75rem;
            min-width: 700px;
        }

        .grades-table thead th,
        .grades-table tbody td {
            padding: 0.5rem 0.4rem;
        }

        .stats-list li {
            flex-direction: column;
            align-items: flex-start;
            gap: 0.5rem;
        }
    }

    @media print {
        body {
            background: white;
        }

        .page-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .filter-card {
            display: none;
        }

        .grades-table-container,
        .stats-card {
            box-shadow: none;
            border: 1px solid #ddd;
            page-break-inside: avoid;
        }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h2>📉 Conditioned Pass Board</h2>
        <p style="color: rgba(255, 255, 255, 0.9); font-size: 1rem; margin: 0;">Students Who Failed Courses in Previous
            Academic Years</p>
    </div>

    <div class="filter-card">
        <form method="POST">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">Select Department</label>
                    <select name="department_id" class="form-select" required>
                        <option value="">-- Select Department --</option>
                        <?php
                        $departments->data_seek(0);
                        while ($dept = $departments->fetch_assoc()): ?>
                            <option value="<?= $dept['department_id'] ?>" <?= ($dept['department_id'] == $department_id) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($dept['department_name']) ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Academic Year</label>
                    <select name="year" class="form-select" required>
                        <?php
                        // Show years from 2024-2025 to 2029-2030
                        for ($y = 2024; $y <= 2029; $y++):
                            $nextYear = $y + 1;
                            ?>
                            <option value="<?= $y ?>" <?= ($year_input == $y) ? 'selected' : '' ?>>
                                <?= $y . '-' . $nextYear ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-md-2">
                    <label class="form-label">Semester</label>
                    <select name="semester" id="semester" class="form-select" required>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?= $i ?>" <?= ($semester == $i) ? 'selected' : '' ?>><?= $i ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">🔍 Show Conditioned List</button>
                </div>
            </div>
        </form>
    </div>

    <?php if ($department_id): ?>
        <!-- Export Section -->
        <div class="export-section">
            <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#exportModal">📄 Export the
                Report as PDF</button>
            <!-- new button linking to degree-style page -->
            <?php if ($can_edit): ?>
                <a href="conditional_pass_degree.php?department_id=<?= urlencode((string) $department_id) ?>&year=<?= urlencode((string) $year_display) ?>&semester=<?= urlencode((string) $semester) ?>"
                    class="btn btn-primary ms-2">🎓 Grade Editor</a>
            <?php endif; ?>
        </div>

        <?php if (empty($courses)): ?>
            <div class="empty-alert">
                <h4 style="margin-bottom: 1rem;">⚠️ No Data Found</h4>
                <p style="margin: 0;">
                    No courses found for:<br>
                    <strong>Department ID:</strong> <?= htmlspecialchars($department_id) ?><br>
                    <strong>Academic Year:</strong> <?= htmlspecialchars($year_display) ?><br>
                    <strong>Semester:</strong> <?= htmlspecialchars($semester) ?><br><br>
                    Please verify that courses exist in the database with year value:
                    <strong><?= htmlspecialchars($year) ?></strong>
                </p>
            </div>
        <?php elseif (empty($students)): ?>
            <div class="empty-alert">
                <h4 style="margin-bottom: 1rem;">⚠️ No Conditioned Students Found</h4>
                <p style="margin: 0;">
                    No students with past failures found for the selected filters.
                </p>
            </div>
        <?php else: ?>
            <div class="grades-table-container">
                <div class="table-responsive">
                    <table class="grades-table">
                        <thead>
                            <tr>
                                <th>Rank</th>
                                <th>Student ID</th>
                                <th>Student Name</th>
                                <?php foreach ($courses as $course): ?>
                                    <th><?= htmlspecialchars($course['course_name']) ?><br><small>(ECTS:
                                            <?= number_format($course['ects'], 0) ?>)</small></th>
                                <?php endforeach; ?>
                                <th>Total (ECTS)</th>
                                <th>Average</th>
                                <?php if ($can_edit): ?>
                                    <th>Edit Grade</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php

                            $student_ranks = [];
                            $class_averages = [];
                            $pass_all = 0;
                            $fail_any_1st = 0;
                            $fail_any_2nd = 0;

                            foreach ($students as $student) {
                                $sum_weighted = 0.0;
                                $grades = [];       // second attempt per course
                                $extra_attempt_grades_3rd = [];
                                $extra_attempt_grades_4th = [];
                                $extra_3rd_sum_weighted = 0.0;
                                $extra_4th_sum_weighted = 0.0;
                                $second_attempt = false;
                                $show_3rd_row = false;
                                $show_4th_row = false;
                                $has_failed_1st = false;
                                $has_failed_2nd = false;
                                $extra_3rd_failed = false;
                                $extra_4th_failed = false;

                                foreach ($courses as $course) {
                                    $cid = $course['course_id'];
                                    $ects = (float) $course['ects'];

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
                                            $grade_to_use = normScore($prefinal + (float) $attempt);
                                            $grades[$cid] = $grade_to_use;
                                            if ($grade_to_use < 50)
                                                $has_failed_2nd = true;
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
                                        $prefinal2 = normScore((float) ($extra_attempt_data['midterm2'] ?? 0) + (float) ($extra_attempt_data['daily2'] ?? 0));

                                        if ((int) ($extra_attempt_data['absent3rd'] ?? 0) === 1 || $extra_attempt_data['final3rd'] !== null) {
                                            $show_3rd_row = true;
                                            if ((int) ($extra_attempt_data['absent3rd'] ?? 0) === 1) {
                                                $extra_attempt_grades_3rd[$cid] = 'Absent';
                                                $extra_3rd_failed = true;
                                            } else {
                                                $val3 = normScore($prefinal2 + (float) $extra_attempt_data['final3rd']);
                                                $extra_attempt_grades_3rd[$cid] = $val3;
                                                if ($val3 < 50)
                                                    $extra_3rd_failed = true;
                                            }
                                            $extra_3rd_sum_weighted += (is_numeric($extra_attempt_grades_3rd[$cid]) ? $extra_attempt_grades_3rd[$cid] : 0) * $ects;
                                        }

                                        if ((int) ($extra_attempt_data['absent4th'] ?? 0) === 1 || $extra_attempt_data['final4th'] !== null) {
                                            $show_4th_row = true;
                                            if ((int) ($extra_attempt_data['absent4th'] ?? 0) === 1) {
                                                $extra_attempt_grades_4th[$cid] = 'Absent';
                                                $extra_4th_failed = true;
                                            } else {
                                                $val4 = normScore($prefinal2 + (float) $extra_attempt_data['final4th']);
                                                $extra_attempt_grades_4th[$cid] = $val4;
                                                if ($val4 < 50)
                                                    $extra_4th_failed = true;
                                            }
                                            $extra_4th_sum_weighted += (is_numeric($extra_attempt_grades_4th[$cid]) ? $extra_attempt_grades_4th[$cid] : 0) * $ects;
                                        }
                                    }
                                }

                                $average = $total_ects > 0 ? normScore($sum_weighted / $total_ects) : 0.00;
                                $class_averages[] = $average;

                                if (!$has_failed_1st)
                                    $pass_all++;
                                if ($has_failed_1st)
                                    $fail_any_1st++;
                                if ($has_failed_1st && $has_failed_2nd)
                                    $fail_any_2nd++;

                                $entry = [
                                    'student' => $student,
                                    'grades' => $grades,
                                    'total' => normScore($sum_weighted),
                                    'average' => $average,
                                    'second_attempt' => $second_attempt,
                                    'failed_both' => $has_failed_1st && $has_failed_2nd,
                                ];

                                if ($show_3rd_row) {
                                    $entry['extra_row_3rd'] = [
                                        'grades' => $extra_attempt_grades_3rd,
                                        'failed' => $extra_3rd_failed,
                                    ];
                                }
                                if ($show_4th_row) {
                                    $entry['extra_row_4th'] = [
                                        'grades' => $extra_attempt_grades_4th,
                                        'failed' => $extra_4th_failed,
                                    ];
                                }

                                $student_ranks[] = $entry;
                            }

                            // Rank by average (desc)
                            usort($student_ranks, fn($a, $b) => $b['average'] <=> $a['average']);
                            $rank = 1;

                            foreach ($student_ranks as $entry):
                                $student = $entry['student'];
                                $grades = $entry['grades'];
                                $total = $entry['total'];
                                $average = $entry['average'];
                                $failed_both = $entry['failed_both'];
                                ?>
                                <tr>
                                    <td class="rank-cell">-</td>
                                    <td class="student-id-cell"><?= htmlspecialchars($student['student_id']) ?></td>
                                    <td class="student-name-cell">
                                        <?= htmlspecialchars($student['full_name']) ?>
                                        <span class="badge bg-warning text-dark">2nd</span>
                                    </td>
                                    <?php foreach ($courses as $c):
                                        $val = $grades[$c['course_id']] ?? 0.0;
                                        $isFail = (is_numeric($val) && $val < 50) || $val === "Absent";
                                        ?>
                                        <td class="grade-cell"
                                            style="text-align: center; <?= $isFail ? 'background-color: #dc3545; color: white;' : '' ?>">
                                            <?= is_numeric($val) ? number_format($val, 2) : $val ?>
                                        </td>
                                    <?php endforeach; ?>
                                    <td class="total-cell <?= $failed_both ? 'failed' : '' ?>">
                                        <b><?= number_format($total, 2) ?></b>
                                    </td>
                                    <td class="average-cell <?= $failed_both ? 'failed' : '' ?>">
                                        <b><?= number_format($average, 2) ?></b>
                                    </td>
                                    <?php if ($can_edit): ?>
                                        <td>
                                            <a href="conditional_pass_degree.php?student_id=<?= $student['student_id'] ?>&department_id=<?= $department_id ?>&year=<?= $year_input ?>&semester=<?= $semester ?>"
                                                class="btn btn-sm btn-outline-primary">Edit</a>
                                        </td>
                                    <?php endif; ?>
                                </tr>

                                <?php if (!empty($entry['extra_row_3rd'])): ?>
                                    <tr>
                                        <td class="rank-cell">-</td>
                                        <td class="student-id-cell"><?= htmlspecialchars($student['student_id']) ?></td>
                                        <td class="student-name-cell">
                                            <?= htmlspecialchars($student['full_name']) ?>
                                            <span class="badge bg-danger text-light">3rd</span>
                                        </td>
                                        <?php foreach ($courses as $c):
                                            $val = $entry['extra_row_3rd']['grades'][$c['course_id']] ?? '';
                                            $isFail = (is_numeric($val) && $val < 50) || $val === "Absent";
                                            ?>
                                            <td class="grade-cell"
                                                style="text-align: center; <?= $isFail ? 'background-color: #dc3545; color: white;' : '' ?>">
                                                <?= $val === '' ? '-' : (is_numeric($val) ? number_format($val, 2) : $val) ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="total-cell">
                                            <b>-</b>
                                        </td>
                                        <td class="average-cell">
                                            <b>-</b>
                                        </td>
                                        <?php if ($can_edit): ?>
                                            <td>-</td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endif; ?>

                                <?php if (!empty($entry['extra_row_4th'])): ?>
                                    <tr>
                                        <td class="rank-cell">-</td>
                                        <td class="student-id-cell"><?= htmlspecialchars($student['student_id']) ?></td>
                                        <td class="student-name-cell">
                                            <?= htmlspecialchars($student['full_name']) ?>
                                            <span class="badge bg-danger text-light">4th</span>
                                        </td>
                                        <?php foreach ($courses as $c):
                                            $val = $entry['extra_row_4th']['grades'][$c['course_id']] ?? '';
                                            $isFail = (is_numeric($val) && $val < 50) || $val === "Absent";
                                            ?>
                                            <td class="grade-cell"
                                                style="text-align: center; <?= $isFail ? 'background-color: #dc3545; color: white;' : '' ?>">
                                                <?= $val === '' ? '-' : (is_numeric($val) ? number_format($val, 2) : $val) ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="total-cell">
                                            <b>-</b>
                                        </td>
                                        <td class="average-cell">
                                            <b>-</b>
                                        </td>
                                        <?php if ($can_edit): ?>
                                            <td>-</td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endif; ?>

                                <?php $rank++; endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <?php
            // ---- Class statistics ----
            $total_students = count($students);
            $pass_ratio = $total_students > 0 ? normScore(($pass_all / $total_students) * 100) : 0;
            $fail1_ratio = $total_students > 0 ? normScore(($fail_any_1st / $total_students) * 100) : 0;
            $fail2_ratio = $total_students > 0 ? normScore(($fail_any_2nd / $total_students) * 100) : 0;
            $class_avg = normScore(array_sum($class_averages) / max(count($class_averages), 1));
            ?>

            <div class="stats-card">
                <h4>📊 Class Statistics</h4>
                <ul class="stats-list">
                    <li>
                        <strong>Total Students:</strong>
                        <span class="stats-value"><?= $total_students ?></span>
                    </li>
                    <li>
                        <strong>Passed All Courses (1st Attempt):</strong>
                        <span class="stats-value"><?= $pass_all ?> (<?= number_format($pass_ratio, 2) ?>%)</span>
                    </li>
                    <li>
                        <strong>Failed Any Course (1st Attempt):</strong>
                        <span class="stats-value"><?= $fail_any_1st ?> (<?= number_format($fail1_ratio, 2) ?>%)</span>
                    </li>
                    <li>
                        <strong>Failed Any Course (2nd Attempt):</strong>
                        <span class="stats-value"><?= $fail_any_2nd ?> (<?= number_format($fail2_ratio, 2) ?>%)</span>
                    </li>
                    <li>
                        <strong>Class Average:</strong>
                        <span class="stats-value"><?= number_format($class_avg, 2) ?></span>
                    </li>
                    <li>
                        <strong>Highest Average:</strong>
                        <span class="stats-value"><?= number_format(max($class_averages), 2) ?></span>
                    </li>
                    <li>
                        <strong>Lowest Average:</strong>
                        <span class="stats-value"><?= number_format(min($class_averages), 2) ?></span>
                    </li>
                </ul>
            </div>

            <div class="stats-card">
                <h4>📘 Per Course Failure Summary</h4>
                <div class="table-responsive">
                    <table class="course-failure-table">
                        <thead>
                            <tr>
                                <th>Course Name</th>
                                <th>Failed in 1st Attempt</th>
                                <th>Failed in 2nd Attempt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course):
                                $cid = $course['course_id'];
                                $fail_1st = 0;
                                $fail_2nd = 0;

                                foreach ($students as $student) {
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

                                    if ($absent_1st || (is_numeric($g1) && $g1 < 50)) {
                                        $fail_1st++;
                                    }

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

                                    if (($absent_1st || (is_numeric($g1) && $g1 < 50)) && $attempt !== null) {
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

                                        if ($absent_2nd || (is_numeric($prefinal + (float) $attempt) && normScore($prefinal + (float) $attempt) < 50)) {
                                            $fail_2nd++;
                                        }
                                    }
                                }
                                ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($course['course_name']) ?></strong></td>
                                    <td><?= $fail_1st ?></td>
                                    <td><?= $fail_2nd ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Examination Committee Section -->
            <div class="committee-card">
                <h5><strong>Examination Committee</strong></h5>
                <div class="table-responsive">
                    <table class="committee-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Role</th>
                                <th>Signature</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($committee)): ?>
                                <?php foreach ($committee as $m): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($m['name']) ?></td>
                                        <td><?= htmlspecialchars($m['position']) ?></td>
                                        <td></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="3" style="text-align:center;">No committee defined for
                                        <?= htmlspecialchars((string) $year_input) ?> – Semester
                                        <?= htmlspecialchars((string) $semester) ?>.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Export Modal -->
<div class="modal fade" id="exportModal" tabindex="-1" aria-labelledby="exportModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exportModalLabel">Export Conditioned Pass Report</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p><strong>Current Academic Year:</strong> <?= htmlspecialchars($year_display) ?></p>
                <form id="exportForm" method="POST" action="export_conditioned_pdf.php" target="_blank">
                    <input type="hidden" name="department_id" value="<?= htmlspecialchars($department_id) ?>">
                    <input type="hidden" name="data_year" value="<?= htmlspecialchars($year_input) ?>">
                    <input type="hidden" name="semester" value="<?= htmlspecialchars($semester) ?>">
                    <div class="form-group">
                        <label for="exportAcademicYearText">Academic Year (for PDF Header)</label>
                        <input type="text" class="form-control" id="exportAcademicYearText" name="academic_year_text"
                            value="<?= htmlspecialchars($year_display) ?>" placeholder="e.g. 2024-2025" required>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" form="exportForm" class="btn btn-danger">Export PDF</button>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
