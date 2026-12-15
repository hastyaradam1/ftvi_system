<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Ensure `is_100_grade` column exists in courses table
$col_check_100 = $conn->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'is_100_grade'");
if ($col_check_100) {
    $col_check_100->execute();
    $col_res_100 = $col_check_100->get_result()->fetch_assoc();
    if (intval($col_res_100['cnt']) === 0) {
        $conn->query("ALTER TABLE courses ADD COLUMN is_100_grade TINYINT(1) NOT NULL DEFAULT 0 AFTER state");
    }
    $col_check_100->close();
}

// Ensure `is_summer_training` column exists in courses table
$col_check_summer = $conn->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'is_summer_training'");
if ($col_check_summer) {
    $col_check_summer->execute();
    $col_res_summer = $col_check_summer->get_result()->fetch_assoc();
    if (intval($col_res_summer['cnt']) === 0) {
        $conn->query("ALTER TABLE courses ADD COLUMN is_summer_training TINYINT(1) NOT NULL DEFAULT 0 AFTER is_100_grade");
    }
    $col_check_summer->close();
}

// Initialize variables
$error = "";
$success = "";
// Selected academic year filter from GET
$selected_year = $_GET['year'] ?? '';
$selected_department = $_GET['department_id'] ?? '';
$selected_semester = $_GET['semester'] ?? '';
$selected_state = $_GET['state'] ?? 'all';

// Handle form submission for adding a course
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_course') {
    $department_id = intval($_POST['department_id']);
    $course_name = trim($_POST['course_name']);
    $year = trim($_POST['year']);
    $semester = intval($_POST['semester']);
    $ects = intval($_POST['ects']);
    $total_hours = intval($_POST['total_hours'] ?? 0);
    $course_code = trim($_POST['course_code']);
    $is_100_grade = isset($_POST['is_100_grade']) ? 1 : 0;
    $is_summer_training = isset($_POST['is_summer_training']) ? 1 : 0;

    if ($department_id && !empty($course_name) && !empty($year) && $semester > 0 && $ects > 0 && $total_hours > 0 && !empty($course_code)) {
        // Insert course into the database
        $stmt = $conn->prepare("INSERT INTO courses (department_id, course_name, year, semester, ects, total_hours, course_code, is_100_grade, is_summer_training, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->bind_param("issiiisii", $department_id, $course_name, $year, $semester, $ects, $total_hours, $course_code, $is_100_grade, $is_summer_training);
        if ($stmt->execute()) {
            $course_id = $stmt->insert_id;

            // Add fixed categories
            if ($is_100_grade) {
                $fixed_categories = [
                    ['category_name' => 'Final', 'percentage' => 100],
                ];
            } else {
                $fixed_categories = [
                    ['category_name' => 'Midterm', 'percentage' => 20],
                    ['category_name' => 'Daily Activities', 'percentage' => 30],
                    ['category_name' => 'Final', 'percentage' => 50],
                ];
            }
            foreach ($fixed_categories as $category) {
                $cat_stmt = $conn->prepare("INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) VALUES (?, ?, ?, 1)");
                $cat_stmt->bind_param("isi", $course_id, $category['category_name'], $category['percentage']);
                $cat_stmt->execute();
                $cat_stmt->close();
            }

            $success = "Course added successfully with fixed categories.";
        } else {
            $error = "Failed to add course. Please try again.";
        }
        $stmt->close();
    } else {
        $error = "All fields are required.";
    }
}

// Fetch departments
$departments = [];
$dept_result = $conn->query("SELECT department_id, department_name FROM department");
if ($dept_result && $dept_result->num_rows > 0) {
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
    }
}

// AJAX handler: return courses filtered by year and state (used by client-side to avoid page reload)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'fetch_courses') {
    $year_filter = trim($_POST['year'] ?? '');
    $department_filter = trim($_POST['department_id'] ?? '');
    $semester_filter = trim($_POST['semester'] ?? '');
    $state_filter = trim($_POST['state'] ?? ''); // expected values: 'all' (or ''), '1', '0'
    $response = ['success' => false, 'courses' => []];

    // Build dynamic query with optional filters
    $sql = "SELECT c.*, d.department_name FROM courses c JOIN department d ON c.department_id = d.department_id";
    $conditions = [];
    $params = [];
    $types = '';

    if ($year_filter !== '') {
        $conditions[] = 'c.year = ?';
        $params[] = $year_filter;
        $types .= 's';
    }
    if ($department_filter !== '') {
        $conditions[] = 'c.department_id = ?';
        $params[] = intval($department_filter);
        $types .= 'i';
    }
    if ($semester_filter !== '') {
        $conditions[] = 'c.semester = ?';
        $params[] = intval($semester_filter);
        $types .= 'i';
    }
    if ($state_filter !== '' && $state_filter !== 'all') {
        $conditions[] = 'c.state = ?';
        $params[] = intval($state_filter);
        $types .= 'i';
    }
    if (!empty($conditions)) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }
    $sql .= ' ORDER BY c.course_name';

    $stmt = $conn->prepare($sql);
    if ($stmt) {
        if ($types !== '') {
            // bind params dynamically
            $bind_names[] = $types;
            for ($i = 0; $i < count($params); $i++) {
                $bind_names[] = &$params[$i];
            }
            call_user_func_array([$stmt, 'bind_param'], $bind_names);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $response['courses'][] = [
                'course_id' => $r['course_id'],
                'course_name' => htmlspecialchars($r['course_name'], ENT_QUOTES, 'UTF-8'),
                'course_code' => htmlspecialchars($r['course_code'], ENT_QUOTES, 'UTF-8'),
                'ects' => htmlspecialchars($r['ects'], ENT_QUOTES, 'UTF-8'),
                'total_hours' => htmlspecialchars($r['total_hours'] ?? '', ENT_QUOTES, 'UTF-8'),
                'year' => htmlspecialchars($r['year'], ENT_QUOTES, 'UTF-8'),
                'semester' => htmlspecialchars($r['semester'], ENT_QUOTES, 'UTF-8'),
                'department_name' => htmlspecialchars($r['department_name'], ENT_QUOTES, 'UTF-8'),
                'state' => isset($r['state']) ? (int)$r['state'] : 1,
                'is_100_grade' => isset($r['is_100_grade']) ? (int)$r['is_100_grade'] : 0,
                'is_summer_training' => isset($r['is_summer_training']) ? (int)$r['is_summer_training'] : 0
            ];
        }
        $stmt->close();
    }

    $response['success'] = true;
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
    exit;
}

// AJAX handler: delete course (checks if assigned to teachers or students first)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_course') {
    $course_id = intval($_POST['course_id'] ?? 0);
    $response = ['success' => false, 'assigned' => false, 'message' => 'Invalid course ID.'];

    if ($course_id > 0) {
        // Fetch course info
        $c_stmt = $conn->prepare("SELECT course_id, course_name, course_code, year, semester FROM courses WHERE course_id = ? LIMIT 1");
        $c_stmt->bind_param('i', $course_id);
        $c_stmt->execute();
        $course_info = $c_stmt->get_result()->fetch_assoc();
        $c_stmt->close();

        if (!$course_info) {
            $response['message'] = 'Course not found.';
        } else {
            // Check assigned teachers
            $teachers = [];
            $t_stmt = $conn->prepare("
                SELECT tc.teacher_id, COALESCE(t.full_name, u.username, CONCAT('Teacher #', tc.teacher_id)) AS teacher_name, u.email
                FROM assign_teachers_courses tc
                LEFT JOIN teachers t ON tc.teacher_id = t.teacher_id
                LEFT JOIN users u ON t.user_id = u.user_id
                WHERE tc.course_id = ?
            ");
            if ($t_stmt) {
                $t_stmt->bind_param('i', $course_id);
                $t_stmt->execute();
                $t_res = $t_stmt->get_result();
                while ($t_row = $t_res->fetch_assoc()) {
                    $teachers[] = [
                        'teacher_id' => $t_row['teacher_id'],
                        'name' => $t_row['teacher_name'],
                        'email' => $t_row['email'] ?? ''
                    ];
                }
                $t_stmt->close();
            }

            $student_count = 0;

            if (!empty($teachers) || $student_count > 0) {
                $response['assigned'] = true;
                $response['course'] = $course_info;
                $response['teachers'] = $teachers;
                $response['student_count'] = $student_count;
                $response['message'] = 'This course is currently assigned and cannot be deleted.';
            } else {
                // Safe to delete: remove grade_categories first, then course
                $del_cat = $conn->prepare("DELETE FROM grade_categories WHERE course_id = ?");
                if ($del_cat) {
                    $del_cat->bind_param('i', $course_id);
                    $del_cat->execute();
                    $del_cat->close();
                }

                $del_course = $conn->prepare("DELETE FROM courses WHERE course_id = ?");
                if ($del_course) {
                    $del_course->bind_param('i', $course_id);
                    if ($del_course->execute()) {
                        $response['success'] = true;
                        $response['message'] = 'Course deleted successfully.';
                    } else {
                        $response['message'] = 'Failed to delete course. It may be referenced by other records.';
                    }
                    $del_course->close();
                }
            }
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
    exit;
}

// AJAX handler: toggle course state (uses `state` column) without a separate file
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_state') {
    $course_id = intval($_POST['course_id'] ?? 0);
    $response = ['success' => false];
    if ($course_id) {
        // Ensure `state` column exists
        $col_check = $conn->prepare("SELECT COUNT(*) AS cnt FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'state'");
        $col_check->execute();
        $col_res = $col_check->get_result()->fetch_assoc();
        if (intval($col_res['cnt']) === 0) {
            $conn->query("ALTER TABLE courses ADD COLUMN state TINYINT(1) NOT NULL DEFAULT 1 AFTER updated_at");
        }
        $col_check->close();

        $stmt = $conn->prepare("SELECT state FROM courses WHERE course_id = ? LIMIT 1");
        $stmt->bind_param('i', $course_id);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $new = $row['state'] ? 0 : 1;
            $up = $conn->prepare("UPDATE courses SET state = ? WHERE course_id = ?");
            $up->bind_param('ii', $new, $course_id);
            $up->execute();
            $up->close();
            $response['success'] = true;
            $response['state'] = (int)$new;
        }
        $stmt->close();
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
    exit;
}

// AJAX handler: delete course (checks if assigned to teachers or students first)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_course') {
    $course_id = intval($_POST['course_id'] ?? 0);
    $response = ['success' => false, 'assigned' => false, 'message' => 'Invalid course ID.'];

    if ($course_id > 0) {
        // Fetch course info
        $c_stmt = $conn->prepare("SELECT course_id, course_name, course_code, year, semester FROM courses WHERE course_id = ? LIMIT 1");
        $c_stmt->bind_param('i', $course_id);
        $c_stmt->execute();
        $course_info = $c_stmt->get_result()->fetch_assoc();
        $c_stmt->close();

        if (!$course_info) {
            $response['message'] = 'Course not found.';
        } else {
            // Check assigned teachers
            $teachers = [];
            $t_stmt = $conn->prepare("
                SELECT tc.teacher_id, COALESCE(t.full_name, u.username, CONCAT('Teacher #', tc.teacher_id)) AS teacher_name, u.email
                FROM assign_teachers_courses tc
                LEFT JOIN teachers t ON tc.teacher_id = t.teacher_id
                LEFT JOIN users u ON t.user_id = u.user_id
                WHERE tc.course_id = ?
            ");
            if ($t_stmt) {
                $t_stmt->bind_param('i', $course_id);
                $t_stmt->execute();
                $t_res = $t_stmt->get_result();
                while ($t_row = $t_res->fetch_assoc()) {
                    $teachers[] = [
                        'teacher_id' => $t_row['teacher_id'],
                        'name' => $t_row['teacher_name'],
                        'email' => $t_row['email'] ?? ''
                    ];
                }
                $t_stmt->close();
            }

            $student_count = 0;

            if (!empty($teachers) || $student_count > 0) {
                $response['assigned'] = true;
                $response['course'] = $course_info;
                $response['teachers'] = $teachers;
                $response['student_count'] = $student_count;
                $response['message'] = 'This course is currently assigned and cannot be deleted.';
            } else {
                // Safe to delete: remove grade_categories first, then course
                $del_cat = $conn->prepare("DELETE FROM grade_categories WHERE course_id = ?");
                if ($del_cat) {
                    $del_cat->bind_param('i', $course_id);
                    $del_cat->execute();
                    $del_cat->close();
                }

                $del_course = $conn->prepare("DELETE FROM courses WHERE course_id = ?");
                if ($del_course) {
                    $del_course->bind_param('i', $course_id);
                    if ($del_course->execute()) {
                        $response['success'] = true;
                        $response['message'] = 'Course deleted successfully.';
                    } else {
                        $response['message'] = 'Failed to delete course. It may be referenced by other records.';
                    }
                    $del_course->close();
                }
            }
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($response);
    exit;
}

// Fetch courses with optional filters
$courses = [];
$sql = "SELECT c.*, d.department_name FROM courses c JOIN department d ON c.department_id = d.department_id";
$conditions = [];
$params = [];
$types = '';

if ($selected_year !== '') {
    $conditions[] = "c.year = ?";
    $params[] = $selected_year;
    $types .= 's';
}
if ($selected_department !== '') {
    $conditions[] = "c.department_id = ?";
    $params[] = (int) $selected_department;
    $types .= 'i';
}
if ($selected_semester !== '') {
    $conditions[] = "c.semester = ?";
    $params[] = (int) $selected_semester;
    $types .= 'i';
}
if ($selected_state !== '' && $selected_state !== 'all') {
    $conditions[] = "c.state = ?";
    $params[] = (int) $selected_state;
    $types .= 'i';
}

if (!empty($conditions)) {
    $sql .= " WHERE " . implode(" AND ", $conditions);
}
$sql .= " ORDER BY c.course_name";

$stmt = $conn->prepare($sql);
if ($stmt) {
    if ($types !== '') {
        $bind_names = [$types];
        foreach ($params as $key => $value) {
            $bind_names[] = &$params[$key];
        }
        call_user_func_array([$stmt, 'bind_param'], $bind_names);
    }
    $stmt->execute();
    $courses_result = $stmt->get_result();
    if ($courses_result && $courses_result->num_rows > 0) {
        while ($row = $courses_result->fetch_assoc()) {
            $courses[] = $row;
        }
    }
    $stmt->close();
}

include 'header.php';
include 'navbar.php';
?>

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<!-- Font Awesome -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    :root {
        --primary: #2563eb;
        --primary-light: #3b82f6;
        --primary-dark: #1d4ed8;
        --primary-bg: #eff6ff;
        --success: #10b981;
        --success-bg: #ecfdf5;
        --warning: #f59e0b;
        --warning-bg: #fffbeb;
        --danger: #ef4444;
        --danger-bg: #fef2f2;
        --gray-50: #f9fafb;
        --gray-100: #f3f4f6;
        --gray-200: #e5e7eb;
        --gray-300: #d1d5db;
        --gray-400: #9ca3af;
        --gray-500: #6b7280;
        --gray-600: #4b5563;
        --gray-700: #374151;
        --gray-800: #1f2937;
        --gray-900: #111827;
        --radius: 8px;
        --radius-lg: 12px;
        --shadow-sm: 0 1px 2px rgba(0,0,0,0.05);
        --shadow: 0 1px 3px rgba(0,0,0,0.1), 0 1px 2px rgba(0,0,0,0.06);
        --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -1px rgba(0,0,0,0.06);
        --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.1), 0 4px 6px -2px rgba(0,0,0,0.05);
    }

    .courses-container {
        max-width: 1400px;
        margin: 0 auto;
        padding: 30px 20px;
    }

    .dashboard-header {
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
        color: white;
        padding: 30px;
        border-radius: var(--radius-lg);
        margin-bottom: 30px;
        box-shadow: var(--shadow-lg);
    }

    .dashboard-header h1 {
        font-size: 1.75rem;
        font-weight: 700;
        margin: 0 0 5px 0;
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .dashboard-header .subtitle {
        margin: 0;
        opacity: 0.9;
        font-size: 0.95rem;
    }

    .stats-overview {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 20px;
        margin-bottom: 30px;
    }

    .stat-card {
        background: white;
        border-radius: var(--radius-lg);
        padding: 20px;
        box-shadow: var(--shadow);
        border: 1px solid var(--gray-200);
        transition: transform 0.2s, box-shadow 0.2s;
    }

    .stat-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-md);
    }

    .stat-card-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
    }

    .stat-value {
        font-size: 2rem;
        font-weight: 700;
        color: var(--gray-800);
        line-height: 1;
    }

    .stat-label {
        font-size: 0.85rem;
        color: var(--gray-500);
        margin-top: 6px;
        font-weight: 500;
    }

    .stat-icon {
        width: 48px;
        height: 48px;
        border-radius: var(--radius);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
    }

    .stat-icon.primary { background: var(--primary-bg); color: var(--primary); }
    .stat-icon.success { background: var(--success-bg); color: var(--success); }
    .stat-icon.warning { background: var(--warning-bg); color: var(--warning); }
    .stat-icon.danger { background: var(--danger-bg); color: var(--danger); }

    .content-card {
        background: white;
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow);
        border: 1px solid var(--gray-200);
        margin-bottom: 24px;
        overflow: hidden;
    }

    .content-card-header {
        padding: 20px 24px;
        border-bottom: 1px solid var(--gray-200);
        display: flex;
        align-items: center;
        gap: 10px;
        font-weight: 600;
        color: var(--gray-800);
        font-size: 1rem;
    }

    .content-card-header i {
        color: var(--primary);
    }

    .content-card-body {
        padding: 24px;
    }

    .form-label-modern {
        font-weight: 500;
        color: var(--gray-700);
        margin-bottom: 8px;
        font-size: 0.875rem;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .form-label-modern i {
        color: var(--gray-400);
        font-size: 0.8rem;
    }

    .form-control, .form-select {
        border-radius: var(--radius);
        border: 1px solid var(--gray-300);
        padding: 10px 14px;
        font-size: 0.9rem;
        transition: all 0.2s;
        color: var(--gray-700);
    }

    .form-control:focus, .form-select:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
    }

    .form-check-input:checked {
        background-color: var(--primary);
        border-color: var(--primary);
    }

    .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 20px;
    }

    .btn-add {
        background: var(--primary);
        color: white;
        border: none;
        padding: 12px 28px;
        border-radius: var(--radius);
        font-weight: 600;
        font-size: 0.9rem;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: all 0.2s;
        cursor: pointer;
    }

    .btn-add:hover {
        background: var(--primary-dark);
        color: white;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .filter-row {
        display: flex;
        gap: 16px;
        flex-wrap: wrap;
        align-items: flex-end;
    }

    .filter-item {
        flex: 1;
        min-width: 180px;
    }

    .filter-item label {
        font-size: 0.8rem;
        font-weight: 500;
        color: var(--gray-600);
        margin-bottom: 6px;
        display: flex;
        align-items: center;
        gap: 5px;
    }

    .filter-item label i {
        color: var(--gray-400);
    }

    .filter-item select {
        width: 100%;
    }

    .table-modern {
        width: 100%;
        border-collapse: collapse;
    }

    .table-modern thead th {
        background: var(--gray-50);
        color: var(--gray-600);
        font-weight: 600;
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        padding: 14px 16px;
        border-bottom: 2px solid var(--gray-200);
    }

    .table-modern tbody td {
        padding: 14px 16px;
        vertical-align: middle;
        border-bottom: 1px solid var(--gray-100);
        font-size: 0.9rem;
        color: var(--gray-700);
    }

    .table-modern tbody tr:hover {
        background: var(--gray-50);
    }

    .table-modern tbody tr:last-child td {
        border-bottom: none;
    }

    .course-name {
        font-weight: 600;
        color: var(--gray-800);
    }

    .badge-grade {
        background: var(--primary-bg);
        color: var(--primary);
        font-size: 0.7rem;
        padding: 3px 8px;
        border-radius: 4px;
        font-weight: 600;
        margin-top: 4px;
        display: inline-block;
    }

    .badge-state {
        padding: 5px 12px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .badge-state::before {
        content: '';
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: currentColor;
    }

    .badge-state.active {
        background: var(--success-bg);
        color: var(--success);
    }

    .badge-state.inactive {
        background: var(--danger-bg);
        color: var(--danger);
    }

    .btn-action {
        padding: 6px 14px;
        border-radius: 6px;
        font-size: 0.8rem;
        font-weight: 500;
        border: none;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        transition: all 0.2s;
        cursor: pointer;
    }

    .btn-edit {
        background: var(--warning-bg);
        color: var(--warning);
        border: 1px solid rgba(245, 158, 11, 0.2);
    }

    .btn-edit:hover {
        background: var(--warning);
        color: white;
    }

    .btn-state {
        background: var(--primary-bg);
        color: var(--primary);
        border: 1px solid rgba(37, 99, 235, 0.2);
    }

    .btn-state:hover {
        background: var(--primary);
        color: white;
    }

    .btn-delete {
        background: #fee2e2;
        color: #dc2626;
        border: 1px solid rgba(220, 38, 38, 0.2);
    }

    .btn-delete:hover {
        background: #dc2626;
        color: white;
    }

    .alert-modern {
        border-radius: var(--radius);
        padding: 14px 18px;
        margin-bottom: 20px;
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 0.9rem;
    }

    .alert-modern.success {
        background: var(--success-bg);
        color: var(--success);
        border: 1px solid rgba(16, 185, 129, 0.2);
    }

    .alert-modern.danger {
        background: var(--danger-bg);
        color: var(--danger);
        border: 1px solid rgba(239, 68, 68, 0.2);
    }

    .empty-state {
        text-align: center;
        padding: 60px 20px;
        color: var(--gray-400);
    }

    .empty-state i {
        font-size: 3rem;
        margin-bottom: 15px;
        opacity: 0.5;
    }

    .empty-state p {
        font-size: 1rem;
        margin: 0;
    }

    /* DataTables Customization */
    .dataTables_wrapper .dataTables_filter input {
        border-radius: var(--radius);
        border: 1px solid var(--gray-300);
        padding: 8px 14px;
        font-size: 0.9rem;
        transition: all 0.2s;
    }

    .dataTables_wrapper .dataTables_filter input:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        outline: none;
    }

    .dataTables_wrapper .dataTables_length select {
        border-radius: var(--radius);
        border: 1px solid var(--gray-300);
        padding: 8px 30px 8px 12px;
        font-size: 0.9rem;
    }

    .dataTables_wrapper .dataTables_info {
        color: var(--gray-500);
        font-size: 0.85rem;
    }

    .dataTables_wrapper .dt-buttons {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }

    .dataTables_wrapper .dt-buttons .btn {
        border-radius: 6px;
        font-weight: 500;
        padding: 8px 14px;
        border: 1px solid;
        font-size: 0.8rem;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .dt-btn-copy { background: white; color: var(--primary); border-color: var(--primary) !important; }
    .dt-btn-copy:hover { background: var(--primary); color: white; }
    .dt-btn-csv { background: white; color: var(--success); border-color: var(--success) !important; }
    .dt-btn-csv:hover { background: var(--success); color: white; }
    .dt-btn-excel { background: white; color: var(--success); border-color: var(--success) !important; }
    .dt-btn-excel:hover { background: var(--success); color: white; }
    .dt-btn-pdf { background: white; color: var(--danger); border-color: var(--danger) !important; }
    .dt-btn-pdf:hover { background: var(--danger); color: white; }
    .dt-btn-print { background: white; color: var(--gray-700); border-color: var(--gray-700) !important; }
    .dt-btn-print:hover { background: var(--gray-700); color: white; }

    @media (max-width: 768px) {
        .courses-container { padding: 15px 10px; }
        .dashboard-header { padding: 20px; }
        .dashboard-header h1 { font-size: 1.4rem; }
        .stats-overview { grid-template-columns: 1fr 1fr; }
        .form-grid { grid-template-columns: 1fr; }
        .filter-row { flex-direction: column; }
        .filter-item { width: 100%; min-width: unset; }
        .content-card-body { padding: 16px; }
    }

    @media (max-width: 480px) {
        .stats-overview { grid-template-columns: 1fr; }
    }

    @media print {
        .dashboard-header, .stats-overview, .content-card:first-of-type { display: none; }
    }
</style>

<div class="courses-container">
    <div class="dashboard-header">
        <h1><i class="fas fa-book-open"></i> Manage Courses</h1>
        <p class="subtitle">Create, organize and manage academic courses</p>
    </div>

    <?php if ($success): ?>
        <div class="alert-modern success"><i class="fas fa-check-circle"></i> <?= $success ?></div>
    <?php elseif ($error): ?>
        <div class="alert-modern danger"><i class="fas fa-exclamation-circle"></i> <?= $error ?></div>
    <?php endif; ?>

    <div class="stats-overview">
        <div class="stat-card">
            <div class="stat-card-header">
                <div>
                    <div class="stat-value"><?= count($courses) ?></div>
                    <div class="stat-label"><i class="fas fa-book me-1"></i>Total Courses</div>
                </div>
                <div class="stat-icon primary"><i class="fas fa-book"></i></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-header">
                <div>
                    <div class="stat-value"><?= count(array_filter($courses, fn($c) => $c['state'] == 1)) ?></div>
                    <div class="stat-label"><i class="fas fa-check-circle me-1"></i>Active Courses</div>
                </div>
                <div class="stat-icon success"><i class="fas fa-check-circle"></i></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-header">
                <div>
                    <div class="stat-value"><?= count(array_filter($courses, fn($c) => $c['state'] == 0)) ?></div>
                    <div class="stat-label"><i class="fas fa-pause-circle me-1"></i>Inactive Courses</div>
                </div>
                <div class="stat-icon danger"><i class="fas fa-pause-circle"></i></div>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-header">
                <div>
                    <div class="stat-value"><?= count($departments) ?></div>
                    <div class="stat-label"><i class="fas fa-building me-1"></i>Departments</div>
                </div>
                <div class="stat-icon warning"><i class="fas fa-building"></i></div>
            </div>
        </div>
    </div>

    <div class="content-card">
        <div class="content-card-header">
            <i class="fas fa-plus-circle"></i> Add New Course
        </div>
        <div class="content-card-body">
            <form method="POST" action="">
                <input type="hidden" name="action" value="add_course">
                <div class="form-grid">
                    <div>
                        <label for="department_id" class="form-label-modern"><i class="fas fa-building"></i> Department</label>
                        <select name="department_id" id="department_id" class="form-select" required>
                            <option value="" disabled selected>Select Department</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?= $department['department_id'] ?>"><?= htmlspecialchars($department['department_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="course_name" class="form-label-modern"><i class="fas fa-tag"></i> Course Name</label>
                        <input type="text" class="form-control" id="course_name" name="course_name" placeholder="Enter course name" required>
                    </div>
                    <div>
                        <label for="course_code" class="form-label-modern"><i class="fas fa-hashtag"></i> Course Code</label>
                        <input type="text" class="form-control" id="course_code" name="course_code" placeholder="e.g. CS101" required>
                    </div>
                    <div>
                        <label for="year" class="form-label-modern"><i class="fas fa-calendar"></i> Academic Year</label>
                        <select name="year" id="year" class="form-select" required>
                            <option value="" disabled selected>Select Academic Year</option>
                            <option value="2024-2025">2024-2025</option>
                            <option value="2025-2026">2025-2026</option>
                            <option value="2026-2027">2026-2027</option>
                            <option value="2027-2028">2027-2028</option>
                            <option value="2028-2029">2028-2029</option>
                            <option value="2029-2030">2029-2030</option>
                        </select>
                    </div>
                    <div>
                        <label for="semester" class="form-label-modern"><i class="fas fa-clock"></i> Semester</label>
                        <select name="semester" id="semester" class="form-select" required>
                            <option value="" disabled selected>Select Semester</option>
                            <option value="1">Semester 1</option>
                            <option value="2">Semester 2</option>
                            <option value="3">Semester 3</option>
                            <option value="4">Semester 4</option>
                        </select>
                    </div>
                    <div>
                        <label for="ects" class="form-label-modern"><i class="fas fa-graduation-cap"></i> ECTS</label>
                        <input type="number" class="form-control" id="ects" name="ects" min="1" placeholder="e.g. 6" required>
                    </div>
                    <div>
                        <label for="total_hours" class="form-label-modern"><i class="fas fa-hourglass-half"></i> Total Hours</label>
                        <input type="number" class="form-control" id="total_hours" name="total_hours" min="1" placeholder="e.g. 42" required>
                    </div>
                </div>
                <div style="margin-top: 20px; display: flex; align-items: center; gap: 20px; flex-wrap: wrap;">
                    <div class="form-check" style="margin: 0;">
                        <input type="checkbox" class="form-check-input" id="is_100_grade" name="is_100_grade" value="1">
                        <label class="form-check-label" for="is_100_grade" style="font-size: 0.9rem; color: var(--gray-600);">This course uses 100% grading</label>
                    </div>
                    <div class="form-check" style="margin: 0;">
                        <input type="checkbox" class="form-check-input" id="is_summer_training" name="is_summer_training" value="1">
                        <label class="form-check-label" for="is_summer_training" style="font-size: 0.9rem; color: var(--gray-600);">This course is summer training</label>
                    </div>
                    <button type="submit" class="btn-add" style="margin-left: auto;">
                        <i class="fas fa-plus"></i> Add Course
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="content-card">
        <div class="content-card-header">
            <i class="fas fa-list"></i> Courses List
        </div>
        <div class="content-card-body">
            <div class="filter-row" style="margin-bottom: 24px;">
                <div class="filter-item">
                    <label><i class="fas fa-building"></i> Department</label>
                    <select name="department_id" id="filter_department" class="form-select">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?= $department['department_id'] ?>" <?= ($selected_department !== '' && (string)$selected_department === (string)$department['department_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($department['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label><i class="fas fa-clock"></i> Semester</label>
                    <select name="semester" id="filter_semester" class="form-select">
                        <option value="">All Semesters</option>
                        <option value="1" <?= ($selected_semester === '1') ? 'selected' : '' ?>>Semester 1</option>
                        <option value="2" <?= ($selected_semester === '2') ? 'selected' : '' ?>>Semester 2</option>
                        <option value="3" <?= ($selected_semester === '3') ? 'selected' : '' ?>>Semester 3</option>
                        <option value="4" <?= ($selected_semester === '4') ? 'selected' : '' ?>>Semester 4</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label><i class="fas fa-calendar"></i> Academic Year</label>
                    <select name="year" id="filter_year" class="form-select">
                        <option value="" <?= ($selected_year === '' ? 'selected' : ''); ?>>All Years</option>
                        <option value="2024-2025" <?= ($selected_year === '2024-2025' ? 'selected' : ''); ?>>2024-2025</option>
                        <option value="2025-2026" <?= ($selected_year === '2025-2026' ? 'selected' : ''); ?>>2025-2026</option>
                        <option value="2026-2027" <?= ($selected_year === '2026-2027' ? 'selected' : ''); ?>>2026-2027</option>
                        <option value="2027-2028" <?= ($selected_year === '2027-2028' ? 'selected' : ''); ?>>2027-2028</option>
                        <option value="2028-2029" <?= ($selected_year === '2028-2029' ? 'selected' : ''); ?>>2028-2029</option>
                        <option value="2029-2030" <?= ($selected_year === '2029-2030' ? 'selected' : ''); ?>>2029-2030</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label><i class="fas fa-flag"></i> State</label>
                    <select name="state" id="filter_state" class="form-select">
                        <option value="all" <?= ($selected_state === 'all') ? 'selected' : '' ?>>All</option>
                        <option value="1" <?= ($selected_state === '1') ? 'selected' : '' ?>>Active</option>
                        <option value="0" <?= ($selected_state === '0') ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
            </div>

            <?php if (!empty($courses)): ?>
                <div class="table-responsive">
                    <table class="table-modern w-100" id="coursesTable">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Course Name</th>
                                <th>Code</th>
                                <th>ECTS</th>
                                <th>Total Hours</th>
                                <th>Year</th>
                                <th>Semester</th>
                                <th>Department</th>
                                <th>State</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($courses as $course): ?>
                                <tr>
                                    <td><?= $course['course_id'] ?></td>
                                    <td>
                                        <span class="course-name"><?= htmlspecialchars($course['course_name']) ?></span>
                                        <?php if (isset($course['is_100_grade']) && $course['is_100_grade']): ?>
                                            <br><span class="badge-grade">100 Grade</span>
                                        <?php endif; ?>
                                        <?php if (!empty($course['is_summer_training'])): ?>
                                            <br><span class="badge-grade">Summer Training</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($course['course_code']) ?></td>
                                    <td><?= htmlspecialchars($course['ects']) ?></td>
                                    <td><?= htmlspecialchars($course['total_hours'] ?? '') ?></td>
                                    <td><?= htmlspecialchars($course['year']) ?></td>
                                    <td><?= htmlspecialchars($course['semester']) ?></td>
                                    <td><?= htmlspecialchars($course['department_name']) ?></td>
                                    <td>
                                        <?php if (isset($course['state']) && $course['state']): ?>
                                            <span class="badge-state active state-badge" data-id="<?= $course['course_id'] ?>">Active</span>
                                        <?php else: ?>
                                            <span class="badge-state inactive state-badge" data-id="<?= $course['course_id'] ?>">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="display: flex; gap: 6px;">
                                            <a href="edit_course.php?course_id=<?= $course['course_id'] ?>" class="btn-action btn-edit"><i class="fas fa-pen"></i> Edit</a>
                                            <button type="button" class="btn-action btn-state state-btn" data-id="<?= $course['course_id'] ?>"><i class="fas fa-sync-alt"></i> State</button>
                                            <button type="button" class="btn-action btn-delete delete-btn" data-id="<?= $course['course_id'] ?>" data-name="<?= htmlspecialchars($course['course_name']) ?>" data-code="<?= htmlspecialchars($course['course_code']) ?>"><i class="fas fa-trash-alt"></i> Delete</button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-book-open"></i>
                    <p>No courses found</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- JS Libraries -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<!-- DataTables Buttons -->
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<!-- Initialize DataTable -->
<script>
    $(document).ready(function () {
        // Initialize DataTable and expose as a function for re-initialization after AJAX updates
        function initCoursesTable() {
            return $('#coursesTable').DataTable({
                responsive: true,
                ordering: true,
                searching: true,
                paging: true,
                lengthChange: true,
                pageLength: 10,
                dom: 'Bfrtip',
                buttons: ['copy', 'csv', 'excel', 'pdf', 'print']
            });
        }

        // initial table
        var coursesTable = initCoursesTable();

        // Function to fetch courses using current filter values
        function fetchFilteredCourses() {
            var departmentId = $('#filter_department').val() || '';
            var semester = $('#filter_semester').val() || '';
            var year = $('#filter_year').val() || '';
            var state = $('#filter_state').val() || 'all';
            $.ajax({
                url: 'manage_courses.php',
                method: 'POST',
                data: { action: 'fetch_courses', department_id: departmentId, semester: semester, year: year, state: state },
                dataType: 'json',
                success: function (res) {
                    if (!res.success) return;

                    // Build tbody HTML
                    var tbody = '';
                    res.courses.forEach(function (c) {
                        var stateBadge = (c.state && c.state == 1)
                            ? '<span class="badge-state active state-badge" data-id="' + c.course_id + '">Active</span>'
                            : '<span class="badge-state inactive state-badge" data-id="' + c.course_id + '">Inactive</span>';

                        var is100GradeBadge = (c.is_100_grade && c.is_100_grade == 1)
                            ? '<br><span class="badge-grade">100 Grade</span>'
                            : '';
                        var summerBadge = (c.is_summer_training && c.is_summer_training == 1)
                            ? '<br><span class="badge-grade">Summer Training</span>'
                            : '';

                        tbody += '<tr>' +
                            '<td>' + c.course_id + '</td>' +
                            '<td><span class="course-name">' + c.course_name + '</span>' + is100GradeBadge + summerBadge + '</td>' +
                            '<td>' + c.course_code + '</td>' +
                            '<td>' + c.ects + '</td>' +
                            '<td>' + (c.total_hours ?? '') + '</td>' +
                            '<td>' + c.year + '</td>' +
                            '<td>' + c.semester + '</td>' +
                            '<td>' + c.department_name + '</td>' +
                            '<td>' + stateBadge + '</td>' +
                            '<td><div style="display:flex;gap:6px;"><a href="edit_course.php?course_id=' + c.course_id + '" class="btn-action btn-edit"><i class="fas fa-pen"></i> Edit</a> '
                            + '<button type="button" class="btn-action btn-state state-btn" data-id="' + c.course_id + '"><i class="fas fa-sync-alt"></i> State</button> '
                            + '<button type="button" class="btn-action btn-delete delete-btn" data-id="' + c.course_id + '" data-name="' + $('<div>').text(c.course_name).html() + '" data-code="' + $('<div>').text(c.course_code).html() + '"><i class="fas fa-trash-alt"></i> Delete</button></div></td>' +
                            '</tr>';
                    });

                    const newUrl = new URL(window.location.href);
                    if (departmentId) newUrl.searchParams.set('department_id', departmentId); else newUrl.searchParams.delete('department_id');
                    if (semester) newUrl.searchParams.set('semester', semester); else newUrl.searchParams.delete('semester');
                    if (year) newUrl.searchParams.set('year', year); else newUrl.searchParams.delete('year');
                    if (state && state !== 'all') newUrl.searchParams.set('state', state); else newUrl.searchParams.delete('state');
                    window.history.replaceState({}, '', newUrl);

                    // Replace table body and reinitialize DataTable
                    if ($.fn.DataTable.isDataTable('#coursesTable')) {
                        $('#coursesTable').DataTable().clear().destroy();
                    }
                    $('#coursesTable tbody').html(tbody);
                    coursesTable = initCoursesTable();
                },
                error: function (xhr, status, err) {
                    console.error('Failed to fetch courses', err);
                }
            });
        }

        // Bind filters to the same fetch function
        $('#filter_department, #filter_semester, #filter_year, #filter_state').on('change', function () {
            fetchFilteredCourses();
        });

            // Handle in-page State button click via AJAX to toggle `state`
            $(document).on('click', '.state-btn', function (e) {
                e.preventDefault();
                var btn = $(this);
                var courseId = btn.data('id');
                if (!courseId) return;
                $.ajax({
                    url: 'manage_courses.php',
                    method: 'POST',
                    dataType: 'json',
                    data: { action: 'toggle_state', course_id: courseId },
                    success: function (res) {
                        if (res && res.success) {
                            var badge = $('.state-badge[data-id="' + courseId + '"]');
                            if (badge.length) {
                                if (res.state && res.state == 1) {
                                    badge.removeClass('inactive').addClass('active').text('Active');
                                } else {
                                    badge.removeClass('active').addClass('inactive').text('Inactive');
                                }
                            }
                        } else {
                            console.warn('Failed to update state for', courseId);
                        }
                    },
                    error: function () {
                        console.error('State toggle request failed for', courseId);
                    }
                });
            });

            // Delete Course Modal & Handler
            var pendingDeleteCourseId = null;
            var deleteModalEl = document.getElementById('deleteCourseModal');
            var deleteModal = deleteModalEl ? new bootstrap.Modal(deleteModalEl) : null;

            $(document).on('click', '.delete-btn', function (e) {
                e.preventDefault();
                var btn = $(this);
                pendingDeleteCourseId = btn.data('id');
                var courseName = btn.data('name') || '';
                var courseCode = btn.data('code') || '';

                $('#deleteConfirmSection').show();
                $('#deleteAssignedSection').hide();
                $('#deleteErrorSection').hide();
                $('#confirmDeleteBtn').show().prop('disabled', false).html('<i class="fas fa-trash-alt"></i> Delete Course');
                $('#deleteCourseTargetName').text(courseName + (courseCode ? ' (' + courseCode + ')' : ''));

                if (deleteModal) deleteModal.show();
            });

            $('#confirmDeleteBtn').on('click', function () {
                if (!pendingDeleteCourseId) return;
                var btn = $(this);
                btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Deleting...');

                $.ajax({
                    url: 'manage_courses.php',
                    method: 'POST',
                    dataType: 'json',
                    data: { action: 'delete_course', course_id: pendingDeleteCourseId },
                    success: function (res) {
                        if (res && res.success) {
                            if (deleteModal) deleteModal.hide();
                            // Remove row from DataTable or reload
                            var row = $('.delete-btn[data-id="' + pendingDeleteCourseId + '"]').closest('tr');
                            if ($.fn.DataTable.isDataTable('#coursesTable')) {
                                $('#coursesTable').DataTable().row(row).remove().draw(false);
                            } else {
                                row.remove();
                            }
                        } else if (res && res.assigned) {
                            $('#deleteConfirmSection').hide();
                            $('#confirmDeleteBtn').hide();
                            $('#deleteAssignedSection').show();

                            var c = res.course || {};
                            $('#assignedCourseDetails').html(
                                '<strong>' + $('<div>').text(c.course_name || '').html() + '</strong>' +
                                (c.course_code ? ' <span class="badge bg-secondary ms-1">' + $('<div>').text(c.course_code).html() + '</span>' : '') +
                                '<div class="text-muted small mt-1">Year: ' + $('<div>').text(c.year || '-').html() + ' | Semester: ' + $('<div>').text(c.semester || '-').html() + '</div>'
                            );

                            var teachersHtml = '';
                            if (res.teachers && res.teachers.length > 0) {
                                teachersHtml += '<div class="mb-2"><strong><i class="fas fa-chalkboard-teacher text-primary me-1"></i> Assigned Teachers (' + res.teachers.length + '):</strong></div><ul class="list-group list-group-flush mb-3">';
                                res.teachers.forEach(function (t) {
                                    teachersHtml += '<li class="list-group-item px-0 py-1 d-flex justify-content-between align-items-center">' +
                                        '<span>' + $('<div>').text(t.name).html() + '</span>' +
                                        (t.email ? '<span class="text-muted small">' + $('<div>').text(t.email).html() + '</span>' : '') +
                                        '</li>';
                                });
                                teachersHtml += '</ul>';
                            }

                            if (res.student_count && res.student_count > 0) {
                                teachersHtml += '<div class="alert alert-info py-2 px-3 mb-0"><i class="fas fa-user-graduate me-1"></i> <strong>' + res.student_count + '</strong> student(s) are currently enrolled in this course.</div>';
                            }

                            $('#assignedDetailsList').html(teachersHtml);
                        } else {
                            $('#deleteConfirmSection').hide();
                            $('#confirmDeleteBtn').hide();
                            $('#deleteErrorSection').show().text((res && res.message) ? res.message : 'Failed to delete course.');
                        }
                    },
                    error: function (xhr, status, err) {
                        $('#deleteConfirmSection').hide();
                        $('#confirmDeleteBtn').hide();
                        var msg = 'An error occurred while communicating with the server.';
                        if (xhr && xhr.responseText) {
                            msg += ' (' + xhr.status + ': ' + xhr.responseText.substring(0, 200) + ')';
                        }
                        $('#deleteErrorSection').show().text(msg);
                    }
                });
            });
    });
</script>

<!-- Delete Course Modal -->
<div class="modal fade" id="deleteCourseModal" tabindex="-1" aria-labelledby="deleteCourseModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border-radius: 14px; border: none; box-shadow: 0 20px 40px rgba(0,0,0,0.15);">
            <div class="modal-header" style="border-bottom: 1px solid #e2e8f0;">
                <h5 class="modal-title" id="deleteCourseModalLabel"><i class="fas fa-trash-alt text-danger me-2"></i>Delete Course</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="deleteConfirmSection">
                    <p class="mb-2">Are you sure you want to delete this course?</p>
                    <div class="p-3 rounded" style="background: #f8fafc; border: 1px solid #e2e8f0;">
                        <strong id="deleteCourseTargetName"></strong>
                    </div>
                    <p class="text-danger small mt-2 mb-0"><i class="fas fa-exclamation-triangle me-1"></i>This action cannot be undone.</p>
                </div>

                <div id="deleteAssignedSection" style="display: none;">
                    <div class="alert alert-warning d-flex align-items-start gap-2 mb-3">
                        <i class="fas fa-exclamation-circle mt-1 fs-5"></i>
                        <div>
                            <strong>Cannot Delete Course</strong>
                            <div class="small">This course is currently assigned and cannot be deleted until all assignments are removed.</div>
                        </div>
                    </div>
                    <div id="assignedCourseDetails" class="p-3 rounded mb-3" style="background: #f8fafc; border: 1px solid #e2e8f0;"></div>
                    <div id="assignedDetailsList"></div>
                </div>

                <div id="deleteErrorSection" class="alert alert-danger mb-0" style="display: none;"></div>
            </div>
            <div class="modal-footer" style="border-top: 1px solid #e2e8f0;">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-danger" id="confirmDeleteBtn"><i class="fas fa-trash-alt"></i> Delete Course</button>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>