<?php

// Start session
session_start();

// Ensure correct local time display (set to Baghdad / UTC+3)
date_default_timezone_set('Asia/Baghdad');

// Check if the user is logged in and is a student
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

function settings_column_exists(mysqli $conn, string $column_name): bool
{
    $escaped_column = $conn->real_escape_string($column_name);
    $check_result = $conn->query("SHOW COLUMNS FROM settings LIKE '{$escaped_column}'");
    if (!$check_result) {
        return false;
    }

    $column_exists = $check_result->num_rows > 0;
    $check_result->close();

    return $column_exists;
}

function ensure_feedback_stage_columns(mysqli $conn): void
{
    $required_columns = [
        'student_feedback_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_feedback_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_feedback_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_feedback_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_certificate_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_certificate_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => 'student_feedback_results_stage1_visible'
        ],
        'student_certificate_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_certificate_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => 'student_feedback_results_stage2_visible'
        ],
        'student_conditional_pass_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_conditional_pass_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ]
    ];

    foreach ($required_columns as $column_name => $config) {
        if (!settings_column_exists($conn, $column_name)) {
            $conn->query($config['alter']);

            if (!empty($config['legacy']) && settings_column_exists($conn, $config['legacy'])) {
                $conn->query("UPDATE settings SET `{$column_name}` = `{$config['legacy']}`");
            }
        }
    }
}

ensure_feedback_stage_columns($conn);

$student_feedback_stage_visibility = [
    1 => 1,
    2 => 1
];
$student_certificate_stage_visibility = [
    1 => 1,
    2 => 1
];
$student_conditional_pass_stage_visibility = [
    1 => 1,
    2 => 1
];

try {
    $student_certificate_stage1_column = settings_column_exists($conn, 'student_certificate_stage1_visible')
        ? 'student_certificate_stage1_visible'
        : (settings_column_exists($conn, 'student_feedback_results_stage1_visible') ? 'student_feedback_results_stage1_visible' : null);
    $student_certificate_stage2_column = settings_column_exists($conn, 'student_certificate_stage2_visible')
        ? 'student_certificate_stage2_visible'
        : (settings_column_exists($conn, 'student_feedback_results_stage2_visible') ? 'student_feedback_results_stage2_visible' : null);

    $settings_sql = "SELECT "
        . (settings_column_exists($conn, 'student_feedback_stage1_visible') ? "student_feedback_stage1_visible" : "1")
        . " AS student_feedback_stage1_visible, "
        . (settings_column_exists($conn, 'student_feedback_stage2_visible') ? "student_feedback_stage2_visible" : "1")
        . " AS student_feedback_stage2_visible, "
        . ($student_certificate_stage1_column !== null ? $student_certificate_stage1_column : "1")
        . " AS student_certificate_stage1_visible, "
        . ($student_certificate_stage2_column !== null ? $student_certificate_stage2_column : "1")
        . " AS student_certificate_stage2_visible, "
        . (settings_column_exists($conn, 'student_conditional_pass_stage1_visible') ? "student_conditional_pass_stage1_visible" : "1")
        . " AS student_conditional_pass_stage1_visible, "
        . (settings_column_exists($conn, 'student_conditional_pass_stage2_visible') ? "student_conditional_pass_stage2_visible" : "1")
        . " AS student_conditional_pass_stage2_visible
        FROM settings
        LIMIT 1";

    $settings_stmt = $conn->prepare($settings_sql);
    if ($settings_stmt) {
        $settings_stmt->execute();
        $settings_row = $settings_stmt->get_result()->fetch_assoc();
        if ($settings_row) {
            $student_feedback_stage_visibility[1] = isset($settings_row['student_feedback_stage1_visible']) ? (int) $settings_row['student_feedback_stage1_visible'] : 1;
            $student_feedback_stage_visibility[2] = isset($settings_row['student_feedback_stage2_visible']) ? (int) $settings_row['student_feedback_stage2_visible'] : 1;
            $student_certificate_stage_visibility[1] = isset($settings_row['student_certificate_stage1_visible']) ? (int) $settings_row['student_certificate_stage1_visible'] : 1;
            $student_certificate_stage_visibility[2] = isset($settings_row['student_certificate_stage2_visible']) ? (int) $settings_row['student_certificate_stage2_visible'] : 1;
            $student_conditional_pass_stage_visibility[1] = isset($settings_row['student_conditional_pass_stage1_visible']) ? (int) $settings_row['student_conditional_pass_stage1_visible'] : 1;
            $student_conditional_pass_stage_visibility[2] = isset($settings_row['student_conditional_pass_stage2_visible']) ? (int) $settings_row['student_conditional_pass_stage2_visible'] : 1;
        }
        $settings_stmt->close();
    }
} catch (Exception $e) {
    $student_feedback_stage_visibility = [
        1 => 1,
        2 => 1
    ];
    $student_certificate_stage_visibility = [
        1 => 1,
        2 => 1
    ];
    $student_conditional_pass_stage_visibility = [
        1 => 1,
        2 => 1
    ];
}

// Enable error reporting for debugging
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    // Fetch student id, name, department and stage
    $user_id = $_SESSION['user_id'];

    $stmt = $conn->prepare("SELECT student_id, full_name, show_certificate, department_id, stage FROM students WHERE user_id = ?");
    if (!$stmt) {
        throw new Exception("SQL Error: " . $conn->error);
    }
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($student_id, $full_name, $show_certificate, $student_department_id, $student_stage_id);
    $stmt->fetch();
    $stmt->close();

    $student_name = htmlspecialchars($full_name);

    // Ensure department and stage are numeric (stage is a simple number like 1)
    $student_department_id = ($student_department_id !== null && $student_department_id !== '') ? intval($student_department_id) : null;
    $student_stage_id = ($student_stage_id !== null && $student_stage_id !== '') ? intval($student_stage_id) : null;

    // If a notification "Done" button is clicked, record per-user read
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['notification_id'])) {
        $notification_id = intval($_POST['notification_id']);
        // Insert a per-user read record. Requires a `notification_reads` table:
        // CREATE TABLE notification_reads (notification_id INT, user_id INT, read_at DATETIME, PRIMARY KEY(notification_id,user_id));
        $ins = $conn->prepare("INSERT INTO notification_reads (notification_id, user_id, read_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE read_at = NOW()");
        if ($ins) {
            $ins->bind_param("ii", $notification_id, $user_id);
            $ins->execute();
            $ins->close();
        } else {
            // Fallback: `notification_reads` table missing — no per-user read tracking available.
            // Previously this updated `notifications.is_read`, but that column was removed from the schema.
            // We leave a no-op here to avoid SQL errors.
        }
        // Redirect to prevent form resubmission
        header("Location: student_dashboard.php");
        exit();
    }

    // Fetch notifications applicable to this student (by user, department, stage), unread and not expired
    $notifications = [];
                // Use 0 as wildcard for NULL department/stage when binding
                $dept_param = ($student_department_id !== null) ? intval($student_department_id) : 0;
                $stage_param = ($student_stage_id !== null) ? intval($student_stage_id) : 0;

                // Handle "Mark all" action to mark all matching notifications as read for this user
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_all_notifications'])) {
                    // Insert per-user read rows for all matching notifications. Uses `notification_reads` table.
                    $mark_all_sql = "INSERT IGNORE INTO notification_reads (notification_id, user_id, read_at)
                                      SELECT notification_id, ?, NOW() FROM notifications
                                      WHERE (expires_at IS NULL OR expires_at > NOW())
                                      AND (
                                         (department_id IS NULL OR department_id = ? OR ? = 0)
                                         AND (stage_id IS NULL OR stage_id = ? OR ? = 0)
                                      )";
                    $ustmt = $conn->prepare($mark_all_sql);
                    if ($ustmt) {
                        $ustmt->bind_param("iiiii", $user_id, $dept_param, $dept_param, $stage_param, $stage_param);
                        $ustmt->execute();
                        $ustmt->close();
                    } else {
                        // Fallback: update notifications table if notification_reads doesn't exist
                        $update_sql = "UPDATE notifications SET is_read = 1
                                       WHERE is_read = 0
                                       AND (expires_at IS NULL OR expires_at > NOW())
                                       AND (
                                           (department_id IS NULL OR department_id = ? OR ? = 0)
                                           AND (stage_id IS NULL OR stage_id = ? OR ? = 0)
                                       )";
                        $fallback = $conn->prepare($update_sql);
                        if ($fallback) {
                            $fallback->bind_param("iiii", $dept_param, $dept_param, $stage_param, $stage_param);
                            $fallback->execute();
                            $fallback->close();
                        }
                    }
                    header("Location: student_dashboard.php");
                    exit();
                }

                // Select notifications that the current user hasn't read yet.
                // If `notification_reads` table exists include per-notification read_count and LEFT JOIN to exclude reads for this user.
                $notif_sql = '';
                $reads_table_exists = false;
                try {
                    $check = $conn->query("SHOW TABLES LIKE 'notification_reads'");
                    if ($check && $check->num_rows > 0) {
                        $reads_table_exists = true;
                    }
                    if ($check) $check->close();
                } catch (Exception $e) {
                    $reads_table_exists = false;
                }

                if ($reads_table_exists) {
                    // note: n.user_id is the creator/author (admin) of the notification, not the intended student recipient
                    $notif_sql = "SELECT n.notification_id, n.user_id AS creator_user_id, n.type, n.title, n.message, n.link, n.created_at, n.department_id, n.stage_id,
                                         (SELECT COUNT(*) FROM notification_reads nr_all WHERE nr_all.notification_id = n.notification_id) AS read_count
                                  FROM notifications n
                                  LEFT JOIN notification_reads nr ON n.notification_id = nr.notification_id AND nr.user_id = ?
                                  WHERE nr.user_id IS NULL
                                  AND (n.expires_at IS NULL OR n.expires_at > NOW())
                                  AND (
                                      (n.department_id IS NULL OR n.department_id = ? OR ? = 0)
                                      AND (n.stage_id IS NULL OR n.stage_id = ? OR ? = 0)
                                  )
                                  ORDER BY n.priority DESC, n.created_at DESC";
                } else {
                    // Fallback: select notifications without read_count and using LEFT JOIN on a non-existent table would fail
                          // fallback: select basic fields; alias creator_user_id to avoid confusion with recipient user id
                          $notif_sql = "SELECT n.notification_id, n.user_id AS creator_user_id, n.type, n.title, n.message, n.link, n.created_at, n.department_id, n.stage_id,
                                      0 AS read_count
                                  FROM notifications n
                                  WHERE (n.expires_at IS NULL OR n.expires_at > NOW())
                                  AND (
                                      (n.department_id IS NULL OR n.department_id = ? OR ? = 0)
                                      AND (n.stage_id IS NULL OR n.stage_id = ? OR ? = 0)
                                  )
                                  ORDER BY n.priority DESC, n.created_at DESC";
                }

                $stmt = $conn->prepare($notif_sql);
                if ($stmt) {
                        if ($reads_table_exists) {
                            // bind parameters: user_id, dept_param, dept_param, stage_param, stage_param
                            $stmt->bind_param("iiiii", $user_id, $dept_param, $dept_param, $stage_param, $stage_param);
                        } else {
                            // when reads table missing we don't pass user_id
                            $stmt->bind_param("iiii", $dept_param, $dept_param, $stage_param, $stage_param);
                        }
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $notifications = $result->fetch_all(MYSQLI_ASSOC);
                        $stmt->close();
                }

} catch (Exception $e) {
    // Handle errors gracefully
    $student_name = "Unknown";
    $last_warning = null;
    $personal_warnings = [];
    error_log($e->getMessage());
}

// Fetch the courses the student is enrolled in
$courses = [];
try {
    $course_stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE department_id = (SELECT department_id FROM students WHERE user_id = ?) and semester=2");
    $course_stmt->bind_param("i", $user_id);
    $course_stmt->execute();
    $course_result = $course_stmt->get_result();
    while ($row = $course_result->fetch_assoc()) {
        $courses[] = $row;
    }
    $course_stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

// Fetch all unique categories (Midterm, Daily Activities, Final)
$categories = ["Midterm", "Daily Activities", "Final"];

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
    <title>Student Dashboard</title>
    <!-- Font Awesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Google Fonts - Vazirmatn for RTL support -->
    <link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600;700&display=swap" rel="stylesheet">
</head>
<body>

<style>
    * {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
    }

    :root {
        --primary: #2563eb;
        --primary-light: #3b82f6;
        --primary-dark: #1e40af;
        --secondary: #64748b;
        --success: #10b981;
        --warning: #f59e0b;
        --danger: #ef4444;
        --info: #06b6d4;
        --gray-50: #f8fafc;
        --gray-100: #f1f5f9;
        --gray-200: #e2e8f0;
        --gray-300: #cbd5e1;
        --gray-400: #94a3b8;
        --gray-500: #64748b;
        --gray-600: #475569;
        --gray-700: #334155;
        --gray-800: #1e293b;
        --gray-900: #0f172a;
        --white: #ffffff;
        --border: #e2e8f0;
        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
        --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
    }

    body {
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', sans-serif;
        background: linear-gradient(135deg, #f5f7fa 0%, #e8ecf1 100%);
        min-height: 100vh;
        color: var(--gray-900);
        line-height: 1.6;
    }

    .student-dashboard {
        background: transparent;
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
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
        border-radius: 16px;
        padding: 48px 40px;
        margin-bottom: 32px;
        box-shadow: var(--shadow-xl);
        color: var(--white);
        position: relative;
        overflow: hidden;
    }

    .dashboard-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
        animation: pulse 15s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 0.3; }
    }

    .dashboard-header-content {
        position: relative;
        z-index: 1;
    }

    .dashboard-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        margin-bottom: 12px;
        letter-spacing: -0.025em;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .dashboard-header .subtitle {
        font-size: 1.125rem;
        display: flex;
        align-items: center;
        gap: 24px;
        flex-wrap: wrap;
        opacity: 0.95;
    }

    .notification-bell {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: var(--white);
        background: rgba(255,255,255,0.08);
        padding: 8px 12px;
        border-radius: 999px;
        text-decoration: none;
    }

    .notification-bell:hover { background: rgba(255,255,255,0.12); }

    .notif-badge {
        background: var(--danger);
        color: var(--white);
        min-width: 20px;
        height: 20px;
        padding: 0 6px;
        border-radius: 999px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.75rem;
        font-weight: 700;
    }

    .dashboard-header .subtitle span {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .dashboard-header .subtitle i {
        font-size: 1rem;
    }

    /* Warning Sections */
    .warnings-container {
        margin-bottom: 32px;
    }

    .warning-card {
        background: var(--white);
        border-radius: 12px;
        padding: 24px;
        margin-bottom: 16px;
        box-shadow: var(--shadow-md);
        border-left: 4px solid;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
        animation: slideIn 0.3s ease-out;
    }

    @keyframes slideIn {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .warning-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-lg);
    }

    .warning-card.broadcast {
        border-left-color: var(--warning);
        background: linear-gradient(135deg, #fff7ed 0%, #ffffff 100%);
    }

    .warning-card.personal {
        border-left-color: var(--danger);
        background: linear-gradient(135deg, #fef2f2 0%, #ffffff 100%);
    }

    .warning-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 12px;
        gap: 16px;
    }

    .warning-title {
        font-size: 1.25rem;
        font-weight: 600;
        color: var(--gray-900);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 12px;
        flex: 1;
    }

    .warning-title i {
        font-size: 1.125rem;
        color: var(--warning);
    }

    .warning-card.personal .warning-title i {
        color: var(--danger);
    }

    .warning-description {
        font-size: 1rem;
        color: var(--gray-700);
        margin: 0;
        line-height: 1.6;
    }

    .warning-card[style*="direction: rtl"] {
        direction: rtl;
        font-family: 'Vazirmatn', sans-serif;
    }

    .warning-actions {
        margin-top: 16px;
        display: flex;
        justify-content: flex-end;
        gap: 12px;
    }

    .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        padding: 10px 20px;
        font-size: 0.9375rem;
        font-weight: 500;
        border: none;
        border-radius: 8px;
        cursor: pointer;
        transition: all 0.2s ease;
        text-decoration: none;
        line-height: 1.5;
    }

    .btn-success {
        background: var(--success);
        color: var(--white);
    }

    .btn-success:hover {
        background: #059669;
        transform: translateY(-1px);
        box-shadow: var(--shadow-md);
    }

    .btn-success:active {
        transform: translateY(0);
    }

    /* Features Section */
    .features-container {
        background: var(--white);
        border-radius: 16px;
        padding: 40px;
        box-shadow: var(--shadow-lg);
        margin-bottom: 32px;
    }

    .section-title {
        font-size: 1.75rem;
        font-weight: 700;
        color: var(--gray-900);
        margin-bottom: 32px;
        padding-bottom: 16px;
        border-bottom: 3px solid var(--border);
        display: flex;
        align-items: center;
        gap: 12px;
        letter-spacing: -0.025em;
    }

    .section-title i {
        color: var(--primary);
        font-size: 1.5rem;
    }

    .features-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
        gap: 24px;
    }

    .feature-card {
        background: var(--white);
        border: 2px solid var(--border);
        border-radius: 12px;
        padding: 28px;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        text-decoration: none;
        color: inherit;
        display: block;
        position: relative;
        overflow: hidden;
    }

    .feature-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: var(--primary);
        transform: scaleX(0);
        transform-origin: left;
        transition: transform 0.3s ease;
    }

    .feature-card:hover {
        border-color: var(--primary);
        box-shadow: var(--shadow-lg);
        transform: translateY(-4px);
        text-decoration: none;
        color: inherit;
    }

    .feature-card:hover::before {
        transform: scaleX(1);
    }

    .feature-icon-wrapper {
        display: flex;
        align-items: center;
        margin-bottom: 20px;
        gap: 16px;
    }

    .feature-icon {
        width: 56px;
        height: 56px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
        color: var(--white);
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-light) 100%);
        flex-shrink: 0;
        box-shadow: var(--shadow-md);
        transition: transform 0.3s ease;
    }

    .feature-card:hover .feature-icon {
        transform: scale(1.1) rotate(5deg);
    }

    .feature-card.profile .feature-icon {
        background: linear-gradient(135deg, #7c3aed 0%, #a855f7 100%);
    }

    .feature-card.documents .feature-icon {
        background: linear-gradient(135deg, var(--info) 0%, #0891b2 100%);
    }

    .feature-card.certificate .feature-icon {
        background: linear-gradient(135deg, var(--success) 0%, #059669 100%);
    }

    .feature-card.grades .feature-icon {
        background: linear-gradient(135deg, var(--warning) 0%, #d97706 100%);
    }

    .feature-card.conditional-pass .feature-icon {
        background: linear-gradient(135deg, #8b5cf6 0%, #6366f1 100%);
    }

    .feature-title {
        font-size: 1.125rem;
        font-weight: 600;
        color: var(--gray-900);
        margin-bottom: 8px;
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .feature-description {
        font-size: 0.9375rem;
        color: var(--gray-600);
        margin: 0;
        line-height: 1.6;
    }

    .feature-arrow {
        position: absolute;
        top: 24px;
        right: 24px;
        color: var(--gray-400);
        font-size: 1.25rem;
        transition: all 0.3s ease;
    }

    .feature-card:hover .feature-arrow {
        color: var(--primary);
        transform: translateX(4px);
    }

    /* Responsive Design */
    @media (max-width: 1024px) {
        .dashboard-wrapper {
            padding: 30px 20px;
        }

        .features-grid {
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 20px;
        }
    }

    @media (max-width: 768px) {
        .dashboard-wrapper {
            padding: 20px 15px;
        }

        .dashboard-header {
            padding: 32px 24px;
        }

        .dashboard-header h1 {
            font-size: 1.875rem;
        }

        .dashboard-header .subtitle {
            font-size: 0.9375rem;
            gap: 16px;
        }

        .features-container {
            padding: 24px 20px;
        }

        .section-title {
            font-size: 1.5rem;
        }

        .features-grid {
            grid-template-columns: 1fr;
            gap: 16px;
        }

        .feature-card {
            padding: 24px;
        }

        .warning-card {
            padding: 20px;
        }

        .warning-title {
            font-size: 1.125rem;
        }

        .warning-description {
            font-size: 0.9375rem;
        }
    }

    @media (max-width: 480px) {
        .dashboard-header h1 {
            font-size: 1.5rem;
        }

        .dashboard-header .subtitle {
            flex-direction: column;
            align-items: flex-start;
            gap: 8px;
        }

        .feature-icon-wrapper {
            flex-direction: column;
            align-items: flex-start;
        }

        .warning-header {
            flex-direction: column;
        }
    }

    @media (min-width: 1400px) {
        .dashboard-wrapper {
            padding: 50px 40px;
        }
    }

    /* Loading animation for cards */
    @keyframes fadeInUp {
        from {
            opacity: 0;
            transform: translateY(20px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .feature-card {
        animation: fadeInUp 0.5s ease-out backwards;
    }

    .feature-card:nth-child(1) { animation-delay: 0.1s; }
    .feature-card:nth-child(2) { animation-delay: 0.2s; }
    .feature-card:nth-child(3) { animation-delay: 0.3s; }
    .feature-card:nth-child(4) { animation-delay: 0.4s; }
</style>

<div class="student-dashboard">
    <div class="dashboard-wrapper">
        <!-- Header Section -->
        <div class="dashboard-header">
            <div class="dashboard-header-content">
                <h1><i class="fas fa-graduation-cap"></i> Welcome, <?php echo $student_name; ?></h1>
                <div class="subtitle">
                    <span><i class="fas fa-calendar-alt"></i> <?php echo date('l, F j, Y'); ?></span>
                    <span><i class="fas fa-clock"></i> <?php echo date('h:i A'); ?></span>
                    <?php $unread_count = !empty($notifications) ? count($notifications) : 0; ?>
                    <a href="#notifications" class="notification-bell" title="Notifications">
                        <i class="fas fa-bell"></i>
                        <?php if ($unread_count > 0): ?>
                            <span class="notif-badge"><?php echo $unread_count; ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </div>
        </div>

        <!-- Notification Detail Modal -->
        <div id="notifModal" class="notif-modal" aria-hidden="true">
            <div class="notif-modal-overlay" data-close="true"></div>
            <div class="notif-modal-panel" role="dialog" aria-modal="true" aria-labelledby="notifModalTitle">
                <button class="notif-modal-close" aria-label="Close">&times;</button>

                <div class="notif-modal-header">
                    <div class="notif-modal-icon"><i class="fas fa-bell"></i></div>
                    <div class="notif-modal-title-wrap">
                        <h3 id="notifModalTitle">Notification</h3>
                        <div id="notifModalMeta" class="notif-modal-meta"></div>
                    </div>
                    <div id="notifModalType" class="notif-type" style="display:none;"></div>
                </div>

                <div id="notifModalBody" class="notif-modal-body"></div>

                <div class="notif-modal-footer">
                    <div class="spacer"></div>
                    <a id="notifModalLink" href="#" target="_blank" class="btn" style="display:none;">Open link</a>
                    <button type="button" id="notifModalCancel" class="btn">Close</button>
                    <button type="button" id="notifModalDone" class="btn btn-success">Done</button>
                </div>
            </div>
        </div>

        <!-- Notifications dropdown (anchored under bell) -->
        <style>
            .notif-dropdown { position: absolute; display: none; background: #fff; border-radius: 10px; box-shadow: 0 12px 40px rgba(13,38,59,0.2); min-width: 320px; max-width: 420px; max-height: 60vh; overflow:auto; z-index:2147483647; transform-origin: top right; transition: transform 160ms ease, opacity 160ms ease; opacity:0; }
            .notif-dropdown.open { display: block; opacity:1; transform: translateY(0) scale(1); }
            .notif-header { display:flex; align-items:center; justify-content:space-between; padding:12px 14px; border-bottom:1px solid var(--border); background:#fff; border-top-left-radius:10px; border-top-right-radius:10px; }
            .notif-header .title { font-weight:700; color:var(--gray-900); display:flex; gap:8px; align-items:center; }
            .notif-header .actions { display:flex; gap:8px; align-items:center; }
            .notif-header .mark-all { background:transparent; border:1px solid var(--border); padding:6px 10px; border-radius:8px; cursor:pointer; color:var(--gray-700); }
            .notif-body { padding:8px; }
            .notif-dropdown .empty { padding: 20px; color: var(--gray-600); text-align:center; }
            .notif-item { padding: 12px 14px; border-bottom: 1px solid var(--border); display:block; background:#fff; }
            .notif-item:last-child { border-bottom: none; }
            .notif-item.personal { background: linear-gradient(90deg, rgba(254,242,242,0.6), rgba(255,255,255,0)); }
            .notif-item.broadcast { background: linear-gradient(90deg, rgba(255,247,237,0.6), rgba(255,255,255,0)); }
            .notif-item .row { display:flex; align-items:flex-start; gap:10px; }
            .notif-item .icon { width:36px; height:36px; border-radius:8px; background:var(--primary); color:#fff; display:flex; align-items:center; justify-content:center; font-size:14px; flex-shrink:0; }
            .notif-item .content { flex:1; min-width:0; overflow:hidden; }
            .notif-item .title { font-weight:600; color:var(--gray-900); margin-bottom:4px; }
            .notif-item .title { display:flex; align-items:center; justify-content:space-between; gap:8px; }
            .notif-item .title .title-text { flex:1; }
            .notif-type { font-size:0.75rem; padding:4px 8px; border-radius:999px; font-weight:700; text-transform:capitalize; white-space:nowrap; }
            .notif-type.warning { background:var(--warning); color:#fff; }
            .notif-type.info { background:var(--info); color:#fff; }
            .notif-type.alert { background:var(--danger); color:#fff; }
            .notif-type.broadcast { background:var(--primary); color:#fff; }
            .notif-item .msg { color:var(--gray-700); font-size:0.95rem; margin-bottom:6px; overflow:hidden; display:-webkit-box; -webkit-box-orient:vertical; -webkit-line-clamp:3; text-overflow:ellipsis; white-space:normal; word-break:break-word; }
            .notif-item .meta { font-size:0.8rem; color:var(--gray-500); }
            .notif-actions { margin-top:8px; display:flex; gap:8px; justify-content:flex-start; }
            .notif-actions .btn { padding:6px 10px; font-size:0.8125rem; border-radius:6px; }
            .notif-header .mark-all { padding:6px 8px; font-size:0.8125rem; }
            .notif-caret { position:absolute; width:12px; height:12px; transform: rotate(45deg); background: #fff; box-shadow: -3px -3px 8px rgba(0,0,0,0.05); }
            /* custom scrollbar */
            .notif-dropdown::-webkit-scrollbar { width:10px; }
            .notif-dropdown::-webkit-scrollbar-thumb { background: linear-gradient(180deg,#e2e8f0,#cbd5e1); border-radius:10px; }

            /* Modal for notification details */
            .notif-modal { position: fixed; inset: 0; display: none; align-items: center; justify-content: center; z-index:2147483650; }
            .notif-modal.open { display: flex; }
            .notif-modal-overlay { position: absolute; inset: 0; background: rgba(15,23,42,0.55); backdrop-filter: blur(2px); }
            .notif-modal-panel { position: relative; background: #fff; border-radius: 12px; width: min(720px, 96%); max-height: 80vh; box-shadow: var(--shadow-xl); padding:14px; direction: rtl; font-family: 'Vazirmatn', sans-serif; transform-origin: center top; transform: translateY(-8px) scale(0.98); opacity:0; transition: transform 220ms cubic-bezier(.2,.9,.2,1), opacity 220ms ease; display:flex; flex-direction:column; }
            .notif-modal.open .notif-modal-panel { transform: translateY(0) scale(1); opacity:1; }
            .notif-modal-header { display:flex; align-items:center; gap:12px; padding:6px 4px 12px 4px; border-bottom:1px solid var(--border); }
            .notif-modal-icon { width:44px; height:44px; border-radius:10px; background:linear-gradient(135deg,var(--primary),var(--primary-light)); color:#fff; display:flex; align-items:center; justify-content:center; font-size:18px; flex-shrink:0; }
            .notif-modal-title-wrap { display:flex; flex-direction:column; gap:4px; }
            .notif-modal-panel h3 { margin:0; font-size:1.125rem; color:var(--gray-900); }
            .notif-modal-body { color:var(--gray-700); font-size:0.975rem; margin:12px 0; white-space:pre-wrap; word-break:break-word; overflow-wrap:break-word; hyphens:auto; flex:1; overflow:auto; }
            .notif-modal-meta { font-size:0.85rem; color:var(--gray-500); }
            .notif-type { font-size:0.75rem; padding:6px 10px; border-radius:999px; font-weight:700; text-transform:capitalize; white-space:nowrap; }
            .notif-modal-footer { display:flex; gap:12px; align-items:center; padding-top:12px; justify-content:center; }
            .notif-modal-footer .spacer { display:none; }
            .notif-modal-close { position:absolute; left:12px; top:10px; background:#fff; border:1px solid var(--border); width:42px; height:42px; border-radius:10px; display:flex; align-items:center; justify-content:center; font-size:1.25rem; color:var(--gray-700); box-shadow: var(--shadow-sm); cursor:pointer; transition: transform 0.12s ease, box-shadow 0.12s ease; }
            .notif-modal-close:hover { transform: scale(1.04); box-shadow: var(--shadow-md); }
            .notif-modal .btn { padding:8px 14px; font-size:0.95rem; border-radius:8px; }
        </style>

        <div id="notifDropdown" class="notif-dropdown" aria-hidden="true">
            <div class="notif-header">
                <div class="title"><i class="fas fa-bell"></i> Notifications</div>
                <div class="actions">
                    <form method="POST" style="display:inline;">
                        <input type="hidden" name="mark_all_notifications" value="1">
                        <button type="submit" class="mark-all">Mark all read</button>
                    </form>
                </div>
            </div>
            <div class="notif-body">
            <?php if (!empty($notifications)): ?>
                <?php foreach ($notifications as $notif): ?>
                    <?php
                        $is_targeted = (isset($notif['department_id']) && $notif['department_id'] !== null) || (isset($notif['stage_id']) && $notif['stage_id'] !== null);
                        $type_raw = isset($notif['type']) ? $notif['type'] : 'info';
                        $type_class = preg_replace('/[^a-z0-9_-]/i', '', $type_raw);
                        $type_label = htmlspecialchars(ucfirst($type_raw));
                    ?>
                    <div class="notif-item <?php echo ($is_targeted ? 'personal' : 'broadcast'); ?>" dir="rtl" style="font-family: 'Vazirmatn', sans-serif;">
                        <div class="row">
                            <div class="icon"><?php echo ($type_raw === 'warning' ? '<i class="fas fa-exclamation"></i>' : '<i class="fas fa-info"></i>'); ?></div>
                            <div class="content">
                                <div class="title"><span class="title-text"><?php echo htmlspecialchars($notif['title']); ?></span><span class="notif-type <?php echo $type_class; ?>"><?php echo $type_label; ?></span></div>
                                <div class="msg"><?php echo htmlspecialchars($notif['message']); ?></div>
                                <?php $created_label = htmlspecialchars(date('M j, H:i', strtotime($notif['created_at']))); $read_count = isset($notif['read_count']) ? intval($notif['read_count']) : 0; ?>
                                <div class="meta"><?php echo $created_label; ?></div>
                                <div class="notif-actions">
                                    <button type="button" class="btn btn-open" 
                                        data-notif-id="<?php echo intval($notif['notification_id']); ?>"
                                        data-title="<?php echo htmlspecialchars($notif['title'], ENT_QUOTES); ?>"
                                        data-message="<?php echo htmlspecialchars($notif['message'], ENT_QUOTES); ?>"
                                        data-link="<?php echo htmlspecialchars($notif['link'], ENT_QUOTES); ?>"
                                        data-created="<?php echo htmlspecialchars($notif['created_at'], ENT_QUOTES); ?>"
                                        data-read-count="<?php echo intval($notif['read_count']); ?>"
                                    >Open</button>
                                    <form method="POST" style="display:inline;">
                                        <input type="hidden" name="notification_id" value="<?php echo $notif['notification_id']; ?>">
                                        <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> Done</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="empty">No notifications.</div>
            <?php endif; ?>
            </div>
        </div>

    <script>
        (function(){
            var bell = document.querySelector('.notification-bell');
            var dropdown = document.getElementById('notifDropdown');
            if (!bell || !dropdown) return;

            // attach dropdown to body so it's not clipped
            if (dropdown.parentNode !== document.body) document.body.appendChild(dropdown);

            function openDropdown(){
                var rect = bell.getBoundingClientRect();
                var top = rect.bottom + window.scrollY + 8;

                // Attach and show dropdown briefly to measure size
                if (dropdown.parentNode !== document.body) document.body.appendChild(dropdown);
                dropdown.classList.add('open');
                dropdown.style.top = top + 'px';

                // compute desired left so the dropdown's right edge aligns with bell's right edge
                var ddWidth = dropdown.offsetWidth || dropdown.getBoundingClientRect().width || 320;
                var desiredLeft = rect.right + window.scrollX - ddWidth;

                // clamp to viewport with 8px margin
                var minLeft = 8 + window.scrollX;
                var maxLeft = Math.max(minLeft, window.innerWidth - ddWidth - 8 + window.scrollX);
                var finalLeft = Math.min(Math.max(desiredLeft, minLeft), maxLeft);

                dropdown.style.left = finalLeft + 'px';
                dropdown.style.right = 'auto';

                dropdown.setAttribute('aria-hidden','false');
                // small entrance animation
                dropdown.style.transform = 'translateY(-6px) scale(0.98)';
                setTimeout(function(){ dropdown.style.transform = ''; }, 10);
            }

            function closeDropdown(){
                dropdown.classList.remove('open');
                dropdown.setAttribute('aria-hidden','true');
            }

            bell.addEventListener('click', function(e){ e.preventDefault(); if (dropdown.classList.contains('open')) closeDropdown(); else openDropdown(); });

            document.addEventListener('click', function(e){ if (!dropdown.contains(e.target) && !bell.contains(e.target)) closeDropdown(); });
            document.addEventListener('keydown', function(e){ if (e.key === 'Escape') closeDropdown(); });
            window.addEventListener('resize', function(){ if (dropdown.classList.contains('open')) closeDropdown(); });

            // Modal logic for Open button
            var modal = document.getElementById('notifModal');
            var modalTitle = document.getElementById('notifModalTitle');
            var modalBody = document.getElementById('notifModalBody');
            var modalMeta = document.getElementById('notifModalMeta');
            var modalType = document.getElementById('notifModalType');
            var modalLink = document.getElementById('notifModalLink');
            var modalDone = document.getElementById('notifModalDone');
            var modalCancel = document.getElementById('notifModalCancel');

            function openModal(data){
                modalTitle.textContent = data.title || 'Notification';
                modalBody.textContent = data.message || '';
                var createdText = data.created ? (new Date(data.created)).toLocaleString() : '';
                var readText = (data.read_count && parseInt(data.read_count,10) > 0) ? (' • Read by ' + parseInt(data.read_count,10) + ' students') : '';
                modalMeta.textContent = createdText;
                // type badge
                if (data.type) {
                    modalType.textContent = data.type.charAt(0).toUpperCase() + data.type.slice(1);
                    modalType.className = 'notif-type ' + (data.type.replace(/[^a-z0-9_-]/ig,'') || 'info');
                    modalType.style.display = 'inline-block';
                } else {
                    modalType.style.display = 'none';
                }
                if (data.link) { modalLink.href = data.link; modalLink.style.display = 'inline-flex'; } else { modalLink.style.display = 'none'; }
                modal.dataset.notifId = data.id || '';
                modal.classList.add('open');
                modal.setAttribute('aria-hidden','false');
                // focus for accessibility
                modal.querySelector('.notif-modal-panel').focus && modal.querySelector('.notif-modal-panel').focus();
            }

            function closeModal(){
                modal.classList.remove('open');
                modal.setAttribute('aria-hidden','true');
                delete modal.dataset.notifId;
            }

            // Delegate open buttons — close dropdown first, then open modal
            document.addEventListener('click', function(e){
                var btn = e.target.closest('.btn-open');
                if (!btn) return;
                e.preventDefault();
                // close the dropdown panel if open
                try { closeDropdown(); } catch (err) { /* ignore */ }
                var data = {
                    id: btn.getAttribute('data-notif-id'),
                    title: btn.getAttribute('data-title'),
                    message: btn.getAttribute('data-message'),
                    link: btn.getAttribute('data-link'),
                    created: btn.getAttribute('data-created'),
                    type: btn.getAttribute('data-type'),
                    read_count: btn.getAttribute('data-read-count')
                };
                openModal(data);
            });

            // Close modal handlers
            modal.addEventListener('click', function(e){ if (e.target.matches('[data-close]') || e.target.classList.contains('notif-modal-overlay')) closeModal(); });
            document.querySelector('.notif-modal-close').addEventListener('click', closeModal);
            if (modalCancel) modalCancel.addEventListener('click', closeModal);
            document.addEventListener('keydown', function(e){ if (e.key === 'Escape' && modal.classList.contains('open')) closeModal(); });

            // Modal Done -> submit mark-as-read via POST form
            modalDone.addEventListener('click', function(){
                var nid = modal.dataset.notifId;
                if (!nid) return closeModal();
                var form = document.createElement('form');
                form.method = 'POST';
                form.style.display = 'none';
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'notification_id'; input.value = nid;
                form.appendChild(input);
                document.body.appendChild(form);
                form.submit();
            });
        })();
    </script>

        <!-- Features Section -->
        <div class="features-container">
            <h2 class="section-title">
                <i class="fas fa-th-large"></i>
                Dashboard Menu
            </h2>
            
            <div class="features-grid">
                <!-- View Profile -->
                <a href="view_profile.php" class="feature-card profile">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-user-circle"></i>
                        </div>
                        <h5 class="feature-title">View Profile</h5>
                    </div>
                    <p class="feature-description">Check your personal and academic details, update information, and manage your account settings.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>

                <!-- Upload Documents -->
                <a href="upload_documents.php" class="feature-card documents">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-file-upload"></i>
                        </div>
                        <h5 class="feature-title">Upload Documents</h5>
                    </div>
                    <p class="feature-description">Submit required documents for verification and academic record processing.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>

                <!-- My Certificate -->
                <?php if (isset($student_certificate_stage_visibility[$student_stage_id]) && (int) $student_certificate_stage_visibility[$student_stage_id] === 1): ?>
                <a href="student_certificate.php" class="feature-card certificate">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-certificate"></i>
                        </div>
                        <h5 class="feature-title">My Certificate</h5>
                    </div>

                    <p class="feature-description">View, download, and print your official academic certificate and grades.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>
                <?php endif; ?>

                <!-- Moodle - Course Lectures -->
                <a href="/moodle/student.php" class="feature-card moodle">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-book-open"></i>
                        </div>
                        <h5 class="feature-title">Moodle - Course Lectures</h5>
                    </div>
                    <p class="feature-description">Open Moodle to view your course lectures, materials, and resources.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>

                <!-- Course Feedback -->
                <?php if (isset($student_feedback_stage_visibility[$student_stage_id]) && (int) $student_feedback_stage_visibility[$student_stage_id] === 1): ?>
                <a href="std_feedback.php" class="feature-card feedback">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-comments"></i>
                        </div>
                        <h5 class="feature-title">Course Feedback</h5>
                    </div>
                    <p class="feature-description">Provide feedback for your courses and instructors. Your input helps improve teaching quality.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>
                <?php endif; ?>

                <!-- Conditional Pass -->
                <?php if (isset($student_conditional_pass_stage_visibility[$student_stage_id]) && (int) $student_conditional_pass_stage_visibility[$student_stage_id] === 1): ?>
                <a href="student_conditioned_grade.php" class="feature-card conditional-pass">
                    <div class="feature-icon-wrapper">
                        <div class="feature-icon">
                            <i class="fas fa-check-circle"></i>
                        </div>
                        <h5 class="feature-title">Conditional Pass</h5>
                    </div>
                    <p class="feature-description">View your conditional pass results and academic progress.</p>
                    <i class="fas fa-arrow-right feature-arrow"></i>
                </a>
                <?php endif; ?>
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

