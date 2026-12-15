<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in as an admin or finance
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 5])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch all departments
$departments = [];
$dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
$dept_stmt->execute();
$dept_result = $dept_stmt->get_result();
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
}
$dept_stmt->close();

// Initialize filter variables
$selected_department = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
$selected_stage = isset($_GET['stage']) ? (string) trim($_GET['stage']) : '';
$stage_options = [
    '1' => 'Stage 1',
    '2' => 'Stage 2',
];

if (!array_key_exists($selected_stage, $stage_options)) {
    $selected_stage = '';
}

// Fetch students based on the selected department
$students = [];
if ($selected_department > 0) {
    $query = "SELECT student_id, full_name, finance_check, phone_number, stage FROM students WHERE department_id = ?";
    $params = [$selected_department];
    $types = "i";

    if ($selected_stage !== '') {
        $query .= " AND stage = ?";
        $params[] = intval($selected_stage);
        $types .= "i";
    }

    $query .= " ORDER BY full_name ASC";
    $stmt = $conn->prepare($query);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $students[] = $row;
    }
    $stmt->close();
}

include 'header.php';
include 'navbar.php';
?>

<style>
    :root {
        --page-bg: linear-gradient(180deg, #f4f7fb 0%, #eef3f8 100%);
        --panel-bg: rgba(255, 255, 255, 0.96);
        --panel-border: rgba(15, 23, 42, 0.08);
        --text-main: #14213d;
        --text-muted: #5f6b7a;
        --accent: #1d4ed8;
        --accent-dark: #163ea8;
        --success: #15803d;
        --danger: #b91c1c;
        --shadow-lg: 0 24px 60px rgba(15, 23, 42, 0.12);
        --shadow-md: 0 14px 34px rgba(15, 23, 42, 0.08);
        --radius-xl: 24px;
        --radius-lg: 18px;
        --radius-md: 14px;
    }

    body {
        background: var(--page-bg);
        color: var(--text-main);
    }

    .student-check-page {
        padding-top: 28px;
        padding-bottom: 44px;
    }

    .student-check-shell {
        max-width: 1240px;
        margin: 0 auto;
    }

    .student-check-hero {
        position: relative;
        overflow: hidden;
        background:
            radial-gradient(circle at top right, rgba(29, 78, 216, 0.18), transparent 34%),
            radial-gradient(circle at bottom left, rgba(14, 165, 233, 0.14), transparent 28%),
            linear-gradient(135deg, #ffffff 0%, #f7fbff 100%);
        border: 1px solid var(--panel-border);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-lg);
        padding: 32px;
        margin-bottom: 24px;
    }

    .student-check-hero h1 {
        margin: 0 0 8px;
        font-size: clamp(2rem, 3vw, 2.7rem);
        font-weight: 800;
        letter-spacing: -0.03em;
        color: var(--text-main);
    }

    .student-check-hero p {
        margin: 0;
        max-width: 760px;
        color: var(--text-muted);
        font-size: 1rem;
    }

    .student-check-panel {
        background: var(--panel-bg);
        border: 1px solid var(--panel-border);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-md);
        padding: 24px;
        backdrop-filter: blur(10px);
    }

    .filter-grid {
        align-items: end;
        row-gap: 16px;
    }

    .filter-label {
        display: block;
        margin-bottom: 8px;
        color: var(--text-main);
        font-weight: 700;
        font-size: 0.95rem;
    }

    .student-check-panel .form-select {
        min-height: 52px;
        border-radius: var(--radius-md);
        border: 1px solid rgba(148, 163, 184, 0.45);
        box-shadow: none;
        font-weight: 600;
    }

    .student-check-panel .form-select:focus {
        border-color: rgba(29, 78, 216, 0.65);
        box-shadow: 0 0 0 0.22rem rgba(29, 78, 216, 0.14);
    }

    .filter-button {
        min-height: 52px;
        border: none;
        border-radius: var(--radius-md);
        background: linear-gradient(135deg, var(--accent) 0%, #2563eb 100%);
        box-shadow: 0 14px 24px rgba(37, 99, 235, 0.25);
        font-weight: 700;
        letter-spacing: 0.01em;
    }

    .filter-button:hover,
    .filter-button:focus {
        background: linear-gradient(135deg, var(--accent-dark) 0%, #1d4ed8 100%);
    }

    .section-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 18px;
    }

    .section-heading h3 {
        margin: 0;
        font-size: 1.25rem;
        font-weight: 800;
        color: var(--text-main);
    }

    .results-chip {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 8px 14px;
        border-radius: 999px;
        background: #e8f0ff;
        color: #1e40af;
        font-size: 0.92rem;
        font-weight: 700;
    }

    .table-card {
        margin-top: 24px;
        background: var(--panel-bg);
        border: 1px solid var(--panel-border);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-md);
        padding: 24px;
    }

    .table-card .table {
        margin-bottom: 0;
        vertical-align: middle;
    }

    .table-card thead th {
        border-bottom: none;
        background: #eef4fb;
        color: #334155;
        font-size: 0.9rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        padding: 16px 14px;
    }

    .table-card tbody td {
        padding: 16px 14px;
        border-color: rgba(226, 232, 240, 0.9);
    }

    .table-card tbody tr:hover {
        background: rgba(59, 130, 246, 0.04);
    }

    .status-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 96px;
        padding: 8px 14px;
        border-radius: 999px;
        font-size: 0.86rem;
        font-weight: 800;
        letter-spacing: 0.01em;
    }

    .status-badge.paid {
        background: rgba(22, 163, 74, 0.12);
        color: #166534;
    }

    .status-badge.unpaid {
        background: rgba(220, 38, 38, 0.12);
        color: #991b1b;
    }

    .action-buttons {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .action-buttons .btn {
        border-radius: 12px;
        font-weight: 700;
        padding: 8px 12px;
    }

    .empty-state {
        margin-top: 24px;
        background: var(--panel-bg);
        border: 1px dashed rgba(148, 163, 184, 0.7);
        border-radius: var(--radius-xl);
        box-shadow: var(--shadow-md);
        padding: 44px 20px;
        text-align: center;
    }

    .empty-state h4 {
        margin-bottom: 8px;
        font-weight: 800;
        color: var(--text-main);
    }

    .empty-state p {
        margin: 0;
        color: var(--text-muted);
    }

    div.dataTables_wrapper div.dataTables_filter input,
    div.dataTables_wrapper div.dataTables_length select {
        border-radius: 12px;
        border: 1px solid rgba(148, 163, 184, 0.45);
        padding: 6px 10px;
    }

    .dt-buttons .dt-button {
        border: none !important;
        border-radius: 12px !important;
        background: #e8f0ff !important;
        color: #1d4ed8 !important;
        font-weight: 700 !important;
        padding: 8px 14px !important;
    }

    .dt-buttons .dt-button:hover {
        background: #dbeafe !important;
    }

    @media (max-width: 768px) {
        .student-check-hero,
        .student-check-panel,
        .table-card,
        .empty-state {
            padding: 18px;
            border-radius: 18px;
        }

        .section-heading {
            align-items: flex-start;
            flex-direction: column;
        }

        .action-buttons {
            flex-direction: column;
        }

        .action-buttons .btn {
            width: 100%;
        }
    }
</style>

<div class="container mt-5">
    <div class="student-check-page">
        <div class="student-check-shell">
            <div class="student-check-hero">
                <h1>Student Tuition Fee Check</h1>
                <p>Filter students by department and stage, review payment status quickly, and update each record from one clean workspace.</p>
            </div>

            <!-- Filter Form -->
            <div class="student-check-panel">
                <form method="GET">
                    <div class="row filter-grid">
                        <div class="col-md-5">
                            <label for="department_id" class="filter-label">Department</label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="" disabled <?php echo ($selected_department <= 0) ? 'selected' : ''; ?>>Select a department</option>
                                <?php foreach ($departments as $department): ?>
                                    <option value="<?php echo $department['department_id']; ?>" <?php echo ($selected_department == $department['department_id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($department['department_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="stage" class="filter-label">Stage</label>
                            <select class="form-select" id="stage" name="stage" required>
                                <option value="" disabled <?php echo ($selected_stage === '') ? 'selected' : ''; ?>>Select stage</option>
                                <?php foreach ($stage_options as $stage_value => $stage_label): ?>
                                    <option value="<?php echo $stage_value; ?>" <?php echo ($selected_stage == (string) $stage_value) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($stage_label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary w-100 filter-button">Filter Students</button>
                        </div>
                    </div>
                </form>
            </div>

            <!-- Display Student Payment Status -->
            <?php if (!empty($students)): ?>
                <div class="table-card">
                    <div class="section-heading">
                        <h3>Student List</h3>
                        <span class="results-chip"><?php echo count($students); ?> Students Found</span>
                    </div>
                    <div class="table-responsive">
                        <table id="studentsTable" class="table table-striped table-bordered">
                            <thead>
                                <tr>
                                    <th>Student #</th>
                                    <th>Student Name</th>
                                    <th>Phone Number</th>
                                    <th>Payment Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $key => $student): ?>
                                    <tr id="student-<?php echo $student['student_id']; ?>">
                                        <td><?php echo $key + 1; ?></td>
                                        <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                        <td><?php echo htmlspecialchars($student['phone_number']); ?></td>
                                        <td id="status-<?php echo $student['student_id']; ?>">
                                            <?php echo ($student['finance_check'] == 1)
                                                ? '<span class="status-badge paid">Paid</span>'
                                                : '<span class="status-badge unpaid">Not Paid</span>'; ?>
                                        </td>
                                        <td>
                                            <div class="action-buttons">
                                                <button class="btn btn-success btn-sm update-status" data-student-id="<?php echo $student['student_id']; ?>" data-status="1">Mark as Paid</button>
                                                <button class="btn btn-danger btn-sm update-status" data-student-id="<?php echo $student['student_id']; ?>" data-status="0">Mark as Not Paid</button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php elseif ($selected_department > 0): ?>
                <div class="empty-state">
                    <h4>No students found</h4>
                    <p>There are no students for the selected department and stage.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Include Bootstrap DataTable with Export & Print -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.11.5/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.2.2/css/buttons.dataTables.min.css">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.2.2/js/buttons.html5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.1.3/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>

<!-- AJAX Script to Update Payment Status -->
<script>
    $(document).ready(function () {
        var table = $('#studentsTable').DataTable({
            dom: 'Bfrtip',
            buttons: [
                'copy', 'csv', 'excel', 'pdf', 'print'
            ],
            "paging": true,
            "searching": true,
            "ordering": true,
            "info": true,
            "lengthChange": true,
            "pageLength": 10, // Default number of rows per page
            "language": {
                "search": "Search Students:",
                "lengthMenu": "Show _MENU_ records per page",
                "info": "Showing _START_ to _END_ of _TOTAL_ records"
            }
        });

        // Use event delegation to attach event to dynamically created buttons
        $('#studentsTable tbody').on("click", ".update-status", function () {
            var studentId = $(this).data("student-id");
            var newStatus = $(this).data("status");

            $.ajax({
                url: "update_finance_check.php",
                type: "POST",
                data: { student_id: studentId, finance_check: newStatus },
                success: function (response) {
                    if (response === "success") {
                        var statusBadge = (newStatus == 1) 
                            ? '<span class="status-badge paid">Paid</span>' 
                            : '<span class="status-badge unpaid">Not Paid</span>';
                        $("#status-" + studentId).html(statusBadge);
                    } else {
                        alert("Failed to update status.");
                    }
                }
            });
        });
    });
</script>


<?php include 'footer.php'; ?>
