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

// Fetch students who uploaded the blood test document
$sql_with_blood_test = "
    SELECT 
        s.student_id, 
        s.full_name, 
        d.document_path 
    FROM students s
    JOIN documents d ON s.student_id = d.student_id
    WHERE d.document_name = 'blood_group'
";
$result_with_blood_test = $conn->query($sql_with_blood_test);
if (!$result_with_blood_test) {
    die("Error in blood test query: " . $conn->error);
}

// Fetch students who did not upload the blood test document
$sql_without_blood_test = "
    SELECT 
        s.student_id, 
        s.full_name, 
        s.phone_number 
    FROM students s
    LEFT JOIN documents d ON s.student_id = d.student_id AND d.document_name = 'blood_group'
    WHERE d.document_id IS NULL
";
$result_without_blood_test = $conn->query($sql_without_blood_test);
if (!$result_without_blood_test) {
    die("Error in missing blood test query: " . $conn->error);
}
include 'header.php';
include 'navbar.php'; 

?>

    <div class="container mt-5">
        <h2 class="text-center mb-4">Check Blood Group Documents</h2>

        <!-- Table for students with blood test -->
        <h3>Students Who Submitted Blood Test</h3>
        <table id="withBloodTestTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Blood Test Document</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($result_with_blood_test->num_rows > 0): ?>
                    <?php while ($row = $result_with_blood_test->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                            <td><?php echo htmlspecialchars($row['full_name']); ?></td>
                            <td>
                                <a href="<?php echo htmlspecialchars($row['document_path']); ?>" target="_blank" class="btn btn-primary btn-sm">View Document</a>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" class="text-center">No students have submitted a blood test.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>

        <!-- Table for students without blood test -->
        <h3 class="mt-5">Students Who Did Not Submit Blood Test</h3>
        <table id="withoutBloodTestTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>Student ID</th>
                    <th>Full Name</th>
                    <th>Phone Number</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($result_without_blood_test->num_rows > 0): ?>
                    <?php while ($row = $result_without_blood_test->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['student_id']); ?></td>
                            <td><?php echo htmlspecialchars($row['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($row['phone_number']); ?></td>
                        </tr>
                    <?php endwhile; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" class="text-center">All students have submitted their blood test.</td>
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
            $('#withBloodTestTable').DataTable({
                dom: 'Bfrtip',
                buttons: ['csv', 'excel', 'pdf', 'print']
            });

            $('#withoutBloodTestTable').DataTable({
                dom: 'Bfrtip',
                buttons: ['csv', 'excel', 'pdf', 'print']
            });
        });
    </script>
<?php include 'footer.php'; ?>
