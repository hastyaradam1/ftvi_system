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

// Handle AJAX Deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    header('Content-Type: application/json');
    $teacher_id = intval($_POST['teacher_id']);
    $course_id  = intval($_POST['course_id']);
    $date       = $_POST['date'];
    $time_from  = $_POST['time_from'];
    $time_to    = $_POST['time_to'];
    $recorded_at= $_POST['recorded_at'];

    // Delete all records matching this session (Teacher + Students)
    $del_stmt = $conn->prepare("
        DELETE FROM attendance 
        WHERE teacher_id = ? 
          AND course_id = ? 
          AND attendance_date = ? 
          AND time_from = ? 
          AND time_to = ? 
          AND recorded_at = ?
    ");
    $del_stmt->bind_param("iissss", $teacher_id, $course_id, $date, $time_from, $time_to, $recorded_at);
    $ok = $del_stmt->execute();
    $del_stmt->close();

    echo json_encode(['success' => $ok]);
    exit;
}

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
$selected_stage = isset($_GET['stage']) ? intval($_GET['stage']) : 1;
if ($selected_stage < 1 || $selected_stage > 2) {
    $selected_stage = 1;
}
$from_date = isset($_GET['from_date']) ? $_GET['from_date'] : date('Y-m-01'); // Default: First day of current month
$to_date = isset($_GET['to_date']) ? $_GET['to_date'] : date('Y-m-d'); // Default: Today

// Fetch attendance summary
$attendance_summary = [];
if ($selected_department > 0) {
    // compute semester range for selected stage (stage 1 -> semesters 1-2, stage 2 -> 3-4, etc.)
    $semester_start = ($selected_stage * 2) - 1;
    $semester_end = $selected_stage * 2;

    $query = "
        SELECT u.username AS teacher_name, a.attendance_date, c.course_name,
               (TIMESTAMPDIFF(HOUR, a.time_from, a.time_to)) AS total_hours,
               a.recorded_at, a.teacher_id, a.course_id, a.time_from, a.time_to
        FROM attendance a
        JOIN teachers t ON a.teacher_id = t.teacher_id
        JOIN users u ON t.user_id = u.user_id
        JOIN courses c ON a.course_id = c.course_id
        JOIN department d ON c.department_id = d.department_id
        WHERE d.department_id = ?
          AND c.semester BETWEEN ? AND ?
          AND a.attendance_date BETWEEN ? AND ?
        GROUP BY t.teacher_id, a.attendance_date, c.course_name, a.recorded_at, a.time_from, a.time_to
        ORDER BY u.username, a.attendance_date";

    $stmt = $conn->prepare($query);
    $stmt->bind_param("iiiss", $selected_department, $semester_start, $semester_end, $from_date, $to_date);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $attendance_summary[] = $row;
    }
    $stmt->close();
}

include 'header.php';
include 'navbar.php';
?>

<style>
/* Custom Modal Styles */
.modal-content {
    border-radius: 15px;
    border: none;
    box-shadow: 0 10px 30px rgba(0,0,0,0.2);
    overflow: hidden;
}
.modal-header {
    background: linear-gradient(135deg, #dc3545 0%, #b02a37 100%);
    color: white;
    border: none;
    padding: 1.5rem;
}
.modal-title {
    font-weight: 600;
}
.modal-body {
    padding: 2rem;
    font-size: 1.1rem;
    color: #495057;
}
.modal-footer {
    border-top: 1px solid #f8f9fa;
    padding: 1.25rem 2rem;
    background: #f8f9fa;
}
.modal-confirm-btn {
    background: linear-gradient(135deg, #dc3545 0%, #b02a37 100%);
    border: none;
    color: white;
    padding: 0.6rem 1.5rem;
    border-radius: 8px;
    font-weight: 600;
    transition: all 0.3s ease;
    box-shadow: 0 4px 6px rgba(220, 53, 69, 0.2);
}
.modal-confirm-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 6px 12px rgba(220, 53, 69, 0.3);
    color: white;
}
.delete-btn {
    padding: 0.4rem 0.8rem;
    border-radius: 6px;
    font-weight: 600;
    transition: all 0.3s ease;
}
.delete-btn:hover {
    transform: scale(1.05);
}
</style>

<div class="container mt-5">
    <h1 class="text-center mb-4">Teacher Attendance Report</h1>

    <!-- Filter Form -->
    <form method="GET" class="mb-4">
        <div class="row">
            <div class="col-md-3">
                <label for="department_id" class="form-label">Select Department</label>
                <select class="form-select" id="department_id" name="department_id" required>
                    <option value="" disabled>Select a department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo $department['department_id']; ?>" <?php echo ($selected_department == $department['department_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($department['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label for="stage" class="form-label">Select Stage</label>
                <select class="form-select" id="stage" name="stage">
                    <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                    <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                </select>
            </div>
            <div class="col-md-3">
                <label for="from_date" class="form-label">From Date</label>
                <input type="date" class="form-control" name="from_date" id="from_date" value="<?php echo htmlspecialchars($from_date); ?>" required>
            </div>
            <div class="col-md-3">
                <label for="to_date" class="form-label">To Date</label>
                <input type="date" class="form-control" name="to_date" id="to_date" value="<?php echo htmlspecialchars($to_date); ?>" required>
            </div>
            <div class="col-md-1 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100">Generate</button>
            </div>
        </div>
    </form>

    <!-- Display Attendance Summary with Bootstrap DataTable -->
    <?php if (!empty($attendance_summary)): ?>
        <h3 class="mb-3">Attendance Summary</h3>
        <div class="table-responsive">
            <table id="attendanceTable" class="table table-striped table-bordered">
                <thead>
                    <tr>
                        <th>Teacher Username</th>
                        <th>Date</th>
                        <th>Course Name</th>
                        <th>Hours</th>
                        <th>Recorded At</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($attendance_summary as $record): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($record['teacher_name']); ?></td>
                            <td><?php echo htmlspecialchars($record['attendance_date']); ?></td>
                            <td><?php echo htmlspecialchars($record['course_name']); ?></td>
                            <td><?php echo number_format($record['total_hours'], 2); ?> hours</td>
                            <td><?php echo htmlspecialchars($record['recorded_at']); ?></td>
                            <td>
                                <button type="button" class="btn btn-sm btn-danger delete-btn" 
                                        data-teacher-id="<?= $record['teacher_id']; ?>"
                                        data-course-id="<?= $record['course_id']; ?>"
                                        data-date="<?= $record['attendance_date']; ?>"
                                        data-time-from="<?= $record['time_from']; ?>"
                                        data-time-to="<?= $record['time_to']; ?>"
                                        data-recorded-at="<?= $record['recorded_at']; ?>"
                                        data-teacher-name="<?= htmlspecialchars($record['teacher_name']); ?>">
                                    🗑️ Delete Session
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="text-center">No attendance records found.</p>
    <?php endif; ?>
</div>

<!-- Include Bootstrap DataTable CSS & Buttons Extension -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.11.5/css/jquery.dataTables.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.3.6/css/buttons.dataTables.min.css">

<!-- Include Required JS Libraries -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.datatables.net/1.11.5/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/dataTables.buttons.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.1.3/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.3.6/js/buttons.print.min.js"></script>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteModalLabel">⚠️ Confirm Session Deletion</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                Are you sure you want to delete the entire attendance session for teacher <strong id="deleteTeacherName"></strong>?
                <p class="text-danger mt-2 mb-0"><strong>Warning:</strong> This will delete attendance for ALL students in this session. This action cannot be undone.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn modal-confirm-btn" id="confirmDeleteBtn">
                    🗑️ Yes, Delete Everything
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    $(document).ready(function () {
        const table = $('#attendanceTable').DataTable({
            "paging": true,
            "searching": true,
            "ordering": true,
            "info": true,
            "lengthChange": true,
            "pageLength": 10,
            "dom": 'Bfrtip',
            "buttons": [
                { extend: 'copyHtml5', text: 'Copy', className: 'btn btn-secondary' },
                { extend: 'excelHtml5', text: 'Excel', className: 'btn btn-success' },
                { extend: 'csvHtml5', text: 'CSV', className: 'btn btn-primary' },
                { extend: 'pdfHtml5', text: 'PDF', className: 'btn btn-danger', orientation: 'landscape', pageSize: 'A4' },
                { extend: 'print', text: 'Print', className: 'btn btn-info' }
            ],
            "language": {
                "search": "Search Attendance:",
                "lengthMenu": "Show _MENU_ records per page",
                "info": "Showing _START_ to _END_ of _TOTAL_ records"
            }
        });

        // Delete Logic
        const deleteModal = new bootstrap.Modal(document.getElementById('deleteModal'));
        let sessionToDelete = null;

        $('#attendanceTable').on('click', '.delete-btn', function() {
            const btn = $(this);
            sessionToDelete = {
                teacher_id: btn.data('teacher-id'),
                course_id: btn.data('course-id'),
                date: btn.data('date'),
                time_from: btn.data('time-from'),
                time_to: btn.data('time-to'),
                recorded_at: btn.data('recorded-at'),
                row: btn.closest('tr')
            };
            $('#deleteTeacherName').text(btn.data('teacher-name'));
            deleteModal.show();
        });

        $('#confirmDeleteBtn').on('click', async function() {
            if (!sessionToDelete) return;
            
            const btn = $(this);
            btn.prop('disabled', true).html('⏳ Deleting...');

            // Prepare only the data needed for the backend
            const postData = {
                action: 'delete',
                teacher_id: sessionToDelete.teacher_id,
                course_id: sessionToDelete.course_id,
                date: sessionToDelete.date,
                time_from: sessionToDelete.time_from,
                time_to: sessionToDelete.time_to,
                recorded_at: sessionToDelete.recorded_at
            };

            $.ajax({
                url: window.location.href,
                type: 'POST',
                data: postData,
                success: function(response) {
                    if (response.success) {
                        deleteModal.hide();
                        // Animate row removal
                        sessionToDelete.row.fadeOut(500, function() {
                            table.row(sessionToDelete.row).remove().draw();
                        });
                    } else {
                        alert('❌ Failed to delete session: ' + (response.message || 'Unknown error'));
                    }
                },
                error: function(xhr, status, error) {
                    console.error("Delete error:", error);
                    alert('❌ Network error or server error. Please check console.');
                },
                complete: function() {
                    btn.prop('disabled', false).html('🗑️ Yes, Delete Everything');
                    sessionToDelete = null;
                }
            });
        });
    });
</script>

<?php include 'footer.php'; ?>
