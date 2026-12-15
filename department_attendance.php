<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and is a Teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Handle AJAX Deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete') {
    header('Content-Type: application/json');
    $user_id = $_SESSION['user_id'];
    $t_id = intval($_POST['teacher_id']);
    $c_id = intval($_POST['course_id']);
    $date = $_POST['date'];
    $t_from = $_POST['time_from'];
    $t_to = $_POST['time_to'];
    $recorded_at = $_POST['recorded_at'];

    // Auth check: User must be head of the department for this course
    $auth = $conn->prepare("SELECT department_id FROM department WHERE head_user_id = ?");
    $auth->bind_param("i", $user_id);
    $auth->execute();
    $res = $auth->get_result();
    $allowed_depts = [];
    while($r = $res->fetch_assoc()) $allowed_depts[] = (int)$r['department_id'];
    $auth->close();

    $c_check = $conn->prepare("SELECT department_id FROM courses WHERE course_id = ?");
    $c_check->bind_param("i", $c_id);
    $c_check->execute();
    $c_res = $c_check->get_result()->fetch_assoc();
    $c_check->close();

    if (!$c_res || !in_array((int)$c_res['department_id'], $allowed_depts, true)) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    // Delete from attendance (main table)
    $del_sql = "DELETE FROM attendance WHERE teacher_id = ? AND course_id = ? AND attendance_date = ? AND time_from = ? AND time_to = ?";
    if (!empty($recorded_at)) {
        $del_sql .= " AND recorded_at = ?";
        $del = $conn->prepare($del_sql);
        $del->bind_param("iissss", $t_id, $c_id, $date, $t_from, $t_to, $recorded_at);
    } else {
        $del_sql .= " AND recorded_at IS NULL";
        $del = $conn->prepare($del_sql);
        $del->bind_param("iisss", $t_id, $c_id, $date, $t_from, $t_to);
    }
    
    $ok = $del->execute();
    $del->close();

    echo json_encode(['success' => $ok]);
    exit;
}

// Check if the teacher is a department head and get department info
$user_id = $_SESSION['user_id'];
$department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : null;
$department_name = null;
$is_department_head = false;

// If department_id is provided, verify the teacher is head of that specific department
if ($department_id) {
    $head_check_stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ? AND department_id = ?");
    $head_check_stmt->bind_param("ii", $user_id, $department_id);
    $head_check_stmt->execute();
    $head_result = $head_check_stmt->get_result();
    
    if ($head_row = $head_result->fetch_assoc()) {
        $is_department_head = true;
        $department_id = $head_row['department_id'];
        $department_name = $head_row['department_name'];
    }
    $head_check_stmt->close();
} else {
    // If no department_id provided, check if teacher is head of any department
    // If they are head of only one, redirect to that one
    // If they are head of multiple, redirect to dashboard to select
    $head_check_stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ? ORDER BY department_name");
    $head_check_stmt->bind_param("i", $user_id);
    $head_check_stmt->execute();
    $head_result = $head_check_stmt->get_result();
    $departments = [];
    
    while ($head_row = $head_result->fetch_assoc()) {
        $departments[] = $head_row;
    }
    $head_check_stmt->close();
    
    if (count($departments) === 0) {
        // Not a department head at all
        header("Location: teacher_dashboard.php");
        exit();
    } elseif (count($departments) === 1) {
        // Head of only one department, redirect to that one
        header("Location: department_attendance.php?department_id=" . $departments[0]['department_id']);
        exit();
    } else {
        // Head of multiple departments, redirect to dashboard to select
        header("Location: teacher_dashboard.php");
        exit();
    }
}

// If not a department head of the specified department, redirect
if (!$is_department_head) {
    header("Location: teacher_dashboard.php");
    exit();
}

// Fetch all departments the teacher is head of (for the dropdown selector)
$all_user_departments = [];
$all_depts_stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ? ORDER BY department_name");
$all_depts_stmt->bind_param("i", $user_id);
$all_depts_stmt->execute();
$all_depts_result = $all_depts_stmt->get_result();
while ($dept_row = $all_depts_result->fetch_assoc()) {
    $all_user_departments[] = $dept_row;
}
$all_depts_stmt->close();

// Initialize filter variables
$from_date = isset($_GET['from_date']) ? $_GET['from_date'] : date('Y-m-01'); // Default: First day of current month
$to_date = isset($_GET['to_date']) ? $_GET['to_date'] : date('Y-m-d'); // Default: Today

// Fetch attendance summary
$attendance_summary = [];

// Try different table structures - using GROUP BY to ensure unique records
// Use try-catch to handle missing tables gracefully

// First try: teacher_attendance table (most likely for teacher attendance)
try {
    $query = "
        SELECT 
               ta.attendance_id,
               u.username AS teacher_name, 
               ta.attendance_date, 
               c.course_name,
               ta.time_from,
               ta.time_to,
               (TIMESTAMPDIFF(HOUR, ta.time_from, ta.time_to)) AS total_hours,
               ta.status
        FROM teacher_attendance ta
        JOIN users u ON ta.teacher_id = u.user_id
        LEFT JOIN courses c ON ta.course_id = c.course_id
        JOIN department d ON c.department_id = d.department_id
        WHERE d.department_id = ? AND ta.attendance_date BETWEEN ? AND ? AND u.role_id = 3
        GROUP BY ta.attendance_id, u.username, ta.attendance_date, c.course_name, ta.time_from, ta.time_to, ta.status
        ORDER BY u.username, ta.attendance_date
    ";
    
    $stmt = $conn->prepare($query);
    if ($stmt) {
        $stmt->bind_param("iss", $department_id, $from_date, $to_date);
        if ($stmt->execute()) {
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $attendance_summary[] = $row;
            }
        }
        $stmt->close();
    }
} catch (mysqli_sql_exception $e) {
    // Table doesn't exist, continue to next option
}

// If no results, try teachers_attendance table
if (empty($attendance_summary)) {
    try {
        $query = "
            SELECT 
                   ta.attendance_id,
                   u.username AS teacher_name, 
                   ta.attendance_date, 
                   c.course_name,
                   ta.time_from,
                   ta.time_to,
                   (TIMESTAMPDIFF(HOUR, ta.time_from, ta.time_to)) AS total_hours,
                   ta.status
            FROM teachers_attendance ta
            JOIN users u ON ta.user_id = u.user_id
            LEFT JOIN courses c ON ta.course_id = c.course_id
            JOIN department d ON c.department_id = d.department_id
            WHERE d.department_id = ? AND ta.attendance_date BETWEEN ? AND ? AND u.role_id = 3
            GROUP BY ta.attendance_id, u.username, ta.attendance_date, c.course_name, ta.time_from, ta.time_to, ta.status
            ORDER BY u.username, ta.attendance_date
        ";
        
        $stmt = $conn->prepare($query);
        if ($stmt) {
            $stmt->bind_param("iss", $department_id, $from_date, $to_date);
            if ($stmt->execute()) {
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $attendance_summary[] = $row;
                }
            }
            $stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Table doesn't exist, continue to next option
    }
}

// Last alternative: attendance table (might be student attendance, but we'll group by unique teacher/course/date/time)
// Use subquery to get the most recent status per teacher/course/date/time combination
if (empty($attendance_summary)) {
    try {
        $query = "
            SELECT 
                   a.attendance_id,
                   u.username AS teacher_name, 
                   a.attendance_date, 
                   c.course_name,
                   a.time_from,
                   a.time_to,
                   (TIMESTAMPDIFF(HOUR, a.time_from, a.time_to)) AS total_hours,
                   a.status,
                   a.teacher_id, a.course_id, a.recorded_at
            FROM attendance a
            JOIN teachers t ON a.teacher_id = t.teacher_id
            JOIN users u ON t.user_id = u.user_id
            JOIN courses c ON a.course_id = c.course_id
            JOIN department d ON c.department_id = d.department_id
            INNER JOIN (
                SELECT 
                    a2.teacher_id,
                    a2.course_id,
                    a2.attendance_date,
                    a2.time_from,
                    a2.time_to,
                    MAX(a2.attendance_id) AS max_attendance_id
                FROM attendance a2
                JOIN teachers t2 ON a2.teacher_id = t2.teacher_id
                JOIN courses c2 ON a2.course_id = c2.course_id
                JOIN department d2 ON c2.department_id = d2.department_id
                WHERE d2.department_id = ? AND a2.attendance_date BETWEEN ? AND ?
                GROUP BY a2.teacher_id, a2.course_id, a2.attendance_date, a2.time_from, a2.time_to
            ) AS latest ON a.attendance_id = latest.max_attendance_id
            WHERE d.department_id = ? AND a.attendance_date BETWEEN ? AND ?
            ORDER BY u.username, a.attendance_date
        ";
        
        $stmt = $conn->prepare($query);
        if ($stmt) {
            $stmt->bind_param("ississ", $department_id, $from_date, $to_date, $department_id, $from_date, $to_date);
            if ($stmt->execute()) {
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $attendance_summary[] = $row;
                }
            }
            $stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Table doesn't exist or error occurred, try simpler approach
        try {
            // Simpler fallback: just get distinct combinations and pick the first status
            $query = "
                SELECT 
                       MIN(a.attendance_id) AS attendance_id,
                       u.username AS teacher_name, 
                       a.attendance_date, 
                       c.course_name,
                       a.time_from,
                       a.time_to,
                       (TIMESTAMPDIFF(HOUR, a.time_from, a.time_to)) AS total_hours,
                       SUBSTRING_INDEX(GROUP_CONCAT(a.status ORDER BY a.attendance_id DESC), ',', 1) AS status
                FROM attendance a
                JOIN teachers t ON a.teacher_id = t.teacher_id
                JOIN users u ON t.user_id = u.user_id
                JOIN courses c ON a.course_id = c.course_id
                JOIN department d ON c.department_id = d.department_id
                WHERE d.department_id = ? AND a.attendance_date BETWEEN ? AND ?
                GROUP BY u.username, a.attendance_date, c.course_name, a.time_from, a.time_to
                ORDER BY u.username, a.attendance_date
            ";
            
            $stmt = $conn->prepare($query);
            if ($stmt) {
                $stmt->bind_param("iss", $department_id, $from_date, $to_date);
                if ($stmt->execute()) {
                    $result = $stmt->get_result();
                    while ($row = $result->fetch_assoc()) {
                        $attendance_summary[] = $row;
                    }
                }
                $stmt->close();
            }
        } catch (mysqli_sql_exception $e2) {
            // Final fallback failed
        }
    }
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
    padding: 0.45rem 1rem;
    border-radius: 8px;
    font-weight: 600;
    transition: all 0.3s ease;
    box-shadow: 0 2px 4px rgba(220, 53, 69, 0.1);
}
.delete-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 4px 8px rgba(220, 53, 69, 0.2);
}
</style>

<div class="container mt-5">
    <h1 class="text-center mb-4">Department Teachers Attendance Report</h1>
    
    <?php if (count($all_user_departments) > 1): ?>
    <!-- Department Selector (only show if teacher heads multiple departments) -->
    <div class="row mb-3">
        <div class="col-md-6 mx-auto">
            <form method="GET" class="d-flex gap-2">
                <input type="hidden" name="from_date" value="<?php echo htmlspecialchars($from_date); ?>">
                <input type="hidden" name="to_date" value="<?php echo htmlspecialchars($to_date); ?>">
                <label for="department_select" class="form-label align-self-center mb-0">Select Department:</label>
                <select name="department_id" id="department_select" class="form-select" onchange="this.form.submit()">
                    <?php foreach ($all_user_departments as $dept): ?>
                        <option value="<?php echo $dept['department_id']; ?>" <?php echo ($dept['department_id'] == $department_id) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($dept['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>
    <?php endif; ?>
    
    <p class="text-center text-muted mb-4">Department: <strong><?php echo htmlspecialchars($department_name); ?></strong></p>

    <!-- Filter Form -->
    <form method="GET" class="mb-4">
        <input type="hidden" name="department_id" value="<?php echo htmlspecialchars($department_id); ?>">
        <div class="row">
            <div class="col-md-4">
                <label for="from_date" class="form-label">From Date</label>
                <input type="date" class="form-control" name="from_date" id="from_date" value="<?php echo htmlspecialchars($from_date); ?>" required>
            </div>
            <div class="col-md-4">
                <label for="to_date" class="form-label">To Date</label>
                <input type="date" class="form-control" name="to_date" id="to_date" value="<?php echo htmlspecialchars($to_date); ?>" required>
            </div>
            <div class="col-md-4 d-flex align-items-end">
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
                        <th>Time From</th>
                        <th>Time To</th>
                        <th>Hours</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($attendance_summary as $record): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($record['teacher_name']); ?></td>
                            <td><?php echo htmlspecialchars($record['attendance_date']); ?></td>
                            <td><?php echo htmlspecialchars($record['course_name'] ?? 'N/A'); ?></td>
                            <td><?php echo htmlspecialchars($record['time_from'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($record['time_to'] ?? '-'); ?></td>
                            <td><?php echo number_format($record['total_hours'], 2); ?> hours</td>
                            <td>
                                <?php 
                                $status = $record['status'] ?? 'N/A';
                                $status_class = strtolower($status);
                                ?>
                                <span class="badge bg-<?php 
                                    echo $status_class === 'present' ? 'success' : 
                                        ($status_class === 'absent' ? 'danger' : 
                                        ($status_class === 'late' ? 'warning' : 
                                        ($status_class === 'excused' ? 'info' : 'secondary'))); 
                                ?>">
                                    <?php echo htmlspecialchars($status); ?>
                                </span>
                            </td>
                            <td>
                                <?php if (isset($record['teacher_id'])): ?>
                                <button type="button" class="btn btn-sm btn-danger delete-btn" 
                                        data-teacher-id="<?= $record['teacher_id']; ?>"
                                        data-course-id="<?= $record['course_id']; ?>"
                                        data-date="<?= $record['attendance_date']; ?>"
                                        data-time-from="<?= $record['time_from']; ?>"
                                        data-time-to="<?= $record['time_to']; ?>"
                                        data-recorded-at="<?= $record['recorded_at'] ?? ''; ?>"
                                        data-teacher-name="<?= htmlspecialchars($record['teacher_name']); ?>">
                                    🗑️ Delete
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <p class="text-center">No attendance records found for the selected date range.</p>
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
                    🗑️ Yes, Delete Session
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

            // Prepare clean data for POST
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
                    alert('❌ Network or server error. Please check console.');
                },
                complete: function() {
                    btn.prop('disabled', false).html('🗑️ Yes, Delete Session');
                    sessionToDelete = null;
                }
            });
        });
    });
</script>

<?php include 'footer.php'; ?>
