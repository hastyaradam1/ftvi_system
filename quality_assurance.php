<?php

// Start session
session_start();

// Check if the user is logged in and is a QA Manager (e.g., role_id = 7)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch the logged-in user's username
$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($username);
$stmt->fetch();
$stmt->close();

include 'header.php';
include 'navbar.php';
?>

<!-- Font Awesome for Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer" />

<style>
    * {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
    }

    :root {
        --qa-primary: #2563eb;
        --qa-primary-dark: #1e40af;
        --qa-primary-light: #3b82f6;
        --qa-secondary: #0ea5e9;
        --qa-accent: #06b6d4;
        --qa-success: #10b981;
        --qa-warning: #f59e0b;
        --qa-danger: #ef4444;
        --qa-gray-50: #f8fafc;
        --qa-gray-100: #f1f5f9;
        --qa-gray-200: #e2e8f0;
        --qa-gray-300: #cbd5e1;
        --qa-gray-400: #94a3b8;
        --qa-gray-500: #64748b;
        --qa-gray-600: #475569;
        --qa-gray-700: #334155;
        --qa-gray-800: #1e293b;
        --qa-gray-900: #0f172a;
        --qa-white: #ffffff;
        --qa-border: #e2e8f0;
        --qa-shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        --qa-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --qa-shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
        --qa-shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
    }

    body {
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', 'Fira Sans', 'Droid Sans', 'Helvetica Neue', sans-serif;
        background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 50%, #f0f9ff 100%);
        min-height: 100vh;
        color: var(--qa-gray-900);
        line-height: 1.6;
    }

    .qa-dashboard-container {
        max-width: 1600px;
        margin: 0 auto;
        padding: 2rem 1rem;
    }

    /* Scientific Header */
    .qa-header {
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);
        border-radius: 20px;
        padding: 3rem 2rem;
        margin-bottom: 3rem;
        color: var(--qa-white);
        box-shadow: var(--qa-shadow-xl);
        position: relative;
        overflow: hidden;
    }

    .qa-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -10%;
        width: 500px;
        height: 500px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);
        border-radius: 50%;
    }

    .qa-header::after {
        content: '';
        position: absolute;
        bottom: -30%;
        left: -5%;
        width: 400px;
        height: 400px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.08) 0%, transparent 70%);
        border-radius: 50%;
    }

    .qa-header-content {
        position: relative;
        z-index: 1;
        text-align: center;
    }

    .qa-header h1 {
        font-size: 2.75rem;
        font-weight: 700;
        margin-bottom: 0.75rem;
        text-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
        letter-spacing: -0.02em;
    }

    .qa-header .qa-subtitle {
        font-size: 1.125rem;
        font-weight: 400;
        opacity: 0.95;
        margin-bottom: 1rem;
    }

    .qa-header .qa-role-badge {
        display: inline-block;
        background: rgba(255, 255, 255, 0.2);
        backdrop-filter: blur(10px);
        padding: 0.5rem 1.25rem;
        border-radius: 50px;
        font-size: 0.875rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        border: 1px solid rgba(255, 255, 255, 0.3);
    }

    /* Scientific Grid Layout */
    .qa-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
        gap: 1.75rem;
        margin-bottom: 2rem;
    }

    /* Scientific Card Design */
    .qa-card {
        background: var(--qa-white);
        border-radius: 16px;
        padding: 2rem;
        text-decoration: none;
        color: inherit;
        display: flex;
        flex-direction: column;
        transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
        box-shadow: var(--qa-shadow);
        border: 1px solid var(--qa-border);
        position: relative;
        overflow: hidden;
        min-height: 200px;
    }

    .qa-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 5px;
        background: linear-gradient(90deg, var(--qa-primary) 0%, var(--qa-accent) 100%);
        transform: scaleX(0);
        transform-origin: left;
        transition: transform 0.4s cubic-bezier(0.4, 0, 0.2, 1);
    }

    .qa-card::after {
        content: '';
        position: absolute;
        top: 50%;
        left: 50%;
        width: 0;
        height: 0;
        background: radial-gradient(circle, rgba(37, 99, 235, 0.08) 0%, transparent 70%);
        border-radius: 50%;
        transform: translate(-50%, -50%);
        transition: width 0.6s ease, height 0.6s ease;
    }

    .qa-card:hover {
        transform: translateY(-8px) scale(1.02);
        box-shadow: var(--qa-shadow-xl);
        text-decoration: none;
        color: inherit;
        border-color: var(--qa-primary-light);
    }

    .qa-card:hover::before {
        transform: scaleX(1);
    }

    .qa-card:hover::after {
        width: 300px;
        height: 300px;
    }

    /* Card Icon */
    .qa-card-icon-wrapper {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 64px;
        height: 64px;
        border-radius: 14px;
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-secondary) 100%);
        margin-bottom: 1.5rem;
        position: relative;
        z-index: 1;
        transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
        box-shadow: var(--qa-shadow);
    }

    .qa-card:hover .qa-card-icon-wrapper {
        transform: scale(1.1) rotate(5deg);
        box-shadow: var(--qa-shadow-lg);
    }

    .qa-card-icon {
        font-size: 1.75rem;
        color: var(--qa-white);
    }

    /* Card Content */
    .qa-card-content {
        position: relative;
        z-index: 1;
        flex: 1;
        display: flex;
        flex-direction: column;
    }

    .qa-card-title {
        font-size: 1.25rem;
        font-weight: 700;
        color: var(--qa-gray-900);
        margin-bottom: 0.75rem;
        line-height: 1.3;
        transition: color 0.3s ease;
    }

    .qa-card:hover .qa-card-title {
        color: var(--qa-primary);
    }

    .qa-card-description {
        font-size: 0.9375rem;
        color: var(--qa-gray-600);
        line-height: 1.6;
        margin: 0;
    }

    /* Scientific Category Colors */
    .qa-card.management .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #8b5cf6 0%, #a78bfa 100%);
    }

    .qa-card.activities .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #06b6d4 0%, #22d3ee 100%);
    }

    .qa-card.events .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #10b981 0%, #34d399 100%);
    }

    .qa-card.statistics .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #f59e0b 0%, #fbbf24 100%);
    }

    .qa-card.types .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #ec4899 0%, #f472b6 100%);
    }

    .qa-card.feedback .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #14b8a6 0%, #5eead4 100%);
    }

    .qa-card.reports .qa-card-icon-wrapper {
        background: linear-gradient(135deg, #6366f1 0%, #818cf8 100%);
    }

    /* Responsive Design */
    @media (max-width: 1400px) {
        .qa-grid {
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 1.5rem;
        }
    }

    @media (max-width: 1200px) {
        .qa-grid {
            grid-template-columns: repeat(3, 1fr);
        }

        .qa-header h1 {
            font-size: 2.5rem;
        }
    }

    @media (max-width: 992px) {
        .qa-dashboard-container {
            padding: 1.5rem 1rem;
        }

        .qa-header {
            padding: 2.5rem 1.5rem;
            border-radius: 16px;
        }

        .qa-header h1 {
            font-size: 2.25rem;
        }

        .qa-grid {
            grid-template-columns: repeat(2, 1fr);
            gap: 1.25rem;
        }

        .qa-card {
            padding: 1.75rem;
            min-height: 180px;
        }
    }

    @media (max-width: 768px) {
        .qa-dashboard-container {
            padding: 1.25rem 0.75rem;
        }

        .qa-header {
            padding: 2rem 1.25rem;
            margin-bottom: 2rem;
            border-radius: 14px;
        }

        .qa-header h1 {
            font-size: 2rem;
        }

        .qa-header .qa-subtitle {
            font-size: 1rem;
        }

        .qa-grid {
            grid-template-columns: 1fr;
            gap: 1rem;
        }

        .qa-card {
            padding: 1.5rem;
            min-height: 160px;
        }

        .qa-card-icon-wrapper {
            width: 56px;
            height: 56px;
            margin-bottom: 1.25rem;
        }

        .qa-card-icon {
            font-size: 1.5rem;
        }

        .qa-card-title {
            font-size: 1.125rem;
        }

        .qa-card-description {
            font-size: 0.875rem;
        }
    }

    @media (max-width: 576px) {
        .qa-dashboard-container {
            padding: 1rem 0.5rem;
        }

        .qa-header {
            padding: 1.75rem 1rem;
            border-radius: 12px;
        }

        .qa-header h1 {
            font-size: 1.75rem;
        }

        .qa-header .qa-subtitle {
            font-size: 0.9375rem;
        }

        .qa-header .qa-role-badge {
            font-size: 0.75rem;
            padding: 0.4rem 1rem;
        }

        .qa-card {
            padding: 1.25rem;
            min-height: 150px;
        }

        .qa-card-icon-wrapper {
            width: 48px;
            height: 48px;
            margin-bottom: 1rem;
        }

        .qa-card-icon {
            font-size: 1.25rem;
        }

        .qa-card-title {
            font-size: 1rem;
            margin-bottom: 0.5rem;
        }

        .qa-card-description {
            font-size: 0.8125rem;
        }
    }

    @media (max-width: 400px) {
        .qa-header h1 {
            font-size: 1.5rem;
        }

        .qa-card {
            min-height: 140px;
        }
    }

    /* Print Styles */
    @media print {
        body {
            background: white;
        }

        .qa-header {
            background: var(--qa-primary);
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .qa-card {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid var(--qa-border);
            page-break-inside: avoid;
        }

        .qa-card:hover {
            transform: none;
        }
    }

    /* Accessibility */
    @media (prefers-reduced-motion: reduce) {
        *,
        *::before,
        *::after {
            animation-duration: 0.01ms !important;
            animation-iteration-count: 1 !important;
            transition-duration: 0.01ms !important;
        }
    }

    /* Focus States for Accessibility */
    .qa-card:focus {
        outline: 3px solid var(--qa-primary);
        outline-offset: 2px;
    }

    .qa-card:focus:not(:focus-visible) {
        outline: none;
    }
</style>

<div class="qa-dashboard-container">
    <!-- Scientific Header -->
    <div class="qa-header">
        <div class="qa-header-content">
            <h1>Welcome, <?php echo htmlspecialchars($username); ?></h1>
            <p class="qa-subtitle">Quality Assurance Management System</p>
            <span class="qa-role-badge">QA Manager Panel</span>
        </div>
    </div>

    <!-- Scientific Grid Layout -->
    <div class="qa-grid">
        <!-- Manage Teachers' QA Activities -->
        <a href="manage_teacher_qa.php" class="qa-card management">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-users-cog qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Manage Teachers' QA Activities</h5>
                <p class="qa-card-description">Oversee and coordinate quality assurance activities across all teaching staff members.</p>
            </div>
        </a>

        <!-- Manage QA Activities' Profile -->
        <a href="manage_activity_profile_qa.php" class="qa-card activities">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-clipboard-list qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Manage QA Activities' Profile</h5>
                <p class="qa-card-description">Configure and maintain profiles for various quality assurance activity types and categories.</p>
            </div>
        </a>

        <!-- QA Events – Participation Summary -->
        <a href="events_participate_qa.php" class="qa-card events">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-calendar-check qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">QA Events – Participation Summary</h5>
                <p class="qa-card-description">View comprehensive summaries and analytics of participation in quality assurance events.</p>
            </div>
        </a>

        <!-- View QA Statistics -->
        <a href="qa_statistics_charts.php" class="qa-card statistics">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-chart-bar qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">View QA Statistics</h5>
                <p class="qa-card-description">Access detailed statistical analysis and visualizations of quality assurance metrics and trends.</p>
            </div>
        </a>

        <!-- Manage QA Activity Types -->
        <a href="manage_qa_activity_types.php" class="qa-card types">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-tags qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Manage QA Activity Types</h5>
                <p class="qa-card-description">Define, modify, and organize different types of quality assurance activities and classifications.</p>
            </div>
        </a>

        <!-- Generate Academic Year Report -->
        <a href="generate_academic_year_report.php" class="qa-card reports">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-file-alt qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Generate Academic Year Report</h5>
                <p class="qa-card-description">Create comprehensive annual reports summarizing quality assurance activities and outcomes.</p>
            </div>
        </a>

        <!-- View Guest Registrations -->
        <a href="view_guest_registrations.php" class="qa-card events">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-user-friends qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">View Guest Registrations</h5>
                <p class="qa-card-description">Monitor and manage guest registrations for quality assurance activities and seminars.</p>
            </div>
        </a>

        <!-- Manage Notifications Card -->
        <a href="manage_notifications.php" class="qa-card reports">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-bell qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Manage Notifications</h5>
                <p class="qa-card-description">Create and manage system-wide notifications for departments and stages.</p>
            </div>
        </a>

        <!-- Uploaded Lectures Card -->
        <a href="view_uploaded_lectures.php" class="qa-card reports">
            <div class="qa-card-icon-wrapper">
                <i class="fas fa-chalkboard-teacher qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Uploaded Lectures</h5>
                <p class="qa-card-description">Browse lectures uploaded by instructors and view uploader details.</p>
            </div>
        </a>

        <!-- Generate Qa Certificate Card -->
        <a href="generate_qa_certificate.php" class="qa-card management">
            <div class="qa-card-icon-wrapper" style="background: linear-gradient(135deg, #059669 0%, #10b981 100%);">
                <i class="fas fa-certificate qa-card-icon"></i>
            </div>
            <div class="qa-card-content">
                <h5 class="qa-card-title">Generate Qa Certificate</h5>
                <p class="qa-card-description">Select teachers with academic titles and generate/print their Quality Assurance certificates.</p>
            </div>
        </a>

    </div>
</div>

<?php include 'footer.php'; ?>
