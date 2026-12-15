<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}
header("Location: department_documents.php?tab=outgoing");
exit();
?>

// Auto-create tables if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `unit_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `document_type` enum('نووسراوی فەرمی','ڕێنمایی','ئاگاداری') NOT NULL,
  `title` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `target_departments` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

$conn->query("CREATE TABLE IF NOT EXISTS `unit_document_status` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `document_id` int(11) NOT NULL,
  `department_id` varchar(50) NOT NULL,
  `status` enum('pending','done') NOT NULL DEFAULT 'pending',
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `doc_dept_unique` (`document_id`, `department_id`),
  KEY `idx_doc_id` (`document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

// Check if user is Admin (role 8), Dean (role 10), or a Department Head
$is_admin = ($role_id == 8);
$is_dean = ((int)$role_id === 10);
$can_manage = !$is_dean;
$is_head = false;
$headed_dept_names = [];
$stmt_check_head = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ?");
if ($stmt_check_head) {
    $stmt_check_head->bind_param("i", $user_id);
    $stmt_check_head->execute();
    $res_heads = $stmt_check_head->get_result();
    while ($hr = $res_heads->fetch_assoc()) {
        $is_head = true;
        $headed_dept_names[] = $hr['department_name'];
    }
    $stmt_check_head->close();
}

if (!$is_admin && !$is_head && !$is_dean) {
    header("Location: my_received_documents.php");
    exit();
}

// Handle document deletion
if (isset($_GET['delete'])) {
    if (!$can_manage) {
        header("Location: manage_unit_documents.php");
        exit();
    }
    $del_id = (int)$_GET['delete'];
    
    // Fetch file path
    $stmt = $conn->prepare("SELECT file_path FROM unit_documents WHERE id = ?");
    $stmt->bind_param("i", $del_id);
    $stmt->execute();
    $stmt->bind_result($fpath);
    if ($stmt->fetch()) {
        if (!empty($fpath) && file_exists($fpath)) {
            @unlink($fpath);
        }
    }
    $stmt->close();
    
    $stmt2 = $conn->prepare("DELETE FROM unit_documents WHERE id = ?");
    $stmt2->bind_param("i", $del_id);
    $stmt2->execute();
    $stmt2->close();

    $stmt3 = $conn->prepare("DELETE FROM unit_document_status WHERE document_id = ?");
    $stmt3->bind_param("i", $del_id);
    $stmt3->execute();
    $stmt3->close();
    
    header("Location: manage_unit_documents.php?msg=deleted");
    exit();
}

$error = "";

// Handle document upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_upload'])) {
    if (!$can_manage) {
        header("Location: manage_unit_documents.php");
        exit();
    }
    $title = trim($_POST['title'] ?? '');
    $document_type = trim($_POST['document_type'] ?? '');
    $targets = isset($_POST['target_departments']) && is_array($_POST['target_departments']) ? $_POST['target_departments'] : [];
    
    $valid_types = ['نووسراوی فەرمی', 'ڕێنمایی', 'ئاگاداری'];
    
    if (empty($title)) {
        $error = "تکایە ناونیشانی نووسراو بنووسە.";
    } elseif (!in_array($document_type, $valid_types)) {
        $error = "تکایە جۆری نووسراو بە دروستی دیاری بکە.";
    } elseif (empty($targets) && !isset($_POST['send_to_all'])) {
        $error = "تکایە بەشێک یان سەرجەم بەشەکان هەڵبژێرە.";
    } elseif (!isset($_FILES['document_file']) || $_FILES['document_file']['error'] !== UPLOAD_ERR_OK) {
        $error = "تکایە پەڕگەیەک بۆ بارکردن دیاری بکە.";
    } else {
        if (isset($_POST['send_to_all']) && $_POST['send_to_all'] == '1') {
            $targets = ['admin'];
            $res_all = $conn->query("SELECT department_id FROM department");
            if ($res_all) {
                while ($r = $res_all->fetch_assoc()) {
                    $targets[] = (string)$r['department_id'];
                }
            }
        }
        
        $targets = array_values(array_unique($targets));
        $target_json = json_encode($targets, JSON_UNESCAPED_UNICODE);
        
        $upload_dir = 'unit_documents/';
        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        $orig_ext = pathinfo($_FILES["document_file"]["name"], PATHINFO_EXTENSION);
        $clean_basename = preg_replace("/[^a-zA-Z0-9_-]/", "_", pathinfo($_FILES["document_file"]["name"], PATHINFO_FILENAME));
        $file_name = time() . '_' . substr($clean_basename, 0, 30) . '.' . strtolower($orig_ext);
        $target_file = $upload_dir . $file_name;
        
        $allowed_exts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'zip', 'rar', '7z'];

        // Max file size: 2MB
        $max_size = 2 * 1024 * 1024;
        if ($_FILES['document_file']['size'] > $max_size) {
            $error = "قەبارەی پەڕگەکە نابێت لە ٢ مێگابایت زیاتر بێت (زۆرترین قەبارە ٢ مێگابایتە).";
        } elseif (!in_array(strtolower($orig_ext), $allowed_exts)) {
            $error = "فۆرماتی ئەم پەڕگەیە ڕێگەپێنەدراوە. فۆرماتە ڕێگەپێدراوەکان: PDF, Word, Excel, Images, ZIP.";
        } else {
            if (move_uploaded_file($_FILES["document_file"]["tmp_name"], $target_file)) {
                $stmt = $conn->prepare("INSERT INTO unit_documents (sender_id, document_type, title, file_path, target_departments) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("issss", $user_id, $document_type, $title, $target_file, $target_json);
                if ($stmt->execute()) {
                    $new_doc_id = $conn->insert_id;
                    $stmt->close();

                    // Seed initial status as pending for each target department
                    $stmt_st = $conn->prepare("INSERT INTO unit_document_status (document_id, department_id, status, updated_by) VALUES (?, ?, 'pending', ?)");
                    if ($stmt_st) {
                        foreach ($targets as $tid) {
                            $tid_str = (string)$tid;
                            $stmt_st->bind_param("isi", $new_doc_id, $tid_str, $user_id);
                            $stmt_st->execute();
                        }
                        $stmt_st->close();
                    }

                    header("Location: manage_unit_documents.php?msg=uploaded");
                    exit();
                } else {
                    $error = "هەڵەی بنکەدراوە: " . $conn->error;
                    $stmt->close();
                }
            } else {
                $error = "کێشەیەک لە بارکردنی پەڕگەکە ڕوویدا.";
            }
        }
    }
}

// Fetch departments dictionary [department_id => department_name]
$dept_map = [
    'admin' => 'بەشی کارگێڕی (Administration)'
];
$departments = [];
$res_dept = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
if ($res_dept) {
    while ($r = $res_dept->fetch_assoc()) {
        $dept_map[(string)$r['department_id']] = $r['department_name'];
        $departments[] = $r;
    }
}

// Fetch existing documents
$docs = [];
$count_official = 0;
$count_guidelines = 0;
$count_notices = 0;

$res_docs = $conn->query("SELECT * FROM unit_documents ORDER BY created_at DESC");
if ($res_docs) {
    while ($r = $res_docs->fetch_assoc()) {
        $docs[] = $r;
        if ($r['document_type'] === 'نووسراوی فەرمی') $count_official++;
        elseif ($r['document_type'] === 'ڕێنمایی') $count_guidelines++;
        elseif ($r['document_type'] === 'ئاگاداری') $count_notices++;
    }
}

// Fetch statuses map [document_id => [department_id => status_row]]
$statuses_map = [];
$res_statuses = $conn->query("SELECT document_id, department_id, status, updated_at, updated_by FROM unit_document_status");
if ($res_statuses) {
    while ($st = $res_statuses->fetch_assoc()) {
        $statuses_map[$st['document_id']][$st['department_id']] = $st;
    }
}

// Pre-calculate per-document department status metrics
$count_all_done = 0;
$count_some_pending = 0;

foreach ($docs as &$doc) {
    $targs = json_decode($doc['target_departments'], true);
    if (!is_array($targs)) $targs = [];
    $targs_str = array_map('strval', $targs);

    $dept_details = [];
    $done_count = 0;
    $total_dept_count = count($targs_str);

    foreach ($targs_str as $tid) {
        $dname = $dept_map[$tid] ?? ('بەشی #' . $tid);
        $raw_up = $statuses_map[$doc['id']][$tid]['updated_at'] ?? '';
        $updated_at = !empty($raw_up) ? date('Y-m-d h:i:s A', strtotime($raw_up)) : '';
        if ($st_val === 'done') {
            $done_count++;
        }
        $dept_details[] = [
            'department_id' => $tid,
            'department_name' => $dname,
            'status' => $st_val,
            'updated_at' => $updated_at
        ];
    }

    $doc['dept_details'] = $dept_details;
    $doc['done_count'] = $done_count;
    $doc['total_targets'] = $total_dept_count;

    if ($total_dept_count > 0 && $done_count === $total_dept_count) {
        $doc['overall_status'] = 'done';
        $count_all_done++;
    } else {
        $doc['overall_status'] = 'pending';
        $count_some_pending++;
    }
}
unset($doc);

$total_docs = count($docs);

include 'header.php';
include 'navbar.php'; 
?>

<!-- Font Awesome & Kurdish Google Fonts -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">

<style>
    :root {
        --font-kurdish: 'Vazirmatn', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Tahoma, sans-serif;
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
        --color-primary-50: #eef2ff;
        --color-primary-100: #e0e7ff;
        --color-primary-500: #6366f1;
        --color-primary-600: #4f46e5;
        --color-primary-700: #4338ca;
        --radius-sm: 8px;
        --radius-md: 12px;
        --radius-lg: 16px;
        --shadow-subtle: 0 1px 3px 0 rgba(0, 0, 0, 0.05), 0 1px 2px -1px rgba(0, 0, 0, 0.05);
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
        --shadow-hover: 0 10px 15px -3px rgba(0, 0, 0, 0.07), 0 4px 6px -4px rgba(0, 0, 0, 0.05);
    }

    body {
        font-family: var(--font-kurdish);
        background-color: var(--color-slate-50);
        color: var(--color-slate-800);
        -webkit-font-smoothing: antialiased;
        line-height: 1.7;
        direction: rtl;
        text-align: right;
    }

    .page-wrapper {
        max-width: 1560px;
        margin: 0 auto;
        padding: 24px 16px 48px;
    }

    @media (min-width: 768px) {
        .page-wrapper {
            padding: 32px 24px 64px;
        }
    }

    .app-breadcrumb {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.8125rem;
        color: var(--color-slate-500);
        margin-bottom: 16px;
        font-weight: 500;
    }
    .app-breadcrumb a {
        color: var(--color-slate-500);
        text-decoration: none;
        transition: color 0.15s ease;
    }
    .app-breadcrumb a:hover {
        color: var(--color-primary-600);
    }
    .app-breadcrumb .separator {
        font-size: 0.65rem;
        color: var(--color-slate-400);
        transform: rotate(180deg);
    }

    .page-header {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin-bottom: 28px;
    }
    @media (min-width: 768px) {
        .page-header {
            flex-direction: row;
            align-items: center;
            justify-content: space-between;
        }
    }
    .page-title {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--color-slate-900);
        letter-spacing: -0.02em;
        margin: 0;
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .page-subtitle {
        font-size: 0.875rem;
        color: var(--color-slate-500);
        margin: 0;
    }

    .metric-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 16px;
        margin-bottom: 28px;
    }
    .metric-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-md);
        padding: 16px 20px;
        display: flex;
        align-items: center;
        gap: 16px;
        box-shadow: var(--shadow-subtle);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .metric-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-hover);
    }
    .metric-icon-wrap {
        width: 48px;
        height: 48px;
        border-radius: var(--radius-sm);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
        flex-shrink: 0;
    }
    .metric-icon-all { background: #e0e7ff; color: #4338ca; }
    .metric-icon-official { background: #e0f2fe; color: #0284c7; }
    .metric-icon-guide { background: #f0fdf4; color: #16a34a; }
    .metric-icon-notice { background: #fffbeb; color: #d97706; }
    .metric-value {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--color-slate-900);
        line-height: 1.2;
        letter-spacing: -0.02em;
    }
    .metric-label {
        font-size: 0.8125rem;
        color: var(--color-slate-500);
        font-weight: 600;
    }

    .custom-panel {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-card);
        overflow: hidden;
    }
    .panel-header {
        padding: 18px 24px;
        border-bottom: 1px solid var(--color-slate-200);
        background: #ffffff;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .panel-title {
        font-size: 1.1rem;
        font-weight: 700;
        color: var(--color-slate-900);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .panel-body {
        padding: 24px;
    }

    .form-group-label {
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--color-slate-700);
        margin-bottom: 8px;
        display: block;
    }
    .form-control-custom {
        width: 100%;
        height: 44px;
        padding: 10px 14px;
        font-size: 0.875rem;
        font-family: inherit;
        color: var(--color-slate-800);
        background-color: #ffffff;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        outline: none;
        transition: border-color 0.2s ease, box-shadow 0.2s ease;
    }
    .form-control-custom:focus {
        border-color: var(--color-primary-600);
        box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15);
    }

    .type-radio-group {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 8px;
    }
    .type-radio-btn {
        position: relative;
        cursor: pointer;
    }
    .type-radio-btn input {
        position: absolute;
        opacity: 0;
    }
    .type-radio-card {
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-sm);
        padding: 10px 6px;
        text-align: center;
        transition: all 0.2s ease;
        background: var(--color-slate-50);
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 4px;
    }
    .type-radio-card i {
        font-size: 1.1rem;
        color: var(--color-slate-500);
        transition: color 0.2s ease;
    }
    .type-radio-card span {
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--color-slate-700);
    }
    .type-radio-btn input:checked + .type-radio-card {
        border-color: var(--color-primary-600);
        background: var(--color-primary-50);
    }
    .type-radio-btn input:checked + .type-radio-card i,
    .type-radio-btn input:checked + .type-radio-card span {
        color: var(--color-primary-600);
    }

    .dept-picker-container {
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-sm);
        background: #ffffff;
        overflow: hidden;
    }
    .dept-picker-header {
        background: var(--color-slate-100);
        padding: 10px 14px;
        border-bottom: 1px solid var(--color-slate-200);
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .dept-filter-input {
        width: 100%;
        padding: 8px 12px;
        border: none;
        border-bottom: 1px solid var(--color-slate-200);
        font-size: 0.8125rem;
        outline: none;
        background: #ffffff;
    }
    .dept-list-scroll {
        max-height: 200px;
        overflow-y: auto;
        padding: 8px;
    }
    .dept-checkbox-item {
        display: flex;
        align-items: center;
        padding: 6px 10px;
        border-radius: 6px;
        cursor: pointer;
        transition: background 0.15s ease;
        user-select: none;
    }
    .dept-checkbox-item:hover {
        background: var(--color-slate-100);
    }
    .dept-name-text {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--color-slate-700);
        margin-right: 8px;
    }

    .file-dropzone {
        border: 2px dashed var(--color-slate-300);
        border-radius: var(--radius-sm);
        padding: 20px 16px;
        text-align: center;
        background: var(--color-slate-50);
        cursor: pointer;
        transition: all 0.2s ease;
        position: relative;
    }
    .file-dropzone:hover, .file-dropzone.dragover {
        border-color: var(--color-primary-600);
        background: var(--color-primary-50);
    }
    .file-dropzone input[type="file"] {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        opacity: 0;
        cursor: pointer;
    }
    .dropzone-icon {
        font-size: 1.75rem;
        color: var(--color-primary-600);
        margin-bottom: 6px;
    }
    .file-preview-info {
        display: none;
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: 6px;
        padding: 8px 12px;
        margin-top: 10px;
        font-size: 0.8125rem;
        text-align: right;
        align-items: center;
        justify-content: space-between;
    }

    .btn-submit-custom {
        width: 100%;
        height: 46px;
        background: var(--color-slate-900);
        color: #ffffff;
        font-weight: 700;
        font-size: 0.9rem;
        border: none;
        border-radius: var(--radius-sm);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        transition: all 0.2s ease;
        cursor: pointer;
    }
    .btn-submit-custom:hover {
        background: var(--color-primary-700);
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(79, 70, 229, 0.25);
    }

    .table-toolbar {
        display: flex;
        flex-direction: column;
        gap: 12px;
        margin-bottom: 18px;
    }
    @media (min-width: 992px) {
        .table-toolbar {
            flex-direction: row;
            align-items: center;
            justify-content: space-between;
        }
    }
    .search-box-wrap {
        position: relative;
        flex-grow: 1;
        max-width: 360px;
    }
    .search-box-wrap i {
        position: absolute;
        right: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--color-slate-400);
        font-size: 0.875rem;
    }
    .search-input-custom {
        width: 100%;
        height: 38px;
        padding-right: 36px;
        padding-left: 14px;
        font-size: 0.8125rem;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        background: #ffffff;
        outline: none;
        transition: all 0.15s ease;
    }
    .search-input-custom:focus {
        border-color: var(--color-primary-600);
        box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
    }

    .filter-pills {
        display: flex;
        align-items: center;
        gap: 6px;
        overflow-x: auto;
        padding-bottom: 2px;
        flex-wrap: wrap;
    }
    .filter-pill {
        padding: 5px 12px;
        font-size: 0.78rem;
        font-weight: 600;
        border-radius: 20px;
        border: 1px solid var(--color-slate-200);
        background: #ffffff;
        color: var(--color-slate-600);
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.15s ease;
    }
    .filter-pill:hover {
        border-color: var(--color-slate-300);
        background: var(--color-slate-100);
    }
    .filter-pill.active {
        background: var(--color-slate-900);
        color: #ffffff;
        border-color: var(--color-slate-900);
    }
    .filter-pill.filter-pending.active {
        background: #b45309;
        border-color: #b45309;
        color: #ffffff;
    }
    .filter-pill.filter-done.active {
        background: #15803d;
        border-color: #15803d;
        color: #ffffff;
    }

    .docs-table-responsive {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .docs-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        font-size: 0.875rem;
    }
    .docs-table th {
        background: var(--color-slate-50);
        color: var(--color-slate-600);
        font-weight: 700;
        font-size: 0.78rem;
        letter-spacing: 0.02em;
        padding: 12px 14px;
        border-bottom: 1px solid var(--color-slate-200);
        white-space: nowrap;
        text-align: right;
    }
    .docs-table td {
        padding: 14px;
        border-bottom: 1px solid var(--color-slate-100);
        vertical-align: middle;
        text-align: right;
    }
    .docs-table tbody tr:hover {
        background: var(--color-slate-50);
    }

    .doc-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .badge-official { background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; }
    .badge-guide { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
    .badge-notice { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }

    .dept-tag {
        display: inline-block;
        padding: 2px 8px;
        background: var(--color-slate-100);
        border: 1px solid var(--color-slate-200);
        border-radius: 4px;
        font-size: 0.72rem;
        font-weight: 600;
        color: var(--color-slate-700);
        margin: 2px;
        white-space: nowrap;
    }

    /* Status Pills & Progress */
    .status-summary-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 700;
        border: 1px solid transparent;
        cursor: pointer;
        transition: all 0.15s ease;
        background: #ffffff;
    }
    .status-summary-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(0,0,0,0.08);
    }
    .status-sum-all-done {
        background: #f0fdf4;
        color: #15803d;
        border-color: #bbf7d0;
    }
    .status-sum-partial {
        background: #fffbeb;
        color: #b45309;
        border-color: #fde68a;
    }
    .status-sum-pending {
        background: #f8fafc;
        color: #64748b;
        border-color: #cbd5e1;
    }

    .action-btn-group {
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .btn-action {
        width: 32px;
        height: 32px;
        border-radius: 6px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.8125rem;
        text-decoration: none;
        border: 1px solid transparent;
        transition: all 0.15s ease;
        background: #ffffff;
        cursor: pointer;
    }
    .btn-action-download {
        color: var(--color-slate-700);
        border-color: var(--color-slate-300);
    }
    .btn-action-download:hover {
        background: var(--color-slate-100);
        color: var(--color-slate-900);
    }
    .btn-action-status {
        color: #4f46e5;
        border-color: #c7d2fe;
        background: #eef2ff;
    }
    .btn-action-status:hover {
        background: #e0e7ff;
        color: #4338ca;
    }
    .btn-action-delete {
        color: #ef4444;
        border-color: #fecaca;
    }
    .btn-action-delete:hover {
        background: #fee2e2;
        color: #b91c1c;
    }

    .empty-state {
        text-align: center;
        padding: 48px 20px;
        color: var(--color-slate-400);
    }
    .empty-state i {
        font-size: 3rem;
        margin-bottom: 16px;
        color: var(--color-slate-300);
    }

    /* Modal styling for status manager */
    .modal-content-custom {
        border-radius: var(--radius-lg);
        border: 1px solid var(--color-slate-200);
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        direction: rtl;
        text-align: right;
    }
    .status-dept-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 12px 14px;
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-sm);
        margin-bottom: 8px;
        transition: background 0.15s ease;
    }
    .status-dept-row:hover {
        background: var(--color-slate-50);
    }
    .status-modal-toggle-group {
        display: inline-flex;
        background: var(--color-slate-100);
        padding: 3px;
        border-radius: var(--radius-sm);
        border: 1px solid var(--color-slate-200);
        gap: 2px;
    }
    .status-modal-btn {
        border: none;
        background: transparent;
        color: var(--color-slate-600);
        font-size: 0.75rem;
        font-weight: 700;
        padding: 4px 10px;
        border-radius: 6px;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .status-modal-btn.active.pending-active {
        background: #fef3c7;
        color: #92400e;
        border: 1px solid #fde68a;
    }
    .status-modal-btn.active.done-active {
        background: #15803d;
        color: #ffffff;
    }

    /* Toast Notification */
    .status-toast-container {
        position: fixed;
        bottom: 24px;
        left: 24px;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .status-toast {
        background: #1e293b;
        color: #ffffff;
        padding: 12px 18px;
        border-radius: var(--radius-md);
        font-size: 0.84rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 10px;
        box-shadow: 0 10px 25px -5px rgba(0,0,0,0.25);
        animation: toastSlideUp 0.3s ease;
        direction: rtl;
    }
    .status-toast.toast-success { border-right: 4px solid #22c55e; }
    .status-toast.toast-warning { border-right: 4px solid #f59e0b; }
    .status-toast.toast-error { border-right: 4px solid #ef4444; }
    @keyframes toastSlideUp {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>

<div class="page-wrapper" dir="rtl">
    <!-- Breadcrumbs -->
    <nav class="app-breadcrumb">
        <?php if ($role_id == 8): ?>
            <a href="admin_dashboard.php">داشبۆرد</a>
        <?php else: ?>
            <a href="teacher_dashboard.php">داشبۆرد</a>
        <?php endif; ?>
        <span class="separator"><i class="fas fa-chevron-left"></i></span>
        <span class="text-slate-800 fw-bold">بەڕێوەبردنی نووسراوە فەرمییەکان</span>
    </nav>

    <!-- Page Header -->
    <div class="page-header">
        <div>
            <h1 class="page-title">
                <i class="fas fa-envelope-open-text text-primary"></i>
                بەڕێوەبردنی نووسراوە فەرمییەکان
            </h1>
            <p class="page-subtitle">
                ناردن و ئەرشیفکردنی نووسراوە فەرمییەکان، ڕێنمایی و گشتاندنەکان بە دۆخی چاوەڕوانکراو و تەواوکراو بۆ بەشەکان.
            </p>
        </div>
        <div>
            <a href="my_received_documents.php" class="btn btn-outline-secondary btn-sm px-3 py-2 fw-semibold">
                <i class="fas fa-inbox ms-1"></i> نووسراوە وەرگیراوەکان
            </a>
        </div>
    </div>

    <!-- Feedback Alerts -->
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'uploaded'): ?>
        <div class="alert alert-success alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert">
            <i class="fas fa-check-circle fs-5 ms-2"></i>
            <div><strong>سەرکەوتوو بوو!</strong> نووسراوەکە بە سەرکەوتوویی نێردرا و بارکرا.</div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close" style="left: 0; right: auto;"></button>
        </div>
    <?php endif; ?>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
        <div class="alert alert-warning alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert">
            <i class="fas fa-trash-alt fs-5 ms-2"></i>
            <div>نووسراوەکە بە سەرکەوتوویی سڕدرایەوە.</div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close" style="left: 0; right: auto;"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert">
            <i class="fas fa-exclamation-triangle fs-5 ms-2"></i>
            <div><?= htmlspecialchars($error) ?></div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close" style="left: 0; right: auto;"></button>
        </div>
    <?php endif; ?>

    <!-- Summary Metrics -->
    <div class="metric-grid">
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-all">
                <i class="fas fa-folder-open"></i>
            </div>
            <div>
                <div class="metric-value"><?= $total_docs ?></div>
                <div class="metric-label">گشت نووسراوەکان</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-official">
                <i class="fas fa-stamp"></i>
            </div>
            <div>
                <div class="metric-value"><?= $count_official ?></div>
                <div class="metric-label">نووسراوی فەرمی</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-guide">
                <i class="fas fa-book-bookmark"></i>
            </div>
            <div>
                <div class="metric-value"><?= $count_guidelines ?></div>
                <div class="metric-label">ڕێنمایی</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-notice">
                <i class="fas fa-bullhorn"></i>
            </div>
            <div>
                <div class="metric-value"><?= $count_notices ?></div>
                <div class="metric-label">ئاگاداری</div>
            </div>
        </div>
    </div>

    <!-- Main Layout Grid -->
    <div class="row g-4">
        <?php if ($can_manage): ?>
        <!-- Left: Upload Document Form -->
        <div class="col-12 col-lg-5 col-xl-4">
            <div class="custom-panel">
                <div class="panel-header">
                    <h2 class="panel-title">
                        <i class="fas fa-paper-plane text-primary"></i>
                        ناردنی نووسراوی نوێ
                    </h2>
                </div>
                <div class="panel-body">
                    <form method="POST" enctype="multipart/form-data" id="docUploadForm">
                        <input type="hidden" name="action_upload" value="1">
                        
                        <!-- Title -->
                        <div class="mb-3">
                            <label class="form-group-label" for="docTitle">
                                ناونیشانی نووسراو <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="title" id="docTitle" class="form-control-custom" placeholder="نموونە: بڕیاری دەستبەکاربوونی مامۆستایان" required>
                        </div>

                        <!-- Document Type -->
                        <div class="mb-3">
                            <label class="form-group-label">
                                جۆری نووسراو <span class="text-danger">*</span>
                            </label>
                            <div class="type-radio-group">
                                <label class="type-radio-btn">
                                    <input type="radio" name="document_type" value="نووسراوی فەرمی" checked>
                                    <div class="type-radio-card">
                                        <i class="fas fa-stamp"></i>
                                        <span>نووسراوی فەرمی</span>
                                    </div>
                                </label>
                                <label class="type-radio-btn">
                                    <input type="radio" name="document_type" value="ڕێنمایی">
                                    <div class="type-radio-card">
                                        <i class="fas fa-book-bookmark"></i>
                                        <span>ڕێنمایی</span>
                                    </div>
                                </label>
                                <label class="type-radio-btn">
                                    <input type="radio" name="document_type" value="ئاگاداری">
                                    <div class="type-radio-card">
                                        <i class="fas fa-bullhorn"></i>
                                        <span>ئاگاداری</span>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <!-- Target Departments -->
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-group-label mb-0">
                                    ئاراستەکراوە بۆ بەشەکانی <span class="text-danger">*</span>
                                </label>
                                <span class="text-muted" style="font-size: 0.75rem;" id="selectedCount">٠ بەش هەڵبژێردراوە</span>
                            </div>
                            
                            <div class="dept-picker-container">
                                <div class="dept-picker-header">
                                    <div class="form-check mb-0 p-0">
                                        <input class="form-check-input ms-2 me-0" type="checkbox" name="send_to_all" value="1" id="sendToAllCheckbox">
                                        <label class="form-check-label fw-bold text-primary" for="sendToAllCheckbox" style="font-size: 0.8125rem; cursor: pointer;">
                                            <i class="fas fa-globe ms-1"></i> ناردن بۆ هەموو بەشەکان
                                        </label>
                                    </div>
                                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="clearSelectionBtn" style="font-size: 0.75rem;">پاککردنەوە</button>
                                </div>
                                <input type="text" class="dept-filter-input" id="deptSearchInput" placeholder="گەڕان بەدوای بەشدا...">
                                <div class="dept-list-scroll" id="deptCheckboxesList">
                                    <label class="dept-checkbox-item" style="background-color: #eef2ff; border: 1px solid #c7d2fe; margin-bottom: 6px;">
                                        <input type="checkbox" name="target_departments[]" value="admin" class="dept-check ms-2 me-0">
                                        <span class="dept-name-text fw-bold text-primary"><i class="fas fa-landmark ms-1"></i> بەشی کارگێڕی (Administration)</span>
                                    </label>
                                    <?php foreach ($departments as $dept): ?>
                                        <label class="dept-checkbox-item">
                                            <input type="checkbox" name="target_departments[]" value="<?= $dept['department_id'] ?>" class="dept-check ms-2 me-0">
                                            <span class="dept-name-text"><?= htmlspecialchars($dept['department_name']) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>

                        <!-- File Upload -->
                        <div class="mb-4">
                            <label class="form-group-label">
                                هاوپێچکردنی پەڕگە <span class="text-danger">*</span>
                            </label>
                            <div class="file-dropzone" id="dropzoneBox">
                                <i class="fas fa-cloud-arrow-up dropzone-icon"></i>
                                <div class="fw-semibold text-slate-700" style="font-size: 0.875rem;">
                                    کلیک بکە یان پەڕگەکە لێرە دابنێ
                                </div>
                                <div class="text-muted" style="font-size: 0.75rem; margin-top: 2px;">
                                    PDF, Word, Excel, Images (زۆرترین: ٢ مێگابایت)
                                </div>
                                <input type="file" name="document_file" id="fileInput" required accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.zip">
                            </div>
                            
                            <div class="file-preview-info" id="filePreview">
                                <div class="d-flex align-items-center gap-2 text-truncate">
                                    <i class="fas fa-file-pdf text-primary fs-5"></i>
                                    <div class="text-truncate">
                                        <div class="fw-bold text-dark text-truncate" id="fileNameDisplay" style="font-size: 0.8125rem;"></div>
                                        <div class="text-muted" id="fileSizeDisplay" style="font-size: 0.75rem;"></div>
                                    </div>
                                </div>
                                <button type="button" class="btn-close btn-sm ms-0 me-auto" id="clearFileBtn" aria-label="سڕینەوە"></button>
                            </div>
                        </div>

                        <!-- Submit Button -->
                        <button type="submit" class="btn-submit-custom" id="submitDocBtn">
                            <i class="fas fa-paper-plane"></i>
                            <span>ناردنی نووسراو</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Right: Uploaded Documents Repository -->
        <div class="col-12 <?= $can_manage ? 'col-lg-7 col-xl-8' : '' ?>">
            <div class="custom-panel">
                <div class="panel-header">
                    <h2 class="panel-title">
                        <i class="fas fa-layer-group text-primary"></i>
                        ئەرشیفی نووسراوە نێردراوەکان
                    </h2>
                    <span class="badge" style="font-size: 0.75rem; font-weight: 700; background-color: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 6px 12px; border-radius: 20px;">
                        کۆی گشتی: <?= $total_docs ?>
                    </span>
                </div>
                <div class="panel-body">
                    <!-- Toolbar / Search & Filter -->
                    <div class="table-toolbar">
                        <div class="search-box-wrap">
                            <i class="fas fa-search"></i>
                            <input type="text" id="tableSearchInput" class="search-input-custom" placeholder="گەڕان لە ناونیشان یان بەشەکاندا...">
                        </div>
                        <div class="filter-pills">
                            <button type="button" class="filter-pill active" data-filter="all">هەمووی</button>
                            <button type="button" class="filter-pill filter-pending" data-filter="status-pending">
                                <i class="fas fa-clock ms-1"></i> لە کارکردندایە
                            </button>
                            <button type="button" class="filter-pill filter-done" data-filter="status-done">
                                <i class="fas fa-check-circle ms-1"></i> هەمووی تەواوکراوە
                            </button>
                            <span class="text-slate-300 d-none d-md-inline">|</span>
                            <button type="button" class="filter-pill" data-filter="type-نووسراوی فەرمی">نووسراوی فەرمی</button>
                            <button type="button" class="filter-pill" data-filter="type-ڕێنمایی">ڕێنمایی</button>
                            <button type="button" class="filter-pill" data-filter="type-ئاگاداری">ئاگاداری</button>
                        </div>
                    </div>

                    <!-- Table -->
                    <div class="docs-table-responsive">
                        <table class="docs-table" id="unitDocsTable">
                            <thead>
                                <tr>
                                    <th>جۆری نووسراو</th>
                                    <th>ناونیشانی نووسراو</th>
                                    <th>بەشە ئاراستەکراوەکان</th>
                                    <th>دۆخی بەشەکان</th>
                                    <th>بەروار</th>
                                    <th>کردارەکان</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($docs)): ?>
                                    <tr id="emptyRow">
                                        <td colspan="6">
                                            <div class="empty-state">
                                                <i class="fas fa-inbox"></i>
                                                <h4>هیچ نووسراوێک نەدۆزرایەوە</h4>
                                                <p>هیچ نووسراوێک تا ئێستا نەنێردراوە. دەتوانیت لە ڕێگەی فۆڕمەکەوە نووسراو بنێریت.</p>
                                            </div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($docs as $doc): ?>
                                        <?php 
                                            $targs = json_decode($doc['target_departments'], true);
                                            if (!is_array($targs)) $targs = [];
                                            
                                            $type = $doc['document_type'];
                                            $badge_class = 'badge-official';
                                            $icon = 'fa-stamp';
                                            if ($type === 'ڕێنمایی') {
                                                $badge_class = 'badge-guide';
                                                $icon = 'fa-book-bookmark';
                                            } elseif ($type === 'ئاگاداری') {
                                                $badge_class = 'badge-notice';
                                                $icon = 'fa-bullhorn';
                                            }

                                            $done_cnt = $doc['done_count'];
                                            $tot_cnt = $doc['total_targets'];
                                            $overall_st = $doc['overall_status'];
                                            
                                            // Format status summary
                                            $sum_class = 'status-sum-pending';
                                            $sum_text = $done_cnt . ' لە ' . $tot_cnt . ' تەواوکراوە';
                                            if ($tot_cnt > 0 && $done_cnt === $tot_cnt) {
                                                $sum_class = 'status-sum-all-done';
                                                $sum_text = 'هەمووی تەواوکراوە (' . $tot_cnt . ')';
                                            } elseif ($done_cnt > 0) {
                                                $sum_class = 'status-sum-partial';
                                            }
                                        ?>
                                        <tr class="doc-row" 
                                            id="archiveRow-<?= $doc['id'] ?>"
                                            data-type="type-<?= htmlspecialchars($type) ?>"
                                            data-status="status-<?= $overall_st ?>">
                                            <td>
                                                <span class="doc-badge <?= $badge_class ?>">
                                                    <i class="fas <?= $icon ?>"></i>
                                                    <?= htmlspecialchars($type) ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-slate-900 doc-title-text">
                                                    <?= htmlspecialchars($doc['title']) ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="doc-targets-container">
                                                    <?php 
                                                    if (empty($targs)) {
                                                        echo '<span class="text-muted" style="font-size: 0.75rem;">دیاری نەکراوە</span>';
                                                    } elseif (count($targs) >= count($departments) && count($departments) > 0) {
                                                        echo '<span class="dept-tag bg-primary-subtle text-primary border-primary-subtle"><i class="fas fa-globe ms-1"></i> سەرجەم بەشەکان (' . count($targs) . ')</span>';
                                                    } else {
                                                        $shown = 0;
                                                        foreach ($targs as $tid) {
                                                            if ($shown < 2 && isset($dept_map[$tid])) {
                                                                echo '<span class="dept-tag">' . htmlspecialchars($dept_map[$tid]) . '</span>';
                                                                $shown++;
                                                            }
                                                        }
                                                        $remaining = count($targs) - $shown;
                                                        if ($remaining > 0) {
                                                            echo '<span class="dept-tag bg-slate-200 text-slate-600">+' . $remaining . ' بەشی تر</span>';
                                                        }
                                                    }
                                                    ?>
                                                </div>
                                            </td>
                                            <td>
                                                <!-- Department Status Breakdown Button & Modal Trigger -->
                                                <button type="button" 
                                                        class="status-summary-btn <?= $sum_class ?>" 
                                                        id="sumBadge-<?= $doc['id'] ?>"
                                                        onclick="openStatusModal(<?= $doc['id'] ?>)"
                                                        title="کلیک بکە بۆ بینین و گۆڕینی دۆخی بەشەکان">
                                                    <?php if ($tot_cnt > 0 && $done_cnt === $tot_cnt): ?>
                                                        <i class="fas fa-check-circle"></i>
                                                    <?php else: ?>
                                                        <i class="fas fa-clock"></i>
                                                    <?php endif; ?>
                                                    <span id="sumBadgeText-<?= $doc['id'] ?>"><?= $sum_text ?></span>
                                                    <i class="fas fa-pen-to-square ms-1 opacity-75"></i>
                                                </button>
                                            </td>
                                            <td>
                                                <div class="text-slate-600" style="font-size: 0.8125rem; font-variant-numeric: tabular-nums;">
                                                    <i class="far fa-calendar-alt text-slate-400 ms-1"></i>
                                                    <?= date('Y-m-d', strtotime($doc['created_at'])) ?>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="action-btn-group justify-content-start">
                                                    <button type="button" 
                                                            onclick="openStatusModal(<?= $doc['id'] ?>)" 
                                                            class="btn-action btn-action-status" 
                                                            title="دۆخی بەشەکان (Pending / Done)">
                                                        <i class="fas fa-tasks"></i>
                                                    </button>
                                                    <a href="<?= htmlspecialchars($doc['file_path']) ?>" target="_blank" class="btn-action btn-action-download" title="داگرتنی پەڕگە">
                                                        <i class="fas fa-download"></i>
                                                    </a>
                                                    <?php if ($can_manage): ?>
                                                    <a href="manage_unit_documents.php?delete=<?= $doc['id'] ?>" onclick="return confirmDelete('<?= htmlspecialchars(addslashes($doc['title'])) ?>');" class="btn-action btn-action-delete" title="سڕینەوەی نووسراو">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                    <?php endif; ?>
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
        </div>
    </div>
</div>

<!-- Department Status Modal -->
<div class="modal fade" id="docStatusModal" tabindex="-1" aria-labelledby="docStatusModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content modal-content-custom">
            <div class="modal-header border-bottom py-3">
                <h5 class="modal-title fw-bold text-slate-900" id="docStatusModalLabel">
                    <i class="fas fa-tasks text-primary ms-2"></i>
                    <span>دۆخی بەشەکان بۆ نووسراو:</span>
                    <span id="modalDocTitle" class="text-primary ms-1"></span>
                </h5>
                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="داخستن"></button>
            </div>
            <div class="modal-body py-4">
                <!-- Bulk actions -->
                <div class="d-flex justify-content-between align-items-center mb-3 pb-2 border-bottom">
                    <span class="text-slate-500 font-semibold" style="font-size: 0.8125rem;">
                        دەتوانیت دۆخی هەر بەشێک بە جیا یان هەموویان پێکەوە بگۆڕیت:
                    </span>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-warning fw-bold" id="modalMarkAllPendingBtn">
                            <i class="fas fa-clock ms-1"></i> هەمووی وەک Pending
                        </button>
                        <button type="button" class="btn btn-sm btn-success fw-bold" id="modalMarkAllDoneBtn">
                            <i class="fas fa-check-circle ms-1"></i> هەمووی وەک Done
                        </button>
                    </div>
                </div>

                <!-- Dept list container -->
                <div id="modalDeptListContainer" style="max-height: 380px; overflow-y: auto;">
                    <!-- Populated dynamically via JS -->
                </div>
            </div>
            <div class="modal-footer border-top py-2 justify-content-between">
                <span class="text-muted" style="font-size: 0.75rem;" id="modalSummaryInfo"></span>
                <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">داخستن</button>
            </div>
        </div>
    </div>
</div>

<!-- Toast Container -->
<div class="status-toast-container" id="adminToastContainer"></div>

<script>
// JSON docs metadata for status modal
const docsData = <?= json_encode($docs, JSON_UNESCAPED_UNICODE) ?>;
const docsMap = {};
docsData.forEach(d => {
    docsMap[d.id] = d;
});

let currentActiveModalDocId = null;
let bsStatusModal = null;

document.addEventListener('DOMContentLoaded', function() {
    // 1. Department Filter in Box
    const deptSearchInput = document.getElementById('deptSearchInput');
    const deptCheckboxes = document.querySelectorAll('.dept-checkbox-item');
    const sendToAllCheckbox = document.getElementById('sendToAllCheckbox');
    const clearSelectionBtn = document.getElementById('clearSelectionBtn');
    const deptChecks = document.querySelectorAll('.dept-check');
    const selectedCount = document.getElementById('selectedCount');

    function updateSelectedCount() {
        let count = 0;
        deptChecks.forEach(c => { if(c.checked) count++; });
        if (sendToAllCheckbox.checked) {
            selectedCount.textContent = 'سەرجەم بەشەکان هەڵبژێردراون';
        } else {
            selectedCount.textContent = count + ' بەش هەڵبژێردراوە';
        }
    }

    if (deptSearchInput) {
        deptSearchInput.addEventListener('input', function() {
            const query = this.value.toLowerCase().trim();
            deptCheckboxes.forEach(item => {
                const text = item.querySelector('.dept-name-text').textContent.toLowerCase();
                item.style.display = text.includes(query) ? 'flex' : 'none';
            });
        });
    }

    if (sendToAllCheckbox) {
        sendToAllCheckbox.addEventListener('change', function() {
            deptChecks.forEach(c => {
                c.checked = this.checked;
            });
            updateSelectedCount();
        });
    }

    deptChecks.forEach(c => {
        c.addEventListener('change', function() {
            if (!this.checked && sendToAllCheckbox.checked) {
                sendToAllCheckbox.checked = false;
            }
            updateSelectedCount();
        });
    });

    if (clearSelectionBtn) {
        clearSelectionBtn.addEventListener('click', function() {
            sendToAllCheckbox.checked = false;
            deptChecks.forEach(c => c.checked = false);
            updateSelectedCount();
        });
    }

    // 2. File Upload Preview & Drag Drop
    const dropzoneBox = document.getElementById('dropzoneBox');
    const fileInput = document.getElementById('fileInput');
    const filePreview = document.getElementById('filePreview');
    const fileNameDisplay = document.getElementById('fileNameDisplay');
    const fileSizeDisplay = document.getElementById('fileSizeDisplay');
    const clearFileBtn = document.getElementById('clearFileBtn');

    function formatBytes(bytes, decimals = 2) {
        if (!+bytes) return '0 بایت';
        const k = 1024;
        const dm = decimals < 0 ? 0 : decimals;
        const sizes = ['بایت', 'کیلۆبایت', 'مێگابایت', 'گێگابایت'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return `${parseFloat((bytes / Math.pow(k, i)).toFixed(dm))} ${sizes[i]}`;
    }

    function handleFile(file) {
        if (file) {
            const maxBytes = 2 * 1024 * 1024; // 2MB
            if (file.size > maxBytes) {
                alert("قەبارەی ئەم پەڕگەیە (" + formatBytes(file.size) + ") لە ٢ مێگابایت زیاترە!\nتکایە پەڕگەیەکی کەمتر لە ٢ مێگابایت دیاریبکە.");
                fileInput.value = '';
                filePreview.style.display = 'none';
                dropzoneBox.style.display = 'block';
                return;
            }
            fileNameDisplay.textContent = file.name;
            fileSizeDisplay.textContent = formatBytes(file.size);
            filePreview.style.display = 'flex';
            dropzoneBox.style.display = 'none';
        }
    }

    if (fileInput) {
        fileInput.addEventListener('change', function() {
            if (this.files && this.files[0]) {
                handleFile(this.files[0]);
            }
        });
    }

    if (clearFileBtn) {
        clearFileBtn.addEventListener('click', function() {
            fileInput.value = '';
            filePreview.style.display = 'none';
            dropzoneBox.style.display = 'block';
        });
    }

    ['dragenter', 'dragover'].forEach(eventName => {
        dropzoneBox.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzoneBox.classList.add('dragover');
        }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
        dropzoneBox.addEventListener(eventName, (e) => {
            e.preventDefault();
            e.stopPropagation();
            dropzoneBox.classList.remove('dragover');
        }, false);
    });

    dropzoneBox.addEventListener('drop', (e) => {
        const dt = e.dataTransfer;
        const files = dt.files;
        if (files && files.length > 0) {
            fileInput.files = files;
            handleFile(files[0]);
        }
    });

    // 3. Table Live Filter & Search
    const tableSearchInput = document.getElementById('tableSearchInput');
    const filterPills = document.querySelectorAll('.filter-pill');
    const docRows = document.querySelectorAll('.doc-row');

    let activeFilter = 'all';

    function filterTable() {
        const query = tableSearchInput ? tableSearchInput.value.toLowerCase().trim() : '';

        docRows.forEach(row => {
            const rowType = row.getAttribute('data-type');
            const rowStatus = row.getAttribute('data-status');
            const rowText = row.textContent.toLowerCase();

            let matchesFilter = (activeFilter === 'all');
            if (activeFilter.startsWith('status-')) {
                matchesFilter = (rowStatus === activeFilter);
            } else if (activeFilter.startsWith('type-')) {
                matchesFilter = (rowType === activeFilter);
            }

            const matchesSearch = (!query || rowText.includes(query));

            row.style.display = (matchesFilter && matchesSearch) ? '' : 'none';
        });
    }

    if (tableSearchInput) {
        tableSearchInput.addEventListener('input', filterTable);
    }

    filterPills.forEach(pill => {
        pill.addEventListener('click', function() {
            filterPills.forEach(p => p.classList.remove('active'));
            this.classList.add('active');
            activeFilter = this.getAttribute('data-filter');
            filterTable();
        });
    });

    // 4. Form Submission Button State
    const docUploadForm = document.getElementById('docUploadForm');
    const submitDocBtn = document.getElementById('submitDocBtn');
    if (docUploadForm && submitDocBtn) {
        docUploadForm.addEventListener('submit', function() {
            submitDocBtn.disabled = true;
            submitDocBtn.innerHTML = '<i class="fas fa-spinner fa-spin ms-2"></i><span>تکایە چاوەڕوان بە...</span>';
        });
    }

    // Initialize Bootstrap Modal
    const modalEl = document.getElementById('docStatusModal');
    if (modalEl && typeof bootstrap !== 'undefined') {
        bsStatusModal = new bootstrap.Modal(modalEl);
    }

    // Modal Bulk Buttons
    document.getElementById('modalMarkAllDoneBtn').addEventListener('click', () => {
        if (currentActiveModalDocId) bulkUpdateDocStatus(currentActiveModalDocId, 'done');
    });
    document.getElementById('modalMarkAllPendingBtn').addEventListener('click', () => {
        if (currentActiveModalDocId) bulkUpdateDocStatus(currentActiveModalDocId, 'pending');
    });
});

function confirmDelete(title) {
    return confirm("ئایا دڵنیایت لە سڕینەوەی ئەم نووسراوە:\n\"" + title + "\"؟");
}

function showAdminToast(message, type = 'success') {
    const container = document.getElementById('adminToastContainer');
    if (!container) return;

    const toast = document.createElement('div');
    toast.className = 'status-toast toast-' + type;
    
    let icon = '<i class="fas fa-check-circle text-success fs-5"></i>';
    if (type === 'warning') icon = '<i class="fas fa-clock text-warning fs-5"></i>';
    if (type === 'error') icon = '<i class="fas fa-exclamation-triangle text-danger fs-5"></i>';

    toast.innerHTML = icon + '<span>' + message + '</span>';
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
        toast.style.transition = 'all 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 3500);
}

// Open Status Modal for a Document
function openStatusModal(docId) {
    const doc = docsMap[docId];
    if (!doc) return;

    currentActiveModalDocId = docId;
    document.getElementById('modalDocTitle').textContent = `"${doc.title}"`;
    renderModalDeptList(doc);

    if (bsStatusModal) {
        bsStatusModal.show();
    } else {
        const modalEl = document.getElementById('docStatusModal');
        if (typeof bootstrap !== 'undefined') {
            bsStatusModal = new bootstrap.Modal(modalEl);
            bsStatusModal.show();
        }
    }
}

function renderModalDeptList(doc) {
    const container = document.getElementById('modalDeptListContainer');
    if (!container) return;

    const depts = doc.dept_details || [];
    if (depts.length === 0) {
        container.innerHTML = '<div class="text-center text-muted py-4">هیچ بەشێک دیاری نەکراوە بۆ ئەم نووسراوە.</div>';
        return;
    }

    let html = '';
    depts.forEach(d => {
        const isDone = (d.status === 'done');
        html += `
        <div class="status-dept-row" id="modalDeptRow-${doc.id}-${d.department_id}">
            <div class="d-flex align-items-center gap-2">
                <i class="fas ${d.department_id === 'admin' ? 'fa-landmark text-primary' : 'fa-building text-slate-400'}"></i>
                <div class="fw-bold text-slate-800" style="font-size: 0.875rem;">
                    ${d.department_name}
                </div>
            </div>
            <div class="status-modal-toggle-group">
                <button type="button" 
                        class="status-modal-btn ${!isDone ? 'active pending-active' : ''}"
                        onclick="updateSingleDeptStatus(${doc.id}, '${d.department_id}', 'pending')">
                    <i class="fas fa-clock"></i>
                    <span>Pending</span>
                </button>
                <button type="button" 
                        class="status-modal-btn ${isDone ? 'active done-active' : ''}"
                        onclick="updateSingleDeptStatus(${doc.id}, '${d.department_id}', 'done')">
                    <i class="fas fa-check"></i>
                    <span>Done</span>
                </button>
            </div>
        </div>
        `;
    });

    container.innerHTML = html;
    updateModalSummary(doc);
}

function updateModalSummary(doc) {
    const summaryInfo = document.getElementById('modalSummaryInfo');
    if (summaryInfo) {
        summaryInfo.textContent = `کۆی گشتی بەشەکان: ${doc.total_targets} | تەواوکراو: ${doc.done_count} | لە چاوەڕوانیدایە: ${doc.total_targets - doc.done_count}`;
    }
}

// Single department update from modal
function updateSingleDeptStatus(docId, deptId, newStatus) {
    const doc = docsMap[docId];
    if (!doc) return;

    fetch('update_document_status.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            document_id: docId,
            department_id: deptId,
            status: newStatus
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            // Update local state
            let doneCount = 0;
            doc.dept_details.forEach(d => {
                if (d.department_id == deptId) {
                    d.status = newStatus;
                }
                if (d.status === 'done') doneCount++;
            });
            doc.done_count = doneCount;
            doc.overall_status = (doc.total_targets > 0 && doneCount === doc.total_targets) ? 'done' : 'pending';

            // Re-render modal list
            renderModalDeptList(doc);

            // Update table summary badge
            updateTableSummaryBadge(doc);

            showAdminToast(data.message, newStatus === 'done' ? 'success' : 'warning');
        } else {
            showAdminToast(data.message || 'هەڵەیەک ڕوویدا.', 'error');
        }
    })
    .catch(err => {
        showAdminToast('کێشەیەک لە پەیوەندی بە ڕاژەکار ڕوویدا.', 'error');
        console.error(err);
    });
}

// Bulk update all departments
function bulkUpdateDocStatus(docId, newStatus) {
    const doc = docsMap[docId];
    if (!doc) return;

    fetch('update_document_status.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            document_id: docId,
            mark_all: true,
            status: newStatus
        })
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            // Update local state
            doc.dept_details.forEach(d => {
                d.status = newStatus;
            });
            doc.done_count = (newStatus === 'done') ? doc.total_targets : 0;
            doc.overall_status = (newStatus === 'done') ? 'done' : 'pending';

            // Re-render modal list
            renderModalDeptList(doc);

            // Update table summary badge
            updateTableSummaryBadge(doc);

            showAdminToast(data.message, newStatus === 'done' ? 'success' : 'warning');
        } else {
            showAdminToast(data.message || 'هەڵەیەک ڕوویدا.', 'error');
        }
    })
    .catch(err => {
        showAdminToast('کێشەیەک لە پەیوەندی بە ڕاژەکار ڕوویدا.', 'error');
        console.error(err);
    });
}

function updateTableSummaryBadge(doc) {
    const sumBadge = document.getElementById('sumBadge-' + doc.id);
    const sumBadgeText = document.getElementById('sumBadgeText-' + doc.id);
    const row = document.getElementById('archiveRow-' + doc.id);

    if (row) {
        row.setAttribute('data-status', 'status-' + doc.overall_status);
    }

    if (sumBadge && sumBadgeText) {
        sumBadge.className = 'status-summary-btn';
        if (doc.total_targets > 0 && doc.done_count === doc.total_targets) {
            sumBadge.classList.add('status-sum-all-done');
            sumBadgeText.textContent = 'هەمووی تەواوکراوە (' + doc.total_targets + ')';
        } else if (doc.done_count > 0) {
            sumBadge.classList.add('status-sum-partial');
            sumBadgeText.textContent = doc.done_count + ' لە ' + doc.total_targets + ' تەواوکراوە';
        } else {
            sumBadge.classList.add('status-sum-pending');
            sumBadgeText.textContent = doc.done_count + ' لە ' + doc.total_targets + ' تەواوکراوە';
        }
    }
}
</script>

<?php include 'footer.php'; ?>
