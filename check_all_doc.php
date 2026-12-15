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

// Handle actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'send_message' && isset($_POST['student_id'])) {
        $student_id = intval($_POST['student_id']);
        $warning_message = "Documents have not been uploaded.";
        $issued_by = $_SESSION['user_id']; // Admin ID

        $stmt = $conn->prepare("
            INSERT INTO warnings (student_id, issued_by, warning_title, warning_description, is_shown) 
            VALUES (?, ?, 'Missing Documents', ?, 1)
        ");
        if (!$stmt) {
            die("Prepare failed: " . $conn->error);
        }
        $stmt->bind_param("iis", $student_id, $issued_by, $warning_message);

        if ($stmt->execute()) {
            $success = "Message sent successfully.";
        } else {
            $error = "Failed to send the message. Please try again.";
        }

        $stmt->close();
    }
}

// Fetch students who uploaded documents
$sql_uploaded = "
    SELECT 
        s.student_id, 
        s.full_name, 
        s.phone_number, 
        d.department_name, 
        GROUP_CONCAT(docs.document_name SEPARATOR ', ') AS documents 
    FROM students s
    JOIN department d ON s.department_id = d.department_id
    JOIN documents docs ON s.student_id = docs.student_id
    GROUP BY s.student_id
";
$result_uploaded = $conn->query($sql_uploaded);
if (!$result_uploaded) {
    die("Error in uploaded query: " . $conn->error);
}

// Fetch students who did not upload any documents
$sql_not_uploaded = "
    SELECT 
        s.student_id, 
        s.full_name, 
        s.phone_number, 
        d.department_name
    FROM students s
    JOIN department d ON s.department_id = d.department_id
    LEFT JOIN documents docs ON s.student_id = docs.student_id
    WHERE docs.document_id IS NULL
    GROUP BY s.student_id
";
$result_not_uploaded = $conn->query($sql_not_uploaded);
if (!$result_not_uploaded) {
    die("Error in not uploaded query: " . $conn->error);
}

include 'header.php';
include 'navbar.php'; 

?>



    <div class="container mt-5">
        <h2 class="text-center mb-4">Check All Documents</h2>

        <div class="mb-3">
            <a href="manage_documents.php" class="btn btn-secondary">Back</a>
        </div>

        <!-- Table for Students Who Uploaded Documents -->
        <h3>Students Who Uploaded Documents</h3>
        <table id="uploadedTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Phone Number</th>
                    <th>Department</th>
                    <th>Documents</th>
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
                            <td><?php echo htmlspecialchars($row['department_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['documents']); ?></td>
                            <td>
                                <a href="show_documents.php?student_id=<?php echo $row['student_id']; ?>" class="btn btn-primary btn-sm">Show Documents</a>
                                <a href="print_documents.php?student_id=<?php echo $row['student_id']; ?>" class="btn btn-success btn-sm">Print All Documents</a>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center">No students found</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Table for Students Who Did Not Upload Documents -->
        <h3 class="mt-5">Students Who Did Not Upload Documents</h3>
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
                            <td><?php echo htmlspecialchars($row['department_name']); ?></td>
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
