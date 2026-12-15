<?php

// Enable error reporting for debugging (remove in production)
error_reporting(E_ALL);
ini_set('display_errors', 0);  // Set to 0 for production
ini_set('log_errors', 1);

// Start session
session_start();

// Check if the user is logged in and is a Teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Check if database connection is available
if (!isset($conn) || $conn->connect_error) {
    die("Database connection error. Please contact administrator.");
}

$is_teacher_show_feedback = 0;
try {
    $settings_stmt = $conn->prepare("SELECT is_teacher_show_feedback FROM settings LIMIT 1");
    if ($settings_stmt) {
        if ($settings_stmt->execute()) {
            $settings_row = $settings_stmt->get_result()->fetch_assoc();
            $is_teacher_show_feedback = isset($settings_row['is_teacher_show_feedback']) ? (int) $settings_row['is_teacher_show_feedback'] : 0;
        }
        $settings_stmt->close();
    }
} catch (mysqli_sql_exception $e) {
    $is_teacher_show_feedback = 0;
}

// Fetch the logged-in user's username
$user_id = $_SESSION['user_id'];
$username = "Teacher"; // Default fallback

$stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
if ($stmt) {
    $stmt->bind_param("i", $user_id);
    if ($stmt->execute()) {
        $stmt->bind_result($username);
        $stmt->fetch();
    }
    $stmt->close();
}

// Check if the teacher is a department head (can be head of multiple departments)
$departments_headed = [];

try {
    $head_check_stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ? ORDER BY department_name");
    if ($head_check_stmt) {
        $head_check_stmt->bind_param("i", $user_id);
        if ($head_check_stmt->execute()) {
            $head_result = $head_check_stmt->get_result();
            if ($head_result) {
                while ($head_row = $head_result->fetch_assoc()) {
                    $departments_headed[] = [
                        'department_id' => $head_row['department_id'],
                        'department_name' => $head_row['department_name']
                    ];
                }
            }
        }
        $head_check_stmt->close();
    }
} catch (mysqli_sql_exception $e) {
    // Table doesn't exist or different structure - silently continue
}

$is_department_head = count($departments_headed) > 0;

// Fetch teacher statistics
$stats = [
    'total_courses' => 0,
    'total_students' => 0,
    'total_grades' => 0,
    'today_attendance' => 0
];

// Get teacher_id from users/teachers relationship
$teacher_id = null;
try {
    $teacher_stmt = $conn->prepare("SELECT teacher_id FROM teachers WHERE user_id = ?");
    if ($teacher_stmt) {
        $teacher_stmt->bind_param("i", $user_id);
        if ($teacher_stmt->execute()) {
            $teacher_result = $teacher_stmt->get_result();
            if ($teacher_result && $teacher_row = $teacher_result->fetch_assoc()) {
                $teacher_id = $teacher_row['teacher_id'];
            }
        }
        $teacher_stmt->close();
    }
} catch (mysqli_sql_exception $e) {
    // Table doesn't exist or error - continue without teacher_id
}

// Fetch total courses assigned to this teacher
if ($teacher_id) {
    try {
        $course_stmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) as total FROM teacher_courses WHERE teacher_id = ?");
        if ($course_stmt) {
            $course_stmt->bind_param("i", $teacher_id);
            if ($course_stmt->execute()) {
                $course_result = $course_stmt->get_result();
                if ($course_result && $course_row = $course_result->fetch_assoc()) {
                    $stats['total_courses'] = $course_row['total'];
                }
            }
            $course_stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Table doesn't exist, try alternative
    }

    // Alternative 1: courses table with teacher_id
    if ($stats['total_courses'] == 0) {
        try {
            $course_stmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) as total FROM courses WHERE teacher_id = ?");
            if ($course_stmt) {
                $course_stmt->bind_param("i", $teacher_id);
                if ($course_stmt->execute()) {
                    $course_result = $course_stmt->get_result();
                    if ($course_result && $course_row = $course_result->fetch_assoc()) {
                        $stats['total_courses'] = $course_row['total'];
                    }
                }
                $course_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }

    // Alternative 2: courses linked through attendance table
    if ($stats['total_courses'] == 0) {
        try {
            $course_stmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) as total FROM attendance WHERE teacher_id = ?");
            if ($course_stmt) {
                $course_stmt->bind_param("i", $teacher_id);
                if ($course_stmt->execute()) {
                    $course_result = $course_stmt->get_result();
                    if ($course_result && $course_row = $course_result->fetch_assoc()) {
                        $stats['total_courses'] = $course_row['total'];
                    }
                }
                $course_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }

    // Alternative 3: courses linked through attendance using user_id instead
    if ($stats['total_courses'] == 0) {
        try {
            $course_stmt = $conn->prepare("
                SELECT COUNT(DISTINCT a.course_id) as total 
                FROM attendance a
                JOIN teachers t ON a.teacher_id = t.teacher_id
                WHERE t.user_id = ?
            ");
            if ($course_stmt) {
                $course_stmt->bind_param("i", $user_id);
                if ($course_stmt->execute()) {
                    $course_result = $course_stmt->get_result();
                    if ($course_result && $course_row = $course_result->fetch_assoc()) {
                        $stats['total_courses'] = $course_row['total'];
                    }
                }
                $course_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }

    // Alternative 4: courses table with user_id directly
    if ($stats['total_courses'] == 0) {
        try {
            $course_stmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) as total FROM courses WHERE user_id = ?");
            if ($course_stmt) {
                $course_stmt->bind_param("i", $user_id);
                if ($course_stmt->execute()) {
                    $course_result = $course_stmt->get_result();
                    if ($course_result && $course_row = $course_result->fetch_assoc()) {
                        $stats['total_courses'] = $course_row['total'];
                    }
                }
                $course_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }

    // Fetch total students (students enrolled in teacher's courses)
    try {
        $student_stmt = $conn->prepare("
            SELECT COUNT(DISTINCT s.student_id) as total 
            FROM students s
            JOIN student_courses sc ON s.student_id = sc.student_id
            JOIN teacher_courses tc ON sc.course_id = tc.course_id
            WHERE tc.teacher_id = ?
        ");
        if ($student_stmt) {
            $student_stmt->bind_param("i", $teacher_id);
            if ($student_stmt->execute()) {
                $student_result = $student_stmt->get_result();
                if ($student_result && $student_row = $student_result->fetch_assoc()) {
                    $stats['total_students'] = $student_row['total'];
                }
            }
            $student_stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Table doesn't exist, try alternative
    }

    // Alternative for students - try different table structures
    if ($stats['total_students'] == 0) {
        try {
            $student_stmt = $conn->prepare("
                SELECT COUNT(DISTINCT a.student_id) as total 
                FROM attendance a
                WHERE a.teacher_id = ?
            ");
            if ($student_stmt) {
                $student_stmt->bind_param("i", $teacher_id);
                if ($student_stmt->execute()) {
                    $student_result = $student_stmt->get_result();
                    if ($student_result && $student_row = $student_result->fetch_assoc()) {
                        $stats['total_students'] = $student_row['total'];
                    }
                }
                $student_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }

    // Today's attendance records
    $today = date('Y-m-d');
    try {
        $attendance_stmt = $conn->prepare("SELECT COUNT(*) as total FROM attendance WHERE teacher_id = ? AND attendance_date = ?");
        if ($attendance_stmt) {
            $attendance_stmt->bind_param("is", $teacher_id, $today);
            if ($attendance_stmt->execute()) {
                $attendance_result = $attendance_stmt->get_result();
                if ($attendance_result && $attendance_row = $attendance_result->fetch_assoc()) {
                    $stats['today_attendance'] = $attendance_row['total'];
                }
            }
            $attendance_stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Table doesn't exist or different structure
    }

    // Alternative attendance tables
    if ($stats['today_attendance'] == 0) {
        try {
            $attendance_stmt = $conn->prepare("SELECT COUNT(*) as total FROM teacher_attendance WHERE teacher_id = ? AND attendance_date = ?");
            if ($attendance_stmt) {
                $attendance_stmt->bind_param("is", $user_id, $today);
                if ($attendance_stmt->execute()) {
                    $attendance_result = $attendance_stmt->get_result();
                    if ($attendance_result && $attendance_row = $attendance_result->fetch_assoc()) {
                        $stats['today_attendance'] = $attendance_row['total'];
                    }
                }
                $attendance_stmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            // Table doesn't exist or different structure
        }
    }
}

// Fetch pending incoming documents count for teacher / department head
$pending_incoming_docs_count = 0;
$user_doc_depts = [];

if (!empty($departments_headed)) {
    foreach ($departments_headed as $dept) {
        if (!empty($dept['department_id'])) {
            $user_doc_depts[] = (string) $dept['department_id'];
        }
    }
}

try {
    $res_t = $conn->query("SHOW COLUMNS FROM teachers LIKE 'department_id'");
    if ($res_t && $res_t->num_rows > 0) {
        $stmt_td = $conn->prepare("SELECT department_id FROM teachers WHERE user_id = ?");
        if ($stmt_td) {
            $stmt_td->bind_param("i", $user_id);
            if ($stmt_td->execute()) {
                $res_td = $stmt_td->get_result();
                while ($r = $res_td->fetch_assoc()) {
                    if (!empty($r['department_id'])) {
                        $user_doc_depts[] = (string) $r['department_id'];
                    }
                }
            }
            $stmt_td->close();
        }
    }
} catch (mysqli_sql_exception $e) {
    // Ignore error
}
$user_doc_depts = array_values(array_unique($user_doc_depts));

try {
    $chk_table = $conn->query("SHOW TABLES LIKE 'unit_documents'");
    if ($chk_table && $chk_table->num_rows > 0 && !empty($user_doc_depts)) {
        $statuses_map = [];
        $res_st = $conn->query("SHOW TABLES LIKE 'unit_document_status'");
        if ($res_st && $res_st->num_rows > 0) {
            $st_query = $conn->query("SELECT document_id, department_id, status FROM unit_document_status");
            if ($st_query) {
                while ($st = $st_query->fetch_assoc()) {
                    $statuses_map[$st['document_id']][$st['department_id']] = $st['status'];
                }
            }
        }

        $res_in_docs = $conn->query("SELECT id, sender_id, target_departments FROM unit_documents WHERE sender_id != " . (int) $user_id);
        if ($res_in_docs) {
            while ($doc_row = $res_in_docs->fetch_assoc()) {
                $targets = json_decode($doc_row['target_departments'], true);
                if (!is_array($targets)) {
                    $targets = [];
                }
                $str_targets = array_map('strval', $targets);

                $intersect = array_intersect($user_doc_depts, $str_targets);
                if (in_array('all', $str_targets) || !empty($intersect)) {
                    $target_dept_to_check = !empty($intersect) ? reset($intersect) : reset($user_doc_depts);
                    $doc_status = $statuses_map[$doc_row['id']][$target_dept_to_check] ?? 'pending';
                    if ($doc_status === 'pending') {
                        $pending_incoming_docs_count++;
                    }
                }
            }
        }
    }
} catch (mysqli_sql_exception $e) {
    $pending_incoming_docs_count = 0;
}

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
    <title>Teacher Dashboard</title>
    <!-- Font Awesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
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
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', sans-serif;
            background: var(--gray-50);
        }

        .teacher-dashboard {
            background: var(--gray-50);
            min-height: 100vh;
            padding: 0;
        }

        .dashboard-wrapper {
            max-width: 1400px;
            margin: 0 auto;
            padding: 40px 30px;
        }

        /* Header Section */
        .dashboard-header {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 40px;
            margin-bottom: 30px;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1);
        }

        .dashboard-header h1 {
            color: var(--gray-900);
            font-size: 2rem;
            font-weight: 600;
            margin-bottom: 12px;
            letter-spacing: -0.025em;
        }

        .dashboard-header .subtitle {
            color: var(--gray-600);
            font-size: 0.9375rem;
            display: flex;
            align-items: center;
            gap: 24px;
            flex-wrap: wrap;
        }

        .dashboard-header .subtitle span {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Statistics Section */
        .stats-container {
            margin-bottom: 40px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 40px;
        }

        .stat-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 24px;
            transition: box-shadow 0.2s ease;
            position: relative;
        }

        .stat-card:hover {
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }

        .stat-card.primary {
            border-left: 4px solid var(--primary);
        }

        .stat-card.success {
            border-left: 4px solid var(--success);
        }

        .stat-card.warning {
            border-left: 4px solid var(--warning);
        }

        .stat-card.info {
            border-left: 4px solid var(--info);
        }

        .stat-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
        }

        .stat-content {
            flex: 1;
        }

        .stat-value {
            font-size: 2.25rem;
            font-weight: 700;
            color: var(--gray-900);
            margin-bottom: 4px;
            line-height: 1;
        }

        .stat-label {
            color: var(--gray-600);
            font-size: 0.875rem;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            color: var(--white);
            flex-shrink: 0;
        }

        .stat-card.primary .stat-icon {
            background-color: var(--primary);
        }

        .stat-card.success .stat-icon {
            background-color: var(--success);
        }

        .stat-card.warning .stat-icon {
            background-color: var(--warning);
        }

        .stat-card.info .stat-icon {
            background-color: var(--info);
        }

        /* Features Section */
        .features-container {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 40px;
            box-shadow: 0 1px 3px 0 rgba(0, 0, 0, 0.1);
        }

        .section-title {
            font-size: 1.5rem;
            font-weight: 600;
            color: var(--gray-900);
            margin-bottom: 32px;
            padding-bottom: 16px;
            border-bottom: 2px solid var(--border);
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .section-title i {
            color: var(--primary);
            font-size: 1.25rem;
        }

        .features-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
        }

        .feature-card {
            background: var(--white);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 24px;
            transition: all 0.2s ease;
            text-decoration: none;
            color: inherit;
            display: block;
            position: relative;
        }

        .feature-card:hover {
            border-color: var(--primary);
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            text-decoration: none;
            color: inherit;
        }

        .feature-card.disabled {
            opacity: 0.5;
            cursor: not-allowed;
            pointer-events: none;
            background: var(--gray-50);
        }

        .feature-icon-wrapper {
            display: flex;
            align-items: center;
            margin-bottom: 16px;
            gap: 12px;
        }

        .feature-icon {
            width: 40px;
            height: 40px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            color: var(--white);
            background-color: var(--primary);
            flex-shrink: 0;
        }

        .feature-card.profile .feature-icon {
            background-color: #7c3aed;
        }

        .feature-card.files .feature-icon {
            background-color: var(--info);
        }

        .feature-card.categories .feature-icon {
            background-color: var(--gray-600);
        }

        .feature-card.grades .feature-icon {
            background-color: var(--success);
        }

        .feature-card.manual-grade .feature-icon {
            background-color: var(--warning);
        }

        .feature-card.upload-grade .feature-icon {
            background-color: #ec4899;
        }

        .feature-card.take-attendance .feature-icon {
            background-color: var(--primary);
        }

        .feature-card.show-attendance .feature-icon {
            background-color: var(--info);
        }

        .feature-card.dept-attendance .feature-icon {
            background-color: var(--danger);
        }

        .feature-card.qa .feature-icon {
            background-color: #14b8a6;
        }

        .feature-card.scan .feature-icon {
            background-color: var(--warning);
        }

        .feature-card.view-lectures .feature-icon {
            background-color: #f59e0b;
        }

        .feature-card.theory-groups .feature-icon {
            background-color: #6366f1;
        }

        .feature-card.practice-groups .feature-icon {
            background-color: #0ea5e9;
        }

        .feature-title {
            font-size: 1rem;
            font-weight: 600;
            color: var(--gray-900);
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .feature-description {
            font-size: 0.875rem;
            color: var(--gray-600);
            margin: 0;
            line-height: 1.5;
        }

        .badge-new {
            position: absolute;
            top: 12px;
            right: 12px;
            background-color: var(--danger);
            color: var(--white);
            font-size: 0.625rem;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        /* Notification Popup Badge Number */
        .doc-count-badge {
            position: absolute;
            top: -10px;
            right: -10px;
            min-width: 26px;
            height: 26px;
            padding: 0 7px;
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            color: #ffffff;
            font-size: 0.8125rem;
            font-weight: 700;
            border-radius: 9999px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 12px rgba(220, 38, 38, 0.45), 0 0 0 3px #ffffff;
            z-index: 10;
            animation: doc-badge-pulse 2s infinite ease-in-out;
            letter-spacing: -0.02em;
        }

        @keyframes doc-badge-pulse {

            0%,
            100% {
                transform: scale(1);
                box-shadow: 0 4px 12px rgba(220, 38, 38, 0.45), 0 0 0 3px #ffffff;
            }

            50% {
                transform: scale(1.1);
                box-shadow: 0 6px 16px rgba(220, 38, 38, 0.65), 0 0 0 4px rgba(254, 202, 202, 0.8);
            }
        }

        /* Responsive Design */
        @media (max-width: 768px) {
            .dashboard-wrapper {
                padding: 20px 15px;
            }

            .dashboard-header {
                padding: 24px 20px;
            }

            .dashboard-header h1 {
                font-size: 1.5rem;
            }

            .features-container {
                padding: 24px 20px;
            }

            .stats-grid,
            .features-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .stat-card,
            .feature-card {
                padding: 20px;
            }
        }

        @media (min-width: 1400px) {
            .dashboard-wrapper {
                padding: 50px 40px;
            }
        }
    </style>

    <div class="teacher-dashboard">
        <div class="dashboard-wrapper">
            <!-- Header Section -->
            <div class="dashboard-header">
                <h1><?php echo htmlspecialchars($username); ?></h1>
                <div class="subtitle">
                    <span><i class="fas fa-calendar-alt"></i> <?php echo date('l, F j, Y'); ?></span>
                    <span><i class="fas fa-clock"></i> <?php echo date('h:i A'); ?></span>
                </div>
            </div>

            <!-- Statistics Cards -->
            <div class="stats-container">
                <div class="stats-grid">
                    <?php if ($is_department_head): ?>
                        <div class="stat-card info">
                            <div class="stat-header">
                                <div class="stat-content">
                                    <div class="stat-value"><?php echo count($departments_headed); ?></div>
                                    <div class="stat-label">Departments Headed</div>
                                </div>
                                <div class="stat-icon">
                                    <i class="fas fa-building"></i>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Features Section -->
                <div class="features-container">
                    <h2 class="section-title">
                        <i class="fas fa-th"></i>
                        Control Panel
                    </h2>

                    <div class="features-grid">
                        <!-- Profile Management -->
                        <a href="manage_profile.php" class="feature-card profile">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-user-cog"></i>
                                </div>
                                <h5 class="feature-title">Manage Profile</h5>
                            </div>
                            <p class="feature-description">Update personal information and account settings</p>
                        </a>

                        <!-- File Upload -->
                        <a href="upload_teacher_files.php" class="feature-card files">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-cloud-upload-alt"></i>
                                </div>
                                <h5 class="feature-title">Upload Files</h5>
                            </div>
                            <p class="feature-description">Upload documents and teaching materials</p>
                        </a>

                        <!-- Received & Outgoing Documents / Administration Hub -->
                        <a href="administration.php" class="feature-card profile">
                            <?php if ($pending_incoming_docs_count > 0): ?>
                                <span class="doc-count-badge"
                                    title="<?php echo $pending_incoming_docs_count; ?> new received document<?php echo $pending_incoming_docs_count > 1 ? 's' : ''; ?>">
                                    <?php echo $pending_incoming_docs_count > 99 ? '99+' : $pending_incoming_docs_count; ?>
                                </span>
                            <?php endif; ?>
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-file-invoice"></i>
                                </div>
                                <h5 class="feature-title">Documents & Administration</h5>
                            </div>
                            <p class="feature-description">Administrative letters, leaves, notices, and directives</p>
                        </a>

                        <?php if ($is_teacher_show_feedback === 1): ?>
                            <a href="teacher_feedback_results.php" class="feature-card qa">
                                <div class="feature-icon-wrapper">
                                    <div class="feature-icon">
                                        <i class="fas fa-comments"></i>
                                    </div>
                                    <h5 class="feature-title">Feedback Results</h5>
                                </div>
                                <p class="feature-description">Review student feedback, scores, and course comments</p>
                            </a>
                        <?php endif; ?>

                        <!-- Moodle Link -->
                        <a href="/moodle" class="feature-card moodle" target="_blank" rel="noopener noreferrer">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-chalkboard-teacher"></i>
                                </div>
                                <h5 class="feature-title">Moodle</h5>
                            </div>
                            <p class="feature-description">Open the Moodle LMS in a new tab</p>
                        </a>

                        <!-- Course Categories -->
                        <a href="manage_course_categories.php" onclick="return false;"
                            class="feature-card categories disabled">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-folder-tree"></i>
                                </div>
                                <h5 class="feature-title">Course Categories</h5>
                            </div>
                            <p class="feature-description">Organize and manage course categories</p>
                        </a>

                        <!-- Manage Grades -->
                        <a href="manage_grades.php" class="feature-card grades">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-chart-line"></i>
                                </div>
                                <h5 class="feature-title">Manage Grades</h5>
                            </div>
                            <p class="feature-description">View and manage student grade records</p>
                        </a>

                        <!-- Manual Grades -->
                        <a href="manual_grade.php" class="feature-card manual-grade">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-edit"></i>
                                </div>
                                <h5 class="feature-title">Manual Grades</h5>
                            </div>
                            <p class="feature-description">Enter student grades manually</p>
                        </a>

                        <!-- Upload Grades -->
                        <a href="upload_grades.php" class="feature-card upload-grade">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-file-upload"></i>
                                </div>
                                <h5 class="feature-title">Upload Grades</h5>
                            </div>
                            <p class="feature-description">Bulk upload grades from spreadsheet file</p>
                        </a>

                        <!-- Take Attendance -->
                        <a href="take_attendance.php" class="feature-card take-attendance">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-check-circle"></i>
                                </div>
                                <h5 class="feature-title">Take Attendance</h5>
                            </div>
                            <p class="feature-description">Record student attendance data</p>
                        </a>

                        <!-- Show Attendance -->
                        <a href="show_attendance.php" class="feature-card show-attendance">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-clipboard-list"></i>
                                </div>
                                <h5 class="feature-title">Show Attendance</h5>
                            </div>
                            <p class="feature-description">View attendance records and reports</p>
                        </a>

                        <!-- Edit Attendance (if head) -->
                        <?php if ($is_department_head): ?>
                            <?php foreach ($departments_headed as $dept): ?>
                                <a href="attendance_edit.php?department_id=<?php echo $dept['department_id']; ?>"
                                    class="feature-card show-attendance">
                                    <span class="badge-new">Dept Head</span>
                                    <div class="feature-icon-wrapper">
                                        <div class="feature-icon">
                                            <i class="fas fa-user-check"></i>
                                        </div>
                                        <h5 class="feature-title">Edit Attendance</h5>
                                    </div>
                                    <p class="feature-description">Department:
                                        <?php echo htmlspecialchars($dept['department_name']); ?></p>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <!-- Department Attendance (if head) -->
                        <?php if ($is_department_head): ?>
                            <?php foreach ($departments_headed as $dept): ?>
                                <a href="department_attendance.php?department_id=<?php echo $dept['department_id']; ?>"
                                    class="feature-card dept-attendance">
                                    <span class="badge-new">Dept Head</span>
                                    <div class="feature-icon-wrapper">
                                        <div class="feature-icon">
                                            <i class="fas fa-chalkboard-teacher"></i>
                                        </div>
                                        <h5 class="feature-title">Teachers Attendance</h5>
                                    </div>
                                    <p class="feature-description">Department:
                                        <?php echo htmlspecialchars($dept['department_name']); ?></p>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <!-- View Lectures (if head) -->
                        <?php if ($is_department_head): ?>
                            <?php foreach ($departments_headed as $dept): ?>
                                <a href="view_uploaded_lectures.php?department_id=<?php echo $dept['department_id']; ?>"
                                    class="feature-card view-lectures">
                                    <span class="badge-new">Dept Head</span>
                                    <div class="feature-icon-wrapper">
                                        <div class="feature-icon">
                                            <i class="fas fa-video"></i>
                                        </div>
                                        <h5 class="feature-title">View Lectures</h5>
                                    </div>
                                    <p class="feature-description">Department:
                                        <?php echo htmlspecialchars($dept['department_name']); ?></p>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <!-- Theoretical Groups (if head) -->
                        <?php if ($is_department_head): ?>
                            <?php foreach ($departments_headed as $dept): ?>
                                <a href="theory_group.php?department_id=<?php echo $dept['department_id']; ?>"
                                    class="feature-card theory-groups">
                                    <span class="badge-new">Dept Head</span>
                                    <div class="feature-icon-wrapper">
                                        <div class="feature-icon">
                                            <i class="fas fa-book-reader"></i>
                                        </div>
                                        <h5 class="feature-title">Theoretical Groups</h5>
                                    </div>
                                    <p class="feature-description">Department:
                                        <?php echo htmlspecialchars($dept['department_name']); ?></p>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <!-- Practical Groups (if head) -->
                        <?php if ($is_department_head): ?>
                            <?php foreach ($departments_headed as $dept): ?>
                                <a href="practice_group.php?department_id=<?php echo $dept['department_id']; ?>"
                                    class="feature-card practice-groups">
                                    <span class="badge-new">Dept Head</span>
                                    <div class="feature-icon-wrapper">
                                        <div class="feature-icon">
                                            <i class="fas fa-flask"></i>
                                        </div>
                                        <h5 class="feature-title">Practical Groups</h5>
                                    </div>
                                    <p class="feature-description">Department:
                                        <?php echo htmlspecialchars($dept['department_name']); ?></p>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <!-- Quality Assurance -->
                        <a href="teacher_qa.php" class="feature-card qa">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-award"></i>
                                </div>
                                <h5 class="feature-title">Quality Assurance</h5>
                            </div>
                            <p class="feature-description">Quality assurance reports and evaluations</p>
                        </a>

                        <!-- Participation Scan -->
                        <a href="qa_participation_scan.php" class="feature-card scan">
                            <div class="feature-icon-wrapper">
                                <div class="feature-icon">
                                    <i class="fas fa-qrcode"></i>
                                </div>
                                <h5 class="feature-title">Participation Scan</h5>
                            </div>
                            <p class="feature-description">Scan QR codes for student participation</p>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php
    if (file_exists('footer.php')) {
        include 'footer.php';
    } else {
        echo "<!-- footer.php not found -->";
    }
    ?>

</body>

</html>