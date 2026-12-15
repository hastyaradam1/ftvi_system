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
                </div>
            </div>
        </div>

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

