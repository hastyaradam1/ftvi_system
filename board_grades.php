<?php

session_start();

include 'db_connection.php';



if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    echo "<script>alert('Unauthorized access!'); window.location.href='dashboard.php';</script>";
    exit();
}

$departments   = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

$department_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : (isset($_GET['department_id']) ? intval($_GET['department_id']) : 0);

$year_input    = intval($_POST['year'] ?? $_GET['year'] ?? date('Y'));

$stage         = (isset($_POST['stage']) && $_POST['stage'] !== '') ? intval($_POST['stage']) : ((isset($_GET['stage']) && $_GET['stage'] !== '') ? intval($_GET['stage']) : '');

$semester      = intval($_POST['semester'] ?? $_GET['semester'] ?? 1);



// Format year for database query (e.g., "2024-2025")

$year = $year_input . '-' . ($year_input + 1);

$year_display = $year;



$previous_year_input = $year_input - 1;

$previous_year = $previous_year_input . '-' . $year_input;



$courses = $students = [];

$total_ects = 0;



if ($department_id) {

    $courses_result = $conn->query("SELECT * FROM courses WHERE department_id = '$department_id' AND year = '$year' AND semester = '$semester'");

    while ($row = $courses_result->fetch_assoc()) {

        $total_ects += (float)$row['ects'];

        $courses[] = $row;

    }
    // Only get students who have grades for courses in the selected year and semester
    if (!empty($courses)) {

        $course_ids = array_map(function($c) { return $c['course_id']; }, $courses);

        $course_ids_str = implode(',', array_map('intval', $course_ids));

        

        $stage_filter = '';

        if ($stage && is_numeric($stage)) {

            $stage = intval($stage);

            $stage_filter = " AND s.stage = '$stage'";

        }

        

        $students_result = $conn->query("

            SELECT DISTINCT s.*

            FROM students s

            INNER JOIN grades g ON s.student_id = g.student_id

            WHERE s.department_id = '$department_id'

              AND g.course_id IN ($course_ids_str)

              $stage_filter

            ORDER BY s.full_name ASC

        ");

    } else {

        $stage_filter = '';

        if ($stage && is_numeric($stage)) {

            $stage = intval($stage);

            $stage_filter = " AND stage = '$stage'";

        }

        $students_result = $conn->query("SELECT * FROM students WHERE department_id = '$department_id' $stage_filter ORDER BY full_name ASC");

    }

    

    while ($row = $students_result->fetch_assoc()) $students[] = $row;



    // Note: carried-over (previous-year failed) students removed by design.
}


// --- Examination Committee for this year/semester ---

$committee = [];

$cm_stmt = $conn->prepare("

    SELECT name, position

    FROM examination_committee

    WHERE year = ? AND semester = ?

    ORDER BY 

        (position = 'Head of Committee') DESC,  -- put Head first

        name ASC

");

$cm_stmt->bind_param("si", $year, $semester);

$cm_stmt->execute();

$cm_res = $cm_stmt->get_result();

while ($r = $cm_res->fetch_assoc()) {

    $committee[] = $r;

}



include 'header.php';

include 'navbar.php';



/** Normalize any numeric value to float rounded to 2 decimals */

function normScore($v) { return round((float)$v, 2); }



function hasFailedInYearSemester($conn, $student_id, $year, $semester, $department_id) {

    $courses_result = $conn->query("SELECT * FROM courses WHERE department_id = '$department_id' AND year = '$year' AND semester = '$semester'");

    while ($course = $courses_result->fetch_assoc()) {

        $cid = $course['course_id'];

        $first_attempt_data = $conn->query("

            SELECT SUM(g.grade) AS total, MAX(g.absent_1st) AS absent_1st

            FROM grades g

            JOIN grade_categories gc ON g.category_id = gc.category_id

            WHERE g.student_id = '$student_id'

              AND g.course_id = '$cid'

              AND LOWER(gc.category_name) NOT LIKE '%2nd%'

              AND LOWER(gc.category_name) NOT LIKE '%second%'

              AND LOWER(gc.category_name) NOT LIKE '%attempt%'

        ")->fetch_assoc();

        $g1 = $first_attempt_data['total'] ?? 0;

        $absent_1st = $first_attempt_data['absent_1st'] ?? 0;

        $g1 = round((float)$g1, 2);

        $failed_first = $absent_1st || (is_numeric($g1) && $g1 < 50);

        if ($failed_first) {

            $attempt_data = $conn->query("

                SELECT grade, absent_2nd

                FROM grades g

                JOIN grade_categories gc ON g.category_id = gc.category_id

                WHERE g.student_id = '$student_id'

                  AND g.course_id = '$cid'

                  AND LOWER(gc.category_name) = 'final exam 2nd attempt'

            ")->fetch_assoc();

            $attempt = $attempt_data['grade'] ?? null;

            $absent_2nd = $attempt_data['absent_2nd'] ?? 0;

            if ($attempt !== null) {

                $prefinal = $conn->query("

                    SELECT SUM(g.grade) AS prefinal

                    FROM grades g

                    JOIN grade_categories gc ON g.category_id = gc.category_id

                    WHERE g.student_id = '$student_id'

                      AND g.course_id = '$cid'

                      AND gc.category_name IN ('daily activities','midterm')

                ")->fetch_assoc()['prefinal'] ?? 0;

                $prefinal = round((float)$prefinal, 2);

                if ($absent_2nd) {

                    return true;

                } else {

                    $g2 = ((float)$attempt == -1.0) ? $prefinal : round($prefinal + (float)$attempt, 2);

                    if ($g2 < 50) return true;

                }

            } else {

                return true;

            }

        }

    }

    return false;

}

?>

<style>

    * {

        box-sizing: border-box;

    }



    body {

        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);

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



    .btn-danger {

        background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);

        border: none;

        border-radius: 8px;

        padding: 0.75rem 1.5rem;

        font-weight: 600;

        transition: all 0.3s ease;

        box-shadow: 0 4px 15px rgba(245, 87, 108, 0.3);

    }



    .btn-danger:hover {

        transform: translateY(-2px);

        box-shadow: 0 6px 20px rgba(245, 87, 108, 0.4);

    }



    .export-section {

        background: #ffffff;

        border-radius: 16px;

        padding: 1.5rem;

        margin-bottom: 2rem;

        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);

        border: 1px solid rgba(0, 0, 0, 0.05);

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

        min-width: 800px;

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

        position: sticky;

        top: 0;

        z-index: 10;

    }

    .grades-table thead th.course-header {

        white-space: normal;

        min-width: 110px;

        line-height: 1.3;

        vertical-align: middle;

    }

    .grades-table thead th.course-header small {

        display: block;

        font-weight: 400;

        opacity: 0.85;

        margin-top: 2px;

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



    .grade-cell {

        font-weight: 600;

        font-family: 'Courier New', monospace;

    }



    .grade-fail {

        background-color: #dc3545 !important;

        color: white !important;

        font-weight: 700;

    }



    .total-cell,

    .average-cell {

        font-weight: 700;

        font-size: 1rem;

        background-color: #f8f9fa;

    }



    .total-cell.failed,

    .average-cell.failed {

        color: #dc3545;

        background-color: #fff5f5;

    }



    .second-attempt-row {

        background-color: #fff9e6 !important;

        font-style: italic;

    }



    .second-attempt-row:hover {

        background-color: #fff3cd !important;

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



    .course-failure-table {

        width: 100%;

        border-collapse: collapse;

        margin-top: 1rem;

    }



    .course-failure-table thead {

        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

        color: white;

    }



    .course-failure-table thead th {

        padding: 1rem;

        text-align: center;

        font-weight: 600;

        border: 1px solid rgba(255, 255, 255, 0.2);

    }



    .course-failure-table tbody td {

        padding: 0.875rem 1rem;

        text-align: center;

        border: 1px solid #e0e0e0;

    }



    .course-failure-table tbody tr:nth-child(even) {

        background-color: #f8f9fa;

    }



    .course-failure-table tbody tr:hover {

        background-color: #e9ecef;

    }



    .committee-card {

        background: #ffffff;

        border-radius: 16px;

        padding: 2rem;

        margin-bottom: 2rem;

        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);

        border: 1px solid rgba(0, 0, 0, 0.05);

    }



    .committee-card h5 {

        color: #2c3e50;

        font-weight: 700;

        margin-bottom: 1.5rem;

        padding-bottom: 1rem;

        border-bottom: 3px solid #667eea;

    }



    .committee-table {

        width: 100%;

        border-collapse: collapse;

        margin-top: 1rem;

    }



    .committee-table thead {

        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

        color: white;

    }



    .committee-table thead th {

        padding: 1rem;

        text-align: left;

        font-weight: 600;

        border: 1px solid rgba(255, 255, 255, 0.2);

    }



    .committee-table tbody td {

        padding: 1rem;

        border: 1px solid #e0e0e0;

        border-top: none;

    }



    .committee-table tbody tr:nth-child(even) {

        background-color: #f8f9fa;

    }



    .committee-table tbody tr:hover {

        background-color: #e9ecef;

    }



    .signature-cell {

        min-height: 60px;

        border-bottom: 2px solid #667eea;

    }



    /* Responsive Design */

    @media (max-width: 1200px) {

        .page-header h2 {

            font-size: 2rem;

        }

    }



    @media (max-width: 992px) {

        .page-container {

            padding: 1.5rem 0.75rem;

        }



        .filter-card {

            padding: 1.5rem;

        }



        .stats-card,

        .committee-card {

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



        .filter-card {

            padding: 1.25rem;

            border-radius: 12px;

        }



        .export-section {

            padding: 1.25rem;

            border-radius: 12px;

        }



        .grades-table-container {

            padding: 1rem;

            border-radius: 12px;

        }



        .grades-table {

            font-size: 0.8rem;

        }



        .grades-table thead th,

        .grades-table tbody td {

            padding: 0.75rem 0.5rem;

        }



        .stats-card,

        .committee-card {

            padding: 1.25rem;

            border-radius: 12px;

        }



        .stats-list li {

            flex-direction: column;

            align-items: flex-start;

            gap: 0.5rem;

        }

    }



    @media (max-width: 576px) {

        .page-header h2 {

            font-size: 1.5rem;

        }



        .filter-card .row > div {

            margin-bottom: 1rem;

        }



        .btn-primary,

        .btn-danger {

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

    }



    /* Print Styles */

    @media print {

        body {

            background: white;

        }



        .page-header {

            background: #667eea;

            -webkit-print-color-adjust: exact;

            print-color-adjust: exact;

        }



        .filter-card,

        .export-section {

            display: none;

        }



        .grades-table-container,

        .stats-card,

        .committee-card {

            box-shadow: none;

            border: 1px solid #ddd;

            page-break-inside: avoid;

        }

    }

</style>



<div class="page-container">

    <div class="page-header">

        <h2>📊 Board Grades with ECTS & Statistics</h2>

        <p style="color: rgba(255, 255, 255, 0.9); font-size: 1rem; margin: 0;">Comprehensive Academic Performance Analysis</p>

    </div>



    <div class="filter-card">

        <form method="POST" id="filterForm">

            <div class="row g-3">

                <div class="col-md-4">

                    <label class="form-label">Select Department</label>

                    <select name="department_id" class="form-select" required>

                        <option value="">-- Select Department --</option>

                        <?php 

                        $departments->data_seek(0); // Reset pointer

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

                    <button type="submit" class="btn btn-primary w-100">🔍 Show Grades</button>

                </div>

            </div>

        </form>

    </div>



    <!-- Export Section -->

    <?php if ($department_id && !empty($courses)): ?>

    <div class="export-section">

        <form method="POST" action="export_board_pdf.php" target="_blank">

            <input type="hidden" name="department_id" value="<?= htmlspecialchars($department_id) ?>">

            <input type="hidden" name="year" value="<?= htmlspecialchars($year) ?>">

            <input type="hidden" name="stage" value="<?= htmlspecialchars($stage) ?>">

            <input type="hidden" name="semester" value="<?= htmlspecialchars($semester) ?>">

            <button type="submit" class="btn btn-danger">📄 Export the Report as PDF</button>

        </form>

    </div>

    <?php elseif ($department_id): ?>

    <div style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 12px; padding: 1.5rem; margin-bottom: 2rem; max-width: 800px; margin-left: auto; margin-right: auto;">

        <h4 style="color: #856404; margin-bottom: 1rem;">⚠️ No Data Found</h4>

        <p style="color: #856404; margin: 0;">

            No courses found for:<br>

            <strong>Department ID:</strong> <?= htmlspecialchars($department_id) ?><br>

            <strong>Academic Year:</strong> <?= htmlspecialchars($year_display) ?><br>

            <strong>Semester:</strong> <?= htmlspecialchars($semester) ?><br><br>

            Please verify that courses exist in the database with year value: <strong><?= htmlspecialchars($year) ?></strong>

        </p>

    </div>

    <?php endif; ?>



    <?php if ($department_id && !empty($courses)): ?>

    <div class="grades-table-container">

        <div class="table-responsive">

            <table class="grades-table">

                <thead>

                    <tr>

                        <th>Rank</th>

                        <th>Student ID</th>

                        <th>Student Name</th>

                        <?php foreach ($courses as $course): ?>

                            <th class="course-header"><?= htmlspecialchars($course['course_name']) ?><small>(ECTS: <?= number_format($course['ects'], 0) ?>)</small></th>

                        <?php endforeach; ?>

                        <th>Total (ECTS)</th>

                        <th>Average</th>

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

                    $grades = [];       // first attempt per course

                    $g2 = [];           // second attempt values per course

                    $second_attempt = false;

                    $has_failed_1st = false;

                    $has_failed_2nd = false;



                    foreach ($courses as $course) {

                        $cid  = $course['course_id'];

                        if ($student['carried_over'] ?? false) {

                            $cid = $prev_course_map[$course['course_name']] ?? 0;

                        }

                        $ects = (float)$course['ects'];



                        if ($cid == 0) {

                            $grades[$course['course_id']] = 0;

                            $sum_weighted += 0 * $ects;

                            continue;

                        }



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
                            $grades[$cid] = "Absent";
                            $has_failed_1st = true; // Absent counts as failed
                        } else {
                            $grades[$cid] = $g1;
                            if ($g1 < 50) {
                                $has_failed_1st = true;
                            }
                        }

                        $attempt_data = $conn->query("
                            SELECT grade, absent_2nd
                            FROM grades g
                            JOIN grade_categories gc ON g.category_id = gc.category_id
                            WHERE g.student_id = '{$student['student_id']}'
                              AND g.course_id   = '$cid'
                              AND LOWER(gc.category_name) = 'final exam 2nd attempt'
                        ")->fetch_assoc();

                        $attempt = $attempt_data['grade'] ?? null;
                        $absent_2nd = $attempt_data['absent_2nd'] ?? 0;



                        // Grade to be used in weighted average
                        $grade_to_use = $absent_1st ? 0 : (is_numeric($g1) ? $g1 : 0);

                        // Check if student failed first attempt (low grade or absent) and has second attempt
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
                                $g2[$cid] = "Absent";
                                $has_failed_2nd = true;
                            } else {

                                $grade_to_use = normScore($prefinal + (float)$attempt);

                                $g2[$cid] = $grade_to_use;

                                if ($grade_to_use < 50) $has_failed_2nd = true;

                            }

                        }



                        $sum_weighted += (is_numeric($grade_to_use) ? $grade_to_use : 0) * $ects;

                    }



                    $average = $total_ects > 0 ? normScore($sum_weighted / $total_ects) : 0.00;

                    $class_averages[] = $average;



                    if (!$has_failed_1st) $pass_all++;

                    if ($has_failed_1st)  $fail_any_1st++;

                    if ($has_failed_1st && $has_failed_2nd) $fail_any_2nd++;



                    $student_ranks[] = [

                        'student'       => $student,

                        'grades1'       => $grades,

                        'grades2'       => $g2,

                        'total'         => normScore($sum_weighted),

                        'average'       => $average,

                        'second_attempt'=> $second_attempt,

                        'failed_both'   => ($has_failed_1st && $has_failed_2nd)

                    ];

                }



                // Rank by average (desc)

                usort($student_ranks, fn($a, $b) => $b['average'] <=> $a['average']);

                $rank = 1;



                foreach ($student_ranks as $entry) {

                    $student        = $entry['student'];

                    $g1             = $entry['grades1'];

                    $g2             = $entry['grades2'];

                    $total          = $entry['total'];

                    $average        = $entry['average'];

                    $second_attempt = $entry['second_attempt'];

                    $failed_both    = $entry['failed_both'];

                ?>

                <tr>

                    <td class="rank-cell"><?= $rank ?></td>

                    <td class="student-id-cell"><?= htmlspecialchars($student['student_id']) ?></td>

                    <td class="student-name-cell"><?= htmlspecialchars($student['full_name']) ?> <span class="badge bg-info">1st</span></td>

<?php foreach ($courses as $c) { 

            $val = $g1[$c['course_id']] ?? 0;

            $isFail = (is_numeric($val) && $val < 50) || $val === "Absent";

        ?>

            <td class="grade-cell <?= $isFail ? 'grade-fail' : '' ?>">

                <?= is_numeric($val) ? number_format($val, 2) : $val ?>

            </td>

        <?php } ?>

                    <td class="total-cell <?= $failed_both ? 'failed' : '' ?>"><b><?= number_format($total, 2) ?></b></td>

                    <td class="average-cell <?= $failed_both ? 'failed' : '' ?>"><b><?= number_format($average, 2) ?></b></td>

                </tr>



                <?php if ($second_attempt) { ?>

                <tr class="second-attempt-row">

                    <td></td>

                    <td></td>

                    <td class="student-name-cell"><?= htmlspecialchars($student['full_name']) ?> <span class="badge bg-warning text-dark">2nd</span></td>

<?php foreach ($courses as $c) {

            $g = $g2[$c['course_id']] ?? '-';

            $isFail2 = (is_numeric($g) && $g < 50) || $g === "Absent";

        ?>

            <td class="grade-cell <?= $isFail2 ? 'grade-fail' : '' ?>">

                <?= is_numeric($g) ? number_format($g, 2) : $g ?>

            </td>

        <?php } ?>

                    <td colspan="2" style="text-align: center; color: #6c757d;">–</td>

                </tr>

                <?php } $rank++; } ?>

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

        <p>Per course failure details are not available at this time.</p>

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

                    <?php if (!empty($committee)) { ?>

                        <?php foreach ($committee as $m) { ?>

                            <tr>

                                <td><strong><?= htmlspecialchars($m['name']) ?></strong></td>

                                <td><?= htmlspecialchars($m['position']) ?></td>

                                <td class="signature-cell"></td>

                            </tr>

                        <?php } ?>

                    <?php } else { ?>

                        <tr>

                            <td colspan="3" style="text-align:center; padding: 2rem; color: #6c757d;">

                                No committee defined for <?= htmlspecialchars($year) ?>, semester <?= htmlspecialchars($semester) ?>.

                            </td>

                        </tr>

                    <?php } ?>

                </tbody>

            </table>

        </div>

    </div>



    <?php endif; ?>

</div>



<script>

    // Initialize on page load - preserve the selected semester from PHP

    document.addEventListener('DOMContentLoaded', function() {

        const semesterSelect = document.getElementById('semester');

        const currentSemester = <?= json_encode($semester) ?>;

        

        // Only update if semester select exists and we have a valid semester value

        if (semesterSelect && currentSemester) {

            // Check if the current semester option exists

            const optionExists = Array.from(semesterSelect.options).some(opt => parseInt(opt.value) === parseInt(currentSemester));

            if (optionExists) {

                semesterSelect.value = currentSemester;

            }

        }

    });

    // AJAX form submission to avoid page reload
    const filterForm = document.getElementById('filterForm');
    if (filterForm) {
        filterForm.addEventListener('submit', function(e) {
            e.preventDefault();
            const form = e.target;
            const formData = new FormData(form);
            
            // Show loading indicator
            const submitBtn = form.querySelector('button[type="submit"]');
            if (!submitBtn) return;
            
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '⏳ Loading...';
            submitBtn.disabled = true;
            
            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.text())
            .then(html => {
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, 'text/html');
                
                // Find the content area after the filter card
                const newPageContainer = doc.querySelector('.page-container');
                const currentPageContainer = document.querySelector('.page-container');
                
                if (newPageContainer && currentPageContainer) {
                    // Find the filter card in the current page to preserve it
                    const filterCard = currentPageContainer.querySelector('.filter-card');
                    const filterCardHTML = filterCard ? filterCard.outerHTML : '';
                    
                    // Get everything after the page-header from new content
                    const newPageHeader = newPageContainer.querySelector('.page-header');
                    
                    // Replace entire page container content
                    currentPageContainer.innerHTML = newPageContainer.innerHTML;
                    
                    // Re-attach the event listener since we replaced the form
                    const newFilterForm = document.getElementById('filterForm');
                    if (newFilterForm) {
                        newFilterForm.addEventListener('submit', arguments.callee);
                    }
                } else {
                    // Fallback: reload page if structure doesn't match
                    window.location.reload();
                }
            })
            .catch(error => {
                console.error('Error:', error);
                if (submitBtn) {
                    submitBtn.innerHTML = originalText;
                    submitBtn.disabled = false;
                }
                alert('An error occurred while loading the data.');
            });
        });
    }

</script>



<?php include 'footer.php'; ?>

