<?php
// attendance_edit.php (single-file: UI + AJAX update)

// ===== Bootstrap error reporting (remove in production) =====
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ===== Session / Auth =====
session_start();
if (!isset($_SESSION['user_id']) || !in_array((int)$_SESSION['role_id'], [1, 3], true)) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    header("Location: index.php");
    exit();
}

// ===== CSRF =====
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ===== DB =====
include 'db_connection.php';

$user_id = (int)$_SESSION['user_id'];
$role_id = (int)$_SESSION['role_id'];
$is_admin = ($role_id === 1);
$headed_departments = [];

if (!$is_admin) {
    $head_stmt = $conn->prepare("
        SELECT department_id, department_name
        FROM department
        WHERE head_user_id = ?
        ORDER BY department_name ASC
    ");
    $head_stmt->bind_param("i", $user_id);
    $head_stmt->execute();
    $head_result = $head_stmt->get_result();
    while ($row = $head_result->fetch_assoc()) {
        $headed_departments[] = $row;
    }
    $head_stmt->close();

    if (empty($headed_departments)) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Unauthorized']);
            exit;
        }
        header("Location: teacher_dashboard.php");
        exit();
    }
}

$allowed_department_ids = $is_admin ? [] : array_map('intval', array_column($headed_departments, 'department_id'));

// ===== AJAX UPDATE HANDLER (same file) =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Handle JSON body or form-urlencoded
    $ctype = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($ctype, 'application/json') !== false) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
    } else {
        $input = $_POST;
    }

    $attendance_id = isset($input['attendance_id']) ? (int)$input['attendance_id'] : 0;
    $action        = $input['action'] ?? 'update';
    $new_status    = isset($input['status']) ? trim($input['status']) : '';
    $csrf_token    = $input['csrf_token'] ?? '';

    header('Content-Type: application/json');

    if (!$attendance_id || !$csrf_token) {
        echo json_encode(['success' => false, 'message' => 'Missing parameters.']);
        exit;
    }
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf_token)) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
        exit;
    }

    if ($action === 'update') {
        $valid_statuses = ['Present','Absent','Late','Excused'];
        if (!$new_status || !in_array($new_status, $valid_statuses, true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status value.']);
            exit;
        }
    }

    // ensure record exists and stays within the allowed department scope
    $chk_sql = "
        SELECT a.attendance_id
        FROM attendance a
        JOIN courses c ON a.course_id = c.course_id
        WHERE a.attendance_id = ?
    ";
    if (!$is_admin) {
        $chk_sql .= " AND c.department_id IN (" . implode(',', $allowed_department_ids) . ")";
    }
    $chk = $conn->prepare($chk_sql);
    $chk->bind_param("i", $attendance_id);
    $chk->execute();
    $exists = $chk->get_result()->fetch_assoc();
    $chk->close();

    if (!$exists) {
        echo json_encode(['success' => false, 'message' => 'Record not found.']);
        exit;
    }

    if ($action === 'delete') {
        $del = $conn->prepare("DELETE FROM attendance WHERE attendance_id = ?");
        $del->bind_param("i", $attendance_id);
        $ok = $del->execute();
        $del->close();
        echo json_encode(['success' => (bool)$ok, 'message' => $ok ? 'Deleted' : 'Delete failed.']);
        exit;
    } else {
        // update
        $upd = $conn->prepare("UPDATE attendance SET status = ? WHERE attendance_id = ?");
        $upd->bind_param("si", $new_status, $attendance_id);
        $ok = $upd->execute();
        $upd->close();

        echo json_encode(['success' => (bool)$ok, 'message' => $ok ? 'Updated' : 'Database update failed.']);
        exit;
    }
}

// ===== UI FILTERS / DATA =====
$selected_course_id     = $_GET['course_id']      ?? 0;
$selected_department_id = $_GET['department_id']  ?? '';
$selected_year          = $_GET['year']           ?? date('Y');
$selected_semester      = $_GET['semester']       ?? 1;
$selected_from_date     = $_GET['from_date']      ?? date('Y-m-01');
$selected_to_date       = $_GET['to_date']        ?? date('Y-m-d');

$records = [];
$access_error = '';

if (!$is_admin) {
    if ($selected_department_id === '' && count($headed_departments) === 1) {
        $selected_department_id = (string)$headed_departments[0]['department_id'];
    }

    if ($selected_department_id !== '' && !in_array((int)$selected_department_id, $allowed_department_ids, true)) {
        $selected_department_id = count($headed_departments) === 1 ? (string)$headed_departments[0]['department_id'] : '';
        $selected_course_id = 0;
        $access_error = 'You can edit attendance only for your department.';
    }
}

// If course selected, fetch editable rows
if ($selected_course_id) {
    $query = "
        SELECT 
            a.attendance_id,
            a.attendance_date,
            a.time_from,
            a.time_to,
            a.status,
            s.student_id,
            s.full_name,
            c.course_name
        FROM attendance a
        JOIN students s ON a.student_id = s.student_id
        JOIN courses  c ON a.course_id  = c.course_id
        WHERE a.course_id = ?
          AND a.attendance_date BETWEEN ? AND ?
    ";
    if (!$is_admin) {
        $query .= " AND c.department_id IN (" . implode(',', $allowed_department_ids) . ")";
    }
    $query .= " ORDER BY s.full_name ASC, a.attendance_date ASC, a.time_from ASC";
    $stmt = $conn->prepare($query);
    $stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        // compute display duration (hours)
        $duration_stmt = $conn->prepare("SELECT TIMESTAMPDIFF(MINUTE, ?, ?) AS minutes");
        $duration_stmt->bind_param("ss", $row['time_from'], $row['time_to']);
        $duration_stmt->execute();
        $dur_res = $duration_stmt->get_result()->fetch_assoc();
        $duration_stmt->close();
        $row['duration_hours'] = round(($dur_res['minutes'] ?? 0) / 60, 2);

        $records[] = $row;
    }
    $stmt->close();
}

// ===== PAGE LAYOUT =====
include 'header.php';
include 'navbar.php';
?>
<style>
:root {
    --primary-color: #4a6fa5;
    --primary-dark: #3d5a85;
    --success-color: #28a745;
    --warning-color: #ffc107;
    --danger-color: #dc3545;
    --info-color: #17a2b8;
    --light-bg: #f8f9fa;
    --card-shadow: 0 2px 8px rgba(0,0,0,0.1);
    --hover-shadow: 0 4px 16px rgba(0,0,0,0.15);
}

body {
    background: linear-gradient(135deg, #f5f7fa 0%, #e9ecef 100%);
    min-height: 100vh;
    overflow-x: hidden;
    display: flex;
    flex-direction: column;
}

.page-header {
    background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-dark) 100%);
    color: white;
    padding: 2rem 0;
    margin: 0 0 2rem 0;
    box-shadow: var(--card-shadow);
    margin-left: calc(-50vw + 50%);
    margin-right: calc(-50vw + 50%);
    padding-left: calc(50vw - 50%);
    padding-right: calc(50vw - 50%);
}

.page-header h1 {
    font-weight: 600;
    margin: 0;
    font-size: 2rem;
    text-shadow: 2px 2px 4px rgba(0,0,0,0.2);
}

.page-header p {
    margin: 0.5rem 0 0;
    opacity: 0.95;
    font-size: 1rem;
}

.filter-card {
    background: white;
    border-radius: 12px;
    box-shadow: var(--card-shadow);
    padding: 2rem;
    margin-bottom: 2rem;
    transition: all 0.3s ease;
    max-width: 100%;
}

.filter-card:hover {
    box-shadow: var(--hover-shadow);
}

.filter-card h5 {
    color: var(--primary-color);
    font-weight: 600;
    margin-bottom: 1.5rem;
    font-size: 1.1rem;
    display: flex;
    align-items: center;
    gap: 0.5rem;
}

.filter-card h5::before {
    content: "⚙";
    font-size: 1.3rem;
}

.form-label {
    font-weight: 600;
    color: #495057;
    margin-bottom: 0.5rem;
    font-size: 0.9rem;
}

.form-select, .form-control {
    border: 2px solid #e9ecef;
    border-radius: 8px;
    padding: 0.6rem 0.75rem;
    transition: all 0.3s ease;
    font-size: 0.95rem;
}

.form-select:focus, .form-control:focus {
    border-color: var(--primary-color);
    box-shadow: 0 0 0 0.2rem rgba(74, 111, 165, 0.15);
}

.btn-primary {
    background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-dark) 100%);
    border: none;
    border-radius: 8px;
    padding: 0.6rem 1.5rem;
    font-weight: 600;
    transition: all 0.3s ease;
    box-shadow: 0 2px 6px rgba(74, 111, 165, 0.3);
}

.btn-primary:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 12px rgba(74, 111, 165, 0.4);
}

.results-card {
    background: white;
    border-radius: 12px;
    box-shadow: var(--card-shadow);
    padding: 1.5rem;
    transition: all 0.3s ease;
    max-width: 100%;
    overflow: hidden;
}

.results-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 1.5rem;
    padding-bottom: 1rem;
    border-bottom: 2px solid #e9ecef;
}

.results-header h3 {
    color: var(--primary-color);
    font-weight: 600;
    margin: 0;
    font-size: 1.3rem;
}

.status-legend {
    display: flex;
    gap: 0.5rem;
    flex-wrap: wrap;
}

.badge-status { 
    font-size: .85rem;
    padding: 0.4rem 0.8rem;
    border-radius: 20px;
    font-weight: 600;
    letter-spacing: 0.3px;
}

.status-present  { 
    background: linear-gradient(135deg, #d1e7dd 0%, #c3e6cb 100%);
    color: #0f5132;
    border: 1px solid #badbcc;
}

.status-absent   { 
    background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%);
    color: #842029;
    border: 1px solid #f1aeb5;
}

.status-late     { 
    background: linear-gradient(135deg, #fff3cd 0%, #ffe69c 100%);
    color: #664d03;
    border: 1px solid #ffe0a1;
}

.status-excused  { 
    background: linear-gradient(135deg, #cfe2ff 0%, #b6d4fe 100%);
    color: #084298;
    border: 1px solid #9ec5fe;
}

.table-container {
    border-radius: 12px;
    overflow: hidden;
    box-shadow: inset 0 0 0 1px #e9ecef;
    width: 100%;
}

.table-fixed {
    max-height: 65vh;
    overflow-y: auto;
    overflow-x: auto;
}

.table-fixed::-webkit-scrollbar {
    width: 8px;
    height: 8px;
}

.table-fixed::-webkit-scrollbar-track {
    background: #f1f1f1;
    border-radius: 10px;
}

.table-fixed::-webkit-scrollbar-thumb {
    background: var(--primary-color);
    border-radius: 10px;
}

.table-fixed::-webkit-scrollbar-thumb:hover {
    background: var(--primary-dark);
}

.table {
    margin-bottom: 0;
}

.table thead th { 
    position: sticky;
    top: 0;
    background: linear-gradient(135deg, var(--primary-color) 0%, var(--primary-dark) 100%);
    color: white;
    z-index: 10;
    font-weight: 600;
    font-size: 0.9rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    padding: 1rem 0.75rem;
    border: none;
}

.table tbody tr {
    transition: all 0.2s ease;
    border-bottom: 1px solid #e9ecef;
}

.table tbody tr:hover {
    background-color: #f8f9fa;
    box-shadow: 0 2px 4px rgba(0,0,0,0.08);
}

.table tbody td {
    padding: 1rem 0.75rem;
    vertical-align: middle;
    font-size: 0.9rem;
}

.status-select {
    border: 2px solid #e9ecef;
    border-radius: 6px;
    font-size: 0.85rem;
    padding: 0.4rem 0.6rem;
}

.save-btn {
    border-radius: 6px;
    font-weight: 600;
    padding: 0.45rem 1.2rem;
    font-size: 0.85rem;
    transition: all 0.3s ease;
    box-shadow: 0 2px 4px rgba(40, 167, 69, 0.2);
}

.save-btn:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 8px rgba(40, 167, 69, 0.3);
}

.btn-outline-success {
    border: 2px solid var(--success-color);
    background: white;
    color: var(--success-color);
}

.no-records {
    text-align: center;
    padding: 3rem;
    color: #6c757d;
    font-size: 1.1rem;
}

.no-records::before {
    content: "📋";
    display: block;
    font-size: 3rem;
    margin-bottom: 1rem;
}

@media (max-width: 768px) {
    .page-header h1 {
        font-size: 1.5rem;
    }
    
    .filter-card {
        padding: 1.5rem;
    }
    
    .results-header {
        flex-direction: column;
        gap: 1rem;
        align-items: flex-start;
    }
    
    .status-legend {
        width: 100%;
    }
}

.loading-overlay {
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    display: none;
    justify-content: center;
    align-items: center;
    z-index: 9999;
}

.loading-spinner {
    color: white;
    font-size: 2rem;
}

/* Custom Modal Styles */
.modal-content {
    border-radius: 15px;
    border: none;
    box-shadow: 0 10px 30px rgba(0,0,0,0.2);
    overflow: hidden;
}
.modal-header {
    background: linear-gradient(135deg, var(--danger-color) 0%, #b02a37 100%);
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
.btn-secondary {
    border-radius: 8px;
    padding: 0.6rem 1.5rem;
    font-weight: 600;
    border: 2px solid #dee2e6;
    background: white;
    color: #6c757d;
}
.btn-secondary:hover {
    background: #e9ecef;
    color: #495057;
    border-color: #ced4da;
}
.modal-confirm-btn {
    background: linear-gradient(135deg, var(--danger-color) 0%, #b02a37 100%);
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
</style>

<div class="loading-overlay" id="loadingOverlay">
    <div class="loading-spinner">
        <div class="spinner-border" role="status">
            <span class="visually-hidden">Loading...</span>
        </div>
    </div>
</div>

<div class="page-header">
    <div class="container">
        <h1>📝 Attendance Editor</h1>
        <p>Manage and update student attendance records</p>
    </div>
</div>

<div class="container" style="flex: 1 0 auto; padding-bottom: 2rem;">
    <div class="filter-card">
        <h5>Filter Attendance Records</h5>
        <form method="GET" class="mb-0" id="filterForm">
        <div class="row">
            <div class="col-md-3">
                <label for="department_id" class="form-label">Select Department</label>
                <select class="form-select" id="department_id" name="department_id" required <?= (!$is_admin && count($headed_departments) === 1) ? 'disabled' : ''; ?>>
                    <option value="" disabled <?= $selected_department_id ? '' : 'selected'; ?>>Select a department</option>
                    <?php
                    if ($is_admin):
                    $dept_result = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
                    while ($dept = $dept_result->fetch_assoc()):
                    ?>
                        <option value="<?= $dept['department_id']; ?>" <?= ($selected_department_id == $dept['department_id']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($dept['department_name']); ?>
                        </option>
                    <?php endwhile; else: foreach ($headed_departments as $dept): ?>
                        <option value="<?= (int)$dept['department_id']; ?>" <?= ((int)$selected_department_id === (int)$dept['department_id']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($dept['department_name']); ?>
                        </option>
                    <?php endforeach; endif; ?>
                </select>
                <?php if (!$is_admin && count($headed_departments) === 1): ?>
                    <input type="hidden" name="department_id" value="<?= (int)$selected_department_id; ?>">
                <?php endif; ?>
            </div>

            <div class="col-md-2">
                <label for="year" class="form-label">Academic Year</label>
                <select class="form-select" name="year" id="year" required>
                    <?php
                    for ($y = 2024; $y <= 2029; $y++) {
                        $display = $y . '-' . ($y + 1);
                        $selected = ($selected_year == $y) ? 'selected' : '';
                        echo "<option value=\"$y\" $selected>$display</option>";
                    }
                    ?>
                </select>
            </div>

            <div class="col-md-2">
                <label for="semester" class="form-label">Semester</label>
                <select class="form-select" name="semester" id="semester" required>
                    <?php for ($i=1; $i<=4; $i++): ?>
                        <option value="<?= $i; ?>" <?= ($selected_semester == $i) ? 'selected' : ''; ?>><?= $i; ?></option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="col-md-3">
                <label for="course_id" class="form-label">Select Course</label>
                <select class="form-select" id="course_id" name="course_id" required>
                    <option value="" disabled <?= $selected_course_id ? '' : 'selected'; ?>>Select a course</option>
                </select>
            </div>

            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100">
                    🔍 Generate Report
                </button>
            </div>
        </div>

        <div class="row mt-3">
            <div class="col-md-3">
                <label for="from_date" class="form-label">📅 From Date</label>
                <input type="date" class="form-control" name="from_date" id="from_date" value="<?= htmlspecialchars($selected_from_date); ?>" required>
            </div>
            <div class="col-md-3">
                <label for="to_date" class="form-label">📅 To Date</label>
                <input type="date" class="form-control" name="to_date" id="to_date" value="<?= htmlspecialchars($selected_to_date); ?>" required>
            </div>
        </div>
    </form>
    </div>

    <?php if ($access_error !== ''): ?>
        <div class="alert alert-warning"><?= htmlspecialchars($access_error); ?></div>
    <?php endif; ?>

    <?php if ($selected_course_id && empty($records)): ?>
        <div class="results-card">
            <div class="no-records">
                No attendance records found for the selected filters.
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($records)): ?>
        <div class="results-card">
            <div class="results-header">
                <div>
                    <h3>✏️ Editable Attendance (<span id="recordCount"><?= count($records); ?></span> records)</h3>
                </div>
                <div class="status-legend">
                    <span class="badge badge-status status-present">✓ Present</span>
                    <span class="badge badge-status status-absent">✗ Absent</span>
                    <span class="badge badge-status status-late">⏰ Late</span>
                    <span class="badge badge-status status-excused">📝 Excused</span>
                </div>
            </div>
            
            <div class="mb-3">
                <div class="row">
                    <div class="col-md-6">
                        <label for="liveSearch" class="form-label">🔍 Search Student Name</label>
                        <input type="text" class="form-control" id="liveSearch" 
                               placeholder="Type to search..." autocomplete="off">
                    </div>
                </div>
            </div>

            <div class="table-container">
                <div class="table-responsive table-fixed">
            <table class="table table-bordered align-middle">
                <thead>
                    <tr>
                        <th style="min-width:220px;">👤 Student</th>
                        <th style="min-width:120px;">📅 Date</th>
                        <th style="min-width:140px;">🕐 Time From</th>
                        <th style="min-width:140px;">🕑 Time To</th>
                        <th style="min-width:110px;">⏱️ Hours</th>
                        <th style="min-width:220px;">📊 Status</th>
                        <th style="min-width:120px;">⚡ Action</th>
                    </tr>
                </thead>
                <tbody id="attendanceBody">
                    <?php foreach ($records as $r): 
                        $statusClass = 'status-' . strtolower($r['status']);
                    ?>
                    <tr id="row-<?= (int)$r['attendance_id']; ?>">
                        <td><?= htmlspecialchars($r['full_name']); ?></td>
                        <td><?= htmlspecialchars($r['attendance_date']); ?></td>
                        <td><?= htmlspecialchars(substr($r['time_from'], 0, 5)); ?></td>
                        <td><?= htmlspecialchars(substr($r['time_to'], 0, 5)); ?></td>
                        <td><?= number_format($r['duration_hours'], 2); ?></td>
                        <td>
                            <div class="d-flex gap-2 align-items-center">
                                <select class="form-select form-select-sm status-select" data-id="<?= (int)$r['attendance_id']; ?>">
                                    <?php foreach (['Present','Absent','Late','Excused'] as $opt): ?>
                                        <option value="<?= $opt; ?>" <?= ($r['status'] === $opt) ? 'selected' : ''; ?>><?= $opt; ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="badge badge-status <?= $statusClass; ?> current-badge">
                                    <?= htmlspecialchars($r['status']); ?>
                                </span>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex gap-1">
                                <button type="button" class="btn btn-sm btn-success save-btn" data-id="<?= (int)$r['attendance_id']; ?>" title="Save Status">
                                    💾 Save
                                </button>
                                <button type="button" class="btn btn-sm btn-danger delete-btn" data-id="<?= (int)$r['attendance_id']; ?>" title="Delete Record">
                                    🗑️ Delete
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteModalLabel">⚠️ Confirm Deletion</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                Are you sure you want to delete the attendance record for <strong id="deleteStudentName"></strong>?
                <p class="text-danger mt-2 mb-0"><small>This action cannot be undone.</small></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn modal-confirm-btn" id="confirmDeleteBtn">
                    🗑️ Yes, Delete
                </button>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>

<script>
document.addEventListener("DOMContentLoaded", function () {
    const csrfToken = "<?= $_SESSION['csrf_token']; ?>";
    const departmentSelect = document.getElementById("department_id");

    function loadCourses() {
        const deptId  = departmentSelect.value;
        const year    = document.getElementById("year").value;
        const sem     = document.getElementById("semester").value;

        if (deptId && year && sem) {
            fetch(`fetch_courses.php?department_id=${deptId}&year=${year}&semester=${sem}`)
                .then(res => res.json())
                .then(data => {
                    const courseSelect = document.getElementById("course_id");
                    courseSelect.innerHTML = '<option value="" disabled selected>Select a course</option>';
                    data.forEach(course => {
                        const option = document.createElement("option");
                        option.value = course.course_id;
                        option.textContent = course.course_name;
                        courseSelect.appendChild(option);
                    });
                    const preselected = "<?= (int)$selected_course_id; ?>";
                    if (preselected) courseSelect.value = preselected;
                })
                .catch(() => {});
        }
    }

    departmentSelect.addEventListener("change", loadCourses);
    document.getElementById("year").addEventListener("change", loadCourses);
    document.getElementById("semester").addEventListener("change", loadCourses);
    loadCourses();

    // Show loading overlay on form submit
    document.getElementById("filterForm").addEventListener("submit", function() {
        document.getElementById("loadingOverlay").style.display = "flex";
    });

    // Live search functionality
    const liveSearchInput = document.getElementById("liveSearch");
    if (liveSearchInput) {
        liveSearchInput.addEventListener("input", function() {
            const searchTerm = this.value.toLowerCase().trim();
            const tableBody = document.getElementById("attendanceBody");
            const rows = tableBody.getElementsByTagName("tr");
            let visibleCount = 0;

            for (let row of rows) {
                const studentName = row.cells[0].textContent.toLowerCase();
                if (studentName.includes(searchTerm)) {
                    row.style.display = "";
                    visibleCount++;
                } else {
                    row.style.display = "none";
                }
            }

            // Update record count
            document.getElementById("recordCount").textContent = visibleCount;
        });
    }

    function setBadge(el, status) {
        const map = {
            'Present': 'status-present',
            'Absent' : 'status-absent',
            'Late'   : 'status-late',
            'Excused': 'status-excused'
        };
        el.classList.remove('status-present','status-absent','status-late','status-excused');
        el.classList.add(map[status] || 'status-present');
        el.textContent = status;
    }

    document.querySelectorAll('.status-select').forEach(sel => {
        sel.addEventListener('change', (e) => {
            const tr = e.target.closest('tr');
            const badge = tr.querySelector('.current-badge');
            setBadge(badge, e.target.value);
        });
    });

    document.querySelectorAll('.save-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            const id = e.target.getAttribute('data-id');
            const tr = document.getElementById('row-' + id);
            const select = tr.querySelector('.status-select');
            const newStatus = select.value;

            e.target.disabled = true;
            e.target.innerHTML = '⏳ Saving...';

            try {
                const res = await fetch(location.href, {
                    method: 'POST',
                    headers: {'Content-Type':'application/json'},
                    body: JSON.stringify({
                        attendance_id: id,
                        action: 'update',
                        status: newStatus,
                        csrf_token: csrfToken
                    })
                });
                const data = await res.json();
                if (data.success) {
                    e.target.classList.remove('btn-success');
                    e.target.classList.add('btn-outline-success');
                    e.target.innerHTML = '✓ Saved';
                    
                    // Add success animation to row
                    tr.style.backgroundColor = '#d1e7dd';
                    setTimeout(() => {
                        tr.style.backgroundColor = '';
                    }, 500);
                    
                    setTimeout(() => {
                        e.target.classList.remove('btn-outline-success');
                        e.target.classList.add('btn-success');
                        e.target.innerHTML = '💾 Save';
                        e.target.disabled = false;
                    }, 1500);
                } else {
                    alert('❌ ' + (data.message || 'Failed to update.'));
                    e.target.innerHTML = '💾 Save';
                    e.target.disabled = false;
                }
            } catch (err) {
                alert('❌ Network error. Please try again.');
                e.target.innerHTML = '💾 Save';
                e.target.disabled = false;
            }
        });
    });

    // Handle Delete button (Modal Version)
    const deleteModal = new bootstrap.Modal(document.getElementById('deleteModal'));
    let recordToDelete = null;

    document.querySelectorAll('.delete-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const id = e.target.getAttribute('data-id');
            const tr = document.getElementById('row-' + id);
            const studentName = tr.cells[0].textContent;
            
            recordToDelete = { id, tr, btn: e.target };
            document.getElementById('deleteStudentName').textContent = studentName;
            deleteModal.show();
        });
    });

    document.getElementById('confirmDeleteBtn').addEventListener('click', async function() {
        if (!recordToDelete) return;

        const { id, tr, btn } = recordToDelete;
        const confirmBtn = this;

        confirmBtn.disabled = true;
        confirmBtn.innerHTML = '⏳ Deleting...';

        try {
            const res = await fetch(location.href, {
                method: 'POST',
                headers: {'Content-Type':'application/json'},
                body: JSON.stringify({
                    attendance_id: id,
                    action: 'delete',
                    csrf_token: csrfToken
                })
            });
            const data = await res.json();
            
            if (data.success) {
                deleteModal.hide();
                // Fade out and remove row
                tr.style.transition = 'all 0.5s ease';
                tr.style.opacity = '0';
                tr.style.transform = 'translateX(20px)';
                setTimeout(() => {
                    tr.remove();
                    // Update count
                    const countEl = document.getElementById("recordCount");
                    countEl.textContent = parseInt(countEl.textContent) - 1;
                }, 500);
            } else {
                alert('❌ ' + (data.message || 'Failed to delete.'));
            }
        } catch (err) {
            alert('❌ Network error. Please try again.');
        } finally {
            confirmBtn.disabled = false;
            confirmBtn.innerHTML = '🗑️ Yes, Delete';
            recordToDelete = null;
        }
    });
});
</script>
