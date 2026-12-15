<?php
// Start session
session_start();

// Check if the user is logged in and has the Finance role (Adjust Role ID if needed)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 5) { // Assuming role_id 5 is for Finance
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

// Include header and navigation
include 'header.php';
include 'navbar.php'; 
?>

<div class="container dashboard-container">
    <h1 class="text-center mb-5">Welcome, <?php echo htmlspecialchars($username); ?></h1>
    <div class="row g-4">
        <!-- Student Check -->
        <div class="col-md-4">
            <a href="student_check.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Student Check</h5>
                </div>
            </a>
        </div>

        <!-- Teacher Attendance -->
        <div class="col-md-4">
            <a href="teacher_attendance.php" class="text-decoration-none">
                <div class="card shadow-sm text-center p-3">
                    <h5 class="card-title">Teacher Attendance</h5>
                </div>
            </a>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
