<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$error = "";
$success = "";

// Fetch departments
$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

// Capture filter values
$selected_department_id = $_POST['department_id'] ?? '';
$selected_year = $_POST['year'] ?? date('Y');
$selected_semester = $_POST['semester'] ?? 1;

// Suspend All / Unsuspend All for filtered courses
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['department_id'], $_POST['year'], $_POST['semester'])) {
    $new_status = $_POST['action'] === 'suspend_all' ? 1 : 0;
    $selected_department_id = $_POST['department_id'];
    $selected_year = $_POST['year'];
    $selected_semester = $_POST['semester'];

    $stmt = $conn->prepare("
        UPDATE assign_teachers_courses a
        JOIN courses c ON a.course_id = c.course_id
        SET a.suspended = ?
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
    ");
    $stmt->bind_param("iiii", $new_status, $selected_department_id, $selected_year, $selected_semester);
    if ($stmt->execute()) {
        $success = $new_status ? "Filtered assignments suspended." : "Filtered assignments unsuspended.";
    } else {
        $error = "Failed to update suspension.";
    }
    $stmt->close();
}

// Suspend/Unsuspend individual row
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_suspension_id'])) {
    $assign_id = intval($_POST['toggle_suspension_id']);
    $current_status = intval($_POST['current_status']);
    $new_status = $current_status === 1 ? 0 : 1;

    $selected_department_id = $_POST['department_id'];
    $selected_year = $_POST['year'];
    $selected_semester = $_POST['semester'];

    $stmt = $conn->prepare("UPDATE assign_teachers_courses SET suspended = ? WHERE assign_id = ?");
    $stmt->bind_param("ii", $new_status, $assign_id);
    if ($stmt->execute()) {
        $success = $new_status ? "Assignment suspended." : "Assignment unsuspended.";
    } else {
        $error = "Failed to update.";
    }
    $stmt->close();
}

// Delete assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_assignment_id'])) {
    $assign_id = intval($_POST['delete_assignment_id']);
    $selected_department_id = $_POST['department_id'];
    $selected_year = $_POST['year'];
    $selected_semester = $_POST['semester'];

    $stmt = $conn->prepare("DELETE FROM assign_teachers_courses WHERE assign_id = ?");
    $stmt->bind_param("i", $assign_id);
    if ($stmt->execute()) {
        $success = "Assignment deleted.";
    } else {
        $error = "Failed to delete.";
    }
    $stmt->close();
}

// Fetch teachers
$teachers = [];
$result = $conn->query("SELECT teacher_id, user_id FROM teachers");
while ($row = $result->fetch_assoc()) {
    $stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $row['user_id']);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $teachers[] = ['teacher_id' => $row['teacher_id'], 'username' => $user['username'] ?? 'Unknown'];
    $stmt->close();
}

// Fetch filtered courses
$courses = [];
if ($selected_department_id) {
    $stmt = $conn->prepare("
        SELECT c.course_id, c.course_name, d.department_name, c.year 
        FROM courses c 
        JOIN department d ON c.department_id = d.department_id 
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
    ");
    $stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $courses[] = $row;
    }
    $stmt->close();
}

// Assign teacher
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['teacher_id'], $_POST['course_id'])) {
    $teacher_id = intval($_POST['teacher_id']);
    $course_id = intval($_POST['course_id']);

    $selected_department_id = $_POST['department_id'];
    $selected_year = $_POST['year'];
    $selected_semester = $_POST['semester'];

    if ($teacher_id > 0 && $course_id > 0) {
        $check = $conn->prepare("SELECT * FROM assign_teachers_courses WHERE teacher_id = ? AND course_id = ?");
        $check->bind_param("ii", $teacher_id, $course_id);
        $check->execute();
        $exists = $check->get_result()->num_rows > 0;
        $check->close();

        if ($exists) {
            $error = "This teacher is already assigned.";
        } else {
            $stmt = $conn->prepare("INSERT INTO assign_teachers_courses (teacher_id, course_id, assigned_at, suspended) VALUES (?, ?, NOW(), 0)");
            $stmt->bind_param("ii", $teacher_id, $course_id);
            if ($stmt->execute()) {
                $success = "Assignment created.";
            } else {
                $error = "Failed to assign.";
            }
            $stmt->close();
        }
    } else {
        $error = "Invalid input.";
    }
}

// Fetch current assignments
$assignments = [];
if ($selected_department_id) {
    $stmt = $conn->prepare("
        SELECT 
            a.assign_id, u.username AS teacher_username, c.course_name, 
            d.department_name, c.year, a.assigned_at, a.suspended 
        FROM assign_teachers_courses a
        JOIN teachers t ON a.teacher_id = t.teacher_id
        JOIN users u ON t.user_id = u.user_id
        JOIN courses c ON a.course_id = c.course_id
        JOIN department d ON c.department_id = d.department_id
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
    ");
    $stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) $assignments[] = $row;
    $stmt->close();
}

include 'header.php';
include 'navbar.php';
?>

<!-- DataTables + Select2 CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css">

<div class="container mt-5">
    <h1 class="text-center mb-4">Assign Teachers to Courses</h1>

    <?php if ($success): ?><div class="alert alert-success"><?= $success ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

    <!-- Filter Form -->
    <form method="POST" class="card shadow-sm p-4 mb-4">
        <h3>Filter Courses</h3>
        <div class="row">
            <div class="col-md-4">
                <label>Department</label>
                <select name="department_id" class="form-select" required>
                    <option value="">-- Select Department --</option>
                    <?php
                    $departments->data_seek(0);
                    while ($dept = $departments->fetch_assoc()):
                    ?>
                        <option value="<?= $dept['department_id'] ?>" <?= $dept['department_id'] == $selected_department_id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dept['department_name']) ?>
                        </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label>Year</label>
                <select name="year" class="form-select" required>
                    <option value="2024-2025" <?= $selected_year == '2024-2025' ? 'selected' : '' ?>>2024-2025</option>
                    <option value="2025-2026" <?= $selected_year == '2025-2026' ? 'selected' : '' ?>>2025-2026</option>
                    <option value="2026-2027" <?= $selected_year == '2026-2027' ? 'selected' : '' ?>>2026-2027</option>
                    <option value="2027-2028" <?= $selected_year == '2027-2028' ? 'selected' : '' ?>>2027-2028</option>
                    <option value="2028-2029" <?= $selected_year == '2028-2029' ? 'selected' : '' ?>>2028-2029</option>
                    <option value="2029-2030" <?= $selected_year == '2029-2030' ? 'selected' : '' ?>>2029-2030</option>
                </select>
            </div>
            <div class="col-md-2">
                <label>Semester</label>
                <select name="semester" class="form-select">
                    <?php for ($i = 1; $i <= 4; $i++): ?>
                        <option value="<?= $i ?>" <?= $i == $selected_semester ? 'selected' : '' ?>><?= $i ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex align-items-end">
                <button class="btn btn-primary w-100">Filter</button>
            </div>
        </div>
    </form>

    <!-- Assign Teacher Form -->
    <form method="POST" class="card shadow-sm p-4 mb-4">
        <h3>Assign a Teacher</h3>
        <input type="hidden" name="department_id" value="<?= $selected_department_id ?>">
        <input type="hidden" name="year" value="<?= $selected_year ?>">
        <input type="hidden" name="semester" value="<?= $selected_semester ?>">

        <div class="mb-3">
            <label>Teacher</label>
            <select name="teacher_id" id="teacherSelect" class="form-select" data-placeholder="Search or select a teacher" required>
                <?php foreach ($teachers as $t): ?>
                    <option value="<?= $t['teacher_id'] ?>"><?= htmlspecialchars($t['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="mb-3">
            <label>Course</label>
            <select name="course_id" id="courseSelect" class="form-select" required>
                <?php foreach ($courses as $c): ?>
                    <option value="<?= $c['course_id'] ?>">
                        <?= htmlspecialchars($c['course_name'] . ' (' . $c['department_name'] . ' - ' . $c['year'] . ')') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-success">Assign</button>
    </form>

    <!-- Suspend/Unsuspend Buttons -->
    <form method="POST" class="mb-3 d-flex justify-content-end gap-2">
        <input type="hidden" name="department_id" value="<?= $selected_department_id ?>">
        <input type="hidden" name="year" value="<?= $selected_year ?>">
        <input type="hidden" name="semester" value="<?= $selected_semester ?>">
        <button name="action" value="suspend_all" class="btn btn-warning">Suspend All</button>
        <button name="action" value="unsuspend_all" class="btn btn-success">Unsuspend All</button>
    </form>

    <!-- Current Assignments -->
    <div class="card shadow-sm p-4">
        <h3>Current Assignments</h3>
        <?php if (!empty($assignments)): ?>
            <table id="assignmentsTable" class="table table-bordered table-striped w-100">
                <thead class="table-dark">
                    <tr>
                        <th>Teacher</th>
                        <th>Course</th>
                        <th>Department</th>
                        <th>Year</th>
                        <th>Assigned At</th>
                        <th>Suspended</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($assignments as $a): ?>
                        <tr>
                            <td><?= htmlspecialchars($a['teacher_username']) ?></td>
                            <td><?= htmlspecialchars($a['course_name']) ?></td>
                            <td><?= htmlspecialchars($a['department_name']) ?></td>
                            <td><?= htmlspecialchars($a['year']) ?></td>
                            <td><?= htmlspecialchars($a['assigned_at']) ?></td>
                            <td><?= $a['suspended'] ? 'Yes' : 'No' ?></td>
                            <td>
                                <form method="POST" style="display:inline;">
                                    <input type="hidden" name="toggle_suspension_id" value="<?= $a['assign_id'] ?>">
                                    <input type="hidden" name="current_status" value="<?= $a['suspended'] ?>">
                                    <input type="hidden" name="department_id" value="<?= $selected_department_id ?>">
                                    <input type="hidden" name="year" value="<?= $selected_year ?>">
                                    <input type="hidden" name="semester" value="<?= $selected_semester ?>">
                                    <button class="btn btn-sm btn-warning"><?= $a['suspended'] ? 'Unsuspend' : 'Suspend' ?></button>
                                </form>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this assignment?');">
                                    <input type="hidden" name="delete_assignment_id" value="<?= $a['assign_id'] ?>">
                                    <input type="hidden" name="department_id" value="<?= $selected_department_id ?>">
                                    <input type="hidden" name="year" value="<?= $selected_year ?>">
                                    <input type="hidden" name="semester" value="<?= $selected_semester ?>">
                                    <button class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p>No assignments found for selected filters.</p>
        <?php endif; ?>
    </div>
</div>

<!-- JS libraries -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<!-- Select2 JS -->
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
$(document).ready(function () {
    // DataTable
    $('#assignmentsTable').DataTable({
        responsive: true,
        dom: 'Bfrtip',
        buttons: ['copy', 'csv', 'excel', 'pdf', 'print']
    });

    // Select2 for teacher
    const $teacher = $('#teacherSelect');
    $teacher.select2({
        theme: 'bootstrap-5',
        width: '100%',
        placeholder: $teacher.data('placeholder') || 'Search teacher…',
        allowClear: true
    });

    // Optional: Select2 for course
    $('#courseSelect').select2({
        theme: 'bootstrap-5',
        width: '100%',
        placeholder: 'Search course…',
        allowClear: true
    });
});
</script>

<?php include 'footer.php'; ?>
