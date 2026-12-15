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

// Enable error reporting for debugging
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'send_message' && isset($_POST['student_id'])) {
        $student_id = intval($_POST['student_id']);
        $warning_message = "پارەدان ئەپلۆد نەکراوە";
        $issued_by = $_SESSION['user_id']; // Admin ID

        $stmt = $conn->prepare("INSERT INTO warnings (student_id, issued_by, warning_title, warning_description, is_shown) VALUES (?, ?, 'پارەدان', ?, 1)");
        $stmt->bind_param("iis", $student_id, $issued_by, $warning_message);

        if ($stmt->execute()) {
            $success = "Message sent successfully.";
        } else {
            $error = "Failed to send the message. Please try again.";
        }

        $stmt->close();
    }

    if ($action === 'delete_document' && isset($_POST['document_id'], $_POST['document_path'])) {
        $document_id = intval($_POST['document_id']);
        $document_path = $_POST['document_path'];

        // Delete the file from the server
        if (file_exists($document_path)) {
            unlink($document_path);
        }

        // Delete the record from the documents table
        $stmt = $conn->prepare("DELETE FROM documents WHERE document_id = ?");
        $stmt->bind_param("i", $document_id);

        if ($stmt->execute()) {
            $success = "Document deleted successfully.";
        } else {
            $error = "Failed to delete the document. Please try again.";
        }

        $stmt->close();
    }
}

// Fetch students who uploaded the payment receipt
$sql_uploaded = "
    SELECT 
        d.document_id,
        s.student_id, 
        s.full_name, 
        s.phone_number, 
        s.department, 
        d.document_path 
    FROM students s
    JOIN documents d 
        ON s.student_id = d.student_id AND d.document_name = 'payment_receipt'
";
$result_uploaded = $conn->query($sql_uploaded);

// Fetch students who did not upload the payment receipt
$sql_not_uploaded = "
    SELECT 
        s.student_id, 
        s.full_name, 
        s.phone_number, 
        s.department 
    FROM students s
    LEFT JOIN documents d 
        ON s.student_id = d.student_id AND d.document_name = 'payment_receipt'
    WHERE d.document_id IS NULL
";
$result_not_uploaded = $conn->query($sql_not_uploaded);

include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Check Payment Receipt</h2>

        <div class="mb-3">
            <a href="manage_documents.php" class="btn btn-secondary">Back</a>
        </div>

        <!-- Table for Uploaded Payment Receipts -->
        <h3>Students Who Uploaded</h3>
        <table id="uploadedTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Phone Number</th>
                    <th>Department</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($result_uploaded->num_rows > 0): ?>
                    <?php while ($row = $result_uploaded->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                            <td><?php echo htmlspecialchars($row['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['phone_number']); ?></td>
                            <td><?php echo htmlspecialchars($row['department']); ?></td>
                            <td>
                                <a href="<?php echo htmlspecialchars($row['document_path']); ?>" class="btn btn-primary btn-sm" target="_blank">View Document</a>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="delete_document">
                                    <input type="hidden" name="document_id" value="<?php echo $row['document_id']; ?>">
                                    <input type="hidden" name="document_path" value="<?php echo htmlspecialchars($row['document_path']); ?>">
                                    <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete this document?');">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center">No students found</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Table for Not Uploaded Payment Receipts -->
        <h3 class="mt-5">Students Who Did Not Upload</h3>
        <table id="notUploadedTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Phone Number</th>
                    <th>Department</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($result_not_uploaded->num_rows > 0): ?>
                    <?php while ($row = $result_not_uploaded->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                            <td><?php echo htmlspecialchars($row['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['phone_number']); ?></td>
                            <td><?php echo htmlspecialchars($row['department']); ?></td>
                            <td>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="action" value="send_message">
                                    <input type="hidden" name="student_id" value="<?php echo $row['student_id']; ?>">
                                    <button type="submit" class="btn btn-warning btn-sm">Send Message</button>
                                </form>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="5" class="text-center">No students found</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
    <!-- DataTables JS -->
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#uploadedTable').DataTable({
                dom: 'Bfrtip',
                buttons: ['csv', 'excel', 'pdf', 'print']
            });

            $('#notUploadedTable').DataTable({
                dom: 'Bfrtip',
                buttons: ['csv', 'excel', 'pdf', 'print']
            });
        });
    </script>
<?php include 'footer.php'; ?>
