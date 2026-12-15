<?php

// Start session
session_start();

// Check if the user is logged in and is a Grades Admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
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

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
    }

    .dashboard-container {
        padding: 2rem 1rem;
        max-width: 1400px;
        margin: 0 auto;
    }

    .dashboard-header {
        text-align: center;
        margin-bottom: 3rem;
        padding: 2rem 0;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
    }

    .dashboard-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .dashboard-header .welcome-text {
        font-size: 1.1rem;
        color: rgba(255, 255, 255, 0.9);
        font-weight: 300;
    }

    .dashboard-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 1.5rem;
        padding: 0;
    }

    .dashboard-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem 1.5rem;
        text-decoration: none;
        color: inherit;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        position: relative;
        overflow: hidden;
        min-height: 180px;
    }

    .dashboard-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
        transform: scaleX(0);
        transform-origin: left;
        transition: transform 0.3s ease;
    }

    .dashboard-card::after {
        content: '';
        position: absolute;
        top: -50%;
        left: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(102, 126, 234, 0.1) 0%, transparent 70%);
        opacity: 0;
        transition: opacity 0.3s ease;
    }

    .dashboard-card:hover {
        transform: translateY(-8px) scale(1.02);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.15);
        text-decoration: none;
        color: inherit;
        border-color: rgba(102, 126, 234, 0.2);
    }

    .dashboard-card:hover::before {
        transform: scaleX(1);
    }

    .dashboard-card:hover::after {
        opacity: 1;
    }

    .dashboard-card-icon {
        font-size: 3rem;
        margin-bottom: 1rem;
        display: block;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        line-height: 1;
        filter: drop-shadow(0 2px 4px rgba(0, 0, 0, 0.1));
    }

    .dashboard-card:hover .dashboard-card-icon {
        transform: scale(1.15) rotate(5deg);
        filter: drop-shadow(0 4px 8px rgba(0, 0, 0, 0.15));
    }

    .dashboard-card-title {
        font-size: 1.1rem;
        font-weight: 600;
        color: #2c3e50;
        margin: 0;
        line-height: 1.4;
        transition: color 0.3s ease;
    }

    .dashboard-card:hover .dashboard-card-title {
        color: #667eea;
    }

    /* Emoji icons don't need gradient text effects - they have natural colors */

    /* Disabled card styling */
    .dashboard-card[onclick*="return false"] {
        opacity: 0.6;
        cursor: not-allowed;
        pointer-events: none;
    }

    /* Responsive adjustments */
    @media (max-width: 1200px) {
        .dashboard-grid {
            grid-template-columns: repeat(3, 1fr);
        }
    }

    @media (max-width: 992px) {
        .dashboard-grid {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 768px) {
        .dashboard-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .dashboard-header h1 {
            font-size: 2rem;
        }

        .dashboard-grid {
            grid-template-columns: 1fr;
            gap: 1rem;
        }

        .dashboard-card {
            padding: 1.75rem 1.25rem;
            min-height: 160px;
        }

        .dashboard-card-icon {
            font-size: 2.5rem;
        }
    }

    @media (max-width: 576px) {
        .dashboard-container {
            padding: 1rem 0.5rem;
        }

        .dashboard-header {
            margin-bottom: 2rem;
            padding: 1.25rem 0.75rem;
        }

        .dashboard-header h1 {
            font-size: 1.75rem;
        }

        .dashboard-header .welcome-text {
            font-size: 1rem;
        }

        .dashboard-card {
            padding: 1.5rem 1rem;
            min-height: 150px;
        }

        .dashboard-card-icon {
            font-size: 2.25rem;
        }

        .dashboard-card-title {
            font-size: 1rem;
        }
    }

    @media (max-width: 400px) {
        .dashboard-header h1 {
            font-size: 1.5rem;
        }

        .dashboard-card {
            min-height: 140px;
        }
    }

    /* Print styles */
    @media print {
        body {
            background: white;
        }
        
        .dashboard-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        
        .dashboard-card {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid #ddd;
        }
    }
</style>

<div class="container dashboard-container">
    <div class="dashboard-header">
        <h1>Welcome, <?php echo htmlspecialchars($username); ?></h1>
        <p class="welcome-text">Grades Administration Dashboard</p>
    </div>

    <div class="dashboard-grid">
        <a href="edit_grades.php" class="dashboard-card">
            <span class="dashboard-card-icon">📊</span>
            <h5 class="dashboard-card-title">Overall Review & Edit Grades</h5>
        </a>

        <a href="certificate_review.php" class="dashboard-card">
            <span class="dashboard-card-icon">📜</span>
            <h5 class="dashboard-card-title">Review Certificates</h5>
        </a>

        <a href="detailed_certificate.php" class="dashboard-card">
            <span class="dashboard-card-icon">📋</span>
            <h5 class="dashboard-card-title">Detailed Certificate</h5>
        </a>

        <a href="students_grades.php" class="dashboard-card">
            <span class="dashboard-card-icon">🎓</span>
            <h5 class="dashboard-card-title">Students Certificate</h5>
        </a>

        <?php if ($_SESSION['role_id'] == 1): ?>
        <a href="transcript_generator.php" class="dashboard-card">
            <span class="dashboard-card-icon">📑</span>
            <h5 class="dashboard-card-title">Generate Transcript</h5>
        </a>
        <?php endif; ?>

        <a href="board_grades.php" class="dashboard-card">
            <span class="dashboard-card-icon">👥</span>
            <h5 class="dashboard-card-title">The Board</h5>
        </a>

        <a href="conditioned_pass.php" class="dashboard-card">
            <span class="dashboard-card-icon">📉</span>
            <h5 class="dashboard-card-title">Conditioned Pass Board</h5>
        </a>

        <a href="conditioned_pass_report.php" class="dashboard-card">
            <span class="dashboard-card-icon">📄</span>
            <h5 class="dashboard-card-title">Conditioned Pass Report</h5>
        </a>

        <a href="passing_rates_report.php" class="dashboard-card">
            <span class="dashboard-card-icon">❌</span>
            <h5 class="dashboard-card-title">Failed Students</h5>
        </a>

        <a href="passing_rates_report_by_department.php" class="dashboard-card">
            <span class="dashboard-card-icon">📉</span>
            <h5 class="dashboard-card-title">Failed Students By Department</h5>
        </a>

        <a href="manage_teachers.php" class="dashboard-card">
            <span class="dashboard-card-icon">👨‍🏫</span>
            <h5 class="dashboard-card-title">Manage Teachers</h5>
        </a>

        <a href="teachers_files.php" class="dashboard-card">
            <span class="dashboard-card-icon">📁</span>
            <h5 class="dashboard-card-title">Teachers Files</h5>
        </a>

        <a href="view_uploaded_lectures.php" class="dashboard-card">
            <span class="dashboard-card-icon">📚</span>
            <h5 class="dashboard-card-title">Uploaded Lectures</h5>
        </a>

        <a href="manage_courses.php" class="dashboard-card">
            <span class="dashboard-card-icon">📚</span>
            <h5 class="dashboard-card-title">Manage Courses</h5>
        </a>

        <a href="assign_teachers_to_courses.php" class="dashboard-card">
            <span class="dashboard-card-icon">🔗</span>
            <h5 class="dashboard-card-title">Assign Teachers to Courses</h5>
        </a>

        <a href="manage_notifications.php" class="dashboard-card">
            <span class="dashboard-card-icon">🔔</span>
            <h5 class="dashboard-card-title">Manage Notifications</h5>
        </a>

        <a href="admin_see_feedback_summary.php" class="dashboard-card">
            <span class="dashboard-card-icon">💬</span>
            <h5 class="dashboard-card-title">Feedback Dashboard</h5>
        </a>

        <a href="manage_feedback_settings.php" class="dashboard-card">
            <span class="dashboard-card-icon">S</span>
            <h5 class="dashboard-card-title">Feedback Settings</h5>
        </a>

        <a href="passed_students_all_semesters.php" class="dashboard-card">
            <span class="dashboard-card-icon">🏆</span>
            <h5 class="dashboard-card-title">Passed All 4 Semesters</h5>
        </a>

        <a href="manage_schedule.php" class="dashboard-card" onclick="return false;" style="opacity: 0.6; cursor: not-allowed;">
            <span class="dashboard-card-icon">📅</span>
            <h5 class="dashboard-card-title">Manage Schedule</h5>
        </a>
    </div>
</div>

<?php include 'footer.php'; ?>
