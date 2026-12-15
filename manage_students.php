<?php

/**
 * Advanced Student Management System
 * Optimized for Performance & Modern Design
 */

// Error handling (disable in production)
if (($_SERVER['SERVER_NAME'] ?? '') !== 'production') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    // Suppress deprecation warnings (especially from third-party libraries like phpqrcode)
    error_reporting(E_ALL & ~E_DEPRECATED);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('log_errors', 1);
}

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

include 'db_connection.php';
require_once 'phpqrcode/qrlib.php';

// Ensure withdrawal_reason column exists in students table
$has_withdrawal_reason = true;
$check_col = $conn->query("SHOW COLUMNS FROM students LIKE 'withdrawal_reason'");
if ($check_col && $check_col->num_rows === 0) {
    try {
        $conn->query("ALTER TABLE students ADD COLUMN withdrawal_reason TEXT NULL AFTER status");
    } catch (mysqli_sql_exception $e) {
        // Column could not be added (e.g., insufficient permissions) - fall back below
    }
    $check_col = $conn->query("SHOW COLUMNS FROM students LIKE 'withdrawal_reason'");
    $has_withdrawal_reason = $check_col && $check_col->num_rows > 0;
}
$withdrawal_reason_select = $has_withdrawal_reason ? 's.withdrawal_reason,' : "NULL AS withdrawal_reason,";

// Ensure qrcodes directory exists (using absolute path)
$qrcodes_dir = __DIR__ . '/qrcodes';
if (!is_dir($qrcodes_dir)) {
    mkdir($qrcodes_dir, 0777, true);
}

// AJAX endpoint for checking student count
if (isset($_GET['check_students'])) {
    $selected_department = $_GET['department_id'] ?? 'all';
    $selected_stage = $_GET['stage'] ?? 'all';

    $count_sql = "SELECT COUNT(*) as count FROM students WHERE 1=1";
    $params = [];
    $types = "";

    if ($selected_department !== 'all' && is_numeric($selected_department)) {
        $count_sql .= " AND department_id = ?";
        $params[] = $selected_department;
        $types .= "i";
    }

    if ($selected_stage !== 'all') {
        if ($selected_stage === '0' || $selected_stage === 0) {
            $count_sql .= " AND (stage IS NULL OR stage = 0)";
        } else if (is_numeric($selected_stage)) {
            $count_sql .= " AND stage = ?";
            $params[] = $selected_stage;
            $types .= "i";
        }
    }

    // Apply the selected status filter (defaults to active to match export)
    $selected_status = $_GET['status_filter'] ?? 'active';
    if ($selected_status !== 'all') {
        if ($selected_status === 'active') {
            $count_sql .= " AND (status IS NULL OR status = 'active')";
        } else {
            $count_sql .= " AND status = ?";
            $params[] = $selected_status;
            $types .= "s";
        }
    }

    $stmt = $conn->prepare($count_sql);
    if ($stmt && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }

    if ($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();
        $count = $result->fetch_assoc()['count'];
        $stmt->close();

        header('Content-Type: application/json');
        echo json_encode(['student_count' => (int) $count]);
        exit();
    }
}

// Export to Excel/CSV
if (isset($_GET['export_excel'])) {
    try {
        $selected_department = $_GET['department_id'] ?? 'all';
        $selected_stage = $_GET['stage'] ?? 'all';
        $selected_status = $_GET['status_filter'] ?? 'active';

        // Get department name for filename
        $department_name = 'All_Departments';
        if ($selected_department !== 'all' && is_numeric($selected_department)) {
            $dept_sql = "SELECT department_name FROM department WHERE department_id = ?";
            $stmt = $conn->prepare($dept_sql);
            $stmt->bind_param("i", $selected_department);
            $stmt->execute();
            $dept_result = $stmt->get_result();
            if ($dept_result->num_rows > 0) {
                $dept_row = $dept_result->fetch_assoc();
                $department_name = str_replace(' ', '_', $dept_row['department_name']);
            }
            $stmt->close();
        }

        // Add stage to filename if selected
        $stage_suffix = '';
        if ($selected_stage !== 'all' && is_numeric($selected_stage)) {
            $stage_suffix = '_Stage' . $selected_stage;
        }

        // Add status to filename if a specific status is selected
        $status_suffix = '';
        if ($selected_status !== 'all') {
            $status_suffix = '_' . ucfirst($selected_status);
        }

        // Set headers for CSV download
        header('Content-Type: application/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="students_' . $department_name . $stage_suffix . $status_suffix . '_' . date('Y-m-d') . '.csv"');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM

        $headers = ['ID', 'Full Name', 'Email', 'Date of Birth', 'Gender', 'Address', 'Phone', 'Last Graduated Place', 'Last Graduated Year', 'Grade', 'Stage', 'Status', 'Department', 'Blood Type', 'QR Code Link'];
        fputcsv($output, $headers);

        // Build SQL query
        $sql = "SELECT 
                    s.student_id, s.full_name, u.email, s.date_of_birth, s.gender, s.address, 
                    s.phone_number, s.last_graduated_place, s.last_graduated_years, s.grade, 
                    s.stage, s.status, s.blood_type, d.department_name, s.department_id
                FROM students s
                LEFT JOIN department d ON s.department_id = d.department_id
                JOIN users u ON s.user_id = u.user_id
                WHERE 1=1";

        $params = [];
        $types = "";

        if ($selected_department !== 'all' && is_numeric($selected_department)) {
            $sql .= " AND s.department_id = ?";
            $params[] = $selected_department;
            $types .= "i";
        }

        if ($selected_stage !== 'all') {
            if ($selected_stage === '0' || $selected_stage === 0) {
                // Filter for NULL or 0 stage (Not Set)
                $sql .= " AND (s.stage IS NULL OR s.stage = 0)";
            } else if (is_numeric($selected_stage)) {
                $sql .= " AND s.stage = ?";
                $params[] = $selected_stage;
                $types .= "i";
            }
        }

        if ($selected_status !== 'all') {
            if ($selected_status === 'active') {
                $sql .= " AND (s.status IS NULL OR s.status = 'active')";
            } else {
                $sql .= " AND s.status = ?";
                $params[] = $selected_status;
                $types .= "s";
            }
        }

        $sql .= " ORDER BY s.full_name ASC";

        $stmt = $conn->prepare($sql);
        if ($stmt && !empty($params)) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
        } else if ($stmt) {
            $result = $conn->query($sql);
        } else {
            $result = $conn->query($sql);
        }

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $student_id = $row['student_id'];
                $qr_code_url = "https://re.ftvi.edu.iq/profile.php?id=FTVI$student_id";
                fputcsv($output, [
                    $student_id,
                    $row['full_name'],
                    $row['email'],
                    $row['date_of_birth'],
                    $row['gender'],
                    $row['address'],
                    $row['phone_number'],
                    $row['last_graduated_place'],
                    $row['last_graduated_years'],
                    $row['grade'],
                    $row['stage'] ?? 'Not Set',
                    $row['status'] ?? 'active',
                    $row['department_name'] ?? 'Not Assigned',
                    $row['blood_type'] ?? 'Unknown',
                    $qr_code_url
                ]);
            }
        }

        fclose($output);
        if (isset($stmt))
            $stmt->close();
        exit();

    } catch (Exception $e) {
        error_log("Export error: " . $e->getMessage());
        echo "Export failed: " . $e->getMessage();
        exit();
    }
}

// Export Student QR Codes as ZIP (by year and stage)
if (isset($_REQUEST['export_qr'])) {
    try {
        if (!class_exists('ZipArchive')) {
            throw new Exception("ZipArchive extension is not enabled on this server.");
        }

        $qr_year = $_REQUEST['qr_year'] ?? 'all';
        $qr_stage = $_REQUEST['qr_stage'] ?? 'all';
        $qr_status = $_REQUEST['qr_status'] ?? 'active';

        $sql = "SELECT s.student_id, s.full_name, s.stage, s.year
                FROM students s
                WHERE 1=1";
        $params = [];
        $types = "";

        if ($qr_year !== 'all' && $qr_year !== '') {
            $sql .= " AND s.year = ?";
            $params[] = $qr_year;
            $types .= "s";
        }

        if ($qr_stage !== 'all') {
            if ($qr_stage === '0' || $qr_stage === 0) {
                $sql .= " AND (s.stage IS NULL OR s.stage = 0)";
            } elseif (is_numeric($qr_stage)) {
                $sql .= " AND s.stage = ?";
                $params[] = (int) $qr_stage;
                $types .= "i";
            }
        }

        if ($qr_status !== 'all') {
            if ($qr_status === 'active') {
                $sql .= " AND (s.status IS NULL OR s.status = 'active')";
            } else {
                $sql .= " AND s.status = ?";
                $params[] = $qr_status;
                $types .= "s";
            }
        }

        $sql .= " ORDER BY s.full_name ASC";

        $stmt = $conn->prepare($sql);
        if ($stmt && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        if ($stmt) {
            $stmt->execute();
            $result = $stmt->get_result();
        } else {
            $result = $conn->query($sql);
        }

        $tmp_zip = tempnam(sys_get_temp_dir(), 'qr_export_') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmp_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception("Could not create ZIP archive.");
        }

        $added = 0;
        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $student_id = (int) $row['student_id'];
                $qr_file = $qrcodes_dir . "/student_{$student_id}.png";
                if (!file_exists($qr_file)) {
                    $profile_url = "https://re.ftvi.edu.iq/profile.php?id=FTVI{$student_id}";
                    QRcode::png($profile_url, $qr_file, QR_ECLEVEL_L, 4);
                }
                if (file_exists($qr_file)) {
                    $entry_name = "{$student_id}.png";
                    $zip->addFile($qr_file, $entry_name);
                    $added++;
                }
            }
        }
        $zip->close();
        if (isset($stmt) && $stmt) {
            $stmt->close();
        }

        if ($added === 0) {
            @unlink($tmp_zip);
            echo "<script>alert('No students found matching the selected year and stage.'); window.history.back();</script>";
            exit();
        }

        $year_suffix = ($qr_year !== 'all' && $qr_year !== '') ? '_Year_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $qr_year) : '_AllYears';
        $stage_suffix = ($qr_stage !== 'all') ? '_Stage_' . $qr_stage : '_AllStages';
        $zip_filename = 'student_qrcodes' . $year_suffix . $stage_suffix . '_' . date('Y-m-d') . '.zip';

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zip_filename . '"');
        header('Content-Length: ' . filesize($tmp_zip));
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Expires: 0');
        readfile($tmp_zip);
        @unlink($tmp_zip);
        exit();
    } catch (Exception $e) {
        error_log("QR Export error: " . $e->getMessage());
        echo "QR Export failed: " . htmlspecialchars($e->getMessage());
        exit();
    }
}

// Optimized queries with prepared statements
$departments_sql = "SELECT department_id, department_name FROM department ORDER BY department_name";
$departments_result = $conn->query($departments_sql);
$departments = [];
while ($row = $departments_result->fetch_assoc()) {
    $departments[] = $row;
}

// Statistics queries - optimized
$gender_stats = [];
$gender_stmt = $conn->prepare("SELECT gender, COUNT(*) as count FROM students GROUP BY gender");
if ($gender_stmt) {
    $gender_stmt->execute();
    $gender_result = $gender_stmt->get_result();
    while ($row = $gender_result->fetch_assoc()) {
        $gender_stats[$row['gender']] = $row['count'];
    }
    $gender_stmt->close();
}

$stage_gender_stats = [];
$stage_stmt = $conn->prepare("SELECT stage, gender, COUNT(*) as count FROM students WHERE stage IN (1,2) AND (status IS NULL OR status = 'active') GROUP BY stage, gender");
if ($stage_stmt) {
    $stage_stmt->execute();
    $stage_result = $stage_stmt->get_result();
    while ($row = $stage_result->fetch_assoc()) {
        $stage = $row['stage'];
        $gender = $row['gender'];
        $count = $row['count'];
        if (!isset($stage_gender_stats[$stage])) {
            $stage_gender_stats[$stage] = [];
        }
        $stage_gender_stats[$stage][$gender] = $count;
    }
    $stage_stmt->close();
}

$address_stats = [];
$address_stmt = $conn->prepare("SELECT address, COUNT(*) as count FROM students GROUP BY address");
if ($address_stmt) {
    $address_stmt->execute();
    $address_result = $address_stmt->get_result();
    while ($row = $address_result->fetch_assoc()) {
        $address_stats[$row['address']] = $row['count'];
    }
    $address_stmt->close();
}

$graduate_count = 0;
$grad_stmt = $conn->prepare("SELECT COUNT(*) as count FROM students WHERE status = 'graduated'");
if ($grad_stmt) {
    $grad_stmt->execute();
    $grad_result = $grad_stmt->get_result();
    $grad_row = $grad_result->fetch_assoc();
    $graduate_count = $grad_row['count'];
    $grad_stmt->close();
}

$department_stats = [];
$dept_stmt = $conn->prepare("SELECT d.department_name, COUNT(*) as count 
                             FROM students s 
                             LEFT JOIN department d ON s.department_id = d.department_id 
                             GROUP BY s.department_id, d.department_name");
if ($dept_stmt) {
    $dept_stmt->execute();
    $dept_result = $dept_stmt->get_result();
    while ($row = $dept_result->fetch_assoc()) {
        $department_stats[$row['department_name'] ?? 'Not Assigned'] = $row['count'];
    }
    $dept_stmt->close();
}

// Total student count
$total_stmt = $conn->prepare("SELECT COUNT(*) as total FROM students");
$total_stmt->execute();
$total_result = $total_stmt->get_result();
$total_students = $total_result->fetch_assoc()['total'];
$total_stmt->close();

// Get filter parameters
$selected_department = $_GET['department_filter'] ?? 'all';
$selected_stage = $_GET['stage_filter'] ?? 'all';
$selected_status = $_GET['status_filter'] ?? 'all';

// Main query - optimized with filters
$sql = "SELECT 
            s.student_id, s.full_name, s.date_of_birth, s.gender, s.address, 
            s.phone_number, s.last_graduated_place, s.last_graduated_years, s.grade, 
            s.stage, s.status, " . $withdrawal_reason_select . " s.blood_type, s.department_id, d.department_name, u.email 
        FROM students s
        LEFT JOIN department d ON s.department_id = d.department_id
        JOIN users u ON s.user_id = u.user_id
        WHERE 1=1";

$params = [];
$types = "";

if ($selected_department !== 'all' && is_numeric($selected_department)) {
    $sql .= " AND s.department_id = ?";
    $params[] = $selected_department;
    $types .= "i";
}

if ($selected_stage !== 'all') {
    if ($selected_stage === '0' || $selected_stage === 0) {
        // Filter for NULL or 0 stage (Not Set)
        $sql .= " AND (s.stage IS NULL OR s.stage = 0)";
    } else if (is_numeric($selected_stage)) {
        $sql .= " AND s.stage = ?";
        $params[] = $selected_stage;
        $types .= "i";
    }
}

if ($selected_status !== 'all') {
    if ($selected_status === 'active') {
        $sql .= " AND (s.status IS NULL OR s.status = 'active')";
    } else {
        $sql .= " AND s.status = ?";
        $params[] = $selected_status;
        $types .= "s";
    }
}

$sql .= " ORDER BY s.student_id DESC";

if (!empty($params)) {
    $stmt = $conn->prepare($sql);
    if ($stmt) {
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
    } else {
        $result = $conn->query($sql);
    }
} else {
    $result = $conn->query($sql);
}

include 'header.php';
include 'navbar.php';

$delete_success_message = $_SESSION['delete_success'] ?? '';
$delete_error_message = $_SESSION['delete_error'] ?? '';
unset($_SESSION['delete_success'], $_SESSION['delete_error']);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Management | Advanced Admin Panel</title>

    <!-- Preconnect for Performance -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdn.datatables.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"
        integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw=="
        crossorigin="anonymous" referrerpolicy="no-referrer">

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">

    <!-- DataTables CSS -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
    <!-- Chart.js for Statistics -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js" defer></script>

    <!-- Custom Styles -->
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #f5f5f5;
            padding: 20px;
        }

        .dashboard-container {
            max-width: full;
            margin: 0 auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .dashboard-header {
            background: #2563eb;
            color: white;
            padding: 30px;
            border-radius: 8px 8px 0 0;
        }

        .dashboard-header h1 {
            font-size: 1.8rem;
            font-weight: 600;
            margin: 0;
        }

        .dashboard-header .subtitle {
            font-size: 0.95rem;
            opacity: 0.9;
            margin-top: 5px;
        }

        .stats-overview {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            padding: 20px;
            background: #f9fafb;
        }

        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 6px;
            border: 1px solid #e5e7eb;
        }

        .stat-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
        }

        .stat-icon {
            width: 40px;
            height: 40px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
            background: #e0e7ff;
            color: #2563eb;
        }

        .stat-card.gender .stat-icon {
            background: #cffafe;
            color: #06b6d4;
        }

        .stat-card.address .stat-icon {
            background: #fef3c7;
            color: #f59e0b;
        }

        .stat-card.department .stat-icon {
            background: #d1fae5;
            color: #10b981;
        }

        .stat-value {
            font-size: 2rem;
            font-weight: 700;
            color: #111827;
            margin-bottom: 5px;
        }

        .stat-label {
            font-size: 0.875rem;
            color: #6b7280;
            font-weight: 500;
        }

        .stat-list {
            list-style: none;
            padding: 0;
            margin-top: 15px;
            max-height: 150px;
            overflow-y: auto;
        }

        .stat-list-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px solid #f3f4f6;
        }

        .stat-list-item:last-child {
            border-bottom: none;
        }

        .stat-list-item-name {
            font-weight: 400;
            color: #374151;
            flex: 1;
        }

        .stat-badge {
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 0.8rem;
            font-weight: 600;
            background: #2563eb;
            color: white;
        }

        .action-bar {
            padding: 20px;
            background: white;
            border-bottom: 1px solid #e5e7eb;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .filter-group-modern {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .filter-item {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .filter-item label {
            font-size: 0.875rem;
            color: #374151;
            font-weight: 500;
        }

        .btn-group-modern {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn-modern {
            padding: 10px 20px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 0.875rem;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            cursor: pointer;
            transition: background 0.2s;
        }

        .btn-primary-modern {
            background: #2563eb;
            color: white;
        }

        .btn-primary-modern:hover {
            background: #1d4ed8;
            color: white;
        }

        .btn-secondary-modern {
            background: #6b7280;
            color: white;
        }

        .btn-secondary-modern:hover {
            background: #4b5563;
            color: white;
        }

        .btn-success-modern {
            background: #10b981;
            color: white;
        }

        .btn-success-modern:hover {
            background: #059669;
            color: white;
        }

        .table-container {
            padding: 20px;
            background: white;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .dataTables_wrapper {
            position: relative;
        }

        .dataTables_scroll {
            overflow-x: auto;
            overflow-y: visible;
        }

        .dataTables_scrollHead {
            overflow: hidden;
        }

        .dataTables_scrollBody {
            overflow-x: auto !important;
            overflow-y: visible !important;
        }

        .dataTables_scrollBody table {
            min-width: 100%;
        }

        .table-modern {
            width: 100%;
            border-collapse: collapse;
            min-width: 1800px;
        }

        .table-modern thead th {
            background: #f9fafb;
            color: #374151;
            font-weight: 600;
            font-size: 0.875rem;
            padding: 12px;
            border-bottom: 2px solid #e5e7eb;
            text-align: left;
        }

        .table-modern tbody td {
            padding: 12px;
            vertical-align: middle;
            border-bottom: 1px solid #f3f4f6;
        }

        .table-modern tbody tr:hover {
            background: #f9fafb;
        }

        .student-photo-container {
            position: relative;
            width: 50px;
            height: 50px;
            display: inline-block;
        }

        .student-photo {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #e5e7eb;
            display: block;
        }

        .student-photo-placeholder {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            border: 3px dashed #d1d5db;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f9fafb;
            color: #9ca3af;
            font-size: 1.2rem;
        }

        .qr-code-img {
            width: 60px;
            height: 60px;
            border-radius: 4px;
            border: 1px solid #e5e7eb;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .qr-code-img:hover {
            border-color: #2563eb;
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.3);
            transform: scale(1.05);
        }

        .btn-sm-modern {
            padding: 6px 12px;
            font-size: 0.8rem;
            border-radius: 4px;
            font-weight: 500;
            border: none;
            margin: 2px;
            cursor: pointer;
        }

        .modal-modern .modal-content {
            border-radius: 8px;
            border: 1px solid #e5e7eb;
        }

        .modal-modern .modal-header {
            background: #2563eb;
            color: white;
            padding: 20px;
            border: none;
        }

        .modal-modern .modal-body {
            padding: 20px;
        }

        .modal-modern .modal-footer {
            padding: 15px 20px;
            border-top: 1px solid #e5e7eb;
            background: #f9fafb;
        }

        .form-label-modern {
            font-weight: 500;
            color: #374151;
            margin-bottom: 8px;
            font-size: 0.875rem;
        }

        .form-control-modern {
            border-radius: 6px;
            border: 1px solid #d1d5db;
            padding: 8px 12px;
            font-size: 0.875rem;
        }

        .form-control-modern:focus {
            border-color: #2563eb;
            outline: none;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
        }

        .alert-modern {
            border-radius: 6px;
            border: 1px solid #e5e7eb;
            padding: 15px 20px;
            margin: 20px;
        }

        .loading-spinner {
            display: inline-block;
            width: 20px;
            height: 20px;
            border: 3px solid rgba(255, 255, 255, .3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s ease-in-out infinite;
        }

        @keyframes spin {
            to {
                transform: rotate(360deg);
            }
        }

        /* DataTables Customization */
        .dataTables_wrapper {
            padding: 0;
        }

        .dataTables_wrapper .dataTables_filter input {
            border-radius: 6px;
            border: 1px solid #d1d5db;
            padding: 8px 12px;
            font-size: 0.875rem;
            transition: all 0.2s ease;
        }

        .dataTables_wrapper .dataTables_filter input:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
            outline: none;
        }

        .dataTables_wrapper .dataTables_length select {
            border-radius: 6px;
            border: 1px solid #d1d5db;
            padding: 8px 40px 8px 12px;
            font-size: 0.875rem;
            transition: all 0.2s ease;
        }

        .dataTables_wrapper .dataTables_length select:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.1);
            outline: none;
        }

        .dataTables_wrapper .dataTables_info {
            color: #64748b;
            font-weight: 500;
        }

        .dataTables_wrapper .dt-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .dataTables_wrapper .dt-buttons .btn {
            border-radius: 6px;
            font-weight: 500;
            padding: 8px 16px;
            margin: 0 5px 5px 0;
            border: 1px solid;
            font-size: 0.875rem;
        }

        .dataTables_wrapper .dt-buttons .btn:hover {
            opacity: 0.9;
        }

        /* Copy Button - Blue */
        .dt-btn-copy {
            background-color: #ffffff !important;
            color: #2563eb !important;
            border-color: #2563eb !important;
        }

        .dt-btn-copy:hover {
            background-color: #2563eb !important;
            color: #ffffff !important;
        }

        /* CSV Button - Green */
        .dt-btn-csv {
            background-color: #ffffff !important;
            color: #10b981 !important;
            border-color: #10b981 !important;
        }

        .dt-btn-csv:hover {
            background-color: #10b981 !important;
            color: #ffffff !important;
        }

        /* Excel Button - Green */
        .dt-btn-excel {
            background-color: #ffffff !important;
            color: #10b981 !important;
            border-color: #10b981 !important;
        }

        .dt-btn-excel:hover {
            background-color: #10b981 !important;
            color: #ffffff !important;
        }

        /* PDF Button - Red */
        .dt-btn-pdf {
            background-color: #ffffff !important;
            color: #ef4444 !important;
            border-color: #ef4444 !important;
        }

        .dt-btn-pdf:hover {
            background-color: #ef4444 !important;
            color: #ffffff !important;
        }

        /* Print Button - Black/Dark */
        .dt-btn-print {
            background-color: #ffffff !important;
            color: #1e293b !important;
            border-color: #1e293b !important;
        }

        .dt-btn-print:hover {
            background-color: #1e293b !important;
            color: #ffffff !important;
        }

        /* Columns Button - Gray */
        .dt-btn-columns {
            background-color: #ffffff !important;
            color: #64748b !important;
            border-color: #64748b !important;
        }

        .dt-btn-columns:hover {
            background-color: #64748b !important;
            color: #ffffff !important;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
        }

        .empty-state i {
            font-size: 3rem;
            color: #d1d5db;
            margin-bottom: 15px;
        }

        .empty-state p {
            font-size: 1rem;
            color: #6b7280;
        }

        /* Blood Type Badge Styling */
        .blood-type-badge {
            background: #dc2626 !important;
            color: #ffffff !important;
            font-weight: 600 !important;
            font-size: 0.8rem !important;
            padding: 6px 12px !important;
            border-radius: 4px !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 4px !important;
        }

        /* Scrollbar Styling */
        .stat-list::-webkit-scrollbar {
            width: 6px;
        }

        .stat-list::-webkit-scrollbar-track {
            background: #f3f4f6;
        }

        .stat-list::-webkit-scrollbar-thumb {
            background: #d1d5db;
            border-radius: 3px;
        }

        .stat-list::-webkit-scrollbar-thumb:hover {
            background: #9ca3af;
        }

        @media (max-width: 768px) {
            body {
                padding: 10px;
            }

            .dashboard-header {
                padding: 20px;
            }

            .dashboard-header h1 {
                font-size: 1.5rem;
            }

            .stats-overview {
                grid-template-columns: 1fr;
                padding: 15px;
            }

            .action-bar {
                padding: 15px;
                flex-direction: column;
                align-items: stretch;
            }

            .filter-group-modern {
                width: 100%;
                flex-direction: column;
            }

            .filter-item {
                width: 100%;
            }

            .table-container {
                padding: 10px;
                overflow-x: auto;
            }

            .btn-group-modern {
                width: 100%;
            }

            .btn-modern {
                flex: 1;
                justify-content: center;
            }
        }

        /* Print Styles */
        @media print {

            .action-bar,
            .stats-overview,
            .dashboard-header {
                display: none;
            }

            .table-container {
                padding: 0;
            }
        }
    </style>
</head>

<body>
    <div class="dashboard-container">
        <div class="dashboard-header">
            <h1><i class="fas fa-user-graduate me-2"></i>Student Management</h1>
            <p class="subtitle">Manage student records and information</p>
        </div>

        <?php if (!empty($delete_success_message)): ?>
            <div class="alert alert-success alert-modern" role="alert">
                <i class="fas fa-check-circle me-2"></i>
                <?php echo htmlspecialchars($delete_success_message); ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($delete_error_message)): ?>
            <div class="alert alert-danger alert-modern" role="alert">
                <i class="fas fa-triangle-exclamation me-2"></i>
                <?php echo htmlspecialchars($delete_error_message); ?>
            </div>
        <?php endif; ?>

        <div class="stats-overview">
            <div class="stat-card total">
                <div class="stat-card-header">
                    <div>
                        <div class="stat-value"><?php echo number_format($total_students); ?></div>
                        <div class="stat-label"><i class="fas fa-users me-1"></i>Total Students</div>
                    </div>
                    <div class="stat-icon">
                        <i class="fas fa-users"></i>
                    </div>
                </div>
            </div>

            <div class="stat-card gender">
                <div class="stat-card-header">
                    <div>
                        <div class="stat-value"><?php echo count($gender_stats); ?></div>
                        <div class="stat-label"><i class="fas fa-venus-mars me-1"></i>Gender Groups</div>
                    </div>
                    <div class="stat-icon">
                        <i class="fas fa-venus-mars"></i>
                    </div>
                </div>
                <ul class="stat-list">
                    <?php foreach ($gender_stats as $gender => $count): ?>
                        <li class="stat-list-item">
                            <span class="stat-list-item-name"><?php echo htmlspecialchars($gender); ?></span>
                            <span class="stat-badge"><?php echo $count; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div style="margin-top: 15px; padding-top: 10px; border-top: 1px solid #e5e7eb;">
                    <div style="font-size: 0.875rem; color: #6b7280; font-weight: 500; margin-bottom: 8px;">By Stage:
                    </div>
                    <ul class="stat-list">
                        <?php for ($stage = 1; $stage <= 2; $stage++): ?>
                            <?php if (isset($stage_gender_stats[$stage])): ?>
                                <?php foreach ($stage_gender_stats[$stage] as $gender => $count): ?>
                                    <li class="stat-list-item">
                                        <span class="stat-list-item-name">Stage <?php echo $stage; ?>
                                            <?php echo htmlspecialchars($gender); ?></span>
                                        <span class="stat-badge"><?php echo $count; ?></span>
                                    </li>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        <?php endfor; ?>
                    </ul>
                </div>
            </div>

            <div class="stat-card" style="border-left: 4px solid #f59e0b;">
                <div class="stat-card-header">
                    <div>
                        <div class="stat-value"><?php echo $graduate_count; ?></div>
                        <div class="stat-label"><i class="fas fa-graduation-cap me-1"></i>Graduates</div>
                    </div>
                    <div class="stat-icon" style="background: #fef3c7; color: #f59e0b;">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                </div>
            </div>

            <div class="stat-card address">
                <div class="stat-card-header">
                    <div>
                        <div class="stat-value"><?php echo count($address_stats); ?></div>
                        <div class="stat-label"><i class="fas fa-map-marker-alt me-1"></i>Locations</div>
                    </div>
                    <div class="stat-icon">
                        <i class="fas fa-map-marker-alt"></i>
                    </div>
                </div>
                <ul class="stat-list">
                    <?php
                    $address_count = 0;
                    foreach ($address_stats as $address => $count):
                        if ($address_count++ < 5): // Show top 5
                            ?>
                            <li class="stat-list-item">
                                <span
                                    class="stat-list-item-name"><?php echo htmlspecialchars($address ?: 'Not Specified'); ?></span>
                                <span class="stat-badge"><?php echo $count; ?></span>
                            </li>
                        <?php
                        endif;
                    endforeach;
                    ?>
                </ul>
            </div>

            <div class="stat-card department">
                <div class="stat-card-header">
                    <div>
                        <div class="stat-value"><?php echo count($department_stats); ?></div>
                        <div class="stat-label"><i class="fas fa-building me-1"></i>Departments</div>
                    </div>
                    <div class="stat-icon">
                        <i class="fas fa-building"></i>
                    </div>
                </div>
                <ul class="stat-list">
                    <?php foreach ($department_stats as $dept => $count): ?>
                        <li class="stat-list-item">
                            <span class="stat-list-item-name"><?php echo htmlspecialchars($dept); ?></span>
                            <span class="stat-badge"><?php echo $count; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>

        <div class="action-bar">
            <div class="btn-group-modern">
                <a href="add_student.php" class="btn-modern btn-primary-modern">
                    <i class="fas fa-user-plus"></i> Add Student
                </a>
                <a href="upload_students.php" class="btn-modern btn-secondary-modern">
                    <i class="fas fa-upload"></i> Upload Students
                </a>
                <button type="button" class="btn-modern btn-success-modern" data-bs-toggle="modal"
                    data-bs-target="#exportModal">
                    <i class="fas fa-file-excel"></i> Export to Excel
                </button>
                <button type="button" class="btn-modern btn-primary-modern" data-bs-toggle="modal"
                    data-bs-target="#exportQrModal">
                    <i class="fas fa-qrcode"></i> Export QR Codes
                </button>
            </div>
            <div class="filter-group-modern">
                <div id="filterForm" class="d-flex gap-3 align-items-center flex-wrap">
                    <div class="filter-item">
                        <label for="department_filter" class="form-label-modern mb-1">
                            <i class="fas fa-building me-1"></i>Department:
                        </label>
                        <select class="form-control form-control-modern" id="department_filter"
                            style="min-width: 180px;">
                            <option value="all" <?php echo ($selected_department === 'all') ? 'selected' : ''; ?>>All
                                Departments</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['department_id']; ?>"
                                    data-name="<?php echo htmlspecialchars($dept['department_name']); ?>" <?php echo ($selected_department == $dept['department_id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($dept['department_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="stage_filter" class="form-label-modern mb-1">
                            <i class="fas fa-layer-group me-1"></i>Stage:
                        </label>
                        <select class="form-control form-control-modern" id="stage_filter" style="min-width: 150px;">
                            <option value="all" <?php echo ($selected_stage === 'all') ? 'selected' : ''; ?>>All Stages
                            </option>
                            <option value="1" <?php echo ($selected_stage == '1') ? 'selected' : ''; ?>>Stage 1</option>
                            <option value="2" <?php echo ($selected_stage == '2') ? 'selected' : ''; ?>>Stage 2</option>
                            <option value="0" <?php echo ($selected_stage === '0') ? 'selected' : ''; ?>>Not Set</option>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label for="status_filter" class="form-label-modern mb-1">
                            <i class="fas fa-flag me-1"></i>Status:
                        </label>
                        <select class="form-control form-control-modern" id="status_filter" style="min-width: 150px;">
                            <option value="all" <?php echo (($selected_status ?? 'all') === 'all') ? 'selected' : ''; ?>>
                                All Statuses</option>
                            <option value="active" <?php echo (($selected_status ?? 'all') === 'active') ? 'selected' : ''; ?>>Active</option>
                            <option value="graduated" <?php echo (($selected_status ?? 'all') === 'graduated') ? 'selected' : ''; ?>>Graduated</option>
                            <option value="withdrawn" <?php echo (($selected_status ?? 'all') === 'withdrawn') ? 'selected' : ''; ?>>Withdrawn</option>
                        </select>
                    </div>
                    <div class="filter-item d-flex align-items-end">
                        <button type="button" id="clearFilters" class="btn-modern btn-secondary-modern"
                            style="margin-top: 0;">
                            <i class="fas fa-times"></i> Clear
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Export Modal -->
        <div class="modal fade modal-modern" id="exportModal" tabindex="-1" aria-labelledby="exportModalLabel"
            aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="exportModalLabel">
                            <i class="fas fa-file-excel me-2"></i>Export Students to Excel
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Close"></button>
                    </div>
                    <form method="post" id="exportForm">
                        <div class="modal-body">
                            <div class="mb-4">
                                <label for="departmentSelect" class="form-label-modern">
                                    <i class="fas fa-building me-2"></i>Select Department to Export:
                                </label>
                                <select class="form-control form-control-modern" id="departmentSelect"
                                    name="department_id" required>
                                    <option value="all">All Departments</option>
                                    <?php foreach ($departments as $dept): ?>
                                        <option value="<?php echo $dept['department_id']; ?>" <?php echo ($selected_department == $dept['department_id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($dept['department_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label for="stageSelect" class="form-label-modern">
                                    <i class="fas fa-layer-group me-2"></i>Select Stage to Export:
                                </label>
                                <select class="form-control form-control-modern" id="stageSelect" name="stage" required>
                                    <option value="all">All Stages</option>
                                    <option value="1" <?php echo ($selected_stage == '1') ? 'selected' : ''; ?>>Stage 1
                                    </option>
                                    <option value="2" <?php echo ($selected_stage == '2') ? 'selected' : ''; ?>>Stage 2
                                    </option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label for="statusSelect" class="form-label-modern">
                                    <i class="fas fa-flag me-2"></i>Select Status to Export:
                                </label>
                                <select class="form-control form-control-modern" id="statusSelect" name="status_filter"
                                    required>
                                    <option value="all">All Statuses</option>
                                    <option value="active" <?php echo (($selected_status ?? 'all') === 'active') ? 'selected' : ''; ?>>Active</option>
                                    <option value="graduated" <?php echo (($selected_status ?? 'all') === 'graduated') ? 'selected' : ''; ?>>Graduated</option>
                                    <option value="withdrawn" <?php echo (($selected_status ?? 'all') === 'withdrawn') ? 'selected' : ''; ?>>Withdrawn</option>
                                </select>
                            </div>
                            <div class="alert alert-info" role="alert">
                                <i class="fas fa-info-circle me-2"></i>
                                <strong>Note:</strong> This will export all students matching the selected department,
                                stage, and status to a CSV file compatible with Excel.
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                                <i class="fas fa-times me-1"></i> Cancel
                            </button>
                            <button type="submit" name="export_excel" class="btn btn-success">
                                <i class="fas fa-download me-1"></i> Export to Excel
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Export QR Codes Modal -->
        <?php
        $qr_years = [];
        $qr_years_res = $conn->query("SELECT DISTINCT year FROM students WHERE year IS NOT NULL AND year != '' ORDER BY year DESC");
        if ($qr_years_res) {
            while ($yr = $qr_years_res->fetch_assoc()) {
                $qr_years[] = $yr['year'];
            }
        }
        ?>
        <div class="modal fade modal-modern" id="exportQrModal" tabindex="-1" aria-labelledby="exportQrModalLabel"
            aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="exportQrModalLabel">
                            <i class="fas fa-qrcode me-2"></i>Export Student QR Codes
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Close"></button>
                    </div>
                    <form method="get" action="manage_students.php" id="exportQrForm"
                        onsubmit="const m = bootstrap.Modal.getInstance(document.getElementById('exportQrModal')); if (m) m.hide();">
                        <div class="modal-body">
                            <div class="mb-4">
                                <label for="qrYearSelect" class="form-label-modern">
                                    <i class="fas fa-calendar-alt me-2"></i>Select Year:
                                </label>
                                <select class="form-control form-control-modern" id="qrYearSelect" name="qr_year"
                                    required>
                                    <option value="all">All Years</option>
                                    <?php foreach ($qr_years as $yr): ?>
                                        <option value="<?php echo htmlspecialchars($yr); ?>">
                                            <?php echo htmlspecialchars($yr); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label for="qrStageSelect" class="form-label-modern">
                                    <i class="fas fa-layer-group me-2"></i>Select Stage:
                                </label>
                                <select class="form-control form-control-modern" id="qrStageSelect" name="qr_stage"
                                    required>
                                    <option value="all">All Stages</option>
                                    <option value="1" <?php echo ($selected_stage == '1') ? 'selected' : ''; ?>>Stage 1
                                    </option>
                                    <option value="2" <?php echo ($selected_stage == '2') ? 'selected' : ''; ?>>Stage 2
                                    </option>
                                    <option value="0" <?php echo ($selected_stage === '0') ? 'selected' : ''; ?>>Not Set
                                    </option>
                                </select>
                            </div>
                            <div class="mb-4">
                                <label for="qrStatusSelect" class="form-label-modern">
                                    <i class="fas fa-flag me-2"></i>Select Status:
                                </label>
                                <select class="form-control form-control-modern" id="qrStatusSelect" name="qr_status"
                                    required>
                                    <option value="active" selected>Active</option>
                                    <option value="all">All Statuses</option>
                                    <option value="graduated">Graduated</option>
                                    <option value="withdrawn">Withdrawn</option>
                                </select>
                            </div>
                            <div class="alert alert-info" role="alert">
                                <i class="fas fa-info-circle me-2"></i>
                                <strong>Note:</strong> This will download a ZIP file containing the QR code PNGs for all
                                students matching the selected year and stage.
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                                <i class="fas fa-times me-1"></i> Cancel
                            </button>
                            <button type="submit" name="export_qr" value="1" class="btn btn-primary">
                                <i class="fas fa-download me-1"></i> Export QR Codes (ZIP)
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Withdrawal Reason Modal -->
        <div class="modal fade modal-modern" id="withdrawalReasonModal" tabindex="-1"
            aria-labelledby="withdrawalReasonModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title" id="withdrawalReasonModalLabel">
                            <i class="fas fa-user-slash me-2"></i>Withdrawal Reason
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                            aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label-modern fw-bold text-muted small">STUDENT NAME</label>
                            <div id="modalStudentName" class="fs-5 fw-bold text-dark"></div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label-modern fw-bold text-muted small">STUDENT ID</label>
                            <div><span id="modalStudentID" class="badge bg-secondary"></span></div>
                        </div>
                        <div>
                            <label class="form-label-modern fw-bold text-muted small">REASON FOR WITHDRAWAL</label>
                            <div id="modalWithdrawalReason" class="p-3 bg-light rounded border text-danger"
                                style="white-space: pre-wrap; word-break: break-word; font-size: 0.95rem; line-height: 1.5;">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                            <i class="fas fa-times me-1"></i> Close
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="table-container">
            <table id="studentsTable" class="table table-modern table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>ID</th>
                        <th>Photo</th>
                        <th>Full Name</th>
                        <th>Email</th>
                        <th>Date of Birth</th>
                        <th>Gender</th>
                        <th>Address</th>
                        <th>Phone</th>
                        <th>Last Graduated Place</th>
                        <th>Last Graduated Year</th>
                        <th>Grade</th>
                        <th>Stage</th>
                        <th>Status</th>
                        <th>Department</th>
                        <th>Blood Type</th>
                        <th>QR Code</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $i = 0;
                    if ($result && $result->num_rows > 0):
                        while ($row = $result->fetch_assoc()):
                            $i++;
                            $student_id = $row['student_id'];
                            // QR code URL format: https://re.ftvi.edu.iq/profile.php?id=FTVI{student_id}
                            // This URL will be encoded in the QR code and will open when scanned by camera
                            $profile_url = "https://re.ftvi.edu.iq/profile.php?id=FTVI" . $student_id;

                            // QR code file paths - use absolute path for file operations, relative for web display
                            $qr_code_dir = __DIR__ . "/qrcodes";
                            $qr_code_filename = "student_$student_id.png";
                            $qr_code_file_absolute = $qr_code_dir . "/" . $qr_code_filename;
                            $qr_code_file_web = "qrcodes/" . $qr_code_filename;

                            // Ensure qrcodes directory exists
                            if (!is_dir($qr_code_dir)) {
                                mkdir($qr_code_dir, 0777, true);
                            }

                            // Generate QR code with the profile URL
                            if (!file_exists($qr_code_file_absolute) || isset($_GET['regenerate_qr'])) {
                                if (function_exists('imagecreatetruecolor')) {
                                    $old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED);
                                    QRcode::png($profile_url, $qr_code_file_absolute, QR_ECLEVEL_L, 4);
                                    error_reporting($old_error_reporting);
                                }
                            }

                            // Check for student photo with multiple possible extensions and paths
                            $photo_extensions = ['jpg', 'jpeg', 'png', 'JPG', 'JPEG', 'PNG'];
                            $photo_found = false;
                            $photo_url = '';
                            $found_path = '';

                            // Define possible physical file paths to check (file system paths)
                            $physical_paths = [
                                __DIR__ . "/uploads/students/{$student_id}",
                                $_SERVER['DOCUMENT_ROOT'] . "/re/uploads/students/{$student_id}",
                                $_SERVER['DOCUMENT_ROOT'] . "/uploads/students/{$student_id}",
                                dirname(__DIR__) . "/uploads/students/{$student_id}",
                                "uploads/students/{$student_id}"
                            ];

                            // Check each path with each extension to see if file exists
                            foreach ($physical_paths as $base_path) {
                                foreach ($photo_extensions as $ext) {
                                    $test_path = $base_path . '.' . $ext;
                                    if (file_exists($test_path) && is_file($test_path)) {
                                        $photo_found = true;
                                        $found_path = $test_path;
                                        // Determine web URL based on where file was found
                                        if (strpos($test_path, $_SERVER['DOCUMENT_ROOT']) === 0) {
                                            // File is within document root - create URL path
                                            $photo_url = str_replace($_SERVER['DOCUMENT_ROOT'], '', $test_path);
                                            $photo_url = str_replace('\\', '/', $photo_url);
                                            // Ensure it starts with /
                                            if (substr($photo_url, 0, 1) !== '/') {
                                                $photo_url = '/' . $photo_url;
                                            }
                                        } elseif (strpos($test_path, __DIR__) === 0) {
                                            // File is relative to script directory - use relative URL (like QR codes)
                                            $photo_url = str_replace(__DIR__ . '/', '', $test_path);
                                            $photo_url = str_replace('\\', '/', $photo_url);
                                        } else {
                                            // Relative path - use as is
                                            $photo_url = str_replace('\\', '/', $test_path);
                                        }
                                        break 2; // Break out of both loops
                                    }
                                }
                            }

                            // If photo not found, use default relative path (browser will handle 404 with onerror)
                            if (!$photo_found) {
                                $photo_url = "uploads/students/{$student_id}.jpg";
                            }
                            ?>
                            <tr>
                                <td><strong><?php echo $i; ?></strong></td>
                                <td><strong><?php echo htmlspecialchars($student_id); ?></strong></td>
                                <td>
                                    <div class="student-photo-container">
                                        <?php if ($photo_found): ?>
                                            <img src="<?php echo htmlspecialchars($photo_url) . '?v=123'; ?>" alt="Student Photo"
                                                class="student-photo" loading="lazy"
                                                onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                            <div class="student-photo-placeholder" style="display: none;">
                                                <i class="fas fa-user"></i>
                                            </div>
                                        <?php else: ?>
                                            <img src="<?php echo htmlspecialchars($photo_url) . '?v=123'; ?>" alt="Student Photo"
                                                class="student-photo" loading="lazy" style="display: none;"
                                                onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
                                            <div class="student-photo-placeholder">
                                                <i class="fas fa-user"></i>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><strong><?php echo htmlspecialchars($row['full_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($row['email']); ?></td>
                                <td><?php echo htmlspecialchars($row['date_of_birth']); ?></td>
                                <td>
                                    <span class="badge bg-info"><?php echo htmlspecialchars($row['gender']); ?></span>
                                </td>
                                <td><?php echo htmlspecialchars($row['address'] ?: 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($row['phone_number'] ?: 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($row['last_graduated_place'] ?: 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($row['last_graduated_years'] ?: 'N/A'); ?></td>
                                <td>
                                    <span
                                        class="badge bg-success"><?php echo htmlspecialchars($row['grade'] ?: 'N/A'); ?></span>
                                </td>
                                <td>
                                    <?php
                                    $stage = $row['stage'] ?? null;
                                    if ($stage) {
                                        $stage_class = 'stage-' . $stage;
                                        $stage_colors = [
                                            1 => 'bg-info',
                                            2 => 'bg-primary',
                                            3 => 'bg-warning',
                                            4 => 'bg-danger'
                                        ];
                                        $stage_color = $stage_colors[$stage] ?? 'bg-secondary';
                                        ?>
                                        <span class="badge <?php echo $stage_color; ?>">Stage
                                            <?php echo htmlspecialchars($stage); ?></span>
                                    <?php } else { ?>
                                        <span class="badge bg-secondary">Not Set</span>
                                    <?php } ?>
                                </td>
                                <td>
                                    <?php
                                    $status = $row['status'] ?? 'active';
                                    $withdrawal_reason = $row['withdrawal_reason'] ?? '';
                                    if ($status === 'active') {
                                        $status_badge = 'bg-success';
                                        $status_label = 'Active';
                                    } elseif ($status === 'graduated') {
                                        $status_badge = 'bg-warning text-dark';
                                        $status_label = 'Graduated';
                                    } elseif ($status === 'withdrawn') {
                                        $status_badge = 'bg-danger';
                                        $status_label = 'Withdrawn';
                                    } else {
                                        $status_badge = 'bg-secondary';
                                        $status_label = ucfirst($status);
                                    }
                                    ?>
                                    <span class="badge <?php echo $status_badge; ?>"><?php echo $status_label; ?></span>
                                    <?php if ($status === 'withdrawn'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger btn-view-reason ms-1"
                                            data-student-name="<?php echo htmlspecialchars($row['full_name']); ?>"
                                            data-student-id="<?php echo htmlspecialchars($row['student_id']); ?>"
                                            data-reason="<?php echo htmlspecialchars($withdrawal_reason ?: 'No reason recorded.'); ?>"
                                            title="View Withdrawal Reason"
                                            style="padding: 2px 6px; font-size: 0.75rem; border-radius: 4px;">
                                            <i class="fas fa-question-circle"></i> Reason
                                        </button>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span
                                        class="badge bg-primary"><?php echo htmlspecialchars($row['department_name'] ?? 'Not Assigned'); ?></span>
                                </td>
                                <td style="text-align: center; vertical-align: middle;">
                                    <?php
                                    $blood_type = !empty($row['blood_type']) ? strtoupper(trim($row['blood_type'])) : null;
                                    $blood_type_display = $blood_type ? $blood_type : 'N/A';
                                    ?>
                                    <span class="blood-type-badge"
                                        title="Blood Group: <?php echo htmlspecialchars($blood_type_display); ?>"
                                        style="background: linear-gradient(135deg, #dc2626 0%, #b91c1c 100%); background-color: #dc2626; color: #ffffff; font-weight: 700; font-size: 0.85rem; padding: 8px 14px; border-radius: 8px; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.3); border: 1px solid rgba(255, 255, 255, 0.2); text-transform: uppercase; letter-spacing: 0.5px; display: inline-flex; align-items: center; gap: 4px; min-width: 60px; justify-content: center; line-height: 1.2;">
                                        <i class="fas fa-tint"
                                            style="font-size: 0.9rem; opacity: 0.9; margin-right: 4px;"></i><?php echo htmlspecialchars($blood_type_display); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (file_exists($qr_code_file_absolute)): ?>
                                        <a href="<?php echo htmlspecialchars($profile_url); ?>" target="_blank"
                                            title="Click to open profile: <?php echo htmlspecialchars($profile_url); ?>"
                                            style="display: inline-block;">
                                            <img src="<?php echo htmlspecialchars($qr_code_file_web); ?>"
                                                alt="QR Code - Scan to view profile" class="qr-code-img" loading="lazy"
                                                style="cursor: pointer;">
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted" title="QR Code will be generated automatically">
                                            <i class="fas fa-qrcode"></i> Generating...
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="btn-group" role="group">
                                        <a href="edit_student.php?student_id=<?php echo $student_id; ?>"
                                            class="btn btn-sm-modern btn-warning" title="Edit Student">
                                            <i class="fas fa-edit"></i> Edit
                                        </a>
                                        <a href="delete_student.php?student_id=<?php echo (int) $student_id; ?>&token=<?php echo urlencode($_SESSION['csrf_token']); ?><?php echo ($selected_department !== 'all') ? '&department_filter=' . urlencode($selected_department) : ''; ?><?php echo ($selected_stage !== 'all') ? '&stage_filter=' . urlencode($selected_stage) : ''; ?>"
                                            class="btn btn-sm-modern btn-danger"
                                            onclick="return confirm('Are you sure you want to delete this student? This action cannot be undone.');"
                                            title="Delete Student">
                                            <i class="fas fa-trash-alt"></i> Delete
                                        </a>
                                        <a href="show_documents.php?student_id=<?php echo $student_id; ?>"
                                            class="btn btn-sm-modern btn-info" title="View Documents">
                                            <i class="fas fa-file-alt"></i> Docs
                                        </a>
                                        <a href="upload_student_photo.php?student_id=<?php echo $student_id; ?>"
                                            class="btn btn-sm-modern btn-secondary" title="Upload Photo">
                                            <i class="fas fa-camera"></i> Photo
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php
                        endwhile;
                    else:
                        ?>
                        <tr>
                            <td colspan="18" class="empty-state">
                                <i class="fas fa-inbox"></i>
                                <p>No students
                                    found<?php echo ($selected_department !== 'all' || $selected_stage !== 'all') ? ' with the selected filters' : ' in the database'; ?>
                                </p>
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"
        integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-C6RzsynM9kWDrMNeT87bh95OGNyZPhcTNXj1NW7RuBCsyN/o0jlpcV8Qyq46cDfL"
        crossorigin="anonymous"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.colVis.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

    <script>
        $(document).ready(function () {
            // Check table structure before initializing
            const $table = $('#studentsTable');
            const headerCols = $table.find('thead tr:first th').length;

            // Remove empty state row with colspan before DataTables initialization
            // DataTables will handle empty tables itself
            $table.find('tbody tr').each(function () {
                const $row = $(this);
                const $colspanCell = $row.find('td[colspan]');
                if ($colspanCell.length > 0) {
                    const colspan = parseInt($colspanCell.attr('colspan'));
                    if (colspan === headerCols) {
                        // This is an empty state row - remove it, DataTables will show its own empty message
                        $row.remove();
                    }
                }
            });

            // Initialize DataTable with advanced features
            let dataTable;
            try {
                dataTable = $('#studentsTable').DataTable({
                    responsive: false,
                    autoWidth: false,
                    scrollX: true,
                    scrollCollapse: false,
                    columnDefs: [
                        { targets: 0, width: "50px" },   // #
                        { targets: 1, width: "80px" },   // ID
                        { targets: 2, width: "70px" },   // Photo
                        { targets: 3, width: "150px" },  // Full Name
                        { targets: 4, width: "180px" },  // Email
                        { targets: 5, width: "120px" },  // Date of Birth
                        { targets: 6, width: "100px" },  // Gender
                        { targets: 7, width: "150px" },  // Address
                        { targets: 8, width: "120px" },  // Phone
                        { targets: 9, width: "150px" },  // Last Graduated Place
                        { targets: 10, width: "120px" }, // Last Graduated Year
                        { targets: 11, width: "80px" },  // Grade
                        { targets: 12, width: "100px" }, // Stage
                        { targets: 13, width: "110px" }, // Status
                        { targets: 14, width: "150px" }, // Department
                        { targets: 15, width: "120px" }, // Blood Type
                        { targets: 16, width: "100px" }, // QR Code
                        { targets: 17, width: "200px", orderable: false }  // Actions
                    ],
                    dom: '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>rt<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>B',
                    buttons: [
                        {
                            extend: 'copy',
                            text: '<i class="fas fa-copy"></i> Copy',
                            className: 'btn btn-sm dt-btn-copy',
                            exportOptions: {
                                columns: ':visible'
                            }
                        },
                        {
                            extend: 'csv',
                            text: '<i class="fas fa-file-csv"></i> CSV',
                            className: 'btn btn-sm dt-btn-csv',
                            exportOptions: {
                                columns: ':visible'
                            }
                        },
                        {
                            extend: 'excel',
                            text: '<i class="fas fa-file-excel"></i> Excel',
                            className: 'btn btn-sm dt-btn-excel',
                            exportOptions: {
                                columns: ':visible'
                            }
                        },
                        {
                            extend: 'pdf',
                            text: '<i class="fas fa-file-pdf"></i> PDF',
                            className: 'btn btn-sm dt-btn-pdf',
                            exportOptions: {
                                columns: ':visible'
                            },
                            orientation: 'landscape',
                            pageSize: 'A4'
                        },
                        {
                            extend: 'print',
                            text: '<i class="fas fa-print"></i> Print',
                            className: 'btn btn-sm dt-btn-print',
                            exportOptions: {
                                columns: ':visible'
                            }
                        },
                        {
                            extend: 'colvis',
                            text: '<i class="fas fa-columns"></i> Columns',
                            className: 'btn btn-sm dt-btn-columns'
                        }
                    ],
                    pageLength: 25,
                    lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                    order: [[1, 'desc']],
                    language: {
                        search: "",
                        searchPlaceholder: "Search students by name, email, ID, department...",
                        lengthMenu: "Show _MENU_ entries",
                        info: "Showing _START_ to _END_ of _TOTAL_ students",
                        infoEmpty: "No students found",
                        infoFiltered: "(filtered from _MAX_ total students)",
                        zeroRecords: "No matching students found",
                        paginate: {
                            first: "<i class='fas fa-angle-double-left'></i>",
                            previous: "<i class='fas fa-angle-left'></i>",
                            next: "<i class='fas fa-angle-right'></i>",
                            last: "<i class='fas fa-angle-double-right'></i>"
                        }
                    },
                    drawCallback: function (settings) {
                        // Add smooth fade-in animation
                        $(this.api().table().body()).find('tr').each(function (index) {
                            $(this).css({
                                'opacity': '0',
                                'transform': 'translateY(10px)'
                            });
                            setTimeout(() => {
                                $(this).css({
                                    'transition': 'all 0.3s ease',
                                    'opacity': '1',
                                    'transform': 'translateY(0)'
                                });
                            }, index * 10);
                        });
                    },
                    initComplete: function () {
                        // Add styling to search input
                        $('.dataTables_filter input').addClass('form-control form-control-modern');
                        $('.dataTables_length select').addClass('form-select form-control-modern');
                        // Ensure buttons are properly styled
                        $('.dt-buttons').css({
                            'display': 'flex',
                            'gap': '10px',
                            'flex-wrap': 'wrap',
                            'margin-bottom': '20px'
                        });
                    }
                });
            } catch (error) {
                console.error('DataTables initialization error:', error);
                // Fallback: try to reinitialize without responsive if error occurs
                if ($('#studentsTable').hasClass('dataTable')) {
                    $('#studentsTable').DataTable().destroy();
                }
                $('#studentsTable').DataTable({
                    autoWidth: false,
                    pageLength: 25,
                    order: [[1, 'desc']]
                });
            }

            // Custom filter function for DataTables (no page reload)
            if (typeof dataTable !== 'undefined' && dataTable) {
                $.fn.dataTable.ext.search.push(
                    function (settings, data, dataIndex) {
                        // Only apply to our table
                        if (settings.nTable.id !== 'studentsTable') {
                            return true;
                        }

                        const departmentFilter = $('#department_filter').val();
                        const stageFilter = $('#stage_filter').val();
                        const statusFilter = $('#status_filter').val();

                        // Get the row element
                        const api = new $.fn.dataTable.Api(settings);
                        const row = api.row(dataIndex).node();
                        if (!row) return true;

                        // Get department from the row (column 14 - Department, 0-indexed)
                        const departmentCell = $(row).find('td:eq(14)');
                        const departmentName = departmentCell.find('.badge').text().trim() || departmentCell.text().trim();
                        const selectedDeptName = $('#department_filter option:selected').data('name');

                        // Get stage from the row (column 12 - Stage, 0-indexed)
                        const stageCell = $(row).find('td:eq(12)');
                        // Normalize whitespace because the badge markup places the stage number
                        // on a separate line, which previously prevented matching "Stage 1".
                        const stageText = stageCell.text().replace(/\s+/g, ' ').trim();
                        let rowStage = null;
                        const stageMatch = stageText.match(/\bStage\s*(\d+)\b/i);
                        if (stageMatch) {
                            rowStage = stageMatch[1];
                        } else if (/^Not Set$/i.test(stageText) || stageText === '') {
                            rowStage = '0';
                        }

                        // Get status from the row (column 13 - Status, 0-indexed)
                        const statusCell = $(row).find('td:eq(13)');
                        const statusText = statusCell.text().trim().toLowerCase();
                        let rowStatus = 'active';
                        if (statusText.includes('graduated')) rowStatus = 'graduated';
                        else if (statusText.includes('withdrawn')) rowStatus = 'withdrawn';

                        // Filter by department
                        if (departmentFilter !== 'all') {
                            if (!selectedDeptName || departmentName !== selectedDeptName) {
                                return false;
                            }
                        }

                        // Filter by stage
                        if (stageFilter !== 'all') {
                            if (rowStage !== stageFilter) {
                                return false;
                            }
                        }

                        // Filter by status
                        if (statusFilter !== 'all') {
                            if (rowStatus !== statusFilter) {
                                return false;
                            }
                        }

                        return true;
                    }
                );

                // Apply filters when dropdowns change (no page reload)
                $('#department_filter, #stage_filter, #status_filter').on('change', function () {
                    dataTable.draw();
                    // Update URL without reloading
                    const dept = $('#department_filter').val();
                    const stage = $('#stage_filter').val();
                    const status = $('#status_filter').val();
                    const url = new URL(window.location);
                    if (dept === 'all') {
                        url.searchParams.delete('department_filter');
                    } else {
                        url.searchParams.set('department_filter', dept);
                    }
                    if (stage === 'all') {
                        url.searchParams.delete('stage_filter');
                    } else {
                        url.searchParams.set('stage_filter', stage);
                    }
                    if (status === 'all') {
                        url.searchParams.delete('status_filter');
                    } else {
                        url.searchParams.set('status_filter', status);
                    }
                    window.history.pushState({}, '', url);
                });

                // Clear filters button
                $('#clearFilters').on('click', function () {
                    $('#department_filter').val('all');
                    $('#stage_filter').val('all');
                    $('#status_filter').val('all');
                    dataTable.draw();
                    // Clear URL parameters
                    const url = new URL(window.location);
                    url.searchParams.delete('department_filter');
                    url.searchParams.delete('stage_filter');
                    url.searchParams.delete('status_filter');
                    window.history.pushState({}, '', url);
                });

                // Apply initial filters if set in URL
                const urlParams = new URLSearchParams(window.location.search);
                const initialDept = urlParams.get('department_filter');
                const initialStage = urlParams.get('stage_filter');
                const initialStatus = urlParams.get('status_filter');
                if (initialDept || initialStage || initialStatus) {
                    // Filters are already set in dropdowns from PHP, just trigger draw
                    setTimeout(function () {
                        dataTable.draw();
                    }, 100);
                }
            }

            // Sync export modal with current filters when opened
            $('#exportModal').on('show.bs.modal', function () {
                const currentDept = $('#department_filter').val() || 'all';
                const currentStage = $('#stage_filter').val() || 'all';
                const currentStatus = $('#status_filter').val() || 'all';
                $('#departmentSelect').val(currentDept);
                $('#stageSelect').val(currentStage);
                $('#statusSelect').val(currentStatus);
            });

            // Fix modal backdrop removal issue
            $('#exportModal').on('hidden.bs.modal', function () {
                // Remove any lingering backdrop elements
                $('.modal-backdrop').remove();
                // Remove modal-open class and restore body styles
                $('body').removeClass('modal-open');
                $('body').css({
                    'overflow': '',
                    'padding-right': ''
                });
            });

            // Also handle when modal is being hidden
            $('#exportModal').on('hide.bs.modal', function () {
                // Prevent multiple backdrops
                $('.modal-backdrop').not(':first').remove();
            });

            // Clean up on page unload
            $(window).on('beforeunload', function () {
                $('.modal-backdrop').remove();
                $('body').removeClass('modal-open');
            });

            // Handle export form submission
            $('#exportForm').on('submit', function (e) {
                e.preventDefault();

                const selectedDepartment = $('#departmentSelect').val();
                const selectedStage = $('#stageSelect').val();
                const selectedStatus = $('#statusSelect').val();
                const departmentName = $('#departmentSelect option:selected').text();
                const stageName = $('#stageSelect option:selected').text();
                const statusName = $('#statusSelect option:selected').text();
                const submitBtn = $(this).find('button[type="submit"]');
                const originalHtml = submitBtn.html();

                // Check if department/stage/status has students
                $.ajax({
                    url: window.location.href,
                    type: 'GET',
                    data: {
                        check_students: 1,
                        department_id: selectedDepartment,
                        stage: selectedStage,
                        status_filter: selectedStatus
                    },
                    dataType: 'json',
                    success: function (response) {
                        if (response.student_count === 0) {
                            alert('No students found for ' + departmentName + (selectedStage !== 'all' ? ' - ' + stageName : '') + (selectedStatus !== 'all' ? ' - ' + statusName : '') + '.\n\nPlease add students before exporting.');
                            return;
                        }

                        // Show loading state
                        submitBtn.html('<span class="loading-spinner me-2"></span> Exporting...').prop('disabled', true);

                        // Close modal (backdrop will be removed by event handler)
                        $('#exportModal').modal('hide');

                        // Trigger download via iframe
                        const exportUrl = window.location.href.split('?')[0] + '?export_excel=1&department_id=' + encodeURIComponent(selectedDepartment) + '&stage=' + encodeURIComponent(selectedStage) + '&status_filter=' + encodeURIComponent(selectedStatus);
                        const iframe = document.createElement('iframe');
                        iframe.style.display = 'none';
                        iframe.src = exportUrl;
                        document.body.appendChild(iframe);

                        // Clean up
                        setTimeout(function () {
                            document.body.removeChild(iframe);
                            submitBtn.html(originalHtml).prop('disabled', false);
                        }, 2000);
                    },
                    error: function () {
                        alert('Error checking department data. Please try again.');
                        submitBtn.html(originalHtml).prop('disabled', false);
                    }
                });
            });

            // Handle Withdrawal Reason Modal
            $(document).on('click', '.btn-view-reason', function (e) {
                e.preventDefault();
                const studentName = $(this).data('student-name') || 'Student';
                const studentId = $(this).data('student-id') || '-';
                const reason = $(this).data('reason') || 'No reason provided.';

                $('#modalStudentName').text(studentName);
                $('#modalStudentID').text('ID: ' + studentId);
                $('#modalWithdrawalReason').text(reason);

                const modal = new bootstrap.Modal(document.getElementById('withdrawalReasonModal'));
                modal.show();
            });

            // Keyboard shortcuts
            $(document).on('keydown', function (e) {
                // Ctrl/Cmd + K for search focus
                if ((e.ctrlKey || e.metaKey) && e.key === 'k') {
                    e.preventDefault();
                    $('.dataTables_filter input').focus().select();
                }

                // Escape to clear search
                if (e.key === 'Escape') {
                    $('.dataTables_filter input').val('').trigger('keyup');
                }
            });

            // Smooth scroll to top on page change
            $('.dataTables_wrapper').on('click', '.paginate_button', function () {
                $('html, body').animate({
                    scrollTop: $('.dashboard-container').offset().top - 20
                }, 500);
            });

            // Lazy load images
            if ('IntersectionObserver' in window) {
                const imageObserver = new IntersectionObserver((entries, observer) => {
                    entries.forEach(entry => {
                        if (entry.isIntersecting) {
                            const img = entry.target;
                            if (img.dataset.src) {
                                img.src = img.dataset.src;
                                img.removeAttribute('data-src');
                            }
                            observer.unobserve(img);
                        }
                    });
                });

                document.querySelectorAll('img[data-src]').forEach(img => imageObserver.observe(img));
            }
        });
    </script>

    <?php include 'footer.php'; ?>

</body>

</html>

<?php
// Close database connection
if (isset($conn)) {
    $conn->close();
}
?>