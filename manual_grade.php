<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";
$selected_course_id = null;
$selected_stage = null;

// Check if there is a manually selected stage from GET request
if (isset($_GET['stage'])) {
    $selected_stage = intval($_GET['stage']);
}

// Check if there is a manually selected course from GET request
if (isset($_GET['course_id'])) {
    $selected_course_id = intval($_GET['course_id']);
}

// Fetch teacher's assigned courses filtered by stage
$user_id = $_SESSION['user_id'];
$courses = [];

if ($selected_stage) {
    // Determine semesters based on stage: Stage 1 = semesters 1-2, Stage 2 = semesters 3-4
    $semester_start = ($selected_stage == 1) ? 1 : 3;
    $semester_end = ($selected_stage == 1) ? 2 : 4;
    
    $course_stmt = $conn->prepare("
        SELECT c.course_id, c.course_name, d.department_name 
        FROM assign_teachers_courses a 
        JOIN courses c ON a.course_id = c.course_id 
        JOIN teachers t ON a.teacher_id = t.teacher_id 
        JOIN department d ON c.department_id = d.department_id 
        WHERE t.user_id = ? AND a.suspended = 0 
        AND c.semester >= ? AND c.semester <= ?
        ORDER BY c.course_name ASC
    ");
    
    if ($course_stmt) {
        $course_stmt->bind_param("iii", $user_id, $semester_start, $semester_end);
        $course_stmt->execute();
        $course_result = $course_stmt->get_result();
        
        while ($row = $course_result->fetch_assoc()) {
            $courses[] = $row;
        }
        $course_stmt->close();
    } else {
        $error = "Error preparing course query: " . $conn->error;
    }
}

// Fetch students, categories, and grades
$students = [];
$categories = [];
$grades = [];

// Only fetch students if both course and stage are selected
if ($selected_course_id && $selected_stage) {
    // Fetch students in the department of the selected course, filtered by stage
    $student_stmt = $conn->prepare("
        SELECT s.student_id, s.full_name 
        FROM students s 
        JOIN courses c ON c.department_id = s.department_id 
        WHERE c.course_id = ? AND s.stage = ? AND s.status = 'active'
        ORDER BY s.full_name ASC
    ");
    $student_stmt->bind_param("ii", $selected_course_id, $selected_stage);
    $student_stmt->execute();
    $student_result = $student_stmt->get_result();
    while ($row = $student_result->fetch_assoc()) {
        $students[] = $row;
    }
    $student_stmt->close();

    // Fetch categories for the course
    $category_stmt = $conn->prepare("
        SELECT category_id, category_name, percentage
        FROM grade_categories 
        WHERE course_id = ?
    ");
    $category_stmt->bind_param("i", $selected_course_id);
    $category_stmt->execute();
    $category_result = $category_stmt->get_result();
    while ($row = $category_result->fetch_assoc()) {
        $categories[] = $row;
    }
    $category_stmt->close();

    // Remove any 'Final' category entries that have 0% (these create a Pre-Final 0% column)
    $filtered = [];
    foreach ($categories as $c) {
        $name_l = strtolower(trim($c['category_name'] ?? ''));
        $pct = intval($c['percentage']);
        if (strpos($name_l, 'final') !== false && $pct === 0) {
            // skip 0%-final categories
            continue;
        }
        $filtered[] = $c;
    }
    $categories = $filtered;

    // Fetch grades for the course
    $grade_stmt = $conn->prepare("
        SELECT g.student_id, g.category_id, g.grade 
        FROM grades g 
        JOIN grade_categories gc ON g.category_id = gc.category_id 
        WHERE gc.course_id = ?
    ");
    $grade_stmt->bind_param("i", $selected_course_id);
    $grade_stmt->execute();
    $grade_result = $grade_stmt->get_result();
    while ($row = $grade_result->fetch_assoc()) {
        $grades[$row['student_id']][$row['category_id']] = $row['grade'];
    }
    $grade_stmt->close();
}

// Handle form submission for updating grades
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['grades'])) {
    foreach ($_POST['grades'] as $student_id => $student_grades) {
        foreach ($student_grades as $category_id => $grade) {
            $grade = is_numeric($grade) ? floatval($grade) : 0;
            // Round to nearest integer: floor below .5, ceil at .5 and above
            $grade = ((($grade - floor($grade)) >= 0.5) ? ceil($grade) : floor($grade));
            $max_grade = isset($categories_map[$category_id]) ? intval($categories_map[$category_id]['percentage']) : 100;
            if ($grade < 0 || $grade > $max_grade) {
                continue;
            }

            // Check if the grade exists
            $check_stmt = $conn->prepare("SELECT COUNT(*) FROM grades WHERE student_id = ? AND category_id = ?");
            $check_stmt->bind_param("ii", $student_id, $category_id);
            $check_stmt->execute();
            $check_stmt->bind_result($grade_exists);
            $check_stmt->fetch();
            $check_stmt->close();

            if ($grade_exists > 0) {
                // Update grade
                $update_stmt = $conn->prepare("UPDATE grades SET grade = ? WHERE student_id = ? AND category_id = ?");
                $update_stmt->bind_param("dii", $grade, $student_id, $category_id);
                $update_stmt->execute();
                $update_stmt->close();
            } else {
                // Insert new grade
                $insert_stmt = $conn->prepare("INSERT INTO grades (student_id, category_id, course_id, grade) VALUES (?, ?, ?, ?)");
                $insert_stmt->bind_param("iiid", $student_id, $category_id, $selected_course_id, $grade);
                $insert_stmt->execute();
                $insert_stmt->close();
            }
        }
    }
    // ✅ Redirect to refresh the page and show updated grades
    $redirect_url = "manual_grade.php?course_id=" . $selected_course_id . "&stage=" . $selected_stage . "&success=1";
    header("Location: " . $redirect_url);
    exit();
}

// Build category lookup and identify Midterm/Daily/Final category IDs
$categories_map = [];
$midterm_id = null;
$daily_id = null;
$final_id = null;
foreach ($categories as $c) {
    $categories_map[$c['category_id']] = $c;
    $name = strtolower(trim($c['category_name']));
    if (strpos($name, 'midterm') !== false || strpos($name, 'mid term') !== false || strpos($name, 'mid') === 0) {
        $midterm_id = $c['category_id'];
    }
    if (strpos($name, 'daily') !== false || strpos($name, 'daily activities') !== false || strpos($name, 'daily activity') !== false || strpos($name, 'activity') !== false) {
        $daily_id = $c['category_id'];
    }
    if (strpos($name, 'final') !== false) {
        $final_id = $c['category_id'];
    }
}

// Fallbacks: if not found by name, try matching by expected percentages (common case: 20% midterm, 30% daily)
if (!$midterm_id || !$daily_id) {
    foreach ($categories as $c) {
        $pct = intval($c['percentage']);
        if (!$midterm_id && $pct === 20) {
            $midterm_id = $c['category_id'];
        }
        if (!$daily_id && $pct === 30) {
            $daily_id = $c['category_id'];
        }
    }
}

// Final fallback: looser name match
if (!$midterm_id || !$daily_id) {
    foreach ($categories as $c) {
        $name = strtolower(trim($c['category_name']));
        if (!$midterm_id && (stripos($name, 'mid') !== false || stripos($name, 'term') !== false)) {
            $midterm_id = $c['category_id'];
        }
        if (!$daily_id && (stripos($name, 'daily') !== false || stripos($name, 'activity') !== false)) {
            $daily_id = $c['category_id'];
        }
    }
}

include 'header.php';
include 'navbar.php';
?>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<style>
    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    .mg-page {
        padding: 2rem 1rem 3rem;
        max-width: 1500px;
        margin: 0 auto;
    }

    /* ── Header ── */
    .mg-header {
        position: relative;
        overflow: hidden;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 1.5rem;
        flex-wrap: wrap;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        padding: 2rem 2.25rem;
        margin-bottom: 2rem;
        color: #fff;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
    }

    .mg-header::before {
        content: '';
        position: absolute;
        inset: 0;
        background:
            radial-gradient(ellipse 60% 80% at 85% 20%, rgba(255, 255, 255, 0.14) 0%, transparent 60%);
        pointer-events: none;
    }

    .mg-header > * {
        position: relative;
    }

    .mg-header h1 {
        font-size: 2rem;
        font-weight: 700;
        color: #fff;
        margin: 0 0 0.35rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .mg-header .subtitle {
        margin: 0;
        font-size: 0.95rem;
        color: rgba(255, 255, 255, 0.85);
        font-weight: 300;
    }

    .mg-header-meta {
        display: flex;
        gap: 0.75rem;
        flex-wrap: wrap;
    }

    .mg-meta-chip {
        background: rgba(255, 255, 255, 0.12);
        border: 1px solid rgba(255, 255, 255, 0.18);
        border-radius: 10px;
        padding: 0.6rem 1rem;
        backdrop-filter: blur(4px);
        text-align: center;
        min-width: 110px;
    }

    .mg-meta-chip .num {
        display: block;
        font-size: 1.25rem;
        font-weight: 700;
        line-height: 1.2;
    }

    .mg-meta-chip .lbl {
        display: block;
        font-size: 0.7rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: rgba(255, 255, 255, 0.7);
    }

    /* ── Alerts ── */
    .mg-alert {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        border: none;
        border-radius: 12px;
        padding: 1rem 1.25rem;
        font-weight: 600;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
        margin-bottom: 1.5rem;
        animation: mgFadeIn 0.35s ease;
    }

    .mg-alert i {
        font-size: 1.1rem;
    }

    .mg-alert-success {
        background: linear-gradient(135deg, #d1fae5 0%, #a7f3d0 100%);
        color: #065f46;
        border-left: 4px solid #10b981;
    }

    .mg-alert-danger {
        background: #fef2f2;
        color: #b91c1c;
        border-left: 4px solid #dc2626;
    }

    @keyframes mgFadeIn {
        from { opacity: 0; transform: translateY(-8px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    /* ── Cards ── */
    .mg-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .mg-card .card-title-row {
        display: flex;
        align-items: center;
        gap: 0.6rem;
        font-weight: 700;
        color: #2c3e50;
        font-size: 1.05rem;
        margin-bottom: 1.25rem;
    }

    .mg-card .card-title-row i {
        color: #667eea;
    }

    /* ── Filter ── */
    .mg-filter .form-label {
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.5rem;
        font-size: 0.95rem;
    }

    .mg-filter .form-select {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.75rem 1rem;
        font-size: 0.95rem;
        transition: border-color 0.3s ease, box-shadow 0.3s ease;
    }

    .mg-filter .form-select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .mg-filter .form-select:disabled {
        background-color: #f5f6fa;
        color: #8a94a6;
    }

    /* ── Table card ── */
    .mg-table-card .card-title-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 1rem;
        flex-wrap: wrap;
        margin-bottom: 1.25rem;
    }

    .mg-table-card .card-title-row h3 {
        display: flex;
        align-items: center;
        gap: 0.6rem;
        font-size: 1.2rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
    }

    .mg-table-card .card-title-row h3 i {
        color: #667eea;
    }

    .mg-count-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        background: #eef0ff;
        color: #5a67d8;
        border-radius: 999px;
        padding: 0.4rem 0.9rem;
        font-size: 0.82rem;
        font-weight: 600;
    }

    .mg-hint {
        display: flex;
        align-items: flex-start;
        gap: 0.6rem;
        background: #f8f9fe;
        border: 1px dashed #c7cdf5;
        border-radius: 10px;
        padding: 0.8rem 1rem;
        color: #5a67d8;
        font-size: 0.85rem;
        line-height: 1.5;
        margin-bottom: 1.25rem;
    }

    .mg-hint i {
        margin-top: 0.15rem;
    }

    .mg-table-wrap {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        border-radius: 10px;
    }

    .mg-table-wrap::-webkit-scrollbar {
        height: 8px;
    }

    .mg-table-wrap::-webkit-scrollbar-track {
        background: #f1f1f1;
        border-radius: 4px;
    }

    .mg-table-wrap::-webkit-scrollbar-thumb {
        background: #888;
        border-radius: 4px;
    }

    .mg-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        margin: 0;
        min-width: 640px;
    }

    .mg-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: #fff;
    }

    .mg-table thead th {
        padding: 0.9rem 0.75rem;
        font-weight: 600;
        text-align: center;
        border: none;
        font-size: 0.88rem;
        white-space: nowrap;
        vertical-align: middle;
    }

    .mg-table thead th:first-child {
        border-top-left-radius: 10px;
        width: 52px;
    }

    .mg-table thead th:nth-child(2) {
        text-align: left;
    }

    .mg-table thead th:last-child {
        border-top-right-radius: 10px;
    }

    .mg-table tbody td {
        padding: 0.65rem 0.75rem;
        text-align: center;
        vertical-align: middle;
        border-bottom: 1px solid #e9ecf5;
        font-size: 0.9rem;
        color: #2c3e50;
    }

    .mg-table tbody td.mg-name {
        text-align: left;
        font-weight: 600;
        white-space: nowrap;
    }

    .mg-table tbody td.mg-name i {
        color: #667eea;
        margin-right: 0.55rem;
    }

    .mg-table tbody td.mg-rank {
        color: #8a94a6;
        font-weight: 600;
        width: 52px;
    }

    .mg-table tbody tr:nth-child(even) {
        background-color: #f8f9fe;
    }

    .mg-table tbody tr:hover {
        background-color: #eef0ff;
    }

    /* ── Grade inputs ── */
    .mg-grade-input {
        width: 92px;
        margin: 0 auto;
        display: block;
        padding: 0.5rem 0.4rem;
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        text-align: center;
        font-size: 0.9rem;
        font-weight: 600;
        color: #2c3e50;
        background: #fff;
        transition: border-color 0.25s ease, box-shadow 0.25s ease;
        -moz-appearance: textfield;
    }

    .mg-grade-input::-webkit-outer-spin-button,
    .mg-grade-input::-webkit-inner-spin-button {
        -webkit-appearance: none;
        margin: 0;
    }

    .mg-grade-input:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.2);
        outline: none;
    }

    .mg-grade-input.is-invalid {
        border-color: #dc2626;
        box-shadow: 0 0 0 0.2rem rgba(220, 38, 38, 0.15);
        background: #fef2f2;
    }

    .mg-grade-readonly {
        width: 92px;
        margin: 0 auto;
        display: block;
        padding: 0.5rem 0.4rem;
        border: 2px solid #e5e7eb;
        border-radius: 8px;
        text-align: center;
        font-size: 0.9rem;
        font-weight: 700;
        color: #7c3aed;
        background: linear-gradient(135deg, #f5f3ff 0%, #ede9fe 100%);
        cursor: not-allowed;
    }

    /* ── Save bar ── */
    .mg-save-bar {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 1rem;
        flex-wrap: wrap;
        margin-top: 1.5rem;
    }

    .mg-save-note {
        color: #8a94a6;
        font-size: 0.85rem;
        margin-right: auto;
        display: flex;
        align-items: center;
        gap: 0.45rem;
    }

    .mg-btn-save {
        display: inline-flex;
        align-items: center;
        gap: 0.6rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        border-radius: 10px;
        padding: 0.8rem 2rem;
        font-size: 0.95rem;
        font-weight: 700;
        color: #fff;
        cursor: pointer;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
        box-shadow: 0 4px 14px rgba(102, 126, 234, 0.35);
    }

    .mg-btn-save:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 20px rgba(102, 126, 234, 0.45);
        color: #fff;
    }

    .mg-btn-save:active {
        transform: translateY(0);
    }

    /* ── Empty states ── */
    .mg-empty {
        background: #ffffff;
        border-radius: 16px;
        padding: 3rem 2rem;
        text-align: center;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .mg-empty .mg-empty-icon {
        width: 72px;
        height: 72px;
        margin: 0 auto 1.25rem;
        border-radius: 20px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.8rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: #fff;
        box-shadow: 0 8px 20px rgba(102, 126, 234, 0.3);
    }

    .mg-empty h4 {
        font-weight: 700;
        color: #2c3e50;
        margin-bottom: 0.5rem;
    }

    .mg-empty p {
        color: #7f8899;
        margin: 0 auto;
        max-width: 420px;
        font-size: 0.95rem;
    }

    /* ── Responsive ── */
    @media (max-width: 992px) {
        .mg-page {
            padding: 1.5rem 0.75rem 2.5rem;
        }

        .mg-header,
        .mg-card {
            padding: 1.5rem;
        }
    }

    @media (max-width: 768px) {
        .mg-header h1 {
            font-size: 1.6rem;
        }

        .mg-header-meta {
            width: 100%;
        }

        .mg-meta-chip {
            flex: 1;
        }

        .mg-table thead th,
        .mg-table tbody td {
            padding: 0.6rem 0.4rem;
            font-size: 0.82rem;
        }

        .mg-table tbody td.mg-name {
            position: sticky;
            left: 0;
            background: inherit;
            z-index: 1;
            min-width: 160px;
            box-shadow: 1px 0 0 #e9ecf5;
        }

        .mg-table thead th:nth-child(2) {
            position: sticky;
            left: 0;
            z-index: 2;
            background: #6f58c5;
            min-width: 160px;
        }

        .mg-table tbody tr:nth-child(even) td.mg-name {
            background-color: #f8f9fe;
        }

        .mg-table tbody tr:hover td.mg-name {
            background-color: #eef0ff;
        }

        .mg-grade-input,
        .mg-grade-readonly {
            width: 74px;
            padding: 0.4rem 0.3rem;
            font-size: 0.85rem;
        }
    }

    @media (max-width: 576px) {
        .mg-card {
            padding: 1.1rem;
            border-radius: 12px;
        }

        .mg-empty {
            padding: 2rem 1.25rem;
            border-radius: 12px;
        }

        .mg-save-bar {
            flex-direction: column;
            align-items: stretch;
        }

        .mg-save-note {
            margin-right: 0;
            justify-content: center;
        }

        .mg-btn-save {
            width: 100%;
            justify-content: center;
        }
    }
</style>

<div class="mg-page">
    <div class="mg-header">
        <div>
            <h1><i class="fas fa-pen-to-square"></i> Manual Grade Entry</h1>
            <p class="subtitle">Enter or update your students' grades for each category</p>
        </div>
        <?php if ($selected_course_id && $selected_stage && !empty($students) && !empty($categories)): ?>
            <div class="mg-header-meta">
                <div class="mg-meta-chip">
                    <span class="num"><?php echo count($students); ?></span>
                    <span class="lbl">Students</span>
                </div>
                <div class="mg-meta-chip">
                    <span class="num"><?php echo count($categories); ?></span>
                    <span class="lbl">Categories</span>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if (isset($_GET['success']) && $_GET['success'] == 1): ?>
        <div class="mg-alert mg-alert-success"><i class="fas fa-circle-check"></i> Grades updated successfully!</div>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <div class="mg-alert mg-alert-danger"><i class="fas fa-circle-exclamation"></i> <?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form method="GET" id="filterForm" class="mg-card mg-filter">
        <div class="card-title-row"><i class="fas fa-filter"></i> Filter</div>
        <div class="row">
            <div class="col-md-6 mb-3 mb-md-0">
                <label for="stage" class="form-label">Select Stage <span class="text-danger">*</span></label>
                <select class="form-select" id="stage" name="stage" required>
                    <option value="" disabled <?php echo ($selected_stage === null) ? 'selected' : ''; ?>>Select Stage</option>
                    <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                    <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                </select>
            </div>
            <div class="col-md-6">
                <label for="course_id" class="form-label">Select Course <span class="text-danger">*</span></label>
                <select class="form-select" id="course_id" name="course_id" required <?php echo (!$selected_stage) ? 'disabled' : ''; ?>>
                    <?php if (!$selected_stage): ?>
                        <option value="" disabled selected>Please select stage first</option>
                    <?php elseif (empty($courses)): ?>
                        <option value="" disabled selected>No available courses for this stage (<?php echo count($courses); ?> found)</option>
                    <?php else: ?>
                        <option value="" disabled <?php echo ($selected_course_id === null) ? 'selected' : ''; ?>>Select Course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?php echo $course['course_id']; ?>"
                                <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($course['course_name'] . ' (' . $course['department_name'] . ')'); ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
        </div>
    </form>

    <?php if ($selected_course_id && $selected_stage && !empty($students) && !empty($categories)): ?>
        <?php
        $selected_course_name = '';
        foreach ($courses as $course) {
            if ($course['course_id'] == $selected_course_id) {
                $selected_course_name = $course['course_name'];
                break;
            }
        }
        ?>
        <form method="POST">
            <input type="hidden" name="course_id" value="<?php echo $selected_course_id; ?>">
            <input type="hidden" name="stage" value="<?php echo $selected_stage; ?>">
            <div class="mg-card mg-table-card">
                <div class="card-title-row">
                    <h3>
                        <i class="fas fa-table"></i>
                        Stage <?php echo (int) $selected_stage; ?> Grades<?php echo $selected_course_name !== '' ? ' &mdash; ' . htmlspecialchars($selected_course_name) : ''; ?>
                    </h3>
                    <span class="mg-count-badge"><i class="fas fa-user-graduate"></i> <?php echo count($students); ?> students &middot; <?php echo count($categories); ?> categories</span>
                </div>
                <div class="mg-hint">
                    <i class="fas fa-lightbulb"></i>
                    <span>Enter a grade for each category (0 up to its maximum). <strong>Pre-Final</strong> is calculated automatically as Midterm + Daily Activities.</span>
                </div>
                <div class="mg-table-wrap">
                    <table class="mg-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Student Name</th>
                                <?php foreach ($categories as $category): ?>
                                    <?php if (stripos($category['category_name'], 'final') !== false): ?>
                                        <th>Pre-Final (<?php echo intval($category['percentage']); ?>%)</th>
                                    <?php else: ?>
                                        <th><?php echo htmlspecialchars($category['category_name']); ?> (<?php echo htmlspecialchars($category['percentage']); ?>%)</th>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $row_number = 1; ?>
                            <?php foreach ($students as $student): ?>
                                <tr>
                                    <td class="mg-rank"><?php echo $row_number++; ?></td>
                                    <td class="mg-name"><i class="fas fa-user"></i><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <?php foreach ($categories as $category): ?>
                                        <td>
                                            <?php
                                                $cat_id = $category['category_id'];
                                                $student_id = $student['student_id'];
                                                $cat_name_l = strtolower(trim($category['category_name']));

                                                // If this is the Final category, compute Pre-Final from Midterm & Daily Activities and disable input
                                                if (stripos($cat_name_l, 'final') !== false) {
                                                    $mid_val = ($midterm_id && isset($grades[$student_id][$midterm_id])) ? floatval($grades[$student_id][$midterm_id]) : 0;
                                                    $daily_val = ($daily_id && isset($grades[$student_id][$daily_id])) ? floatval($grades[$student_id][$daily_id]) : 0;
                                                    // Pre-Final is the simple sum of Midterm + Daily Activities
                                                    $computed = $mid_val + $daily_val;
                                                    echo '<input type="number" class="mg-grade-readonly" disabled value="' . htmlspecialchars(round($computed,2)) . '" title="Calculated automatically (Midterm + Daily Activities)">';
                                                } else {
                                                    $val = isset($grades[$student_id][$cat_id]) ? $grades[$student_id][$cat_id] : '';
                                                    $max = intval($category['percentage']);
                                                    echo '<input type="number" class="mg-grade-input" name="grades['.$student_id.']['.$cat_id.']" value="'.htmlspecialchars($val).'" min="0" max="'.$max.'" step="0.1">';
                                                }
                                            ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="mg-save-bar">
                    <span class="mg-save-note"><i class="fas fa-circle-info"></i> Grades are rounded to the nearest whole number when saved.</span>
                    <button type="submit" class="mg-btn-save"><i class="fas fa-floppy-disk"></i> Save Grades</button>
                </div>
            </div>
        </form>
    <?php elseif ($selected_course_id && $selected_stage && empty($students)): ?>
        <div class="mg-empty">
            <div class="mg-empty-icon"><i class="fas fa-users-slash"></i></div>
            <h4>No Students Found</h4>
            <p>No active students found for Stage <?php echo (int) $selected_stage; ?> in the selected course's department.</p>
        </div>
    <?php elseif ($selected_course_id && $selected_stage && empty($categories)): ?>
        <div class="mg-empty">
            <div class="mg-empty-icon"><i class="fas fa-list-check"></i></div>
            <h4>No Grade Categories</h4>
            <p>No grade categories found for the selected course. Please configure categories first.</p>
        </div>
    <?php elseif (!$selected_stage): ?>
        <div class="mg-empty">
            <div class="mg-empty-icon"><i class="fas fa-layer-group"></i></div>
            <h4>Select a Stage</h4>
            <p>Choose a stage above to load the courses assigned to you.</p>
        </div>
    <?php elseif ($selected_stage && !$selected_course_id): ?>
        <div class="mg-empty">
            <div class="mg-empty-icon"><i class="fas fa-book-open"></i></div>
            <h4>Select a Course</h4>
            <p>Choose one of your courses for this stage to view students and enter grades.</p>
        </div>
    <?php endif; ?>
</div>

<?php include 'footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const stageSelect = document.getElementById('stage');
    const courseSelect = document.getElementById('course_id');
    const filterForm = document.getElementById('filterForm');
    
    // Enable course dropdown if stage is already selected on page load
    if (stageSelect.value && !courseSelect.disabled) {
        // Course dropdown should already be enabled by PHP, but ensure it's enabled
        courseSelect.disabled = false;
    }
    
    // Handle stage change
    stageSelect.addEventListener('change', function() {
        if (stageSelect.value) {
            // Remove course_id from URL when stage changes
            const url = new URL(window.location.href);
            url.searchParams.delete('course_id');
            url.searchParams.set('stage', stageSelect.value);
            url.searchParams.delete('success'); // Remove success message when changing filters
            
            // Redirect to new URL with only stage parameter
            window.location.href = url.toString();
        } else {
            // If stage is cleared, disable course dropdown
            courseSelect.value = '';
            courseSelect.disabled = true;
            courseSelect.innerHTML = '<option value="" disabled selected>Please select stage first</option>';
        }
    });
    
    // Handle course change
    courseSelect.addEventListener('change', function() {
        if (courseSelect.value && !courseSelect.disabled) {
            // Submit form to load students for selected course
            filterForm.submit();
        }
    });

    // Auto-select the current value when a grade cell is clicked/focused
    document.addEventListener('focusin', function(e) {
        if (e.target.classList && e.target.classList.contains('mg-grade-input')) {
            e.target.select();
        }
    });
    document.addEventListener('click', function(e) {
        if (e.target.classList && e.target.classList.contains('mg-grade-input')) {
            e.target.select();
        }
    });

    // Validate grade inputs before form submission
    const gradeForm = document.querySelector('form[method="POST"]');
    if (gradeForm) {
        gradeForm.addEventListener('submit', function(e) {
            const inputs = gradeForm.querySelectorAll('input[type="number"]:not([disabled])');
            let valid = true;
            inputs.forEach(function(input) {
                const val = parseFloat(input.value);
                const max = parseFloat(input.getAttribute('max'));
                if (input.value !== '' && (isNaN(val) || val < 0 || val > max)) {
                    valid = false;
                    input.classList.add('is-invalid');
                } else {
                    input.classList.remove('is-invalid');
                }
            });
            if (!valid) {
                e.preventDefault();
                alert('Grades must be between 0 and the category maximum.');
            }
        });
    }
});
</script>
