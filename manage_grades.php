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

    // Remove 'Final' and related retry/final-exam categories (case-insensitive)
    $categories = array_values(array_filter($categories, function($c) {
        $name = strtolower(trim($c['category_name'] ?? ''));
        if ($name === '') return false;
        // exclude categories that look like final exams or second attempts
        if (strpos($name, 'final') !== false) return false;
        if (preg_match('/\b2nd\b/i', $name)) return false;
        if (strpos($name, 'second') !== false) return false;
        if (strpos($name, 'resit') !== false) return false;
        if (preg_match('/re[-\s]?exam/', $name)) return false;
        if (strpos($name, 'makeup') !== false) return false;
        return true;
    }));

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

// Handle CSV download
if (isset($_GET['download_csv']) && $selected_course_id && $selected_stage) {
    // Re-fetch students and categories for CSV
    $csv_students = [];
    $csv_categories = [];
    $csv_grades = [];
    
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
        $csv_students[] = $row;
    }
    $student_stmt->close();
    
    $category_stmt = $conn->prepare("
        SELECT category_id, category_name, percentage
        FROM grade_categories 
        WHERE course_id = ?
    ");
    $category_stmt->bind_param("i", $selected_course_id);
    $category_stmt->execute();
    $category_result = $category_stmt->get_result();
    while ($row = $category_result->fetch_assoc()) {
        $csv_categories[] = $row;
    }
    $category_stmt->close();
    // Remove 'Final' and related retry/final-exam categories from CSV export
    $csv_categories = array_values(array_filter($csv_categories, function($c) {
        $name = strtolower(trim($c['category_name'] ?? ''));
        if ($name === '') return false;
        if (strpos($name, 'final') !== false) return false;
        if (preg_match('/\b2nd\b/i', $name)) return false;
        if (strpos($name, 'second') !== false) return false;
        if (strpos($name, 'resit') !== false) return false;
        if (preg_match('/re[-\s]?exam/', $name)) return false;
        if (strpos($name, 'makeup') !== false) return false;
        return true;
    }));
    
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
        $csv_grades[$row['student_id']][$row['category_id']] = $row['grade'];
    }
    $grade_stmt->close();
    
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="grades.csv"');

    $output = fopen('php://output', 'w');

    // Write the header row
    $header = ['Student ID', 'Course ID', 'Student Name'];
    foreach ($csv_categories as $category) {
        $header[] = $category['category_name'];
    }
    fputcsv($output, $header);

    // Write the data rows
    foreach ($csv_students as $student) {
        $row = [
            $student['student_id'], // Student ID
            $selected_course_id,     // Course ID
            $student['full_name']   // Student Name
        ];
        foreach ($csv_categories as $category) {
            $grade_value = isset($csv_grades[$student['student_id']][$category['category_id']]) 
                ? $csv_grades[$student['student_id']][$category['category_id']] 
                : 0;
            $row[] = $grade_value;
        }
        fputcsv($output, $row);
    }

    fclose($output);
    exit();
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

    .mg-header {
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

    .mg-alert {
        border: none;
        border-radius: 12px;
        padding: 1rem 1.25rem;
        font-weight: 500;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
        margin-bottom: 1.5rem;
    }

    .mg-alert-danger {
        background: #fef2f2;
        color: #b91c1c;
        border-left: 4px solid #dc2626;
    }

    .mg-filter-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .mg-filter-card .card-title-row {
        display: flex;
        align-items: center;
        gap: 0.6rem;
        font-weight: 700;
        color: #2c3e50;
        font-size: 1.05rem;
        margin-bottom: 1.25rem;
    }

    .mg-filter-card .card-title-row i {
        color: #667eea;
    }

    .mg-filter-card .form-label {
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.5rem;
        font-size: 0.95rem;
    }

    .mg-filter-card .form-select {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.75rem 1rem;
        font-size: 0.95rem;
        transition: border-color 0.3s ease, box-shadow 0.3s ease;
    }

    .mg-filter-card .form-select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .mg-filter-card .form-select:disabled {
        background-color: #f5f6fa;
        color: #8a94a6;
    }

    .mg-table-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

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
        min-width: 600px;
    }

    .mg-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: #fff;
    }

    .mg-table thead th {
        padding: 0.9rem 1rem;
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
        padding: 0.85rem 1rem;
        text-align: center;
        vertical-align: middle;
        border-bottom: 1px solid #e9ecf5;
        font-size: 0.9rem;
        color: #2c3e50;
    }

    .mg-table tbody td.mg-name {
        text-align: left;
        font-weight: 600;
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

    .mg-table tbody td.mg-grade {
        font-weight: 700;
        color: #5a67d8;
    }

    .mg-table tbody td.mg-grade.zero {
        color: #b0b7c3;
        font-weight: 500;
    }

    .mg-table tbody tr:nth-child(even) {
        background-color: #f8f9fe;
    }

    .mg-table tbody tr:hover {
        background-color: #eef0ff;
    }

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

    @media (max-width: 992px) {
        .mg-page {
            padding: 1.5rem 0.75rem 2.5rem;
        }

        .mg-header,
        .mg-filter-card,
        .mg-table-card {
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
            padding: 0.7rem 0.5rem;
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
    }

    @media (max-width: 576px) {
        .mg-filter-card,
        .mg-table-card {
            padding: 1.1rem;
            border-radius: 12px;
        }

        .mg-empty {
            padding: 2rem 1.25rem;
            border-radius: 12px;
        }
    }
</style>

<div class="mg-page">
    <div class="mg-header">
        <div>
            <h1><i class="fas fa-layer-group"></i> Manage Grades</h1>
            <p class="subtitle">Select a stage and one of your courses to view students' grades</p>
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

    <?php if (!empty($error)): ?>
        <div class="alert mg-alert mg-alert-danger"><i class="fas fa-circle-exclamation me-2"></i><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <form method="GET" id="filterForm" class="mg-filter-card">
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
        <div class="mg-table-card">
            <div class="card-title-row">
                <h3>
                    <i class="fas fa-table"></i>
                    Stage <?php echo (int) $selected_stage; ?> Grades<?php echo $selected_course_name !== '' ? ' &mdash; ' . htmlspecialchars($selected_course_name) : ''; ?>
                </h3>
                <span class="mg-count-badge"><i class="fas fa-user-graduate"></i> <?php echo count($students); ?> students &middot; <?php echo count($categories); ?> categories</span>
            </div>
            <div class="mg-table-wrap">
                <table class="mg-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student Name</th>
                            <?php foreach ($categories as $category): ?>
                                <th><?php echo htmlspecialchars($category['category_name']); ?> (<?php echo htmlspecialchars($category['percentage']); ?>%)</th>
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
                                    <?php
                                    $grade_value = isset($grades[$student['student_id']][$category['category_id']])
                                        ? $grades[$student['student_id']][$category['category_id']]
                                        : 0;
                                    ?>
                                    <td class="mg-grade<?php echo ($grade_value === 0 || $grade_value === '0' || $grade_value === '' || $grade_value === null) ? ' zero' : ''; ?>"><?php echo htmlspecialchars($grade_value); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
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
            <p>Choose one of your courses for this stage to view students and their grades.</p>
        </div>
    <?php endif; ?>
</div>

<?php include 'footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const stageSelect = document.getElementById('stage');
    const courseSelect = document.getElementById('course_id');
    const filterForm = document.getElementById('filterForm');
    
    // Get URL parameters
    const urlParams = new URLSearchParams(window.location.search);
    const urlStage = urlParams.get('stage');
    const urlCourseId = urlParams.get('course_id');
    
    // Enable course dropdown if stage is already selected on page load
    if (stageSelect.value || urlStage) {
        // Course dropdown should already be enabled by PHP, but ensure it's enabled
        courseSelect.disabled = false;
        
        // If course is in URL but not selected in dropdown, ensure it's selected
        if (urlCourseId && courseSelect.value !== urlCourseId) {
            // The PHP should have already set this, but just in case
            courseSelect.value = urlCourseId;
        }
    }
    
    // Handle stage change
    stageSelect.addEventListener('change', function() {
        if (stageSelect.value) {
            // Remove course_id from URL when stage changes (user manually changed stage)
            const url = new URL(window.location.href);
            url.searchParams.delete('course_id');
            url.searchParams.set('stage', stageSelect.value);
            url.searchParams.delete('success'); // Remove success message when changing filters
            url.searchParams.delete('download_csv'); // Remove download_csv parameter
            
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
});
</script>
