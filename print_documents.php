<?php
// Start session
session_start();

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Check if student_id is provided
if (!isset($_GET['student_id'])) {
    die("Student ID not provided.");
}

$student_id = intval($_GET['student_id']);

// Fetch student details
$student_stmt = $conn->prepare("SELECT full_name, department FROM students WHERE student_id = ?");
$student_stmt->bind_param("i", $student_id);
$student_stmt->execute();
$student_stmt->bind_result($student_name, $department);
$student_stmt->fetch();
$student_stmt->close();

// Fetch student documents
$documents_stmt = $conn->prepare("SELECT document_name, document_path FROM documents WHERE student_id = ?");
$documents_stmt->bind_param("i", $student_id);
$documents_stmt->execute();
$documents_result = $documents_stmt->get_result();
$documents_stmt->close();

include 'header.php';
include 'navbar.php'; 
?>

    <div class="container mt-5">
        <div class="text-center mb-4">
            <h2>Documents for <?php echo htmlspecialchars($student_name); ?></h2>
            <p><strong>Department:</strong> <?php echo htmlspecialchars($department); ?></p>
        </div>

        <div class="mb-3 no-print">
            <a href="check_all_doc.php" class="btn btn-secondary">Back</a>
            <button onclick="window.print()" class="btn btn-success">Print</button>
        </div>

        <?php if ($documents_result->num_rows > 0): ?>
            <div class="row">
                <?php while ($row = $documents_result->fetch_assoc()): ?>
                    <div class="col-md-4 mb-3">
                        <div class="card">
                            <div class="card-body text-center">
                                <h5 class="card-title"><?php echo htmlspecialchars($row['document_name']); ?></h5>
                                <a href="<?php echo htmlspecialchars($row['document_path']); ?>" class="btn btn-primary" target="_blank">View Document</a>
                            </div>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <div class="alert alert-warning text-center">No documents found for this student.</div>
        <?php endif; ?>
    </div>

<?php include 'footer.php'; ?>
