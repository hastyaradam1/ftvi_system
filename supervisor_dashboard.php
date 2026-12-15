<?php
// Start session
session_start();

// Check if the user is logged in and is a Supervisor
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 4) {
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

<div class="container dashboard-container mt-4">
    <h1 class="text-center mb-5">Welcome, <?php echo htmlspecialchars($username); ?></h1>
    <div class="row g-4">
        <div class="col-md-4">
            <a href="manage_teachers.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Manage Teachers</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="teachers_files.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Teachers Files</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="manage_courses.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Manage Courses</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="assign_teachers_to_courses.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Assign Teachers to Courses</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="certificate_review.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Review Certificates</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="manage_notifications.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Manage Notifications</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="manage_feedback_settings.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Feedback Settings</h5>
                </div>
            </a>
        </div>
        <div class="col-md-4">
            <a href="admin_see_feedback_summary.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Feedback Dashboard</h5>
                </div>
            </a>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>