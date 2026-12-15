<?php
// Start session
session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Check if student_id is provided
if (!isset($_GET['student_id'])) {
    header("Location: manage_students.php");
    exit();
}

$student_id = $_GET['student_id'];

// Fetch documents for the student
$stmt = $conn->prepare("SELECT document_name, document_path, uploaded_at FROM documents WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();

include 'header.php';
include 'navbar.php'; 
?>

    <div class="container mt-5">
        <h2 class="text-center mb-4">Student Documents</h2>

        <table class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Document Name</th>
                    <th>Uploaded At</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($result->num_rows > 0): ?>
                    <?php while ($row = $result->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['document_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['uploaded_at']); ?></td>
                            <td>
                                <a href="<?php echo htmlspecialchars($row['document_path']); ?>" class="btn btn-primary btn-sm" target="_blank">View</a>
                                <a href="<?php echo htmlspecialchars($row['document_path']); ?>" class="btn btn-success btn-sm" download>Download</a>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" class="text-center">No documents found</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
        <a href="manage_students.php" class="btn btn-secondary">Back</a>
    </div>


<?php include 'footer.php'; ?>
