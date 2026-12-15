<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the appropriate role (Supervisor or Grades Admin)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch departments
$departments = [];
$dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
$dept_stmt->execute();
$dept_result = $dept_stmt->get_result();
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
}
$dept_stmt->close();

// Initialize filters
$selected_department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
$selected_year = isset($_GET['year']) ? $_GET['year'] : '2025-2026';
$selected_stage = isset($_GET['stage']) ? intval($_GET['stage']) : 0;
$selected_semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
$selected_name = isset($_GET['name']) ? trim($_GET['name']) : '';
$filter_feedback_complete = isset($_GET['feedback_complete']) ? 1 : 0;
$filter_feedback_incomplete = isset($_GET['feedback_incomplete']) ? 1 : 0;
$show_graduated = isset($_GET['graduated']) && $_GET['graduated'] == '1';
$student_status_filter = $show_graduated ? 'graduated' : 'active';
$students = [];

// Extract starting year from academic year string
$year_start = intval(explode('-', $selected_year)[0]);

// Convert year to academic year format (e.g., 2025 -> "2025-2026")
// $academic_year is now the selected_year itself
$academic_year = $selected_year;

// Debug: Log filter values (remove in production)
// error_log("Filters - Department: $selected_department_id, Year: $selected_year, Stage: $selected_stage, Semester: $selected_semester");

// Fetch students based on selected department, year, and stage
// Strategy:
// For PAST years: Show students based on their GRADES for courses in that year/semester/department
//   (This is the source of truth - shows students who were in that stage at that time)
// For CURRENT/FUTURE years: Show students from students table + students with grades
//   (Allows viewing registered students even if they don't have grades yet)
if ($selected_department_id > 0 && $selected_stage > 0 && $year_start > 0 && $selected_semester > 0) {
    $students_list = [];
    $current_year = date('Y');
    $is_past_year = ($year_start + 1 < $current_year);

    // PRIMARY STRATEGY: Get students who have grades for courses in the selected year/semester/department
    // This works for ALL years (past, present, future) and shows the actual stage the student was in
    // The semester determines the stage: semesters 1-2 = Stage 1, semesters 3-4 = Stage 2
    try {
        $stmt = $conn->prepare("
                                                    SELECT DISTINCT g.student_id 
                                                    FROM grades g 
                                                    JOIN grade_categories gc ON g.category_id = gc.category_id
                                                    JOIN courses c ON gc.course_id = c.course_id
                                                    WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
                                                ");
        if ($stmt) {
            $stmt->bind_param("isi", $selected_department_id, $selected_year, $selected_semester);
            $stmt->execute();
            $result = $stmt->get_result();
            $student_ids_with_grades = [];
            while ($row = $result->fetch_assoc()) {
                $student_ids_with_grades[] = $row['student_id'];
            }
            $stmt->close();

            // Get student information for those who have grades
            if (!empty($student_ids_with_grades)) {
                $placeholders = implode(',', array_fill(0, count($student_ids_with_grades), '?'));
                $name_condition = $selected_name ? " AND s.full_name LIKE ?" : "";
                $stmt = $conn->prepare("
                                                            SELECT DISTINCT s.student_id, s.full_name, s.show_certificate 
                                                            FROM students s 
                                                            WHERE s.student_id IN ($placeholders) {$name_condition} AND s.status = ?
                                                            ORDER BY s.full_name ASC
                                                        ");
                if ($stmt) {
                    $params = $student_ids_with_grades;
                    $types = str_repeat('i', count($student_ids_with_grades));
                    if ($selected_name) {
                        $params[] = "%{$selected_name}%";
                        $types .= 's';
                    }
                    $params[] = $student_status_filter;
                    $types .= 's';
                    $stmt->bind_param($types, ...$params);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    while ($row = $result->fetch_assoc()) {
                        $students_list[$row['student_id']] = $row;
                    }
                    $stmt->close();
                }
            }
        }
    } catch (Exception $e) {
        error_log("Error fetching students with grades: " . $e->getMessage());
    }

    // SECONDARY STRATEGY: For current/future years ONLY, also include students from students table
    // This allows viewing students who are registered but don't have grades yet
    // For past years, we ONLY use grades (historical data is the source of truth)
    if (!$is_past_year) {
        try {
            // Determine expected stage based on semester: sem 1-2 = Stage 1, sem 3-4 = Stage 2
            $expected_stage = ceil($selected_semester / 2);

            // Only add students if the selected stage matches the expected stage for this semester
            if ($selected_stage == $expected_stage) {
                $name_condition = $selected_name ? " AND full_name LIKE ?" : "";
                $stmt = $conn->prepare("
                                                            SELECT student_id, full_name, show_certificate 
                                                            FROM students 
                                                            WHERE department_id = ? AND stage = ?{$name_condition} AND status = ?
                                                            ORDER BY full_name ASC
                                                        ");
                if ($stmt) {
                    $params = [$selected_department_id, $selected_stage];
                    $types = 'ii';
                    if ($selected_name) {
                        $params[] = "%{$selected_name}%";
                        $types .= 's';
                    }
                    $params[] = $student_status_filter;
                    $types .= 's';
                    $stmt->bind_param($types, ...$params);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    while ($row = $result->fetch_assoc()) {
                        // Add if not already in the list (merge with existing students from grades)
                        if (!isset($students_list[$row['student_id']])) {
                            $students_list[$row['student_id']] = $row;
                        }
                    }
                    $stmt->close();
                }
            }
        } catch (Exception $e) {
            error_log("Error fetching students from students table: " . $e->getMessage());
        }
    }

    foreach ($students_list as &$student) {
        $student['feedback_completed'] = has_completed_feedback(
            $conn,
            $student['student_id'],
            $student['full_name'],
            $selected_department_id,
            $selected_stage,
            $selected_semester
        );
    }
    unset($student);

    $students_list = array_filter($students_list, function ($student) use ($filter_feedback_complete, $filter_feedback_incomplete) {
        return matches_feedback_filter(
            !empty($student['feedback_completed']),
            $filter_feedback_complete,
            $filter_feedback_incomplete
        );
    });

    // Convert associative array to indexed array
    $students = array_values($students_list);
}

// Fetch student grades but only for the selected department
function fetch_student_grades($conn, $student_id, $selected_department_id, $year_start, $selected_semester)
{
    $grades = [];
    $stmt = $conn->prepare("
        SELECT c.course_name, 
               COALESCE(MAX(CASE WHEN gc.category_name = 'Midterm' THEN g.grade END), 'N.E.') AS midterm,
               COALESCE(MAX(CASE WHEN gc.category_name = 'Daily Activities' THEN g.grade END), 'N.E.') AS daily_activities,
               COALESCE(MAX(CASE WHEN gc.category_name = 'Final' THEN g.grade END), 'N.E.') AS final,
               COALESCE(MAX(CASE WHEN gc.category_name = 'Final Exam 2nd Attempt' THEN g.grade END), 'N.E.') AS final_2nd
        FROM courses c
        LEFT JOIN grades g ON c.course_id = g.course_id AND g.student_id = ?
        
        LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
        GROUP BY c.course_name
        ORDER BY c.course_name
    ");
    $stmt->bind_param("iiii", $student_id, $selected_department_id, $year_start, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $row['pre_final'] = is_numeric($row['midterm']) && is_numeric($row['daily_activities'])
            ? round($row['midterm'] + $row['daily_activities'], 1)
            : 'N.E.';
        $grades[] = $row;
    }
    $stmt->close();
    return $grades;
}

function column_exists($conn, $table, $column)
{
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

function bind_dynamic_params($stmt, $types, $params)
{
    if ($types === '' || empty($params)) {
        return;
    }

    $bind = [$types];
    foreach ($params as $index => $value) {
        $bind[] = &$params[$index];
    }

    call_user_func_array([$stmt, 'bind_param'], $bind);
}

function feedback_identity_filter($useStudentId, $studentId, $fullName, $studentColumn = 'student_id', $nameColumn = 'fullname', $useNameColumn = true)
{
    if ($useStudentId && $studentId > 0) {
        if ($useNameColumn && $fullName !== null && $fullName !== '') {
            return [
                'sql' => "((" . $studentColumn . " = ?) OR (" . $studentColumn . " IS NULL AND " . $nameColumn . " = ?))",
                'types' => 'is',
                'params' => [$studentId, $fullName]
            ];
        }

        return [
            'sql' => $studentColumn . " = ?",
            'types' => 'i',
            'params' => [$studentId]
        ];
    }

    if ($useNameColumn && $fullName !== null && $fullName !== '') {
        return [
            'sql' => $nameColumn . " = ?",
            'types' => 's',
            'params' => [$fullName]
        ];
    }

    return [
        'sql' => "1 = 0",
        'types' => '',
        'params' => []
    ];
}

function has_completed_feedback($conn, $studentId, $fullName, $dept, $stage, $semester)
{
    static $feedbackCompletionHasStudentId = null;
    static $feedbackCompletionHasFullname = null;

    if ($feedbackCompletionHasStudentId === null) {
        $feedbackCompletionHasStudentId = column_exists($conn, 'feedback_completion', 'student_id');
        $feedbackCompletionHasFullname = column_exists($conn, 'feedback_completion', 'fullname');
    }

    $identity = feedback_identity_filter(
        $feedbackCompletionHasStudentId,
        (int) $studentId,
        $fullName,
        'student_id',
        'fullname',
        $feedbackCompletionHasFullname
    );

    $sql = "SELECT id
            FROM feedback_completion
            WHERE " . $identity['sql'] . "
              AND department_id = ?
              AND stage = ?
              AND semester = ?
            LIMIT 1";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return false;
    }

    $types = $identity['types'] . 'iii';
    $params = array_merge($identity['params'], [(int) $dept, (int) $stage, (int) $semester]);
    bind_dynamic_params($stmt, $types, $params);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return !empty($row);
}

function matches_feedback_filter($feedbackCompleted, $showCompleteOnly, $showIncompleteOnly)
{
    if ($showCompleteOnly && !$showIncompleteOnly) {
        return $feedbackCompleted;
    }

    if ($showIncompleteOnly && !$showCompleteOnly) {
        return !$feedbackCompleted;
    }

    return true;
}

// Handle AJAX request for fetching students
if (isset($_GET['ajax']) && $_GET['ajax'] === 'fetch_students') {
    header('Content-Type: application/json');

    $department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
    $year = isset($_GET['year']) ? $_GET['year'] : '';
    $stage = isset($_GET['stage']) ? intval($_GET['stage']) : 0;
    $semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
    $name = isset($_GET['name']) ? trim($_GET['name']) : '';
    $feedback_complete = isset($_GET['feedback_complete']) ? 1 : 0;
    $feedback_incomplete = isset($_GET['feedback_incomplete']) ? 1 : 0;
    $show_graduated = isset($_GET['graduated']) && $_GET['graduated'] == '1';
    $student_status_filter = $show_graduated ? 'graduated' : 'active';

    $year_start = intval(explode('-', $year)[0]);
    $academic_year = $year;
    $current_year = date('Y');
    $is_past_year = ($year_start + 1 < $current_year);

    $students = [];

    if ($department_id > 0 && $stage > 0 && $year_start > 0 && $semester > 0) {
        $students_list = [];

        // PRIMARY STRATEGY: Get students who have grades for courses in the selected year/semester/department
        try {
            $stmt = $conn->prepare("
                SELECT DISTINCT g.student_id 
                FROM grades g 
                JOIN grade_categories gc ON g.category_id = gc.category_id
                JOIN courses c ON gc.course_id = c.course_id
                WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
            ");
            if ($stmt) {
                $stmt->bind_param("isi", $department_id, $year, $semester);
                $stmt->execute();
                $result = $stmt->get_result();
                $student_ids_with_grades = [];
                while ($row = $result->fetch_assoc()) {
                    $student_ids_with_grades[] = $row['student_id'];
                }
                $stmt->close();

                // Get student information for those who have grades
                if (!empty($student_ids_with_grades)) {
                    $placeholders = implode(',', array_fill(0, count($student_ids_with_grades), '?'));
                    $name_condition = $name ? " AND s.full_name LIKE ?" : "";
                    $stmt = $conn->prepare("
                        SELECT DISTINCT s.student_id, s.full_name, s.show_certificate 
                        FROM students s 
                        WHERE s.student_id IN ($placeholders) {$name_condition} AND s.status = ?
                        ORDER BY s.full_name ASC
                    ");
                    if ($stmt) {
                        $params = $student_ids_with_grades;
                        $types = str_repeat('i', count($student_ids_with_grades));
                        if ($name) {
                            $params[] = "%{$name}%";
                            $types .= 's';
                        }
                        $params[] = $student_status_filter;
                        $types .= 's';
                        $stmt->bind_param($types, ...$params);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        while ($row = $result->fetch_assoc()) {
                            $students_list[$row['student_id']] = $row;
                        }
                        $stmt->close();
                    }
                }
            }
        } catch (Exception $e) {
            error_log("Error fetching students with grades: " . $e->getMessage());
        }

        // SECONDARY STRATEGY: For current/future years ONLY, also include students from students table
        if (!$is_past_year) {
            try {
                // Determine expected stage based on semester: sem 1-2 = Stage 1, sem 3-4 = Stage 2
                $expected_stage = ceil($semester / 2);

                // Only add students if the selected stage matches the expected stage for this semester
                if ($stage == $expected_stage) {
                    $name_condition = $name ? " AND full_name LIKE ?" : "";
                    $stmt = $conn->prepare("
                        SELECT student_id, full_name, show_certificate 
                        FROM students 
                        WHERE department_id = ? AND stage = ?{$name_condition} AND status = ?
                        ORDER BY full_name ASC
                    ");
                    if ($stmt) {
                        $params = [$department_id, $stage];
                        $types = 'ii';
                        if ($name) {
                            $params[] = "%{$name}%";
                            $types .= 's';
                        }
                        $params[] = $student_status_filter;
                        $types .= 's';
                        $stmt->bind_param($types, ...$params);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        while ($row = $result->fetch_assoc()) {
                            // Add if not already in the list (merge with existing students from grades)
                            if (!isset($students_list[$row['student_id']])) {
                                $students_list[$row['student_id']] = $row;
                            }
                        }
                        $stmt->close();
                    }
                }
            } catch (Exception $e) {
                error_log("Error fetching students from students table: " . $e->getMessage());
            }
        }

        foreach ($students_list as &$student) {
            $student['feedback_completed'] = has_completed_feedback(
                $conn,
                $student['student_id'],
                $student['full_name'],
                $department_id,
                $stage,
                $semester
            );
        }
        unset($student);

        $students_list = array_filter($students_list, function ($student) use ($feedback_complete, $feedback_incomplete) {
            return matches_feedback_filter(
                !empty($student['feedback_completed']),
                $feedback_complete,
                $feedback_incomplete
            );
        });

        // Convert associative array to indexed array
        $students = array_values($students_list);

        // Fetch grades for each student
        foreach ($students as &$student) {
            $student['grades'] = fetch_student_grades($conn, $student['student_id'], $department_id, $year_start, $semester);
        }
        unset($student);
    }

    echo json_encode($students);
    $conn->close();
    exit();
}

include 'header.php';
include 'navbar.php';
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
        max-width: 1600px;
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

    .page-header h1 {
        font-size: 2.25rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .page-header .subtitle {
        font-size: 1rem;
        color: rgba(255, 255, 255, 0.9);
        font-weight: 300;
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

    .filter-card .form-label .text-danger {
        color: #dc3545;
        margin-left: 2px;
    }

    .form-check {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        margin: 0;
    }

    .form-check-input {
        width: 1.1rem;
        height: 1.1rem;
        margin: 0;
        cursor: pointer;
    }

    .form-check-label {
        margin: 0;
        color: #2c3e50;
        font-weight: 500;
        cursor: pointer;
    }

    .filter-card .form-select:invalid,
    .filter-card .form-control:invalid {
        border-color: #dc3545;
    }

    .filter-card .form-select:disabled,
    .filter-card .form-control:disabled {
        background-color: #f5f5f5;
        cursor: not-allowed;
        opacity: 0.7;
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

    .btn-filter {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        border-radius: 8px;
        padding: 0.75rem 2rem;
        font-weight: 600;
        color: white;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        font-size: 1rem;
    }

    .btn-filter:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        color: white;
    }

    .btn-filter:active {
        transform: translateY(0);
    }

    .bulk-actions {
        background: #ffffff;
        border-radius: 16px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        display: flex;
        gap: 1rem;
        justify-content: center;
        flex-wrap: wrap;
    }

    .btn-bulk {
        padding: 0.75rem 1.5rem;
        border-radius: 8px;
        font-weight: 600;
        font-size: 0.95rem;
        transition: all 0.3s ease;
        border: none;
        cursor: pointer;
    }

    .btn-show-all {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);
    }

    .btn-show-all:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);
        color: white;
    }

    .btn-hide-all {
        background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(235, 51, 73, 0.3);
    }

    .btn-hide-all:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(235, 51, 73, 0.4);
        color: white;
    }

    .student-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        transition: all 0.3s ease;
        position: relative;
        overflow: hidden;
    }

    .student-card.feedback-missing {
        border: 2px solid #f5c2c7;
        background: linear-gradient(180deg, #fff7f7 0%, #ffffff 100%);
        box-shadow: 0 8px 24px rgba(220, 53, 69, 0.12);
    }

    .student-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .student-card.feedback-missing::before {
        background: linear-gradient(90deg, #dc3545 0%, #ff8a65 100%);
    }

    .student-card:hover {
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.12);
        transform: translateY(-2px);
    }

    .student-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 1.5rem;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .student-name {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
    }

    .student-meta {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        flex-wrap: wrap;
    }

    .feedback-warning-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        padding: 0.45rem 0.85rem;
        border-radius: 999px;
        background: #fdecea;
        color: #b42318;
        border: 1px solid #f5c2c7;
        font-size: 0.9rem;
        font-weight: 700;
    }

    .feedback-warning-text {
        margin: 0 0 1rem 0;
        padding: 0.9rem 1rem;
        border-radius: 10px;
        background: #fff1f2;
        color: #9f1239;
        border-left: 4px solid #e11d48;
        font-weight: 600;
    }

    .toggle-certificate-btn {
        padding: 0.75rem 1.5rem;
        border-radius: 8px;
        font-weight: 600;
        font-size: 0.95rem;
        transition: all 0.3s ease;
        border: none;
        cursor: pointer;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
    }

    .toggle-certificate-btn.btn-success {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
    }

    .toggle-certificate-btn.btn-success:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);
        color: white;
    }

    .toggle-certificate-btn.btn-danger {
        background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
        color: white;
    }

    .toggle-certificate-btn.btn-danger:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(235, 51, 73, 0.4);
        color: white;
    }

    .grades-table-container {
        background: #f8f9fa;
        border-radius: 12px;
        padding: 1.5rem;
        overflow-x: auto;
        margin-top: 1.5rem;
    }

    .grades-table {
        width: 100%;
        border-collapse: collapse;
        background: #ffffff;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 2px 10px rgba(0, 0, 0, 0.05);
    }

    .grades-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .grades-table thead th {
        padding: 1rem;
        text-align: left;
        font-weight: 600;
        font-size: 0.95rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
    }

    .grades-table tbody tr {
        border-bottom: 1px solid #e0e0e0;
        transition: background-color 0.2s ease;
    }

    .grades-table tbody tr:hover {
        background-color: #f8f9fa;
    }

    .grades-table tbody tr:last-child {
        border-bottom: none;
    }

    .grades-table tbody td {
        padding: 1rem;
        color: #2c3e50;
        font-size: 0.95rem;
    }

    .grades-table tbody td:first-child {
        font-weight: 600;
        color: #2c3e50;
    }

    .no-students-message {
        text-align: center;
        padding: 3rem 2rem;
        background: #ffffff;
        border-radius: 16px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
    }

    .no-students-message p {
        font-size: 1.1rem;
        color: #6c757d;
        margin: 0;
    }

    .no-students-icon {
        font-size: 4rem;
        margin-bottom: 1rem;
        opacity: 0.5;
    }

    /* Loading Animation */
    .loading-spinner {
        display: none;
        text-align: center;
        padding: 2rem;
    }

    .loading-spinner.active {
        display: block;
    }

    .spinner {
        border: 4px solid #f3f3f3;
        border-top: 4px solid #667eea;
        border-radius: 50%;
        width: 50px;
        height: 50px;
        animation: spin 1s linear infinite;
        margin: 0 auto;
    }

    @keyframes spin {
        0% {
            transform: rotate(0deg);
        }

        100% {
            transform: rotate(360deg);
        }
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .page-header h1 {
            font-size: 2rem;
        }

        .student-header {
            flex-direction: column;
            align-items: flex-start;
        }
    }

    @media (max-width: 992px) {
        .page-container {
            padding: 1.5rem 0.75rem;
        }

        .filter-card {
            padding: 1.5rem;
        }

        .student-card {
            padding: 1.5rem;
        }

        .grades-table-container {
            padding: 1rem;
        }

        .grades-table thead th,
        .grades-table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.85rem;
        }
    }

    @media (max-width: 768px) {
        .page-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .page-header .subtitle {
            font-size: 0.9rem;
        }

        .filter-card {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .bulk-actions {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .student-card {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .student-name {
            font-size: 1.25rem;
        }

        .grades-table-container {
            padding: 0.75rem;
            border-radius: 8px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .grades-table {
            min-width: 600px;
        }

        .grades-table thead th {
            padding: 0.75rem 0.5rem;
            font-size: 0.8rem;
        }

        .grades-table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.8rem;
        }

        .toggle-certificate-btn {
            padding: 0.6rem 1.25rem;
            font-size: 0.85rem;
        }

        .btn-bulk {
            padding: 0.6rem 1.25rem;
            font-size: 0.85rem;
        }
    }

    @media (max-width: 576px) {
        .page-container {
            padding: 1rem 0.5rem;
        }

        .page-header {
            margin-bottom: 1.5rem;
            padding: 1.25rem 0.75rem;
        }

        .page-header h1 {
            font-size: 1.5rem;
        }

        .filter-card {
            padding: 1rem;
        }

        .filter-card .row>div {
            margin-bottom: 1rem;
        }

        .bulk-actions {
            flex-direction: column;
            padding: 1rem;
        }

        .btn-bulk {
            width: 100%;
        }

        .student-card {
            padding: 1rem;
        }

        .student-name {
            font-size: 1.1rem;
        }

        .toggle-certificate-btn {
            width: 100%;
            padding: 0.75rem;
        }

        .grades-table-container {
            padding: 0.5rem;
        }

        .grades-table {
            min-width: 500px;
        }

        .grades-table thead th {
            padding: 0.5rem 0.3rem;
            font-size: 0.7rem;
        }

        .grades-table tbody td {
            padding: 0.5rem 0.3rem;
            font-size: 0.7rem;
        }
    }

    @media (max-width: 400px) {
        .page-header h1 {
            font-size: 1.25rem;
        }

        .student-name {
            font-size: 1rem;
        }

        .grades-table {
            min-width: 450px;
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
        .bulk-actions,
        .toggle-certificate-btn {
            display: none;
        }

        .student-card {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid #ddd;
            margin-bottom: 1rem;
        }

        .grades-table-container {
            box-shadow: none;
            border: 1px solid #ddd;
        }
    }

    /* Smooth transitions for table visibility */
    .grades-table-container {
        max-height: 0;
        overflow: hidden;
        transition: max-height 0.3s ease, padding 0.3s ease, margin 0.3s ease;
        padding: 0;
        margin: 0;
    }

    .grades-table-container.visible {
        max-height: 5000px;
        padding: 1.5rem;
        margin-top: 1.5rem;
    }

    @media (max-width: 768px) {
        .grades-table-container.visible {
            padding: 0.75rem;
        }
    }

    @media (max-width: 576px) {
        .grades-table-container.visible {
            padding: 0.5rem;
        }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>Review Student Grades</h1>
        <p class="subtitle">Manage Student Certificate Visibility</p>
    </div>

    <!-- Filter Form -->
    <div class="filter-card">
        <form method="GET" id="filterForm">
            <div class="row g-3">
                <div class="col-12 col-md-6 col-lg-3">
                    <label for="department_id" class="form-label">Select Department <span
                            class="text-danger">*</span></label>
                    <select class="form-select" id="department_id" name="department_id" required>
                        <option value="" disabled selected>Select a department</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?php echo $department['department_id']; ?>" <?php echo ($selected_department_id == $department['department_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($department['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="year" class="form-label">Academic Year <span class="text-danger">*</span></label>
                    <select class="form-select" name="year" id="year" required>
                        <option value="" disabled <?php echo !$selected_year ? 'selected' : ''; ?>>Select Year</option>
                        <option value="2024-2025" <?php echo ($selected_year == '2024-2025') ? 'selected' : ''; ?>>
                            2024-2025</option>
                        <option value="2025-2026" <?php echo ($selected_year == '2025-2026') ? 'selected' : ''; ?>>
                            2025-2026</option>
                        <option value="2026-2027" <?php echo ($selected_year == '2026-2027') ? 'selected' : ''; ?>>
                            2026-2027</option>
                        <option value="2027-2028" <?php echo ($selected_year == '2027-2028') ? 'selected' : ''; ?>>
                            2027-2028</option>
                        <option value="2028-2029" <?php echo ($selected_year == '2028-2029') ? 'selected' : ''; ?>>
                            2028-2029</option>
                        <option value="2029-2030" <?php echo ($selected_year == '2029-2030') ? 'selected' : ''; ?>>
                            2029-2030</option>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="stage" class="form-label">Stage <span class="text-danger">*</span></label>
                    <select class="form-select" name="stage" id="stage" required>
                        <option value="" disabled <?php echo !$selected_stage ? 'selected' : ''; ?>>Select Stage
                        </option>
                        <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                        <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="semester" class="form-label">Semester <span class="text-danger">*</span></label>
                    <select class="form-select" name="semester" id="semester" required <?php echo (!$selected_stage ? 'disabled' : ''); ?>>
                        <option value="" disabled <?php echo !$selected_semester ? 'selected' : ''; ?>>Select Semester
                        </option>
                        <?php
                        // Show semesters based on stage
                        if ($selected_stage > 0) {
                            $start_sem = ($selected_stage - 1) * 2 + 1;
                            $end_sem = $selected_stage * 2;
                            for ($i = $start_sem; $i <= $end_sem; $i++):
                                ?>
                                <option value="<?php echo $i; ?>" <?php echo ($selected_semester == $i) ? 'selected' : ''; ?>>
                                    <?php echo $i; ?></option>
                                <?php
                            endfor;
                        }
                        ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-3">
                    <label for="name" class="form-label">Student Name</label>
                    <input type="text" class="form-control" id="name" name="name"
                        value="<?php echo htmlspecialchars($selected_name); ?>" placeholder="Search by student name...">
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label d-block">Feedback Status</label>
                    <div class="d-flex flex-wrap gap-3 pt-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="feedback_complete"
                                name="feedback_complete" value="1" <?php echo $filter_feedback_complete ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="feedback_complete">Show Completed Feedback</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="feedback_incomplete"
                                name="feedback_incomplete" value="1" <?php echo $filter_feedback_incomplete ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="feedback_incomplete">Show Incomplete Feedback</label>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-lg-4">
                    <label class="form-label d-block">Student Status</label>
                    <div class="d-flex flex-wrap gap-3 pt-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="graduated"
                                name="graduated" value="1" <?php echo $show_graduated ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="graduated">Show graduated students instead of
                                active</label>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-md-6 col-lg-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-filter w-100" id="generateBtn">
                        🔍 Apply Filters
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Show/Hide All Buttons -->
    <div class="bulk-actions" id="bulkActionsContainer" style="display: none;">
        <button id="showAllCertificates" class="btn btn-bulk btn-show-all">
            👁️ Show All Grades
        </button>
        <button id="hideAllCertificates" class="btn btn-bulk btn-hide-all">
            🙈 Hide All Grades
        </button>
    </div>

    <!-- Loading Spinner -->
    <div class="loading-spinner" id="loadingSpinner">
        <div class="spinner"></div>
    </div>

    <div id="studentsContainer">
        <!-- Display Students and Grades -->
        <?php if (!empty($students) && $selected_department_id > 0 && $year_start > 0 && $selected_stage > 0 && $selected_semester > 0): ?>
            <?php foreach ($students as $student):
                $grades = fetch_student_grades($conn, $student['student_id'], $selected_department_id, $year_start, $selected_semester);
                $feedback_completed = has_completed_feedback(
                    $conn,
                    $student['student_id'],
                    $student['full_name'],
                    $selected_department_id,
                    $selected_stage,
                    $selected_semester
                );
                ?>
                <div class="student-card <?php echo !$feedback_completed ? 'feedback-missing' : ''; ?>"
                    data-student-id="<?php echo $student['student_id']; ?>">
                    <div class="student-header">
                        <div class="student-meta">
                            <h4 class="student-name"><?php echo htmlspecialchars($student['full_name']); ?></h4>
                            <?php if (!$feedback_completed): ?>
                                <span class="feedback-warning-badge">Feedback Not Completed</span>
                            <?php endif; ?>
                        </div>
                        <button
                            class="toggle-certificate-btn <?php echo $student['show_certificate'] ? 'btn-danger' : 'btn-success'; ?>"
                            data-student-id="<?php echo $student['student_id']; ?>"
                            data-action="<?php echo $student['show_certificate'] ? 'hide' : 'show'; ?>">
                            <?php echo $student['show_certificate'] ? '🙈 Hide Grades' : '👁️ Show Grades'; ?>
                        </button>
                    </div>

                    <?php if (!$feedback_completed): ?>
                        <p class="feedback-warning-text">
                            This student has not completed feedback for the selected department, stage, and semester.
                        </p>
                    <?php endif; ?>

                    <!-- Grades Table -->
                    <div class="grades-table-container <?php echo $student['show_certificate'] ? 'visible' : ''; ?>">
                        <table class="grades-table">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>Midterm</th>
                                    <th>Daily Activities</th>
                                    <th>Pre-Final</th>
                                    <th>Final</th>
                                    <th>Final 2nd</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($grades)): ?>
                                    <?php foreach ($grades as $grade):
                                        $sum_prefinal_final = (is_numeric($grade['pre_final']) && is_numeric($grade['final']))
                                            ? round($grade['pre_final'] + $grade['final'], 1)
                                            : 'N.E.';
                                        ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($grade['course_name']); ?></td>
                                            <td><?php echo is_numeric($grade['midterm']) ? number_format($grade['midterm'], 1) : htmlspecialchars($grade['midterm']); ?>
                                            </td>
                                            <td><?php echo is_numeric($grade['daily_activities']) ? number_format($grade['daily_activities'], 1) : htmlspecialchars($grade['daily_activities']); ?>
                                            </td>
                                            <td><?php echo is_numeric($grade['pre_final']) ? number_format($grade['pre_final'], 1) : htmlspecialchars($grade['pre_final']); ?>
                                            </td>
                                            <td><?php
                                            $final_display = is_numeric($grade['final']) ? number_format($grade['final'], 1) : htmlspecialchars($grade['final']);
                                            $sum_display = is_numeric($sum_prefinal_final) ? number_format($sum_prefinal_final, 1) : htmlspecialchars($sum_prefinal_final);
                                            echo $final_display . ' (' . $sum_display . ')';
                                            ?>
                                            </td>
                                            <td><?php echo is_numeric($grade['final_2nd']) ? number_format($grade['final_2nd'], 1) : htmlspecialchars($grade['final_2nd']); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" style="text-align: center; color: #6c757d;">No grades available for this
                                            student.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="no-students-message">
                <div class="no-students-icon">📋</div>
                <p>No students found for the selected filters.</p>
                <?php if ($selected_department_id > 0 && $year_start > 0 && $selected_stage > 0 && $selected_semester > 0): ?>
                    <p style="font-size: 0.9rem; margin-top: 0.5rem; color: #adb5bd;">
                        No students found matching:<br>
                        • Department ID: <?php echo htmlspecialchars($selected_department_id); ?><br>
                        • Year: <?php echo htmlspecialchars($selected_year); ?><br>
                        • Stage: <?php echo htmlspecialchars($selected_stage); ?><br>
                        • Semester: <?php echo htmlspecialchars($selected_semester); ?><br><br>
                        <strong>Debugging Info:</strong><br>
                        <?php
                        $current_year_debug = date('Y');
                        $is_past_year_debug = (($year_start + 1) < $current_year_debug);

                        if ($is_past_year_debug) {
                            echo "<strong>Past Year Detection:</strong> This is a past year ({$year_start}-" . ($year_start + 1) . " ends before {$current_year_debug})<br>";
                            echo "For past years, students are shown based on their <strong>grades for courses</strong> in that year/semester, not their current stage.<br><br>";

                            // Check students with grades for this year/semester/department
                            $debug_stmt = $conn->prepare("
                                SELECT COUNT(DISTINCT g.student_id) as total 
                                FROM grades g 
                                JOIN grade_categories gc ON g.category_id = gc.category_id
                                JOIN courses c ON gc.course_id = c.course_id
                                WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
                            ");
                            if ($debug_stmt) {
                                $debug_stmt->bind_param("iii", $selected_department_id, $year_start, $selected_semester);
                                $debug_stmt->execute();
                                $debug_result = $debug_stmt->get_result();
                                $debug_row = $debug_result->fetch_assoc();
                                $total_with_grades = $debug_row['total'] ?? 0;
                                $debug_stmt->close();

                                echo "Students with grades for year={$year_start}, semester={$selected_semester}, department={$selected_department_id}: <strong>{$total_with_grades}</strong><br>";

                                if ($total_with_grades == 0) {
                                    echo "<span style='color: #dc3545;'>⚠️ No students have grades for courses in this year/semester. This is expected if no courses were taken or grades were not entered.</span>";
                                }
                            }
                        } else {
                            echo "<strong>Current/Future Year:</strong> This is the current or future year ({$year_start}-" . ($year_start + 1) . " includes {$current_year_debug})<br>";
                            echo "For current/future years, students are shown from the students table AND students with grades.<br><br>";

                            // Check students in students table
                            $debug_stmt = $conn->prepare("
                                SELECT COUNT(*) as total 
                                FROM students 
                                WHERE department_id = ? AND year = ? AND stage = ?
                            ");
                            if ($debug_stmt) {
                                $debug_stmt->bind_param("isi", $selected_department_id, $academic_year, $selected_stage);
                                $debug_stmt->execute();
                                $debug_result = $debug_stmt->get_result();
                                $debug_row = $debug_result->fetch_assoc();
                                $total_students = $debug_row['total'] ?? 0;
                                $debug_stmt->close();

                                echo "Students in database with department_id={$selected_department_id}, year={$academic_year}, stage={$selected_stage}: <strong>{$total_students}</strong><br>";

                                // Also check students with grades
                                $debug_stmt2 = $conn->prepare("
                                    SELECT COUNT(DISTINCT g.student_id) as total 
                                    FROM grades g 
                                    JOIN grade_categories gc ON g.category_id = gc.category_id
                                    JOIN courses c ON gc.course_id = c.course_id
                                    WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
                                ");
                                if ($debug_stmt2) {
                                    $debug_stmt2->bind_param("iii", $selected_department_id, $year_start, $selected_semester);
                                    $debug_stmt2->execute();
                                    $debug_result2 = $debug_stmt2->get_result();
                                    $debug_row2 = $debug_result2->fetch_assoc();
                                    $total_with_grades = $debug_row2['total'] ?? 0;
                                    $debug_stmt2->close();

                                    echo "Students with grades for year={$year_start}, semester={$selected_semester}: <strong>{$total_with_grades}</strong><br>";
                                }
                            }
                        }
                        ?>
                        <br><br>
                        Please verify that students exist in the database with these exact criteria (department_id, year,
                        stage), or try different filter values.
                    </p>
                <?php else: ?>
                    <p style="font-size: 0.9rem; margin-top: 0.5rem; color: #adb5bd;">Please select a department, year, stage,
                        and semester to view students.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'footer.php'; ?>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

<script>
    $(document).ready(function () {
        // Initialize bulk actions visibility based on initial students and name search
        const hasActiveNameSearch = $("#name").val().trim().length > 0;
        if ($("#studentsContainer .student-card").length > 0 && !hasActiveNameSearch) {
            $("#bulkActionsContainer").show();
        } else {
            $("#bulkActionsContainer").hide();
        }

        // Toggle individual student certificate visibility
        $(".toggle-certificate-btn").click(function () {
            var studentId = $(this).data("student-id");
            var action = $(this).data("action");
            var button = $(this);
            var studentCard = button.closest('.student-card');
            var gradesContainer = studentCard.find('.grades-table-container');

            // Show loading
            $("#loadingSpinner").addClass("active");

            $.ajax({
                url: "update_certificate_status.php",
                type: "POST",
                data: { student_id: studentId, action: action },
                dataType: "json",
                success: function (response) {
                    $("#loadingSpinner").removeClass("active");

                    if (response.status === "success") {
                        // Toggle button appearance
                        if (action === "show") {
                            button.removeClass("btn-success").addClass("btn-danger")
                                .html('🙈 Hide Grades')
                                .data("action", "hide");
                            gradesContainer.addClass("visible");
                        } else {
                            button.removeClass("btn-danger").addClass("btn-success")
                                .html('👁️ Show Grades')
                                .data("action", "show");
                            gradesContainer.removeClass("visible");
                        }
                    } else {
                        alert("Error: " + response.message);
                    }
                },
                error: function () {
                    $("#loadingSpinner").removeClass("active");
                    alert("Failed to update status. Please try again.");
                }
            });
        });

        function getVisibleStudentIds() {
            return $("#studentsContainer .student-card").map(function () {
                return $(this).data("student-id");
            }).get().filter(function (id) {
                return !!id;
            });
        }

        // Show All Grades (Bulk Action)
        $("#showAllCertificates").click(function () {
            var studentIds = getVisibleStudentIds();

            if (studentIds.length === 0) {
                alert("No students found for the current filter.");
                return;
            }

            $("#loadingSpinner").addClass("active");

            $.ajax({
                url: "update_certificate_status.php",
                type: "POST",
                data: { 'student_ids[]': studentIds, action: "show" },
                dataType: "json",
                success: function (response) {
                    $("#loadingSpinner").removeClass("active");

                    if (response.status === "success") {
                        $(".toggle-certificate-btn").each(function () {
                            $(this).removeClass("btn-success").addClass("btn-danger")
                                .html('🙈 Hide Grades')
                                .data("action", "hide");
                        });
                        $(".grades-table-container").addClass("visible");
                    } else {
                        alert("Error: " + response.message);
                    }
                },
                error: function () {
                    $("#loadingSpinner").removeClass("active");
                    alert("Failed to update status. Please try again.");
                }
            });
        });

        // Hide All Grades (Bulk Action)
        $("#hideAllCertificates").click(function () {
            var studentIds = getVisibleStudentIds();

            if (studentIds.length === 0) {
                alert("No students found for the current filter.");
                return;
            }

            $("#loadingSpinner").addClass("active");

            $.ajax({
                url: "update_certificate_status.php",
                type: "POST",
                data: { 'student_ids[]': studentIds, action: "hide" },
                dataType: "json",
                success: function (response) {
                    $("#loadingSpinner").removeClass("active");

                    if (response.status === "success") {
                        $(".toggle-certificate-btn").each(function () {
                            $(this).removeClass("btn-danger").addClass("btn-success")
                                .html('👁️ Show Grades')
                                .data("action", "show");
                        });
                        $(".grades-table-container").removeClass("visible");
                    } else {
                        alert("Error: " + response.message);
                    }
                },
                error: function () {
                    $("#loadingSpinner").removeClass("active");
                    alert("Failed to update status. Please try again.");
                }
            });
        });

        // Update semester options based on stage
        function updateSemesters() {
            const stageVal = $("#stage").val();
            const currentSemester = $("#semester").val(); // Preserve current selection
            const semesterSelect = $("#semester");

            semesterSelect.empty();
            semesterSelect.append('<option value="" disabled>Select Semester</option>');

            let validSemesters = [];
            if (stageVal == '1') {
                // Stage 1: semesters 1, 2
                validSemesters = [1, 2];
                for (let i = 1; i <= 2; i++) {
                    const opt = $('<option></option>').attr('value', i).text(i);
                    if (currentSemester == i) {
                        opt.attr('selected', 'selected');
                    }
                    semesterSelect.append(opt);
                }
                semesterSelect.prop('disabled', false);
            } else if (stageVal == '2') {
                // Stage 2: semesters 3, 4
                validSemesters = [3, 4];
                for (let i = 3; i <= 4; i++) {
                    const opt = $('<option></option>').attr('value', i).text(i);
                    if (currentSemester == i) {
                        opt.attr('selected', 'selected');
                    }
                    semesterSelect.append(opt);
                }
                semesterSelect.prop('disabled', false);
            } else {
                semesterSelect.prop('disabled', true);
            }

            // If current semester is not valid for new stage, clear it
            if (currentSemester && !validSemesters.includes(parseInt(currentSemester))) {
                semesterSelect.val('');
            }
        }

        // Update semesters when stage changes (don't rebuild on page load, PHP already populated correctly)
        $("#stage").on("change", function () {
            updateSemesters();
        });

        // Ensure semester is properly disabled/enabled on page load
        if (!$("#stage").val()) {
            $("#semester").prop('disabled', true);
        }

        // Form validation
        $("#filterForm").on("submit", function (e) {
            if (!$("#department_id").val()) {
                e.preventDefault();
                alert('Please select a department');
                $("#department_id").focus();
                return false;
            }

            if (!$("#year").val()) {
                e.preventDefault();
                alert('Please enter a year');
                $("#year").focus();
                return false;
            }

            if (!$("#stage").val()) {
                e.preventDefault();
                alert('Please select a stage');
                $("#stage").focus();
                return false;
            }

            if (!$("#semester").val() || $("#semester").prop('disabled')) {
                e.preventDefault();
                alert('Please select a semester');
                $("#semester").focus();
                return false;
            }

            return true;
        });

        // Live search for name filter
        let searchTimeout;
        $("#name").on("input", function () {
            clearTimeout(searchTimeout);
            searchTimeout = setTimeout(function () {
                fetchStudents();
            }, 300); // Debounce for 300ms
        });

        $("#feedback_complete, #feedback_incomplete, #graduated").on("change", function () {
            fetchStudents();
        });

        // Function to fetch students via AJAX
        function fetchStudents() {
            const departmentId = $("#department_id").val();
            const year = $("#year").val();
            const stage = $("#stage").val();
            const semester = $("#semester").val();
            const name = $("#name").val().trim();
            const feedbackComplete = $("#feedback_complete").is(":checked") ? 1 : 0;
            const feedbackIncomplete = $("#feedback_incomplete").is(":checked") ? 1 : 0;
            const graduated = $("#graduated").is(":checked") ? 1 : 0;

            if (!departmentId || !year || !stage || !semester) {
                return; // Don't fetch if required filters are not set
            }

            $("#loadingSpinner").addClass("active");
            $("#bulkActionsContainer").hide(); // Hide buttons during search

            $.ajax({
                url: window.location.pathname,
                type: "GET",
                data: {
                    ajax: 'fetch_students',
                    department_id: departmentId,
                    year: year,
                    stage: stage,
                    semester: semester,
                    name: name,
                    feedback_complete: feedbackComplete,
                    feedback_incomplete: feedbackIncomplete,
                    graduated: graduated
                },
                dataType: "json",
                success: function (response) {
                    $("#loadingSpinner").removeClass("active");

                    // Update the students container with new data
                    updateStudentsContainer(response);
                },
                error: function () {
                    $("#loadingSpinner").removeClass("active");
                    $("#bulkActionsContainer").hide(); // Keep buttons hidden on error
                    alert("Failed to fetch students. Please try again.");
                }
            });
        }

        // Function to update the students container with fetched data
        function updateStudentsContainer(students) {
            const container = $("#studentsContainer");

            let html = '';

            // Show/hide bulk actions based on whether there are students AND no active name search
            // (buttons should only appear for explicit filter applications, not live search)
            const hasActiveNameSearch = $("#name").val().trim().length > 0;
            if (students.length > 0 && !hasActiveNameSearch) {
                $("#bulkActionsContainer").show();
            } else {
                $("#bulkActionsContainer").hide();
            }

            if (students.length === 0) {
                html += `
                                                            <div class="no-students-message">
                                                                <div class="no-students-icon">📋</div>
                                                                <p>No students found for the selected filters.</p>
                                                                <p style="font-size: 0.9rem; margin-top: 0.5rem; color: #adb5bd;">Try adjusting your search criteria or name filter.</p>
                                                            </div>
                                                        `;
            } else {
                // Student cards
                students.forEach(function (student) {
                    const grades = student.grades || [];
                    const hasGrades = grades.length > 0;
                    const showGrades = student.show_certificate == 1;
                    const feedbackCompleted = student.feedback_completed == 1 || student.feedback_completed === true;

                    html += `
                                                                <div class="student-card ${feedbackCompleted ? '' : 'feedback-missing'}" data-student-id="${student.student_id}">
                                                                    <div class="student-header">
                                                                        <div class="student-meta">
                                                                            <h4 class="student-name">${student.full_name}</h4>
                                                                            ${feedbackCompleted ? '' : '<span class="feedback-warning-badge">Feedback Not Completed</span>'}
                                                                        </div>
                                                                        <button class="toggle-certificate-btn ${showGrades ? 'btn-danger' : 'btn-success'}" 
                                                                                data-student-id="${student.student_id}" 
                                                                                data-action="${showGrades ? 'hide' : 'show'}">
                                                                            ${showGrades ? '🙈 Hide Grades' : '👁️ Show Grades'}
                                                                        </button>
                                                                    </div>
                                                                    ${feedbackCompleted ? '' : '<p class="feedback-warning-text">This student has not completed feedback for the selected department, stage, and semester.</p>'}


                            <!-- Grades Table -->
                            <div class="grades-table-container ${showGrades ? 'visible' : ''}">
                                <table class="grades-table">
                                    <thead>
                                        <tr>
                                            <th>Course Name</th>
                                            <th>Midterm</th>
                                            <th>Daily Activities</th>
                                            <th>Pre-Final</th>
                                            <th>Final</th>
                                            <th>Final 2nd</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                    `;

                    if (hasGrades) {
                        grades.forEach(function (grade) {
                            const midterm = isNaN(grade.midterm) ? grade.midterm : parseFloat(grade.midterm).toFixed(1);
                            const daily = isNaN(grade.daily_activities) ? grade.daily_activities : parseFloat(grade.daily_activities).toFixed(1);
                            const preFinal = isNaN(grade.pre_final) ? grade.pre_final : parseFloat(grade.pre_final).toFixed(1);
                            const final = isNaN(grade.final) ? grade.final : parseFloat(grade.final).toFixed(1);
                            const final_2nd = isNaN(grade.final_2nd) ? grade.final_2nd : parseFloat(grade.final_2nd).toFixed(1);

                            const pf = parseFloat(grade.pre_final);
                            const fn = parseFloat(grade.final);
                            const sumPreFinalFinal = (!isNaN(pf) && !isNaN(fn)) ? (pf + fn).toFixed(1) : 'N.E.';

                            html += `
                                <tr>
                                    <td>${grade.course_name}</td>
                                    <td>${midterm}</td>
                                    <td>${daily}</td>
                                    <td>${preFinal}</td>
                                    <td>${final} (${sumPreFinalFinal})</td>
                                    <td>${final_2nd}</td>
                                </tr>
                            `;
                        });
                    } else {
                        html += `
                            <tr>
                                <td colspan="6" style="text-align: center; color: #6c757d;">No grades available for this student.</td>
                            </tr>
                        `;
                    }

                    html += `
                                                                            </tbody>
                                                                        </table>
                                                                    </div>
                                                                </div>
                                                            `;
                });
            }

            container.html(html);

            // Re-bind toggle buttons
            $(".toggle-certificate-btn").click(function () {
                var studentId = $(this).data("student-id");
                var action = $(this).data("action");
                var button = $(this);
                var studentCard = button.closest('.student-card');
                var gradesContainer = studentCard.find('.grades-table-container');

                $("#loadingSpinner").addClass("active");

                $.ajax({
                    url: "update_certificate_status.php",
                    type: "POST",
                    data: { student_id: studentId, action: action },
                    dataType: "json",
                    success: function (response) {
                        $("#loadingSpinner").removeClass("active");

                        if (response.status === "success") {
                            if (action === "show") {
                                button.removeClass("btn-success").addClass("btn-danger")
                                    .html('🙈 Hide Grades')
                                    .data("action", "hide");
                                gradesContainer.addClass("visible");
                            } else {
                                button.removeClass("btn-danger").addClass("btn-success")
                                    .html('👁️ Show Grades')
                                    .data("action", "show");
                                gradesContainer.removeClass("visible");
                            }
                        } else {
                            alert("Error: " + response.message);
                        }
                    },
                    error: function () {
                        $("#loadingSpinner").removeClass("active");
                        alert("Failed to update status. Please try again.");
                    }
                });
            });

            // Re-bind bulk action buttons
            $("#showAllCertificates").click(function () {
                var studentIds = $("#studentsContainer .student-card").map(function () {
                    return $(this).data("student-id");
                }).get().filter(function (id) {
                    return !!id;
                });

                if (studentIds.length === 0) {
                    alert("No students found for the current filter.");
                    return;
                }

                $("#loadingSpinner").addClass("active");

                $.ajax({
                    url: "update_certificate_status.php",
                    type: "POST",
                    data: { 'student_ids[]': studentIds, action: "show" },
                    dataType: "json",
                    success: function (response) {
                        $("#loadingSpinner").removeClass("active");

                        if (response.status === "success") {
                            $(".toggle-certificate-btn").each(function () {
                                $(this).removeClass("btn-success").addClass("btn-danger")
                                    .html('🙈 Hide Grades')
                                    .data("action", "hide");
                            });
                            $(".grades-table-container").addClass("visible");
                        } else {
                            alert("Error: " + response.message);
                        }
                    },
                    error: function () {
                        $("#loadingSpinner").removeClass("active");
                        alert("Failed to update status. Please try again.");
                    }
                });
            });

            $("#hideAllCertificates").click(function () {
                var studentIds = $("#studentsContainer .student-card").map(function () {
                    return $(this).data("student-id");
                }).get().filter(function (id) {
                    return !!id;
                });

                if (studentIds.length === 0) {
                    alert("No students found for the current filter.");
                    return;
                }

                $("#loadingSpinner").addClass("active");

                $.ajax({
                    url: "update_certificate_status.php",
                    type: "POST",
                    data: { 'student_ids[]': studentIds, action: "hide" },
                    dataType: "json",
                    success: function (response) {
                        $("#loadingSpinner").removeClass("active");

                        if (response.status === "success") {
                            $(".toggle-certificate-btn").each(function () {
                                $(this).removeClass("btn-danger").addClass("btn-success")
                                    .html('👁️ Show Grades')
                                    .data("action", "show");
                            });
                            $(".grades-table-container").removeClass("visible");
                        } else {
                            alert("Error: " + response.message);
                        }
                    },
                    error: function () {
                        $("#loadingSpinner").removeClass("active");
                        alert("Failed to update status. Please try again.");
                    }
                });
            });
        }
    });
</script>