<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$user_id = $_SESSION['user_id'];
$role_id = $_SESSION['role_id'];
$is_admin = ($role_id == 1 || $role_id == 8);

$is_head = false;
if (!$is_admin) {
    $head_check = $conn->prepare("SELECT 1 FROM department WHERE head_user_id = ?");
    $head_check->bind_param("i", $user_id);
    $head_check->execute();
    if ($head_check->get_result()->num_rows > 0) {
        $is_head = true;
    }
    $head_check->close();
}

if (!$is_admin && !$is_head) {
    header("Location: index.php");
    exit();
}

$departments = [];
$dept_ids = [];
if ($is_admin) {
    $dept_result = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
        $dept_ids[] = $row['department_id'];
    }
} else {
    $stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ? ORDER BY department_name ASC");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $departments[] = $row;
        $dept_ids[] = $row['department_id'];
    }
    $stmt->close();
}

// Ensure department_activities table exists
$conn->query("
CREATE TABLE IF NOT EXISTS department_activities (
    activity_id INT AUTO_INCREMENT PRIMARY KEY,
    activity_name VARCHAR(255) NOT NULL,
    activity_type VARCHAR(255) NOT NULL,
    responsible_party VARCHAR(255) NOT NULL,
    implementer VARCHAR(255) NOT NULL,
    activity_file VARCHAR(255),
    department_id INT NOT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

// Ensure activity_types table exists and seed defaults
$conn->query("
CREATE TABLE IF NOT EXISTS activity_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type_name VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
");

$initial_seed_types = ['سیمینار', 'وۆرکشۆپ', 'پێشانگا', 'یادی نەتەوەیی', 'خولەکان'];
$seed_stmt = $conn->prepare("INSERT IGNORE INTO activity_types (type_name) VALUES (?)");
foreach ($initial_seed_types as $st) {
    $seed_stmt->bind_param("s", $st);
    $seed_stmt->execute();
}
$seed_stmt->close();

// AJAX Endpoint: Add New Activity Type
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_activity_type') {
    header('Content-Type: application/json; charset=utf-8');
    $new_type = trim($_POST['new_type'] ?? '');
    if (empty($new_type)) {
        echo json_encode(['status' => 'error', 'message' => 'تکایە ناوی جۆری چالاکی بنووسە.']);
        exit();
    }

    $ins_stmt = $conn->prepare("INSERT IGNORE INTO activity_types (type_name) VALUES (?)");
    $ins_stmt->bind_param("s", $new_type);
    if ($ins_stmt->execute()) {
        echo json_encode(['status' => 'success', 'type_name' => $new_type]);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'هەڵەیەک ڕوویدا: ' . $conn->error]);
    }
    $ins_stmt->close();
    exit();
}

// Fetch all activity types
$activity_types = [];
$types_res = $conn->query("SELECT type_name FROM activity_types ORDER BY id ASC");
if ($types_res) {
    while ($trow = $types_res->fetch_assoc()) {
        $activity_types[] = $trow['type_name'];
    }
}

// Handle Add Activity
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_activity') {
    $activity_name = trim($_POST['activity_name'] ?? '');
    $activity_type = trim($_POST['activity_type'] ?? '');
    $responsible_party = trim($_POST['responsible_party'] ?? '');
    $implementer = trim($_POST['implementer'] ?? '');
    $department_id = intval($_POST['department_id'] ?? 0);

    if (empty($activity_name) || empty($activity_type) || empty($responsible_party) || empty($implementer) || $department_id <= 0) {
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'تکایە هەموو خانە پێویستەکان پڕ بکە.']);
            exit();
        }
        $error = "تکایە هەموو خانە پێویستەکان پڕ بکە.";
    } else {
        $activity_file = null;
        if (isset($_FILES['activity_file']) && $_FILES['activity_file']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = __DIR__ . '/uploads/activities/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            $file_ext = strtolower(pathinfo($_FILES['activity_file']['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
            if (in_array($file_ext, $allowed_exts)) {
                $filename = time() . '_' . uniqid() . '.' . $file_ext;
                $filepath = $upload_dir . $filename;
                if (move_uploaded_file($_FILES['activity_file']['tmp_name'], $filepath)) {
                    $activity_file = $filename;
                }
            }
        }

        $type_ins = $conn->prepare("INSERT IGNORE INTO activity_types (type_name) VALUES (?)");
        $type_ins->bind_param("s", $activity_type);
        $type_ins->execute();
        $type_ins->close();

        $stmt = $conn->prepare("INSERT INTO department_activities (activity_name, activity_type, responsible_party, implementer, activity_file, department_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssssii", $activity_name, $activity_type, $responsible_party, $implementer, $activity_file, $department_id, $user_id);

        if ($stmt->execute()) {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'success', 'message' => 'چالاکی بە سەرکەوتوویی زیادکرا.']);
                exit();
            }
            header("Location: manage_activities.php?success=چالاکی بە سەرکەوتوویی زیادکرا.");
            exit();
        } else {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'هەڵەیەک ڕوویدا: ' . $stmt->error]);
                exit();
            }
            $error = "هەڵەیەک ڕوویدا لە کاتی زیادکردنی چالاکی: " . $stmt->error;
        }
        $stmt->close();
    }
}

// Handle Update Activity
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_activity') {
    $activity_id = intval($_POST['activity_id'] ?? 0);
    $activity_name = trim($_POST['activity_name'] ?? '');
    $activity_type = trim($_POST['activity_type'] ?? '');
    $responsible_party = trim($_POST['responsible_party'] ?? '');
    $implementer = trim($_POST['implementer'] ?? '');
    $department_id = intval($_POST['department_id'] ?? 0);

    if ($activity_id <= 0 || empty($activity_name) || empty($activity_type) || empty($responsible_party) || empty($implementer) || $department_id <= 0) {
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['status' => 'error', 'message' => 'تکایە هەموو خانە پێویستەکان پڕ بکە.']);
            exit();
        }
        $error = "تکایە هەموو خانە پێویستەکان پڕ بکە.";
    } else {
        // Fetch current file to maintain or replace
        $cur_stmt = $conn->prepare("SELECT activity_file FROM department_activities WHERE activity_id = ?");
        $cur_stmt->bind_param("i", $activity_id);
        $cur_stmt->execute();
        $cur_res = $cur_stmt->get_result();
        $current_act = $cur_res->fetch_assoc();
        $cur_stmt->close();

        $activity_file = $current_act['activity_file'] ?? null;

        if (isset($_FILES['activity_file']) && $_FILES['activity_file']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = __DIR__ . '/uploads/activities/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }
            $file_ext = strtolower(pathinfo($_FILES['activity_file']['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png'];
            if (in_array($file_ext, $allowed_exts)) {
                if (!empty($activity_file) && file_exists($upload_dir . $activity_file)) {
                    unlink($upload_dir . $activity_file);
                }
                $filename = time() . '_' . uniqid() . '.' . $file_ext;
                $filepath = $upload_dir . $filename;
                if (move_uploaded_file($_FILES['activity_file']['tmp_name'], $filepath)) {
                    $activity_file = $filename;
                }
            }
        }

        $type_ins = $conn->prepare("INSERT IGNORE INTO activity_types (type_name) VALUES (?)");
        $type_ins->bind_param("s", $activity_type);
        $type_ins->execute();
        $type_ins->close();

        $up_stmt = $conn->prepare("UPDATE department_activities SET activity_name = ?, activity_type = ?, responsible_party = ?, implementer = ?, activity_file = ?, department_id = ? WHERE activity_id = ?");
        $up_stmt->bind_param("sssssii", $activity_name, $activity_type, $responsible_party, $implementer, $activity_file, $department_id, $activity_id);

        if ($up_stmt->execute()) {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'success', 'message' => 'چالاکی بە سەرکەوتوویی نوێکرایەوە.']);
                exit();
            }
            header("Location: manage_activities.php?success=چالاکی بە سەرکەوتوویی نوێکرایەوە.");
            exit();
        } else {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error', 'message' => 'هەڵەیەک ڕوویدا: ' . $up_stmt->error]);
                exit();
            }
            $error = "هەڵەیەک ڕوویدا لە کاتی نوێکردنەوەی چالاکی: " . $up_stmt->error;
        }
        $up_stmt->close();
    }
}

// Handle Delete Activity
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['action']) && $_GET['action'] === 'delete_activity') {
    $activity_id = intval($_GET['id'] ?? 0);
    if ($activity_id > 0) {
        $stmt = $conn->prepare("SELECT activity_file FROM department_activities WHERE activity_id = ?");
        $stmt->bind_param("i", $activity_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $activity = $result->fetch_assoc();
        $stmt->close();

        if ($activity) {
            if (!empty($activity['activity_file'])) {
                $file_path = __DIR__ . '/uploads/activities/' . $activity['activity_file'];
                if (file_exists($file_path)) {
                    unlink($file_path);
                }
            }

            $stmt = $conn->prepare("DELETE FROM department_activities WHERE activity_id = ?");
            $stmt->bind_param("i", $activity_id);
            $success_del = $stmt->execute();
            $stmt->close();

            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                if ($success_del) {
                    echo json_encode(['status' => 'success']);
                } else {
                    echo json_encode(['status' => 'error']);
                }
                exit();
            }

            if ($success_del) {
                header("Location: manage_activities.php?success=چالاکی بە سەرکەوتوویی سڕایەوە.");
                exit();
            } else {
                header("Location: manage_activities.php?error=هەڵەیەک ڕوویدا لە سڕینەوە.");
                exit();
            }
        } else {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['status' => 'error']);
                exit();
            }
            header("Location: manage_activities.php?error=چالاکی نەدۆزرایەوە.");
            exit();
        }
    }
}

$activities = [];
if (!empty($dept_ids)) {
    $placeholders = implode(',', array_fill(0, count($dept_ids), '?'));
    $types = str_repeat('i', count($dept_ids));
    $stmt = $conn->prepare("
        SELECT da.*, d.department_name 
        FROM department_activities da
        JOIN department d ON da.department_id = d.department_id
        WHERE da.department_id IN ($placeholders)
        ORDER BY da.created_at DESC
    ");
    $stmt->bind_param($types, ...$dept_ids);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $activities[] = $row;
    }
    $stmt->close();
}

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

// Summary Statistics
$total_activities = count($activities);
$distinct_departments = count(array_unique(array_column($activities, 'department_id')));
$with_files_count = count(array_filter($activities, function ($a) {
    return !empty($a['activity_file']);
}));
$current_month = date('Y-m');
$this_month_count = count(array_filter($activities, function ($a) use ($current_month) {
    return !empty($a['created_at']) && strpos($a['created_at'], $current_month) === 0;
}));

// Unique values for quick filters
$filter_departments = [];
$filter_types = [];
foreach ($activities as $act) {
    if (!empty($act['department_name']) && !in_array($act['department_name'], $filter_departments)) {
        $filter_departments[] = $act['department_name'];
    }
    if (!empty($act['activity_type']) && !in_array($act['activity_type'], $filter_types)) {
        $filter_types[] = $act['activity_type'];
    }
}
foreach ($activity_types as $at) {
    if (!empty($at) && !in_array($at, $filter_types)) {
        $filter_types[] = $at;
    }
}
sort($filter_departments);
sort($filter_types);

$html_dir = 'rtl';
$html_lang = 'ku';
include 'header.php';
include 'navbar.php';
?>

<!-- Google Fonts & Font Awesome -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link
    href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap"
    rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">

<!-- SweetAlert2 -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<style>
    :root {
        --font-main: 'Vazirmatn', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        --color-primary: #4f46e5;
        --color-primary-dark: #3730a3;
        --color-primary-light: #eef2ff;
        --color-indigo: #6366f1;
        --color-emerald: #10b981;
        --color-amber: #f59e0b;
        --color-rose: #f43f5e;
        --color-sky: #0284c7;
        --color-slate-50: #f8fafc;
        --color-slate-100: #f1f5f9;
        --color-slate-200: #e2e8f0;
        --color-slate-300: #cbd5e1;
        --color-slate-400: #94a3b8;
        --color-slate-500: #64748b;
        --color-slate-600: #475569;
        --color-slate-700: #334155;
        --color-slate-800: #1e293b;
        --color-slate-900: #0f172a;
        --radius-sm: 8px;
        --radius-md: 14px;
        --radius-lg: 20px;
        --shadow-subtle: 0 1px 3px rgba(0, 0, 0, 0.04), 0 1px 2px rgba(0, 0, 0, 0.02);
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.04);
        --shadow-hover: 0 10px 15px -3px rgba(0, 0, 0, 0.08), 0 4px 6px -4px rgba(0, 0, 0, 0.03);
    }

    body {
        font-family: var(--font-main);
        background-color: #f1f5f9;
        color: var(--color-slate-800);
        direction: rtl;
        text-align: right;
        -webkit-font-smoothing: antialiased;
    }

    .hub-container {
        max-width: 1480px;
        margin: 0 auto;
        padding: 24px 20px 80px;
    }

    /* Breadcrumbs */
    .hub-breadcrumbs {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.875rem;
        color: var(--color-slate-500);
        margin-bottom: 20px;
    }

    .hub-breadcrumbs a {
        color: var(--color-slate-600);
        text-decoration: none;
        transition: color 0.15s ease;
    }

    .hub-breadcrumbs a:hover {
        color: var(--color-primary);
    }

    .hub-breadcrumbs .separator {
        font-size: 0.75rem;
        color: var(--color-slate-400);
    }

    /* Executive Hero Header */
    .executive-header {
        background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 50%, #3730a3 100%);
        border-radius: var(--radius-lg);
        padding: 34px 38px;
        color: #ffffff;
        margin-bottom: 28px;
        box-shadow: 0 16px 32px -8px rgba(30, 27, 75, 0.4);
        position: relative;
        overflow: hidden;
    }

    .executive-header::before {
        content: '';
        position: absolute;
        width: 420px;
        height: 420px;
        border-radius: 50%;
        background: radial-gradient(circle, rgba(99, 102, 241, 0.25) 0%, rgba(99, 102, 241, 0) 70%);
        top: -140px;
        left: -120px;
        pointer-events: none;
    }

    .executive-header::after {
        content: '';
        position: absolute;
        width: 320px;
        height: 320px;
        border-radius: 50%;
        background: radial-gradient(circle, rgba(245, 158, 11, 0.15) 0%, rgba(245, 158, 11, 0) 70%);
        bottom: -100px;
        right: 15%;
        pointer-events: none;
    }

    .header-content-flex {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 22px;
        position: relative;
        z-index: 2;
    }

    .header-title-box h1 {
        font-size: 1.85rem;
        font-weight: 800;
        margin: 0 0 8px 0;
        letter-spacing: -0.02em;
        display: flex;
        align-items: center;
        gap: 14px;
    }

    .header-icon-badge {
        width: 50px;
        height: 50px;
        border-radius: 14px;
        background: rgba(255, 255, 255, 0.12);
        backdrop-filter: blur(8px);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.45rem;
        color: #fbbf24;
        border: 1px solid rgba(255, 255, 255, 0.18);
    }

    .header-title-box p {
        font-size: 0.95rem;
        color: rgba(255, 255, 255, 0.85);
        margin: 0;
        max-width: 680px;
        line-height: 1.7;
    }

    .header-actions {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }

    .btn-action-primary {
        background: #ffffff;
        color: var(--color-primary-dark);
        font-weight: 700;
        font-size: 0.95rem;
        padding: 12px 24px;
        border-radius: var(--radius-md);
        border: none;
        display: inline-flex;
        align-items: center;
        gap: 10px;
        box-shadow: 0 8px 16px rgba(0, 0, 0, 0.15);
        transition: all 0.2s ease;
        cursor: pointer;
        text-decoration: none;
    }

    .btn-action-primary:hover {
        transform: translateY(-2px);
        background: #f8fafc;
        color: var(--color-primary);
        box-shadow: 0 12px 20px rgba(0, 0, 0, 0.25);
    }

    .btn-action-ghost {
        background: rgba(255, 255, 255, 0.12);
        color: #ffffff;
        border: 1px solid rgba(255, 255, 255, 0.2);
        font-weight: 600;
        font-size: 0.92rem;
        padding: 11px 20px;
        border-radius: var(--radius-md);
        display: inline-flex;
        align-items: center;
        gap: 8px;
        backdrop-filter: blur(8px);
        transition: all 0.2s ease;
        text-decoration: none;
        cursor: pointer;
    }

    .btn-action-ghost:hover {
        background: rgba(255, 255, 255, 0.22);
        color: #ffffff;
        transform: translateY(-2px);
    }

    /* Metric Deck */
    .metric-deck {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 18px;
        margin-bottom: 28px;
    }

    .metric-card {
        background: #ffffff;
        border-radius: var(--radius-md);
        padding: 20px 22px;
        border: 1px solid var(--color-slate-200);
        box-shadow: var(--shadow-subtle);
        display: flex;
        align-items: center;
        gap: 16px;
        transition: all 0.2s ease;
        position: relative;
        overflow: hidden;
    }

    .metric-card:hover {
        transform: translateY(-3px);
        box-shadow: var(--shadow-hover);
        border-color: var(--color-slate-300);
    }

    .metric-icon-box {
        width: 52px;
        height: 52px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        flex-shrink: 0;
    }

    .icon-box-all {
        background: #e0e7ff;
        color: #4338ca;
    }

    .icon-box-academic {
        background: #ede9fe;
        color: #7c3aed;
    }

    .icon-box-admin {
        background: #fce7f3;
        color: #db2777;
    }

    .icon-box-approved {
        background: #dcfce7;
        color: #15803d;
    }

    .metric-data {
        min-width: 0;
    }

    .metric-number {
        font-size: 1.75rem;
        font-weight: 800;
        line-height: 1.1;
        color: var(--color-slate-900);
        font-feature-settings: "tnum";
    }

    .metric-label {
        font-size: 0.85rem;
        font-weight: 600;
        color: var(--color-slate-500);
        margin-top: 3px;
    }

    /* Filter & Controls Bar */
    .controls-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-md);
        padding: 16px 20px;
        margin-bottom: 24px;
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
        align-items: center;
        justify-content: space-between;
        box-shadow: var(--shadow-subtle);
    }

    .search-box-wrap {
        position: relative;
        flex: 1 1 280px;
    }

    .search-box-wrap i {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--color-slate-400);
        font-size: 0.95rem;
    }

    .search-box-input {
        width: 100%;
        padding: 10px 42px 10px 16px;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.9rem;
        font-family: var(--font-main);
        outline: none;
        transition: all 0.15s ease;
        background-color: var(--color-slate-50);
    }

    .search-box-input:focus {
        border-color: var(--color-primary);
        background-color: #ffffff;
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.12);
    }

    .filters-group {
        display: flex;
        flex-direction: row;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .filter-select {
        padding: 9px 14px 9px 34px !important;
        background-position: left 10px center !important;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.88rem;
        font-family: var(--font-main);
        background-color: #ffffff;
        color: var(--color-slate-700);
        outline: none;
        cursor: pointer;
        width: auto !important;
        min-width: 160px;
        flex: 1 1 auto;
        transition: border-color 0.15s ease;
    }

    .filter-select:focus {
        border-color: var(--color-primary);
    }

    .btn-reset-filters {
        padding: 9px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.88rem;
        background-color: #ffffff;
        color: var(--color-slate-600);
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .btn-reset-filters:hover {
        background-color: var(--color-slate-100);
        color: var(--color-slate-800);
    }

    /* Main Table Container */
    .table-luxury-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-subtle);
        overflow: hidden;
    }

    .table-luxury-header {
        padding: 20px 24px;
        border-bottom: 1px solid var(--color-slate-200);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
    }

    .table-luxury-header h3 {
        font-size: 1.15rem;
        font-weight: 800;
        color: var(--color-slate-900);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .table-badge-count {
        background: var(--color-primary-light);
        color: var(--color-primary-dark);
        font-size: 0.8rem;
        font-weight: 700;
        padding: 3px 10px;
        border-radius: 20px;
    }

    .table-responsive {
        padding: 0;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .table-responsive::-webkit-scrollbar {
        height: 6px;
    }

    .table-responsive::-webkit-scrollbar-track {
        background: #f1f5f9;
    }

    .table-responsive::-webkit-scrollbar-thumb {
        background: #cbd5e1;
        border-radius: 4px;
    }

    .table-responsive::-webkit-scrollbar-thumb:hover {
        background: #94a3b8;
    }

    #activitiesTable {
        border-collapse: separate !important;
        border-spacing: 0 !important;
        margin-bottom: 0 !important;
        width: 100% !important;
        table-layout: auto !important;
    }

    #activitiesTable thead th {
        background: #f8fafc !important;
        color: var(--color-slate-600) !important;
        font-weight: 700 !important;
        font-size: 0.84rem !important;
        text-transform: uppercase;
        letter-spacing: 0.02em;
        padding: 15px 16px !important;
        border-top: none !important;
        border-bottom: 2px solid var(--color-slate-200) !important;
        white-space: nowrap;
        text-align: right !important;
    }

    #activitiesTable thead th.sorting,
    #activitiesTable thead th.sorting_asc,
    #activitiesTable thead th.sorting_desc {
        text-align: right !important;
        padding-right: 16px !important;
        padding-left: 32px !important;
    }

    #activitiesTable thead th.sorting:before,
    #activitiesTable thead th.sorting:after,
    #activitiesTable thead th.sorting_asc:before,
    #activitiesTable thead th.sorting_asc:after,
    #activitiesTable thead th.sorting_desc:before,
    #activitiesTable thead th.sorting_desc:after {
        right: auto !important;
        left: 10px !important;
    }

    #activitiesTable tbody td {
        padding: 16px 16px !important;
        vertical-align: middle !important;
        border-bottom: 1px solid var(--color-slate-100) !important;
        font-size: 0.9rem;
        color: var(--color-slate-800);
        text-align: right !important;
    }

    #activitiesTable thead th:last-child,
    #activitiesTable tbody td:last-child {
        text-align: center !important;
    }

    #activitiesTable tbody tr:hover {
        background-color: #f8fafc !important;
    }

    /* Activity Meta Cell */
    .activity-cell {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .activity-avatar {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        background: #eef2ff;
        color: var(--color-primary);
        font-weight: 800;
        font-size: 1.1rem;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .activity-info-box .name {
        font-weight: 700;
        color: var(--color-slate-900);
        margin: 0;
        font-size: 0.95rem;
    }

    .activity-info-box .sub {
        font-size: 0.78rem;
        color: var(--color-slate-500);
        margin-top: 2px;
    }

    /* Pills & Badges */
    .pill-type {
        font-size: 0.78rem;
        font-weight: 700;
        padding: 4px 10px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #e0e7ff;
        color: #3730a3;
    }

    .dept-badge-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #f1f5f9;
        border: 1px solid var(--color-slate-300);
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.82rem;
        font-weight: 600;
        color: var(--color-slate-700);
    }

    .date-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.82rem;
        font-weight: 600;
        color: var(--color-slate-600);
    }

    .date-pill i {
        color: var(--color-slate-400);
    }

    /* Action buttons */
    .btn-icon-action {
        width: 34px;
        height: 34px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: 1px solid transparent;
        font-size: 0.88rem;
        transition: all 0.15s ease;
        text-decoration: none;
        cursor: pointer;
    }

    .btn-icon-action.view {
        background: #eef2ff;
        color: #4f46e5;
    }

    .btn-icon-action.view:hover {
        background: #4f46e5;
        color: #ffffff;
    }

    .btn-icon-action.edit {
        background: #f0fdf4;
        color: #16a34a;
    }

    .btn-icon-action.edit:hover {
        background: #16a34a;
        color: #ffffff;
    }

    .btn-icon-action.del {
        background: #fef2f2;
        color: #dc2626;
    }

    .btn-icon-action.del:hover {
        background: #dc2626;
        color: #ffffff;
    }

    .btn-attach {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 6px;
        font-size: 0.82rem;
        font-weight: 600;
        background: #f8fafc;
        border: 1px solid var(--color-slate-300);
        color: var(--color-slate-700);
        text-decoration: none;
        transition: all 0.15s ease;
    }

    .btn-attach:hover {
        background: var(--color-primary);
        border-color: var(--color-primary);
        color: #ffffff;
    }

    /* Modal Styling */
    .modal-content {
        font-family: var(--font-main);
        border-radius: var(--radius-lg);
        border: none;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        overflow: hidden;
    }

    .modal-header {
        background: #ffffff;
        border-bottom: 1px solid var(--color-slate-200);
        padding: 20px 26px;
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
    }

    .modal-header .btn-close {
        margin: 0 !important;
        padding: 8px !important;
    }

    .modal-title {
        font-weight: 800;
        font-size: 1.2rem;
        color: var(--color-slate-900);
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .modal-body {
        padding: 26px;
        background: #fafafa;
    }

    .modal-footer {
        background: #ffffff;
        border-top: 1px solid var(--color-slate-200);
        padding: 16px 26px;
    }

    .detail-card-row {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: 10px;
        padding: 12px 16px;
        margin-bottom: 10px;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .detail-card-row .label {
        color: var(--color-slate-500);
        font-size: 0.86rem;
        font-weight: 600;
    }

    .detail-card-row .val {
        color: var(--color-slate-900);
        font-size: 0.92rem;
        font-weight: 700;
    }

    /* Luxury Modal Styles */
    #createActivityModal .modal-content,
    #editActivityModal .modal-content {
        border-radius: 20px;
        border: 1px solid rgba(226, 232, 240, 0.9);
        box-shadow: 0 25px 60px -15px rgba(15, 23, 42, 0.3);
        overflow: hidden;
    }

    .modal-header-luxury {
        background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 60%, #312e81 100%);
        padding: 22px 28px;
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }

    .modal-icon-badge {
        width: 48px;
        height: 48px;
        border-radius: 14px;
        background: rgba(255, 255, 255, 0.12);
        backdrop-filter: blur(8px);
        border: 1px solid rgba(255, 255, 255, 0.2);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #38bdf8;
        font-size: 1.3rem;
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.25);
    }

    .modal-title-luxury {
        font-size: 1.25rem;
        font-weight: 800;
        color: #ffffff;
        letter-spacing: -0.01em;
        margin: 0;
    }

    .modal-subtitle-luxury {
        font-size: 0.82rem;
        color: #94a3b8;
        font-weight: 500;
        margin-top: 2px;
    }

    .btn-close-luxury {
        background: rgba(255, 255, 255, 0.08);
        border: 1px solid rgba(255, 255, 255, 0.15);
        color: #e2e8f0;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
        cursor: pointer;
        transition: all 0.2s ease;
    }

    .btn-close-luxury:hover {
        background: rgba(239, 68, 68, 0.2);
        border-color: rgba(239, 68, 68, 0.4);
        color: #fca5a5;
        transform: rotate(90deg);
    }

    .modal-body-luxury {
        background: #f8fafc;
        padding: 26px 28px;
    }

    .lux-label {
        display: flex;
        align-items: center;
        gap: 7px;
        font-size: 0.88rem;
        font-weight: 700;
        color: #1e293b;
        margin-bottom: 7px;
    }

    .lux-label i {
        font-size: 0.9rem;
        color: #6366f1;
    }

    .lux-required {
        color: #ef4444;
        font-weight: 800;
    }

    .lux-input,
    .lux-select {
        width: 100%;
        background: #ffffff;
        border: 1.5px solid #e2e8f0;
        border-radius: 12px;
        padding: 10px 14px;
        font-size: 0.92rem;
        font-weight: 500;
        color: #0f172a;
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03);
    }

    .lux-input:focus,
    .lux-select:focus {
        background: #ffffff;
        border-color: #6366f1;
        outline: none;
        box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.12);
    }

    .lux-input::placeholder {
        color: #94a3b8;
        font-size: 0.86rem;
    }

    .btn-add-type-lux {
        background: #eef2ff;
        color: #4f46e5;
        border: 1.5px solid #c7d2fe;
        border-radius: 12px;
        padding: 0 16px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.05rem;
        cursor: pointer;
        transition: all 0.2s ease;
        flex-shrink: 0;
    }

    .btn-add-type-lux:hover {
        background: #4f46e5;
        color: #ffffff;
        border-color: #4f46e5;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(79, 70, 229, 0.28);
    }

    .lux-dropzone {
        border: 2px dashed #cbd5e1;
        border-radius: 14px;
        background: #ffffff;
        padding: 18px 20px;
        text-align: center;
        cursor: pointer;
        transition: all 0.2s ease;
        position: relative;
    }

    .lux-dropzone:hover,
    .lux-dropzone.dragover {
        border-color: #6366f1;
        background: #f5f3ff;
    }

    .dropzone-icon-circle {
        width: 48px;
        height: 48px;
        border-radius: 50%;
        background: #eef2ff;
        color: #4f46e5;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.3rem;
        margin-bottom: 6px;
        transition: transform 0.2s ease;
    }

    .lux-dropzone:hover .dropzone-icon-circle {
        transform: translateY(-2px) scale(1.05);
        background: #4f46e5;
        color: #ffffff;
    }

    .dropzone-text {
        font-size: 0.9rem;
        color: #475569;
        margin-bottom: 6px;
    }

    .dropzone-formats {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        flex-wrap: wrap;
        font-size: 0.76rem;
    }

    .badge-format {
        background: #f1f5f9;
        color: #475569;
        padding: 2px 8px;
        border-radius: 6px;
        font-weight: 600;
    }

    .file-selected-box {
        background: #ecfdf5;
        border: 1px solid #a7f3d0;
        border-radius: 10px;
        padding: 10px 14px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }

    .modal-footer-luxury {
        background: #ffffff;
        border-top: 1px solid #e2e8f0;
        padding: 16px 28px;
        display: flex !important;
        justify-content: space-between !important;
        align-items: center !important;
    }

    .btn-submit-luxury {
        background: linear-gradient(135deg, #4338ca 0%, #3730a3 100%);
        color: #ffffff !important;
        border: none;
        border-radius: 12px;
        padding: 10px 24px;
        font-size: 0.92rem;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        box-shadow: 0 4px 14px rgba(67, 56, 202, 0.28);
        transition: all 0.2s ease;
        cursor: pointer;
    }

    .btn-submit-luxury:hover {
        background: linear-gradient(135deg, #3730a3 0%, #312e81 100%);
        box-shadow: 0 6px 20px rgba(67, 56, 202, 0.4);
        transform: translateY(-1px);
    }

    .btn-cancel-luxury {
        background: #f1f5f9;
        color: #475569;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 10px 20px;
        font-size: 0.9rem;
        font-weight: 600;
        transition: all 0.15s ease;
        cursor: pointer;
    }

    .btn-cancel-luxury:hover {
        background: #e2e8f0;
        color: #0f172a;
    }

    /* DataTables Overrides to match manage_leaves */
    .dataTables_wrapper .dt-buttons {
        display: flex;
        gap: 6px;
        flex-wrap: wrap;
    }

    .dataTables_wrapper .dt-button {
        background: #ffffff !important;
        border: 1px solid var(--color-slate-300) !important;
        color: var(--color-slate-700) !important;
        font-size: 0.82rem !important;
        font-weight: 600 !important;
        padding: 6px 12px !important;
        border-radius: 6px !important;
        box-shadow: none !important;
        transition: all 0.15s ease !important;
    }

    .dataTables_wrapper .dt-button:hover {
        background: var(--color-slate-100) !important;
        border-color: var(--color-slate-400) !important;
        color: var(--color-slate-900) !important;
        transform: none !important;
    }

    /* Responsive DataTables Overrides for RTL */
    table.dataTable.dtr-inline.collapsed>tbody>tr>td.dtr-control:before,
    table.dataTable.dtr-inline.collapsed>tbody>tr>th.dtr-control:before {
        content: '\f067' !important;
        font-family: 'Font Awesome 6 Free' !important;
        font-weight: 900 !important;
        background-color: #eef2ff !important;
        color: var(--color-primary) !important;
        box-shadow: none !important;
        border: 1px solid #c7d2fe !important;
        border-radius: 50% !important;
        height: 24px !important;
        width: 24px !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        font-size: 0.8rem !important;
        transition: all 0.2s ease !important;
    }

    table.dataTable.dtr-inline.collapsed>tbody>tr>td.dtr-control:hover:before,
    table.dataTable.dtr-inline.collapsed>tbody>tr>th.dtr-control:hover:before {
        background-color: var(--color-primary) !important;
        color: #ffffff !important;
    }

    table.dataTable.dtr-inline.collapsed>tbody>tr.parent>td.dtr-control:before,
    table.dataTable.dtr-inline.collapsed>tbody>tr.parent>th.dtr-control:before {
        content: '\f068' !important;
        background-color: var(--color-primary) !important;
        color: #ffffff !important;
        border-color: var(--color-primary) !important;
        transform: rotate(180deg);
    }

    .dtr-details {
        width: 100%;
        padding: 0 !important;
        margin: 0 !important;
        list-style-type: none;
    }

    .dtr-details li {
        display: flex !important;
        flex-wrap: wrap;
        align-items: flex-start !important;
        padding: 10px 16px !important;
        border-bottom: 1px dashed var(--color-slate-200) !important;
        gap: 8px;
    }

    .dtr-details li:last-child {
        border-bottom: none !important;
    }

    .dtr-title {
        font-weight: 700 !important;
        color: var(--color-slate-700) !important;
        text-align: right;
        min-width: 130px;
    }

    .dtr-title:after {
        content: ":";
        margin-right: 4px;
        margin-left: 8px;
    }

    .dtr-data {
        text-align: right;
        flex: 1;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
    }

    .dtr-data .btn-icon-action {
        margin: 0;
    }



    .dataTables_wrapper .bottom {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        flex-direction: row-reverse !important;
        padding: 14px 24px !important;
        background: #f8fafc !important;
        border-top: 1px solid var(--color-slate-200) !important;
        flex-wrap: wrap !important;
        gap: 12px !important;
    }

    .dataTables_wrapper .dataTables_info {
        padding: 0 !important;
        margin: 0 !important;
        float: none !important;
        color: var(--color-slate-600) !important;
        font-weight: 600 !important;
        font-size: 0.88rem !important;
    }

    .dataTables_wrapper .dataTables_paginate {
        padding: 0 !important;
        margin: 0 !important;
        float: none !important;
        display: flex !important;
        align-items: center !important;
    }

    .dataTables_wrapper .dataTables_paginate ul.pagination {
        margin: 0 !important;
        display: flex !important;
        align-items: center !important;
        gap: 4px !important;
    }

    .dataTables_filter,
    .dataTables_length {
        display: none !important;
        /* Managed via custom controls-card */
    }

    .dataTables_wrapper .page-item .page-link {
        border-radius: 8px !important;
        padding: 6px 14px !important;
        font-size: 0.85rem !important;
        font-weight: 600 !important;
        font-family: var(--font-main) !important;
        color: var(--color-slate-700) !important;
        background: #ffffff !important;
        border: 1px solid var(--color-slate-300) !important;
        transition: all 0.15s ease !important;
        box-shadow: 0 1px 2px rgba(0, 0, 0, 0.03) !important;
    }

    .dataTables_wrapper .page-item.active .page-link {
        background-color: var(--color-primary) !important;
        border-color: var(--color-primary) !important;
        color: #ffffff !important;
    }

    .dataTables_wrapper .page-item.disabled .page-link {
        background: #f1f5f9 !important;
        color: var(--color-slate-400) !important;
        border-color: var(--color-slate-200) !important;
        opacity: 0.6 !important;
    }

    /* Empty state */
    .empty-state {
        text-align: center;
        padding: 50px 20px;
        color: var(--color-slate-500);
    }

    .empty-state i {
        font-size: 3.5rem;
        color: var(--color-slate-300);
        margin-bottom: 16px;
    }

    .empty-state h4 {
        font-weight: 800;
        color: var(--color-slate-800);
        margin-bottom: 8px;
    }

    /* =========================================================
       Comprehensive Responsive Breakpoints
       ========================================================= */

    @media (max-width: 1200px) {
        .metric-deck {
            grid-template-columns: repeat(2, 1fr);
        }
    }

    @media (max-width: 992px) {
        .controls-card {
            flex-direction: column;
            align-items: stretch;
            gap: 14px;
        }

        .search-box-wrap {
            flex: 1 1 100%;
            width: 100%;
        }

        .filters-group {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .filter-select {
            flex: 1 1 calc(50% - 10px);
            min-width: 160px;
        }

        .btn-reset-filters {
            flex: 0 0 auto;
        }

        .dataTables_wrapper .dt-buttons {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
        }
    }

    @media (max-width: 768px) {
        .hub-container {
            padding: 16px 12px 60px;
        }

        .hub-breadcrumbs {
            font-size: 0.8rem;
            margin-bottom: 14px;
            overflow-x: auto;
            white-space: nowrap;
            padding-bottom: 4px;
        }

        .executive-header {
            padding: 22px 18px;
            border-radius: 16px;
            margin-bottom: 20px;
        }

        .header-content-flex {
            flex-direction: column;
            align-items: stretch;
            gap: 16px;
        }

        .header-title-box h1 {
            font-size: 1.35rem;
            gap: 10px;
        }

        .header-icon-badge {
            width: 42px;
            height: 42px;
            font-size: 1.2rem;
            border-radius: 12px;
        }

        .header-title-box p {
            font-size: 0.88rem;
            line-height: 1.6;
        }

        .header-actions {
            flex-direction: column;
            width: 100%;
            gap: 8px;
        }

        .btn-action-primary,
        .btn-action-ghost {
            width: 100%;
            justify-content: center;
            padding: 11px 16px;
            font-size: 0.9rem;
        }

        .metric-deck {
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }

        .metric-card {
            padding: 12px 14px;
            gap: 10px;
            border-radius: 12px;
        }

        .metric-icon-box {
            width: 40px;
            height: 40px;
            font-size: 1.15rem;
            border-radius: 10px;
        }

        .metric-number {
            font-size: 1.35rem;
        }

        .metric-label {
            font-size: 0.78rem;
        }

        .controls-card {
            padding: 14px 12px;
            border-radius: 14px;
            margin-bottom: 18px;
        }

        .filters-group {
            flex-direction: column;
            align-items: stretch;
            gap: 8px;
        }

        .filter-select {
            width: 100% !important;
            min-width: 100%;
        }

        .btn-reset-filters {
            width: 100%;
            justify-content: center;
        }

        .dataTables_wrapper .dt-buttons {
            width: 100%;
            gap: 6px;
        }

        .dataTables_wrapper .dt-button {
            flex: 1 1 calc(50% - 6px);
            text-align: center;
            justify-content: center;
            font-size: 0.78rem !important;
            padding: 7px 10px !important;
        }

        .table-card {
            border-radius: 14px;
            overflow: hidden;
        }

        .table-card-header {
            padding: 14px 16px;
            flex-direction: column;
            align-items: flex-start;
            gap: 6px;
        }

        .table-card-header h2 {
            font-size: 1.1rem;
        }

        .dataTables_wrapper .bottom {
            flex-direction: column !important;
            align-items: center !important;
            gap: 12px !important;
            padding: 12px 14px !important;
        }

        .dataTables_wrapper .dataTables_info {
            text-align: center !important;
            width: 100%;
            font-size: 0.82rem !important;
        }

        .dataTables_wrapper .dataTables_paginate {
            justify-content: center !important;
            width: 100%;
        }

        .dataTables_wrapper .dataTables_paginate ul.pagination {
            flex-wrap: wrap;
            justify-content: center;
            gap: 4px;
        }

        /* Modals on Mobile */
        .modal-dialog {
            margin: 10px auto;
            max-width: calc(100% - 20px) !important;
        }

        .modal-header-luxury {
            padding: 16px 18px;
        }

        .modal-icon-badge {
            width: 40px;
            height: 40px;
            font-size: 1.15rem;
            border-radius: 12px;
        }

        .modal-title-luxury {
            font-size: 1.15rem;
        }

        .modal-subtitle-luxury {
            font-size: 0.78rem;
        }

        .modal-body-luxury {
            padding: 18px 16px;
        }

        .modal-footer-luxury {
            padding: 14px 16px;
            flex-direction: column-reverse !important;
            gap: 10px;
            width: 100%;
        }

        .btn-submit-luxury,
        .btn-cancel-luxury {
            width: 100%;
            justify-content: center;
            text-align: center;
        }

        .lux-dropzone {
            padding: 14px 12px;
        }

        .dropzone-icon-circle {
            width: 40px;
            height: 40px;
            font-size: 1.15rem;
        }

        .dropzone-text {
            font-size: 0.84rem;
        }

        .file-selected-box {
            flex-direction: column;
            align-items: stretch;
            gap: 8px;
            text-align: center;
        }

        .file-selected-box .text-end {
            text-align: center !important;
        }

        .detail-card-row {
            flex-direction: column;
            align-items: flex-start;
            gap: 4px;
            padding: 10px 12px;
        }

        .detail-card-row .val {
            text-align: right;
            width: 100%;
            word-break: break-word;
        }
    }

    @media (max-width: 480px) {
        .metric-deck {
            grid-template-columns: 1fr;
        }

        .header-title-box h1 {
            font-size: 1.25rem;
        }

        .dataTables_wrapper .dt-button {
            flex: 1 1 100%;
        }

        .dataTables_wrapper .page-item .page-link {
            padding: 5px 10px !important;
            font-size: 0.8rem !important;
        }
    }
</style>

<div class="hub-container">

    <!-- Breadcrumbs -->
    <div class="hub-breadcrumbs">
        <a href="index.php"><i class="fa-solid fa-house"></i> دەستپێک</a>
        <span class="separator"><i class="fa-solid fa-chevron-left"></i></span>
        <span>کارگێڕی</span>
        <span class="separator"><i class="fa-solid fa-chevron-left"></i></span>
        <span class="text-slate-900 font-semibold">بەڕێوەبردنی چالاکییەکان</span>
    </div>

    <!-- Executive Hero Header -->
    <div class="executive-header">
        <div class="header-content-flex">
            <div class="header-title-box">
                <h1>
                    <span class="header-icon-badge">
                        <i class="fa-solid fa-calendar-check"></i>
                    </span>
                    بەڕێوەبردنی چالاکییەکان
                </h1>
                <p>تۆمارکردن، بەدواداچوون و بەڵگەدارکردنی سەرجەم چالاکییە زانستی، کارگێڕی و کۆمەڵایەتییەکانی بەشەکان لە
                    یەک پلاتفۆرمی یەکگرتوودا.</p>
            </div>
            <div class="header-actions">
                <button type="button" class="btn-action-primary" data-bs-toggle="modal"
                    data-bs-target="#createActivityModal">
                    <i class="fa-solid fa-circle-plus"></i>
                    <span>زیادکردنی چالاکی</span>
                </button>
                <button type="button" onclick="location.reload();" class="btn-action-ghost" title="نوێکردنەوە">
                    <i class="fa-solid fa-rotate"></i>
                    <span>نوێکردنەوە</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Executive Metric Deck -->
    <div class="metric-deck">
        <div class="metric-card">
            <div class="metric-icon-box icon-box-all">
                <i class="fa-solid fa-layer-group"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($total_activities) ?></div>
                <div class="metric-label">کۆی گشتی چالاکییەکان</div>
            </div>
        </div>

        <div class="metric-card">
            <div class="metric-icon-box icon-box-academic">
                <i class="fa-solid fa-landmark"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($distinct_departments) ?></div>
                <div class="metric-label">بەشە بەشداربووەکان</div>
            </div>
        </div>

        <div class="metric-card">
            <div class="metric-icon-box icon-box-admin">
                <i class="fa-solid fa-calendar-days"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($this_month_count) ?></div>
                <div class="metric-label">چالاکییەکانی ئەم مانگە</div>
            </div>
        </div>

        <div class="metric-card">
            <div class="metric-icon-box icon-box-approved">
                <i class="fa-solid fa-paperclip"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($with_files_count) ?></div>
                <div class="metric-label">بەڵگەدار / فایل</div>
            </div>
        </div>
    </div>

    <!-- Controls & Quick Filters -->
    <div class="controls-card">
        <div class="search-box-wrap">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" id="customSearchInput" class="search-box-input"
                placeholder="گەڕان لە نێو چالاکییەکان، بەشەکان، لایەنی بەرپرس...">
        </div>

        <div class="filters-group">
            <select id="deptFilter" class="filter-select">
                <option value="">هەموو بەشەکان</option>
                <?php foreach ($filter_departments as $f_dept): ?>
                    <option value="<?= htmlspecialchars($f_dept) ?>"><?= htmlspecialchars($f_dept) ?></option>
                <?php endforeach; ?>
            </select>

            <select id="typeFilter" class="filter-select">
                <option value="">هەموو جۆرەکان</option>
                <?php foreach ($filter_types as $f_type): ?>
                    <option value="<?= htmlspecialchars($f_type) ?>"><?= htmlspecialchars($f_type) ?></option>
                <?php endforeach; ?>
            </select>

            <button type="button" id="btnResetFilters" class="btn-reset-filters" title="پاککردنەوەی فلتەرەکان">
                <i class="fa-solid fa-filter-circle-xmark"></i>
                <span>پاککردنەوە</span>
            </button>
        </div>
    </div>

    <!-- Main Table Luxury Card -->
    <div class="table-luxury-card">
        <div class="table-luxury-header">
            <h3>
                <i class="fa-solid fa-list-check text-indigo-600"></i>
                لیستی چالاکییەکان
                <span class="table-badge-count"><?= count($activities) ?> تۆمارکراو</span>
            </h3>
            <div id="tableExportButtons"></div>
        </div>

        <div class="table-responsive">
            <table id="activitiesTable" class="table">
                <thead>
                    <tr>
                        <th style="width: 50px; text-align: right !important;">#</th>
                        <th style="text-align: right !important;">ناوی چالاکی</th>
                        <th style="text-align: right !important;">بەش</th>
                        <th style="text-align: right !important;">جۆری چالاکی</th>
                        <th style="text-align: right !important;">لایەنی بەرپرس</th>
                        <th style="text-align: right !important;">لایەنی جێبەجێکار</th>
                        <th style="text-align: right !important;">بەڵگەنامە</th>
                        <th style="text-align: right !important;">ڕێکەوت</th>
                        <th style="width: 110px; text-align: center !important;">کردارەکان</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($activities)): ?>
                        <?php $i = 1;
                        foreach ($activities as $act): ?>
                            <?php
                            $has_file = !empty($act['activity_file']);
                            $file_ext = $has_file ? strtolower(pathinfo($act['activity_file'], PATHINFO_EXTENSION)) : '';
                            $date_formatted = !empty($act['created_at']) ? date('Y-m-d', strtotime($act['created_at'])) : '-';
                            ?>
                            <tr data-dept="<?= htmlspecialchars($act['department_name']) ?>"
                                data-type="<?= htmlspecialchars($act['activity_type']) ?>"
                                data-has-file="<?= $has_file ? '1' : '0' ?>">
                                <td class="text-slate-500 font-bold" style="text-align: right !important;"><?= $i++ ?></td>
                                <td style="text-align: right !important;">
                                    <span class="fw-bold text-slate-800"><?= htmlspecialchars($act['activity_name']) ?></span>
                                </td>
                                <td style="text-align: right !important;">
                                    <span class="dept-badge-pill">
                                        <i class="fa-solid fa-building-user text-slate-400"></i>
                                        <?= htmlspecialchars($act['department_name']) ?>
                                    </span>
                                </td>
                                <td style="text-align: right !important;">
                                    <span class="pill-type">
                                        <i class="fa-solid fa-tag"></i>
                                        <?= htmlspecialchars($act['activity_type']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="font-semibold text-slate-700">
                                        <?= htmlspecialchars($act['responsible_party']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="text-slate-600">
                                        <?= htmlspecialchars($act['implementer']) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($has_file): ?>
                                        <a href="uploads/activities/<?= htmlspecialchars($act['activity_file']) ?>" target="_blank"
                                            class="btn-attach" title="بینین و داگرتنی فایل">
                                            <i class="fa-solid fa-file-arrow-down text-indigo-600"></i>
                                            <span>داگرتن</span>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-slate-400 text-xs font-semibold">بێ هاوپێچ</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="date-pill">
                                        <i class="fa-regular fa-calendar"></i>
                                        <?= $date_formatted ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center justify-content-center gap-1">
                                        <!-- Quick View Button -->
                                        <button type="button" class="btn-icon-action view btn-view-activity"
                                            title="بینینی وردەکاری" data-id="<?= $act['activity_id'] ?>"
                                            data-name="<?= htmlspecialchars($act['activity_name']) ?>"
                                            data-type="<?= htmlspecialchars($act['activity_type']) ?>"
                                            data-dept="<?= htmlspecialchars($act['department_name']) ?>"
                                            data-dept-id="<?= $act['department_id'] ?>"
                                            data-resp="<?= htmlspecialchars($act['responsible_party']) ?>"
                                            data-imp="<?= htmlspecialchars($act['implementer']) ?>"
                                            data-date="<?= $date_formatted ?>"
                                            data-file="<?= $has_file ? htmlspecialchars($act['activity_file']) : '' ?>">
                                            <i class="fa-solid fa-eye"></i>
                                        </button>

                                        <!-- Edit Button -->
                                        <button type="button" class="btn-icon-action edit btn-edit-activity" title="دەستکاری"
                                            data-id="<?= $act['activity_id'] ?>"
                                            data-name="<?= htmlspecialchars($act['activity_name']) ?>"
                                            data-type="<?= htmlspecialchars($act['activity_type']) ?>"
                                            data-dept-id="<?= $act['department_id'] ?>"
                                            data-resp="<?= htmlspecialchars($act['responsible_party']) ?>"
                                            data-imp="<?= htmlspecialchars($act['implementer']) ?>"
                                            data-file="<?= $has_file ? htmlspecialchars($act['activity_file']) : '' ?>">
                                            <i class="fa-solid fa-pen-to-square"></i>
                                        </button>

                                        <!-- Delete Button -->
                                        <button type="button" class="btn-icon-action del btn-delete-activity" title="سڕینەوە"
                                            data-id="<?= $act['activity_id'] ?>"
                                            data-name="<?= htmlspecialchars($act['activity_name']) ?>">
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Create Activity Modal -->
<div class="modal fade" id="createActivityModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form action="manage_activities.php" method="POST" enctype="multipart/form-data" id="createActivityForm">
                <input type="hidden" name="action" value="create_activity">
                <div class="modal-header-luxury">
                    <div class="d-flex align-items-center gap-3">
                        <div class="modal-icon-badge">
                            <i class="fa-solid fa-calendar-plus"></i>
                        </div>
                        <div>
                            <h5 class="modal-title-luxury">زیادکردنی چالاکی نوێ</h5>
                            <div class="modal-subtitle-luxury">تکایە زانیارییە پێویستەکان بە دروستی پڕبکەرەوە</div>
                        </div>
                    </div>
                    <button type="button" class="btn-close-luxury" data-bs-dismiss="modal" aria-label="Close">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
                <div class="modal-body-luxury">
                    <div class="row g-3">
                        <!-- Activity Name -->
                        <div class="col-md-6">
                            <label class="lux-label" for="new_activity_name">
                                <i class="fa-solid fa-signature"></i>
                                <span>ناوی چالاکی</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="new_activity_name" name="activity_name" class="lux-input"
                                placeholder="نموونە: وۆرکشۆپی گەشەپێدانی زانستی" required>
                        </div>

                        <!-- Activity Type -->
                        <div class="col-md-6">
                            <label class="lux-label" for="new_activity_type">
                                <i class="fa-solid fa-tags"></i>
                                <span>جۆری چالاکی</span>
                                <span class="lux-required">*</span>
                            </label>
                            <div class="d-flex gap-2">
                                <select id="new_activity_type" name="activity_type" class="lux-select" required>
                                    <option value="">-- هەڵبژاردنی جۆری چالاکی --</option>
                                    <?php foreach ($activity_types as $type): ?>
                                        <option value="<?= htmlspecialchars($type) ?>">
                                            <?= htmlspecialchars($type) ?>
                                        </option>
                                    <?php endforeach; ?>
                                    <option value="__add_new__" class="fw-bold text-indigo-600">+ زیادکردنی جۆری نوێ...
                                    </option>
                                </select>
                                <button type="button" class="btn-add-type-lux" id="btnQuickAddType"
                                    title="زیادکردنی جۆری نوێ">
                                    <i class="fa-solid fa-plus"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Department Selection -->
                        <div class="col-md-12">
                            <label class="lux-label" for="new_department_id">
                                <i class="fa-solid fa-building-columns"></i>
                                <span>بەش</span>
                                <span class="lux-required">*</span>
                            </label>
                            <select id="new_department_id" name="department_id" class="lux-select" required>
                                <option value="">-- بەشێک هەڵبژێرە --</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= $dept['department_id'] ?>">
                                        <?= htmlspecialchars($dept['department_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Responsible Party -->
                        <div class="col-md-6">
                            <label class="lux-label" for="new_responsible_party">
                                <i class="fa-solid fa-user-tie"></i>
                                <span>لایەنی بەرپرس</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="new_responsible_party" name="responsible_party" class="lux-input"
                                placeholder="نموونە: سەرۆکایەتی بەش، لیژنەی چالاکییەکان" required>
                        </div>

                        <!-- Implementer -->
                        <div class="col-md-6">
                            <label class="lux-label" for="new_implementer">
                                <i class="fa-solid fa-users-gear"></i>
                                <span>لایەنی جێبەجێکار</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="new_implementer" name="implementer" class="lux-input"
                                placeholder="نموونە: مامۆستایانی بەش، ستاف" required>
                        </div>

                        <!-- File Upload Dropzone -->
                        <div class="col-md-12">
                            <label class="lux-label">
                                <i class="fa-solid fa-paperclip"></i>
                                <span>بەڵگەنامەی هاوپێچ</span>
                                <span class="text-muted small fw-normal ms-1">(ئارەزوومەندانە)</span>
                            </label>
                            <input type="file" id="new_activity_file" name="activity_file" class="d-none"
                                accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">

                            <div class="lux-dropzone" id="luxDropzone"
                                onclick="document.getElementById('new_activity_file').click()">
                                <div id="dropzoneIdle">
                                    <div class="dropzone-icon-circle">
                                        <i class="fa-solid fa-cloud-arrow-up"></i>
                                    </div>
                                    <div class="dropzone-text">
                                        <span class="fw-bold text-slate-800">کلیک لێرە بکە بۆ دیاریکردنی فایل</span> یان
                                        فایلەکە ڕابکێشە ئێرە
                                    </div>
                                    <div class="dropzone-formats">
                                        <span class="badge-format">PDF</span>
                                        <span class="badge-format">DOC / DOCX</span>
                                        <span class="badge-format">JPG / PNG</span>
                                        <span class="text-slate-400 small me-1">(ئەوپەڕی 10MB)</span>
                                    </div>
                                </div>
                                <div id="dropzoneSelected" class="d-none">
                                    <div class="file-selected-box">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="fa-solid fa-file-circle-check text-emerald-600 fs-4"></i>
                                            <div class="text-end">
                                                <div class="fw-bold text-slate-800" id="selectedFileName">فایل دیاریکرا
                                                </div>
                                                <div class="text-muted small" id="selectedFileSize">0 KB</div>
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline-danger" id="btnClearFile"
                                            onclick="event.stopPropagation(); clearActivityFile();">
                                            <i class="fa-solid fa-trash-can me-1"></i> سڕینەوە
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer-luxury">
                    <button type="button" class="btn-cancel-luxury" data-bs-dismiss="modal">
                        پاشگەزبوونەوە
                    </button>
                    <button type="submit" class="btn-submit-luxury">
                        <i class="fa-solid fa-check"></i>
                        <span>پاشەکەوتکردنی چالاکی</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Activity Modal -->
<div class="modal fade" id="editActivityModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form action="manage_activities.php" method="POST" enctype="multipart/form-data" id="editActivityForm">
                <input type="hidden" name="action" value="update_activity">
                <input type="hidden" name="activity_id" id="edit_activity_id" value="">

                <div class="modal-header-luxury">
                    <div class="d-flex align-items-center gap-3">
                        <div class="modal-icon-badge" style="color: #fbbf24;">
                            <i class="fa-solid fa-pen-to-square"></i>
                        </div>
                        <div>
                            <h5 class="modal-title-luxury">دەستکاریکردنی چالاکی</h5>
                            <div class="modal-subtitle-luxury">زانیارییەکانی چالاکی نوێ بکەرەوە</div>
                        </div>
                    </div>
                    <button type="button" class="btn-close-luxury" data-bs-dismiss="modal" aria-label="Close">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>
                <div class="modal-body-luxury">
                    <div class="row g-3">
                        <!-- Activity Name -->
                        <div class="col-md-6">
                            <label class="lux-label" for="edit_activity_name">
                                <i class="fa-solid fa-signature"></i>
                                <span>ناوی چالاکی</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="edit_activity_name" name="activity_name" class="lux-input"
                                placeholder="نموونە: وۆرکشۆپی گەشەپێدانی زانستی" required>
                        </div>

                        <!-- Activity Type -->
                        <div class="col-md-6">
                            <label class="lux-label" for="edit_activity_type">
                                <i class="fa-solid fa-tags"></i>
                                <span>جۆری چالاکی</span>
                                <span class="lux-required">*</span>
                            </label>
                            <div class="d-flex gap-2">
                                <select id="edit_activity_type" name="activity_type" class="lux-select" required>
                                    <option value="">-- هەڵبژاردنی جۆری چالاکی --</option>
                                    <?php foreach ($activity_types as $type): ?>
                                        <option value="<?= htmlspecialchars($type) ?>">
                                            <?= htmlspecialchars($type) ?>
                                        </option>
                                    <?php endforeach; ?>
                                    <option value="__add_new__" class="fw-bold text-indigo-600">+ زیادکردنی جۆری نوێ...
                                    </option>
                                </select>
                                <button type="button" class="btn-add-type-lux" id="btnQuickAddTypeEdit"
                                    title="زیادکردنی جۆری نوێ">
                                    <i class="fa-solid fa-plus"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Department Selection -->
                        <div class="col-md-12">
                            <label class="lux-label" for="edit_department_id">
                                <i class="fa-solid fa-building-columns"></i>
                                <span>بەش</span>
                                <span class="lux-required">*</span>
                            </label>
                            <select id="edit_department_id" name="department_id" class="lux-select" required>
                                <option value="">-- بەشێک هەڵبژێرە --</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= $dept['department_id'] ?>">
                                        <?= htmlspecialchars($dept['department_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Responsible Party -->
                        <div class="col-md-6">
                            <label class="lux-label" for="edit_responsible_party">
                                <i class="fa-solid fa-user-tie"></i>
                                <span>لایەنی بەرپرس</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="edit_responsible_party" name="responsible_party" class="lux-input"
                                placeholder="نموونە: سەرۆکایەتی بەش، لیژنەی چالاکییەکان" required>
                        </div>

                        <!-- Implementer -->
                        <div class="col-md-6">
                            <label class="lux-label" for="edit_implementer">
                                <i class="fa-solid fa-users-gear"></i>
                                <span>لایەنی جێبەجێکار</span>
                                <span class="lux-required">*</span>
                            </label>
                            <input type="text" id="edit_implementer" name="implementer" class="lux-input"
                                placeholder="نموونە: مامۆستایانی بەش، ستاف" required>
                        </div>

                        <!-- File Upload Dropzone -->
                        <div class="col-md-12">
                            <label class="lux-label">
                                <i class="fa-solid fa-paperclip"></i>
                                <span>بەڵگەنامەی هاوپێچ</span>
                                <span class="text-muted small fw-normal ms-1">(ئارەزوومەندانە - دەتوانی فایلی نوێ
                                    هەڵبژێریت بۆ گۆڕینی)</span>
                            </label>

                            <!-- Current File Preview if exists -->
                            <div id="editCurrentFileWrapper" class="mb-2 d-none">
                                <div class="file-selected-box" style="background: #f8fafc; border-color: #cbd5e1;">
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="fa-solid fa-file-lines text-indigo-600 fs-4"></i>
                                        <div class="text-end">
                                            <div class="fw-bold text-slate-800">فایلی ئێستا:</div>
                                            <a href="#" id="editCurrentFileLink" target="_blank"
                                                class="text-indigo-600 text-decoration-none fw-semibold small"></a>
                                        </div>
                                    </div>
                                    <span class="badge bg-slate-200 text-slate-700 px-2 py-1 rounded">پارێزراوە</span>
                                </div>
                            </div>

                            <input type="file" id="edit_activity_file" name="activity_file" class="d-none"
                                accept=".pdf,.doc,.docx,.jpg,.jpeg,.png">

                            <div class="lux-dropzone" id="editLuxDropzone"
                                onclick="document.getElementById('edit_activity_file').click()">
                                <div id="editDropzoneIdle">
                                    <div class="dropzone-icon-circle">
                                        <i class="fa-solid fa-cloud-arrow-up"></i>
                                    </div>
                                    <div class="dropzone-text">
                                        <span class="fw-bold text-slate-800">کلیک لێرە بکە بۆ دانانی فایلی نوێ</span>
                                        یان فایلەکە ڕابکێشە ئێرە
                                    </div>
                                    <div class="dropzone-formats">
                                        <span class="badge-format">PDF</span>
                                        <span class="badge-format">DOC / DOCX</span>
                                        <span class="badge-format">JPG / PNG</span>
                                        <span class="text-slate-400 small me-1">(ئەوپەڕی 10MB)</span>
                                    </div>
                                </div>
                                <div id="editDropzoneSelected" class="d-none">
                                    <div class="file-selected-box">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="fa-solid fa-file-circle-check text-emerald-600 fs-4"></i>
                                            <div class="text-end">
                                                <div class="fw-bold text-slate-800" id="editSelectedFileName">فایل
                                                    دیاریکرا</div>
                                                <div class="text-muted small" id="editSelectedFileSize">0 KB</div>
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline-danger"
                                            id="btnEditClearFile"
                                            onclick="event.stopPropagation(); clearEditActivityFile();">
                                            <i class="fa-solid fa-trash-can me-1"></i> سڕینەوە
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer-luxury">
                    <button type="button" class="btn-cancel-luxury" data-bs-dismiss="modal">
                        پاشگەزبوونەوە
                    </button>
                    <button type="submit" class="btn-submit-luxury">
                        <i class="fa-solid fa-floppy-disk"></i>
                        <span>نوێکردنەوەی چالاکی</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Activity Details Modal -->
<div class="modal fade" id="activityViewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fa-solid fa-circle-info text-indigo-600"></i>
                    وردەکاری چالاکی
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-heading me-1 text-slate-400"></i> ناوی چالاکی</span>
                    <span class="val" id="modalActName">-</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-tag me-1 text-slate-400"></i> جۆری چالاکی</span>
                    <span class="val" id="modalActType">-</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-building-columns me-1 text-slate-400"></i> بەش</span>
                    <span class="val" id="modalActDept">-</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-user-tie me-1 text-slate-400"></i> لایەنی بەرپرس</span>
                    <span class="val" id="modalActResp">-</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-users-gear me-1 text-slate-400"></i> لایەنی
                        جێبەجێکار</span>
                    <span class="val" id="modalActImp">-</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fa-solid fa-calendar-day me-1 text-slate-400"></i> ڕێکەوتی
                        دروستکردن</span>
                    <span class="val" id="modalActDate">-</span>
                </div>
                <div class="detail-card-row" id="modalActFileRow">
                    <span class="label"><i class="fa-solid fa-paperclip me-1 text-slate-400"></i> بەڵگەنامەی
                        هاوپێچ</span>
                    <span class="val" id="modalActFileVal">-</span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">داخستن</button>
                <button type="button" id="modalActEditBtn" class="btn btn-primary px-4">
                    <i class="fa-solid fa-pen-to-square me-1"></i> دەستکاری
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Scripts -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<script>
    $(document).ready(function () {
        // Initialize DataTable
        const table = $('#activitiesTable').DataTable({
            responsive: true,
            ordering: true,
            searching: true,
            paging: true,
            pageLength: 10,
            lengthMenu: [[10, 25, 50, -1], [10, 25, 50, "هەموو"]],
            dom: '<"top"B>rt<"bottom"ip><"clear">',
            buttons: [
                { extend: 'excel', text: '<i class="fa-solid fa-file-excel text-emerald-600 me-1"></i> ئێکسڵ', className: 'dt-button' }
            ],
            language: {
                search: "گەڕان:",
                info: "نیشاندانی _START_ تا _END_ لە کۆی _TOTAL_ چالاکی",
                infoEmpty: "",
                infoFiltered: "(فلتەرکراو لە کۆی _MAX_ چالاکی)",
                paginate: { first: "سەرەتا", last: "کۆتایی", next: "دواتر", previous: "پێشتر" },
                emptyTable: "هیچ چالاکییەک نەدۆزرایەوە"
            },
            order: [[0, 'asc']],
            columnDefs: [{ targets: -1, orderable: false, searchable: false }]
        });

        // Move buttons into header bar
        table.buttons().container().appendTo('#tableExportButtons');

        // Custom Live Search
        $('#customSearchInput').on('keyup', function () {
            table.search(this.value).draw();
        });

        // Department Filter
        $('#deptFilter').on('change', function () {
            const val = this.value;
            table.column(2).search(val ? '^' + val + '$' : '', true, false).draw();
        });

        // Type Filter
        $('#typeFilter').on('change', function () {
            const val = this.value;
            table.column(3).search(val ? '^' + val + '$' : '', true, false).draw();
        });

        // Reset Filters
        $('#btnResetFilters').on('click', function () {
            $('#customSearchInput').val('');
            $('#deptFilter').val('');
            $('#typeFilter').val('');
            table.search('').columns().search('').draw();
        });

        // View Modal
        $(document).on('click', '.btn-view-activity', function () {
            const btn = $(this);
            $('#modalActName').text(btn.data('name'));
            $('#modalActType').text(btn.data('type'));
            $('#modalActDept').text(btn.data('dept'));
            $('#modalActResp').text(btn.data('resp'));
            $('#modalActImp').text(btn.data('imp'));
            $('#modalActDate').text(btn.data('date'));
            $('#modalActEditBtn').data('id', btn.data('id'));

            const file = btn.data('file');
            if (file) {
                $('#modalActFileVal').html(`
                <a href="uploads/activities/${file}" target="_blank" class="btn-attach">
                    <i class="fa-solid fa-file-arrow-down text-indigo-600"></i>
                    <span>داگرتنی بەڵگەنامە</span>
                </a>
            `);
            } else {
                $('#modalActFileVal').html('<span class="text-slate-400 text-xs font-semibold">بێ هاوپێچ</span>');
            }

            const viewModal = new bootstrap.Modal(document.getElementById('activityViewModal'));
            viewModal.show();
        });

        // Helper function to reload table data
        function reloadTableData() {
            $.get(window.location.href, function (data) {
                var newDoc = $(data);
                $('.metric-deck').html(newDoc.find('.metric-deck').html());
                var dt = $('#activitiesTable').DataTable();
                dt.clear();
                newDoc.find('#activitiesTable tbody tr').each(function () {
                    if (!$(this).find('.dataTables_empty').length) {
                        dt.row.add(this);
                    }
                });
                dt.draw();
            });
        }

        // Intercept Create Form
        $('#createActivityForm').on('submit', function (e) {
            e.preventDefault();
            var form = $(this);
            $.ajax({
                url: form.attr('action'),
                type: form.attr('method'),
                data: new FormData(this),
                processData: false,
                contentType: false,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                success: function (res) {
                    if (res.status === 'success') {
                        $('#createActivityModal').modal('hide');
                        $('.modal-backdrop').remove();
                        $('body').removeClass('modal-open').css('overflow', '').css('padding-right', '');
                        form[0].reset();
                        if (typeof clearActivityFile === 'function') clearActivityFile();
                        Swal.fire({ icon: 'success', title: 'سەرکەوتوو بوو', text: res.message, timer: 3000, showConfirmButton: false, toast: true, position: 'top-end' });
                        reloadTableData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'هەڵە', text: res.message, timer: 4000, showConfirmButton: false, toast: true, position: 'top-end' });
                    }
                }
            });
        });

        // Intercept Edit Form
        $('#editActivityForm').on('submit', function (e) {
            e.preventDefault();
            var form = $(this);
            $.ajax({
                url: form.attr('action'),
                type: form.attr('method'),
                data: new FormData(this),
                processData: false,
                contentType: false,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                success: function (res) {
                    if (res.status === 'success') {
                        $('#editActivityModal').modal('hide');
                        $('.modal-backdrop').remove();
                        $('body').removeClass('modal-open').css('overflow', '').css('padding-right', '');
                        Swal.fire({ icon: 'success', title: 'سەرکەوتوو بوو', text: res.message, timer: 3000, showConfirmButton: false, toast: true, position: 'top-end' });
                        reloadTableData();
                    } else {
                        Swal.fire({ icon: 'error', title: 'هەڵە', text: res.message, timer: 4000, showConfirmButton: false, toast: true, position: 'top-end' });
                    }
                }
            });
        });

        // SweetAlert2 Delete Confirmation
        $(document).on('click', '.btn-delete-activity', function (e) {
            e.preventDefault();
            const actId = $(this).data('id');
            const actName = $(this).data('name');

            Swal.fire({
                title: 'دڵنیایت لە سڕینەوە؟',
                text: `ئایا دڵنیایت لە سڕینەوەی چالاکی: "${actName}"؟ ئەم کردارە ناگەڕێتەوە!`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#64748b',
                confirmButtonText: '<i class="fa-solid fa-trash-can me-1"></i> بەڵێ، بسڕەوە',
                cancelButtonText: 'پاشگەزبوونەوە',
                customClass: {
                    popup: 'rounded-4'
                }
            }).then((result) => {
                if (result.isConfirmed) {
                    $.ajax({
                        url: `manage_activities.php?action=delete_activity&id=${actId}`,
                        type: 'GET',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        success: function (res) {
                            if (res.status === 'success') {
                                Swal.fire({ icon: 'success', title: 'سەرکەوتوو بوو', text: 'چالاکی بە سەرکەوتوویی سڕایەوە.', timer: 3000, showConfirmButton: false, toast: true, position: 'top-end' });
                                reloadTableData();
                            } else {
                                Swal.fire({ icon: 'error', title: 'هەڵە', text: 'هەڵەیەک ڕوویدا لە سڕینەوە.', timer: 4000, showConfirmButton: false, toast: true, position: 'top-end' });
                            }
                        }
                    });
                }
            });
        });

        // SweetAlert2 Toast for Success / Error messages
        <?php if (!empty($success)): ?>
            Swal.fire({
                icon: 'success',
                title: 'سەرکەوتوو بوو',
                text: <?= json_encode($success) ?>,
                timer: 3500,
                showConfirmButton: false,
                toast: true,
                position: 'top-end'
            });
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            Swal.fire({
                icon: 'error',
                title: 'هەڵە',
                text: <?= json_encode($error) ?>,
                timer: 4000,
                showConfirmButton: false,
                toast: true,
                position: 'top-end'
            });
        <?php endif; ?>

        // Helper: format bytes
        function formatBytes(bytes, decimals = 2) {
            if (bytes === 0) return '0 Bytes';
            const k = 1024;
            const dm = decimals < 0 ? 0 : decimals;
            const sizes = ['Bytes', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
        }

        // -------------------------------------------------------------
        // Create Activity Modal: Dropzone & File Handling
        // -------------------------------------------------------------
        const fileInput = document.getElementById('new_activity_file');
        const luxDropzone = document.getElementById('luxDropzone');
        const dropzoneIdle = document.getElementById('dropzoneIdle');
        const dropzoneSelected = document.getElementById('dropzoneSelected');
        const selectedFileName = document.getElementById('selectedFileName');
        const selectedFileSize = document.getElementById('selectedFileSize');

        function updateFileDisplay(file) {
            if (file) {
                selectedFileName.textContent = file.name;
                selectedFileSize.textContent = formatBytes(file.size);
                dropzoneIdle.classList.add('d-none');
                dropzoneSelected.classList.remove('d-none');
            } else {
                dropzoneIdle.classList.remove('d-none');
                dropzoneSelected.classList.add('d-none');
            }
        }

        if (fileInput) {
            fileInput.addEventListener('change', function () {
                if (this.files && this.files[0]) {
                    updateFileDisplay(this.files[0]);
                } else {
                    updateFileDisplay(null);
                }
            });
        }

        window.clearActivityFile = function () {
            if (fileInput) {
                fileInput.value = '';
                updateFileDisplay(null);
            }
        };

        if (luxDropzone) {
            ['dragenter', 'dragover'].forEach(eventName => {
                luxDropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    luxDropzone.classList.add('dragover');
                }, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                luxDropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    luxDropzone.classList.remove('dragover');
                }, false);
            });

            luxDropzone.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const files = dt.files;
                if (files && files.length > 0) {
                    fileInput.files = files;
                    updateFileDisplay(files[0]);
                }
            });
        }

        // -------------------------------------------------------------
        // Edit Activity Modal: Dropzone & File Handling
        // -------------------------------------------------------------
        const editFileInput = document.getElementById('edit_activity_file');
        const editLuxDropzone = document.getElementById('editLuxDropzone');
        const editDropzoneIdle = document.getElementById('editDropzoneIdle');
        const editDropzoneSelected = document.getElementById('editDropzoneSelected');
        const editSelectedFileName = document.getElementById('editSelectedFileName');
        const editSelectedFileSize = document.getElementById('editSelectedFileSize');

        function updateEditFileDisplay(file) {
            if (file) {
                editSelectedFileName.textContent = file.name;
                editSelectedFileSize.textContent = formatBytes(file.size);
                editDropzoneIdle.classList.add('d-none');
                editDropzoneSelected.classList.remove('d-none');
            } else {
                editDropzoneIdle.classList.remove('d-none');
                editDropzoneSelected.classList.add('d-none');
            }
        }

        if (editFileInput) {
            editFileInput.addEventListener('change', function () {
                if (this.files && this.files[0]) {
                    updateEditFileDisplay(this.files[0]);
                } else {
                    updateEditFileDisplay(null);
                }
            });
        }

        window.clearEditActivityFile = function () {
            if (editFileInput) {
                editFileInput.value = '';
                updateEditFileDisplay(null);
            }
        };

        if (editLuxDropzone) {
            ['dragenter', 'dragover'].forEach(eventName => {
                editLuxDropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    editLuxDropzone.classList.add('dragover');
                }, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                editLuxDropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    editLuxDropzone.classList.remove('dragover');
                }, false);
            });

            editLuxDropzone.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const files = dt.files;
                if (files && files.length > 0) {
                    editFileInput.files = files;
                    updateEditFileDisplay(files[0]);
                }
            });
        }

        // -------------------------------------------------------------
        // Edit Activity: Open & Populate Modal
        // -------------------------------------------------------------
        function openEditActivityModal(data) {
            $('#edit_activity_id').val(data.id);
            $('#edit_activity_name').val(data.name);
            $('#edit_activity_type').val(data.type);
            $('#edit_department_id').val(data.deptId);
            $('#edit_responsible_party').val(data.resp);
            $('#edit_implementer').val(data.imp);

            // Reset new file input
            window.clearEditActivityFile();

            // Check if current file exists
            if (data.file && data.file.trim() !== '') {
                $('#editCurrentFileWrapper').removeClass('d-none');
                $('#editCurrentFileLink')
                    .text(data.file)
                    .attr('href', 'uploads/activities/' + encodeURIComponent(data.file));
            } else {
                $('#editCurrentFileWrapper').addClass('d-none');
                $('#editCurrentFileLink').text('').attr('href', '#');
            }

            const editModal = new bootstrap.Modal(document.getElementById('editActivityModal'));
            editModal.show();
        }

        // Table edit button click
        $(document).on('click', '.btn-edit-activity', function (e) {
            e.preventDefault();
            const btn = $(this);
            openEditActivityModal({
                id: btn.data('id'),
                name: btn.data('name'),
                type: btn.data('type'),
                deptId: btn.data('dept-id'),
                resp: btn.data('resp'),
                imp: btn.data('imp'),
                file: btn.data('file')
            });
        });

        // View modal edit button click
        $('#modalActEditBtn').on('click', function (e) {
            e.preventDefault();
            const actId = $(this).data('id');
            const viewModalEl = document.getElementById('activityViewModal');
            const viewModalInstance = bootstrap.Modal.getInstance(viewModalEl);
            if (viewModalInstance) {
                viewModalInstance.hide();
            }
            const triggerBtn = $(`.btn-edit-activity[data-id="${actId}"]`);
            if (triggerBtn.length) {
                triggerBtn.trigger('click');
            }
        });

        // -------------------------------------------------------------
        // Quick Add Activity Type Functionality (Used by both modals)
        // -------------------------------------------------------------
        function promptAddNewActivityType(targetSelector) {
            targetSelector = targetSelector || '#new_activity_type';
            Swal.fire({
                title: 'زیادکردنی جۆری چالاکی نوێ',
                text: 'تکایە ناوی جۆری چالاکییە نوێیەکە بنووسە:',
                input: 'text',
                inputPlaceholder: 'نموونە: کۆنفرانسی زانستی',
                showCancelButton: true,
                confirmButtonText: '<i class="fa-solid fa-check me-1"></i> زیادکردن',
                cancelButtonText: 'پاشگەزبوونەوە',
                confirmButtonColor: '#4f46e5',
                cancelButtonColor: '#64748b',
                customClass: {
                    popup: 'rounded-4'
                },
                inputValidator: (value) => {
                    if (!value || !value.trim()) {
                        return 'تکایە ناوی جۆری چالاکی بنووسە!';
                    }
                }
            }).then((result) => {
                if (result.isConfirmed && result.value) {
                    const newType = result.value.trim();
                    $.ajax({
                        url: 'manage_activities.php',
                        type: 'POST',
                        data: {
                            action: 'add_activity_type',
                            new_type: newType
                        },
                        dataType: 'json',
                        success: function (res) {
                            if (res.status === 'success') {
                                // Update all type selects (create & edit modals)
                                ['#new_activity_type', '#edit_activity_type'].forEach(sel => {
                                    const $el = $(sel);
                                    const addNewOpt = $el.find('option[value="__add_new__"]');
                                    if ($el.find(`option[value="${newType}"]`).length === 0) {
                                        $('<option>', { value: newType, text: newType }).insertBefore(addNewOpt);
                                    }
                                });

                                // Select the new type in the active selector
                                $(targetSelector).val(newType);

                                // Also append to filter toolbar
                                if ($('#typeFilter option[value="' + newType + '"]').length === 0) {
                                    $('#typeFilter').append($('<option>', { value: newType, text: newType }));
                                }

                                Swal.fire({
                                    icon: 'success',
                                    title: 'سەرکەوتوو بوو',
                                    text: `جۆری "${newType}" بە سەرکەوتوویی زیادکرا.`,
                                    timer: 2000,
                                    showConfirmButton: false,
                                    toast: true,
                                    position: 'top-end'
                                });
                            } else {
                                if ($(targetSelector).val() === '__add_new__') {
                                    $(targetSelector).val('');
                                }
                                Swal.fire('هەڵە', res.message || 'نەتوانرا زیاد بکرێت', 'error');
                            }
                        },
                        error: function () {
                            if ($(targetSelector).val() === '__add_new__') {
                                $(targetSelector).val('');
                            }
                            Swal.fire('هەڵە', 'پەیوەندی لەگەڵ سێرڤەر سەرکەوتوو نەبوو.', 'error');
                        }
                    });
                } else {
                    if ($(targetSelector).val() === '__add_new__') {
                        $(targetSelector).val('');
                    }
                }
            });
        }

        $('#btnQuickAddType').on('click', function (e) {
            e.preventDefault();
            promptAddNewActivityType('#new_activity_type');
        });

        $('#new_activity_type').on('change', function () {
            if ($(this).val() === '__add_new__') {
                promptAddNewActivityType('#new_activity_type');
            }
        });

        $('#btnQuickAddTypeEdit').on('click', function (e) {
            e.preventDefault();
            promptAddNewActivityType('#edit_activity_type');
        });

        $('#edit_activity_type').on('change', function () {
            if ($(this).val() === '__add_new__') {
                promptAddNewActivityType('#edit_activity_type');
            }
        });

        // Reset modals on close
        $('#createActivityModal').on('hidden.bs.modal', function () {
            $('#createActivityForm')[0].reset();
            window.clearActivityFile();
        });

        $('#editActivityModal').on('hidden.bs.modal', function () {
            $('#editActivityForm')[0].reset();
            window.clearEditActivityFile();
            $('#editCurrentFileWrapper').addClass('d-none');
        });
    });
</script>

<?php include 'footer.php'; ?>