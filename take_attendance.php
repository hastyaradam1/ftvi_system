<?php

// Start session
session_start();

// Check if the user is logged in as a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch teacher's assigned courses with department and year, filtered by semester
$user_id = $_SESSION['user_id'];
$courses = [];
// Default to semester 1 for initial load (Stage 1)
$selected_semester = isset($_POST['semester_selection']) ? intval($_POST['semester_selection']) : (isset($_GET['semester']) ? intval($_GET['semester']) : 1);

// Build query with semester filter
$course_query = "
    SELECT c.course_id, c.course_name, d.department_name, c.year, c.semester 
    FROM assign_teachers_courses a 
    JOIN courses c ON a.course_id = c.course_id 
    JOIN department d ON c.department_id = d.department_id
    WHERE a.teacher_id = (SELECT teacher_id FROM teachers WHERE user_id = ?) 
    AND c.semester = ?
    /* only include courses from the latest year for the course's department and semester */
    AND c.year = (
        SELECT MAX(year) FROM courses WHERE department_id = c.department_id AND semester = c.semester
    )
    ORDER BY d.department_name, c.course_name
";
$course_stmt = $conn->prepare($course_query);
$course_stmt->bind_param("ii", $user_id, $selected_semester);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Fetch students if a course is selected
$students = [];
$success = isset($_GET['success']) ? $_GET['success'] : "";
$error = isset($_GET['error']) ? $_GET['error'] : "";
$selected_group = "Theory A"; // Default group
$selected_stage = isset($_POST['stage_selection']) ? intval($_POST['stage_selection']) : 1; // Get selected stage (default to Stage 1)

// Check if this is an AJAX request for loading students
$is_ajax_request = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fetch_courses'])) {
    // Fetch courses based on semester
    $semester = intval($_POST['semester']);
    $course_query = "
        SELECT c.course_id, c.course_name, d.department_name, c.year, c.semester 
        FROM assign_teachers_courses a 
        JOIN courses c ON a.course_id = c.course_id 
        JOIN department d ON c.department_id = d.department_id
        WHERE a.teacher_id = (SELECT teacher_id FROM teachers WHERE user_id = ?) 
        AND c.semester = ?
        /* only include courses from the latest year for the course's department and semester */
        AND c.year = (
            SELECT MAX(year) FROM courses WHERE department_id = c.department_id AND semester = c.semester
        )
        ORDER BY d.department_name, c.course_name
    ";
    $course_stmt = $conn->prepare($course_query);
    $course_stmt->bind_param("ii", $user_id, $semester);
    $course_stmt->execute();
    $course_result = $course_stmt->get_result();
    $courses = [];
    while ($row = $course_result->fetch_assoc()) {
        $courses[] = $row;
    }
    $course_stmt->close();
    // Return JSON
    header('Content-Type: application/json');
    echo json_encode(['courses' => $courses]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['course_id'])) {
    $course_id = intval($_POST['course_id']);
    $selected_group = $_POST['group_selection'] ?? "Theory A"; // Default to Theory A
    $selected_stage = isset($_POST['stage_selection']) ? intval($_POST['stage_selection']) : 1; // Get selected stage (default to Stage 1)
    $selected_semester = isset($_POST['semester_selection']) ? intval($_POST['semester_selection']) : 1; // Get selected semester (default to 1 for Stage 1)

    // Extract only A, B, or C by removing "Theory " or "Practice "
    $group_value = str_replace(["Theory ", "Practice "], "", $selected_group);

    // Ensure the selected course belongs to the logged-in teacher
    $valid_course = false;
    foreach ($courses as $course) {
        if ($course['course_id'] == $course_id) {
            $valid_course = true;
            break;
        }
    }

    if ($valid_course) {
        // Check if stage column exists in students table
        $has_stage_column = false;
        try {
            $columns_check = $conn->query("SHOW COLUMNS FROM students LIKE 'stage'");
            if ($columns_check && $columns_check->num_rows > 0) {
                $has_stage_column = true;
            }
        } catch (Exception $e) {
            // Column doesn't exist or error checking
            $has_stage_column = false;
        }
        
        // Note: Semester is already filtered via course selection, so we only need to filter by stage if column exists
        if ($selected_group == "All Students") {
            // Fetch all students in the department, optionally filtered by stage
            if ($has_stage_column) {
                $query = "SELECT student_id, full_name FROM students 
                          WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                          AND stage = ? AND status = 'active' ORDER BY full_name ASC";
                $student_stmt = $conn->prepare($query);
                if ($student_stmt) {
                    $student_stmt->bind_param("ii", $course_id, $selected_stage);
                }
            } else {
                // Fallback: filter only by department if stage column doesn't exist
                $query = "SELECT student_id, full_name FROM students 
                          WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                          AND status = 'active' ORDER BY full_name ASC";
                $student_stmt = $conn->prepare($query);
                if ($student_stmt) {
                    $student_stmt->bind_param("i", $course_id);
                }
            }
        } else {
            // Determine which column to filter by, and optionally filter by stage
            if (strpos($selected_group, "Theory") !== false) {
                if ($has_stage_column) {
                    $query = "SELECT student_id, full_name FROM students 
                              WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                              AND theory_group = ? 
                              AND stage = ? AND status = 'active' ORDER BY full_name ASC";
                    $student_stmt = $conn->prepare($query);
                    if ($student_stmt) {
                        $student_stmt->bind_param("isi", $course_id, $group_value, $selected_stage);
                    }
                } else {
                    $query = "SELECT student_id, full_name FROM students 
                              WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                              AND theory_group = ? AND status = 'active' ORDER BY full_name ASC";
                    $student_stmt = $conn->prepare($query);
                    if ($student_stmt) {
                        $student_stmt->bind_param("is", $course_id, $group_value);
                    }
                }
            } else {
                if ($has_stage_column) {
                    $query = "SELECT student_id, full_name FROM students 
                              WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                              AND practice_group = ? 
                              AND stage = ? AND status = 'active' ORDER BY full_name ASC";
                    $student_stmt = $conn->prepare($query);
                    if ($student_stmt) {
                        $student_stmt->bind_param("isi", $course_id, $group_value, $selected_stage);
                    }
                } else {
                    $query = "SELECT student_id, full_name FROM students 
                              WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                              AND practice_group = ? AND status = 'active' ORDER BY full_name ASC";
                    $student_stmt = $conn->prepare($query);
                    if ($student_stmt) {
                        $student_stmt->bind_param("is", $course_id, $group_value);
                    }
                }
            }
        }

        // Execute and fetch students
        if ($student_stmt) {
            try {
                $student_stmt->execute();
                $student_result = $student_stmt->get_result();
                if ($student_result) {
                    while ($row = $student_result->fetch_assoc()) {
                        $students[] = $row;
                    }
                }
            } catch (Exception $e) {
                // Log error but don't break the page
                error_log("Error fetching students: " . $e->getMessage());
            }
            $student_stmt->close();
        }
    }
    
    // If this is an AJAX request, return JSON and exit
    if ($is_ajax_request) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'students' => $students,
            'count' => count($students),
            'course_id' => $course_id,
            'date' => $_POST['date'] ?? '',
            'time_from' => $_POST['time_from'] ?? '',
            'time_to' => $_POST['time_to'] ?? '',
            'stage_selection' => $selected_stage,
            'semester_selection' => $selected_semester
        ]);
        exit();
    }
}

// Get today's date for default selection
$today_date = date("Y-m-d");

// Include header and navbar with error checking
if (file_exists('header.php')) {
    include 'header.php';
} else {
    echo "<!-- header.php not found -->";
}

if (file_exists('navbar.php')) {
    include 'navbar.php';
} else {
    echo "<!-- navbar.php not found -->";
} 
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Take Attendance</title>
    <!-- Font Awesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>

<style>
    * {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
    }

    :root {
        --primary: #1e40af;
        --primary-light: #3b82f6;
        --primary-dark: #1e3a8a;
        --secondary: #475569;
        --success: #059669;
        --warning: #d97706;
        --danger: #dc2626;
        --info: #0284c7;
        --gray-50: #f8fafc;
        --gray-100: #f1f5f9;
        --gray-200: #e2e8f0;
        --gray-300: #cbd5e1;
        --gray-400: #94a3b8;
        --gray-600: #475569;
        --gray-700: #334155;
        --gray-800: #1e293b;
        --gray-900: #0f172a;
        --white: #ffffff;
        --border: #e2e8f0;
        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
    }

    body {
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', sans-serif;
        background: var(--gray-50);
        color: var(--gray-900);
        line-height: 1.6;
    }

    .attendance-container {
        min-height: 100vh;
        padding: 40px 20px;
        background: linear-gradient(135deg, var(--gray-50) 0%, #e0e7ff 100%);
    }

    .attendance-wrapper {
        max-width: 1200px;
        margin: 0 auto;
    }

    /* Header Section */
    .page-header {
        background: var(--white);
        border-radius: 12px;
        padding: 32px;
        margin-bottom: 30px;
        box-shadow: var(--shadow-md);
        border: 1px solid var(--border);
    }

    .page-header h1 {
        color: var(--gray-900);
        font-size: 2rem;
        font-weight: 700;
        margin-bottom: 8px;
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .page-header h1 i {
        color: var(--primary);
        font-size: 1.75rem;
    }

    .page-header .subtitle {
        color: var(--gray-600);
        font-size: 0.9375rem;
        margin: 0;
    }

    /* Alert Messages */
    .alert {
        border-radius: 8px;
        padding: 16px 20px;
        margin-bottom: 24px;
        border: none;
        box-shadow: var(--shadow-sm);
        display: flex;
        align-items: center;
        gap: 12px;
        font-weight: 500;
    }

    .alert-success {
        background: #d1fae5;
        color: #065f46;
    }

    .alert-danger {
        background: #fee2e2;
        color: #991b1b;
    }

    /* Form Card */
    .form-card {
        background: var(--white);
        border-radius: 12px;
        padding: 32px;
        margin-bottom: 30px;
        box-shadow: var(--shadow-md);
        border: 1px solid var(--border);
    }

    .form-card-title {
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
        margin-bottom: 24px;
        padding-bottom: 16px;
        border-bottom: 2px solid var(--border);
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .form-card-title i {
        color: var(--primary);
    }

    .form-group {
        margin-bottom: 24px;
    }

    .form-label {
        font-weight: 600;
        color: var(--gray-700);
        margin-bottom: 8px;
        font-size: 0.9375rem;
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .form-label i {
        color: var(--primary);
        font-size: 0.875rem;
    }

    .form-control,
    .form-select {
        border: 2px solid var(--border);
        border-radius: 8px;
        padding: 12px 16px;
        font-size: 0.9375rem;
        transition: all 0.2s ease;
        background: var(--white);
        color: var(--gray-900);
    }

    .form-control:focus,
    .form-select:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 3px rgba(30, 64, 175, 0.1);
        outline: none;
    }

    .form-control:hover,
    .form-select:hover {
        border-color: var(--gray-300);
    }

    /* Button Styles */
    .btn {
        border-radius: 8px;
        padding: 12px 24px;
        font-weight: 600;
        font-size: 0.9375rem;
        transition: all 0.2s ease;
        border: none;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
    }

    .btn-primary {
        background: var(--primary);
        color: var(--white);
    }

    .btn-primary:hover {
        background: var(--primary-dark);
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-success {
        background: var(--success);
        color: var(--white);
    }

    .btn-success:hover {
        background: #047857;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    /* Students Table Card */
    .students-card {
        background: var(--white);
        border-radius: 12px;
        padding: 32px;
        box-shadow: var(--shadow-md);
        border: 1px solid var(--border);
        overflow-x: auto;
    }

    .students-card-title {
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
        margin-bottom: 24px;
        padding-bottom: 16px;
        border-bottom: 2px solid var(--border);
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .students-card-title i {
        color: var(--success);
    }

    .table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        margin-bottom: 0;
    }

    .table thead {
        background: var(--gray-50);
    }

    .table thead th {
        padding: 16px;
        font-weight: 600;
        color: var(--gray-700);
        text-transform: uppercase;
        font-size: 0.8125rem;
        letter-spacing: 0.05em;
        border-bottom: 2px solid var(--border);
        white-space: nowrap;
    }

    .table tbody tr {
        transition: background-color 0.2s ease;
    }

    .table tbody tr:hover {
        background: var(--gray-50);
    }

    .table tbody td {
        padding: 16px;
        border-bottom: 1px solid var(--border);
        color: var(--gray-700);
        vertical-align: middle;
    }

    .table tbody tr:last-child td {
        border-bottom: none;
    }

    .table tbody td:first-child {
        font-weight: 500;
        color: var(--gray-900);
    }

    .table .form-select {
        min-width: 150px;
        margin: 0;
    }

    /* Form Grid Layout */
    .form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 20px;
    }

    .form-grid-full {
        grid-column: 1 / -1;
    }

    /* Info Badge */
    .info-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        background: var(--gray-100);
        color: var(--gray-700);
        border-radius: 6px;
        font-size: 0.8125rem;
        font-weight: 500;
        margin-top: 8px;
    }

    .info-badge i {
        color: var(--info);
    }

    /* Loading State */
    .loading {
        opacity: 0.6;
        pointer-events: none;
    }

    /* Responsive Design */
    @media (max-width: 768px) {
        .attendance-container {
            padding: 20px 15px;
        }

        .page-header,
        .form-card,
        .students-card {
            padding: 24px 20px;
        }

        .page-header h1 {
            font-size: 1.5rem;
        }

        .form-grid {
            grid-template-columns: 1fr;
        }

        .table {
            font-size: 0.875rem;
        }

        .table thead th,
        .table tbody td {
            padding: 12px 8px;
        }

        .btn {
            width: 100%;
            justify-content: center;
        }
    }

    @media (max-width: 480px) {
        .page-header h1 {
            font-size: 1.25rem;
        }

        .form-card-title,
        .students-card-title {
            font-size: 1.125rem;
        }

        .table {
            font-size: 0.8125rem;
        }
    }

    /* Print Styles */
    @media print {
        .attendance-container {
            background: white;
            padding: 0;
        }

        .form-card,
        .page-header {
            box-shadow: none;
            border: none;
        }

        .btn {
            display: none;
        }
    }
</style>

<div class="attendance-container">
    <div class="attendance-wrapper">
        <!-- Page Header -->
        <div class="page-header">
            <h1>
                <i class="fas fa-clipboard-check"></i>
                Take Attendance
            </h1>
            <p class="subtitle">Record and manage student attendance for your courses</p>
        </div>

        <!-- Display success or error messages -->
        <?php if (!empty($success)): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <?php echo htmlspecialchars($success); ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($error); ?>
            </div>
        <?php endif; ?>

        <!-- Attendance Form -->
        <div class="form-card">
            <h2 class="form-card-title">
                <i class="fas fa-calendar-alt"></i>
                Attendance Details
            </h2>
            <form method="POST" id="attendanceForm">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="date" class="form-label">
                            <i class="fas fa-calendar"></i>
                            Select Date
                        </label>
                        <input type="date" class="form-control" name="date" id="date" 
                               value="<?php echo isset($_POST['date']) ? htmlspecialchars($_POST['date']) : $today_date; ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="time_from" class="form-label">
                            <i class="fas fa-clock"></i>
                            From Time
                        </label>
                        <input type="time" class="form-control" name="time_from" id="time_from" 
                               value="<?php echo isset($_POST['time_from']) ? htmlspecialchars($_POST['time_from']) : '09:00'; ?>" 
                               max="14:00" min="09:00" required>
                    </div>

                    <div class="form-group">
                        <label for="time_to" class="form-label">
                            <i class="fas fa-clock"></i>
                            To Time
                        </label>
                        <input type="time" class="form-control" name="time_to" id="time_to" 
                               value="<?php echo isset($_POST['time_to']) ? htmlspecialchars($_POST['time_to']) : '12:00'; ?>" 
                               max="15:00" min="10:00" required>
                    </div>

                    <div class="form-group">
                        <label for="stage_selection" class="form-label">
                            <i class="fas fa-layer-group"></i>
                            Select Stage
                        </label>
                        <select class="form-select" name="stage_selection" id="stage_selection" required>
                                <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                                <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                            </select>
                    </div>

                    <div class="form-group">
                        <label for="semester_selection" class="form-label">
                            <i class="fas fa-book"></i>
                            Select Semester
                        </label>
                        <select class="form-select" name="semester_selection" id="semester_selection" required>
                            <!-- Options will be populated dynamically by JavaScript -->
                        </select>
                    </div>

                    <div class="form-group form-grid-full">
                        <label for="course_id" class="form-label">
                            <i class="fas fa-graduation-cap"></i>
                            Select Course
                        </label>
                        <select class="form-select" name="course_id" id="course_id" required>
                            <option value="" disabled selected>Select a Course</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['course_id']; ?>" 
                                    <?php echo (isset($_POST['course_id']) && $_POST['course_id'] == $course['course_id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_name'] . " (" . $course['department_name'] . " - " . $course['year'] . ")"); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group form-grid-full">
                        <label for="group_selection" class="form-label">
                            <i class="fas fa-users"></i>
                            Select Group
                        </label>
                        <select class="form-select" name="group_selection" id="group_selection">
                            <option value="Theory A" <?php echo ($selected_group == "Theory A") ? 'selected' : ''; ?>>Theory A</option>
                            <option value="Theory B" <?php echo ($selected_group == "Theory B") ? 'selected' : ''; ?>>Theory B</option>
                            <option value="Practice A" <?php echo ($selected_group == "Practice A") ? 'selected' : ''; ?>>Practice A</option>
                            <option value="Practice B" <?php echo ($selected_group == "Practice B") ? 'selected' : ''; ?>>Practice B</option>
                            <option value="Practice C" <?php echo ($selected_group == "Practice C") ? 'selected' : ''; ?>>Practice C</option>
                            <option value="All Students" <?php echo ($selected_group == "All Students") ? 'selected' : ''; ?>>All Students</option>
                        </select>
                        <span class="info-badge">
                            <i class="fas fa-info-circle"></i>
                            Select the group to load students
                        </span>
                    </div>
                </div>

                <div class="form-group" style="margin-top: 32px; margin-bottom: 0;">
                    <button type="button" id="loadStudentsBtn" class="btn btn-primary">
                        <i class="fas fa-search"></i>
                        Load Students
                    </button>
                </div>
            </form>
        </div>

        <!-- Students Attendance Table Container -->
        <div id="studentsContainer">
            <!-- Students Attendance Table (PHP rendered - for initial load) -->
            <?php if (!empty($students)): ?>
                <div class="students-card">
                <h2 class="students-card-title">
                    <i class="fas fa-user-graduate"></i>
                    Student Attendance (<?php echo count($students); ?> students)
                </h2>
                <form method="POST" action="submit_attendance.php">
                    <input type="hidden" name="course_id" value="<?php echo htmlspecialchars($_POST['course_id']); ?>">
                    <input type="hidden" name="date" value="<?php echo htmlspecialchars($_POST['date']); ?>">
                    <input type="hidden" name="time_from" value="<?php echo htmlspecialchars($_POST['time_from']); ?>">
                    <input type="hidden" name="time_to" value="<?php echo htmlspecialchars($_POST['time_to']); ?>">
                    <input type="hidden" name="stage_selection" value="<?php echo htmlspecialchars($selected_stage); ?>">
                    <input type="hidden" name="semester_selection" value="<?php echo htmlspecialchars($selected_semester); ?>">
                    
                    <div style="overflow-x: auto;">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th style="width: 60%;">Student Name</th>
                                    <th style="width: 40%;">Attendance Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $index => $student): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo htmlspecialchars($student['full_name']); ?></strong>
                                        </td>
                                        <td>
                                            <select name="attendance[<?php echo $student['student_id']; ?>]" class="form-select" required>
                                                <option value="Present" selected>Present</option>
                                                <option value="Absent">Absent</option>
                                                <option value="Late">Late</option>
                                                <option value="Excused">Excused</option>
                                            </select>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <div style="margin-top: 24px; display: flex; gap: 12px; flex-wrap: wrap;">
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i>
                            Submit Attendance
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('attendanceForm').reset();" style="background: var(--gray-600); color: var(--white);">
                            <i class="fas fa-redo"></i>
                            Reset Form
                        </button>
                    </div>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const stageSelect = document.getElementById('stage_selection');
    const semesterSelect = document.getElementById('semester_selection');
    const courseSelect = document.getElementById('course_id');
    const form = document.getElementById('attendanceForm');
    const loadStudentsBtn = document.getElementById('loadStudentsBtn');
    const studentsContainer = document.getElementById('studentsContainer');
    
        // Function to update semester options based on selected stage
        function updateSemesterOptions() {
            const selectedStage = parseInt(stageSelect.value);
            semesterSelect.innerHTML = ''; // Clear existing options

            // Compute semester start/end from stage (stage 1 -> semesters 1-2, stage 2 -> 3-4, etc.)
            const start = (selectedStage * 2) - 1;
            const end = selectedStage * 2;
            const semesters = [start, end];

            // Add semester options
            semesters.forEach(function(semester) {
                const option = document.createElement('option');
                option.value = semester;
                option.textContent = 'Semester ' + semester;
                semesterSelect.appendChild(option);
            });

            // Set default selection if available
            const defaultSemester = <?php echo $selected_semester; ?>;
            if (semesters.includes(defaultSemester)) {
                semesterSelect.value = defaultSemester;
            }
        }
    
    // Function to reload courses when semester changes
    function reloadCourses() {
        const selectedSemester = semesterSelect.value;
        if (!selectedSemester) return;
        
        // Show loading in course select
        courseSelect.innerHTML = '<option>Loading courses...</option>';
        courseSelect.disabled = true;
        
        // Clear students if loaded
        studentsContainer.innerHTML = '';
        
        // AJAX request to fetch courses
        const xhr = new XMLHttpRequest();
        xhr.open('POST', window.location.pathname, true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        
        xhr.onload = function() {
            courseSelect.disabled = false;
            if (xhr.status === 200) {
                try {
                    const response = JSON.parse(xhr.responseText);
                    updateCourseOptions(response.courses);
                } catch (e) {
                    console.error('Error parsing courses response:', e);
                    courseSelect.innerHTML = '<option value="" disabled>Error loading courses</option>';
                }
            } else {
                courseSelect.innerHTML = '<option value="" disabled>Error loading courses</option>';
            }
        };
        
        xhr.onerror = function() {
            courseSelect.disabled = false;
            courseSelect.innerHTML = '<option value="" disabled>Error loading courses</option>';
        };
        
        xhr.send('fetch_courses=1&semester=' + encodeURIComponent(selectedSemester));
    }
    
    // Function to update course options
    function updateCourseOptions(courses) {
        courseSelect.innerHTML = '<option value="" disabled selected>Select a Course</option>';
        courses.forEach(function(course) {
            const option = document.createElement('option');
            option.value = course.course_id;
            option.textContent = course.course_name + " (" + course.department_name + " - " + course.year + ")";
            courseSelect.appendChild(option);
        });
    }
    
    // Initialize semester options on page load
    updateSemesterOptions();
    
    // Update semester options when stage changes
    stageSelect.addEventListener('change', function() {
        updateSemesterOptions();
        reloadCourses();
    });
    
    // Reload courses when semester changes
    semesterSelect.addEventListener('change', reloadCourses);
    
    // Function to render students table
    function renderStudentsTable(data) {
        if (!data.students || data.students.length === 0) {
            studentsContainer.innerHTML = `
                <div class="students-card">
                    <div class="alert alert-warning" style="background: #fef3c7; color: #92400e; border: none;">
                        <i class="fas fa-exclamation-triangle"></i>
                        No students found for the selected criteria.
                    </div>
                </div>
            `;
            return;
        }

        let tableRows = '';
        data.students.forEach(function(student) {
            tableRows += `
                <tr>
                    <td>
                        <strong>${escapeHtml(student.full_name)}</strong>
                    </td>
                    <td>
                        <select name="attendance[${student.student_id}]" class="form-select" required>
                            <option value="Present" selected>Present</option>
                            <option value="Absent">Absent</option>
                            <option value="Late">Late</option>
                            <option value="Excused">Excused</option>
                        </select>
                    </td>
                </tr>
            `;
        });

        studentsContainer.innerHTML = `
            <div class="students-card">
                <h2 class="students-card-title">
                    <i class="fas fa-user-graduate"></i>
                    Student Attendance (${data.count} students)
                </h2>
                <form method="POST" action="submit_attendance.php">
                    <input type="hidden" name="course_id" value="${data.course_id}">
                    <input type="hidden" name="date" value="${escapeHtml(data.date)}">
                    <input type="hidden" name="time_from" value="${escapeHtml(data.time_from)}">
                    <input type="hidden" name="time_to" value="${escapeHtml(data.time_to)}">
                    <input type="hidden" name="stage_selection" value="${data.stage_selection}">
                    <input type="hidden" name="semester_selection" value="${data.semester_selection}">
                    
                    <div style="overflow-x: auto;">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th style="width: 60%;">Student Name</th>
                                    <th style="width: 40%;">Attendance Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${tableRows}
                            </tbody>
                        </table>
                    </div>
                    
                    <div style="margin-top: 24px; display: flex; gap: 12px; flex-wrap: wrap;">
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save"></i>
                            Submit Attendance
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="document.getElementById('attendanceForm').reset();" style="background: var(--gray-600); color: var(--white);">
                            <i class="fas fa-redo"></i>
                            Reset Form
                        </button>
                    </div>
                </form>
            </div>
        `;

        // Smooth scroll to students table
        studentsContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Function to escape HTML
    function escapeHtml(text) {
        const map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return text ? text.replace(/[&<>"']/g, m => map[m]) : '';
    }

    // Function to load students via AJAX
    function loadStudents() {
        // Validate form
        if (!form.checkValidity()) {
            form.reportValidity();
            return;
        }

        // Get form data
        const formData = new FormData(form);
        
        // Show loading state
        const originalBtnContent = loadStudentsBtn.innerHTML;
        loadStudentsBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading...';
        loadStudentsBtn.disabled = true;
        studentsContainer.innerHTML = '<div class="students-card"><div style="text-align: center; padding: 40px;"><i class="fas fa-spinner fa-spin" style="font-size: 2rem; color: var(--primary);"></i><p style="margin-top: 16px; color: var(--gray-600);">Loading students...</p></div></div>';

        // Make AJAX request
        const xhr = new XMLHttpRequest();
        xhr.open('POST', window.location.pathname, true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        
        xhr.onload = function() {
            loadStudentsBtn.innerHTML = originalBtnContent;
            loadStudentsBtn.disabled = false;

            if (xhr.status === 200) {
                try {
                    const response = JSON.parse(xhr.responseText);
                    if (response.success) {
                        renderStudentsTable(response);
                    } else {
                        studentsContainer.innerHTML = `
                            <div class="students-card">
                                <div class="alert alert-danger">
                                    <i class="fas fa-exclamation-circle"></i>
                                    Error loading students. Please try again.
                                </div>
                            </div>
                        `;
                    }
                } catch (e) {
                    console.error('Error parsing response:', e);
                    studentsContainer.innerHTML = `
                        <div class="students-card">
                            <div class="alert alert-danger">
                                <i class="fas fa-exclamation-circle"></i>
                                Error processing response. Please try again.
                            </div>
                        </div>
                    `;
                }
            } else {
                studentsContainer.innerHTML = `
                    <div class="students-card">
                        <div class="alert alert-danger">
                            <i class="fas fa-exclamation-circle"></i>
                            Server error. Please try again.
                        </div>
                    </div>
                `;
            }
        };

        xhr.onerror = function() {
            loadStudentsBtn.innerHTML = originalBtnContent;
            loadStudentsBtn.disabled = false;
            studentsContainer.innerHTML = `
                <div class="students-card">
                    <div class="alert alert-danger">
                        <i class="fas fa-exclamation-circle"></i>
                        Network error. Please check your connection and try again.
                    </div>
                </div>
            `;
        };

        xhr.send(formData);
    }

    // Add event listener to load students button
    loadStudentsBtn.addEventListener('click', loadStudents);

    // Also allow Enter key to trigger load (but prevent form submission)
    form.addEventListener('submit', function(e) {
        e.preventDefault();
        loadStudents();
    });
});
</script>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<?php 
if (file_exists('footer.php')) {
    include 'footer.php';
} else {
    echo "<!-- footer.php not found -->";
}
?>

</body>
</html>

