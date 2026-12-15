<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 3, 4, 8, 10])) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
$user_id = (int)$_SESSION['user_id'];
$user_role = (int)$_SESSION['role_id'];
// Strictly role 8 can create, update, and delete; all other roles have read-only access
$can_manage = ($user_role === 8);
$is_dean = ($user_role === 10);

// Auto-create guidelines table if it does not exist
$conn->query("CREATE TABLE IF NOT EXISTS `guidelines` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `type` enum('ministry','institute') NOT NULL DEFAULT 'ministry',
  `ref_number` varchar(100) NOT NULL,
  `subject` varchar(500) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `file_type` varchar(50) DEFAULT NULL,
  `file_size` int(11) DEFAULT 0,
  `issue_date` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_type` (`type`),
  KEY `idx_ref` (`ref_number`),
  KEY `idx_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

// Determine current guideline type ('ministry' or 'institute')
if (!isset($page_type)) {
    $page_type = isset($_GET['type']) && $_GET['type'] === 'institute' ? 'institute' : 'ministry';
}
$is_ministry = ($page_type === 'ministry');

$page_title = $is_ministry ? 'ڕێنماییەکانی وەزارەت' : 'ڕێنماییەکانی پەیمانگە';
$page_subtitle = $is_ministry 
    ? 'یاسا، بڕیارەکان، نوسراوە فەرمییەکان و ڕێنماییە گشتێنراوەکانی وەزارەتی خوێندنی باڵا'
    : 'ڕێنمایی، پەیڕەوی ناوخۆ و بڕیارە فەرمییەکانی سەرۆکایەتی پەیمانگە بۆ بەشەکان';
$type_badge = $is_ministry ? 'وەزارەت' : 'پەیمانگە';
$type_icon = $is_ministry ? 'fa-landmark' : 'fa-university';

$upload_dir = 'uploads/guidelines/';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

$alert_msg = '';
$alert_type = '';

// Helper for human-readable file size
function format_bytes($bytes, $precision = 1) {
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $pow = min(floor(log($bytes, 1024)), count($units) - 1);
    return round($bytes / pow(1024, $pow), $precision) . ' ' . $units[$pow];
}

// ==========================================
// HANDLE ACTIONS (CREATE / UPDATE / DELETE)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$can_manage) {
        header("Location: " . ($page_type === 'ministry' ? 'ministry_guidelines.php' : 'institute_guidelines.php') . "?err=unauthorized");
        exit();
    }
    $action = $_POST['action'] ?? '';

    // 1. ADD / CREATE
    if ($action === 'create') {
        $ref_number = trim($_POST['ref_number'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $issue_date = !empty($_POST['issue_date']) ? $_POST['issue_date'] : date('Y-m-d');
        $notes = trim($_POST['notes'] ?? '');
        $type = in_array($_POST['type'] ?? '', ['ministry', 'institute']) ? $_POST['type'] : $page_type;

        if (empty($ref_number) || empty($subject)) {
            $alert_msg = 'تکایە ژمارەی نووسراو و بابەت بە دروستی پڕبکەرەوە.';
            $alert_type = 'danger';
        } elseif (!isset($_FILES['document_file']) || $_FILES['document_file']['error'] !== UPLOAD_ERR_OK) {
            $alert_msg = 'تکایە پەڕگەیەک (PDF، Word، یان وێنە) هەڵبژێرە بۆ بارکردن.';
            $alert_type = 'danger';
        } elseif ($_FILES['document_file']['size'] > 25 * 1024 * 1024) {
            $alert_msg = 'قەبارەی فایلەکە لە 25MB زیاترە، تکایە فایلێکی بچووکتر هەڵبژێرە.';
            $alert_type = 'danger';
        } else {
            $orig_name = basename($_FILES['document_file']['name']);
            $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
            $allowed_exts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp'];

            if (!in_array($ext, $allowed_exts)) {
                $alert_msg = 'شێوازی فایلەکە گونجاو نییە. تەنها فایلی (PDF, DOC, DOCX, JPG, PNG, WEBP) قبوڵ دەکرێت.';
                $alert_type = 'danger';
            } else {
                $safe_filename = uniqid('guide_' . $type . '_', true) . '.' . $ext;
                $target_path = $upload_dir . $safe_filename;
                $file_size = (int)$_FILES['document_file']['size'];

                if (move_uploaded_file($_FILES['document_file']['tmp_name'], $target_path)) {
                    $stmt = $conn->prepare("INSERT INTO guidelines (type, ref_number, subject, file_name, file_path, file_type, file_size, issue_date, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                    $stmt->bind_param("ssssssissi", $type, $ref_number, $subject, $orig_name, $target_path, $ext, $file_size, $issue_date, $notes, $user_id);
                    if ($stmt->execute()) {
                        $stmt->close();
                        header("Location: " . ($type === 'ministry' ? 'ministry_guidelines.php' : 'institute_guidelines.php') . "?msg=created");
                        exit();
                    } else {
                        @unlink($target_path);
                        $alert_msg = 'هەڵەیەک لە پاشەکەوتکردنی داتاکان ڕوویدا: ' . $conn->error;
                        $alert_type = 'danger';
                        $stmt->close();
                    }
                } else {
                    $alert_msg = 'بارکردنی فایلەکە سەرکەوتوو نەبوو.';
                    $alert_type = 'danger';
                }
            }
        }
    }

    // 2. EDIT / UPDATE
    elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $ref_number = trim($_POST['ref_number'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $issue_date = !empty($_POST['issue_date']) ? $_POST['issue_date'] : date('Y-m-d');
        $notes = trim($_POST['notes'] ?? '');
        $type = in_array($_POST['type'] ?? '', ['ministry', 'institute']) ? $_POST['type'] : $page_type;

        if ($id <= 0 || empty($ref_number) || empty($subject)) {
            $alert_msg = 'تکایە زانیارییەکان بە دروستی پڕبکەرەوە.';
            $alert_type = 'danger';
        } else {
            // Check if new file uploaded
            if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
                if ($_FILES['document_file']['size'] > 25 * 1024 * 1024) {
                    $alert_msg = 'قەبارەی فایلەکە لە 25MB زیاترە.';
                    $alert_type = 'danger';
                } else {
                    $orig_name = basename($_FILES['document_file']['name']);
                    $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
                    $allowed_exts = ['pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp'];

                    if (!in_array($ext, $allowed_exts)) {
                        $alert_msg = 'شێوازی فایلەکە گونجاو نییە.';
                        $alert_type = 'danger';
                    } else {
                        // Remove old file
                        $stmt_old = $conn->prepare("SELECT file_path FROM guidelines WHERE id = ?");
                        $stmt_old->bind_param("i", $id);
                        $stmt_old->execute();
                        $stmt_old->bind_result($old_path);
                        if ($stmt_old->fetch()) {
                            if (!empty($old_path) && file_exists($old_path)) {
                                @unlink($old_path);
                            }
                        }
                        $stmt_old->close();

                        $safe_filename = uniqid('guide_' . $type . '_', true) . '.' . $ext;
                        $target_path = $upload_dir . $safe_filename;
                        $file_size = (int)$_FILES['document_file']['size'];

                        if (move_uploaded_file($_FILES['document_file']['tmp_name'], $target_path)) {
                            $stmt = $conn->prepare("UPDATE guidelines SET type = ?, ref_number = ?, subject = ?, file_name = ?, file_path = ?, file_type = ?, file_size = ?, issue_date = ?, notes = ? WHERE id = ?");
                            $stmt->bind_param("ssssssissi", $type, $ref_number, $subject, $orig_name, $target_path, $ext, $file_size, $issue_date, $notes, $id);
                            if ($stmt->execute()) {
                                $stmt->close();
                                header("Location: " . ($type === 'ministry' ? 'ministry_guidelines.php' : 'institute_guidelines.php') . "?msg=updated");
                                exit();
                            }
                            $stmt->close();
                        }
                    }
                }
            } else {
                // Update without changing file
                $stmt = $conn->prepare("UPDATE guidelines SET type = ?, ref_number = ?, subject = ?, issue_date = ?, notes = ? WHERE id = ?");
                $stmt->bind_param("sssssi", $type, $ref_number, $subject, $issue_date, $notes, $id);
                if ($stmt->execute()) {
                    $stmt->close();
                    header("Location: " . ($type === 'ministry' ? 'ministry_guidelines.php' : 'institute_guidelines.php') . "?msg=updated");
                    exit();
                }
                $stmt->close();
            }
        }
    }

    // 3. DELETE
    elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("SELECT file_path, type FROM guidelines WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->bind_result($fpath, $del_type);
            if ($stmt->fetch()) {
                if (!empty($fpath) && file_exists($fpath)) {
                    @unlink($fpath);
                }
            }
            $stmt->close();

            $stmt_del = $conn->prepare("DELETE FROM guidelines WHERE id = ?");
            $stmt_del->bind_param("i", $id);
            $stmt_del->execute();
            $stmt_del->close();

            header("Location: " . ($page_type === 'ministry' ? 'ministry_guidelines.php' : 'institute_guidelines.php') . "?msg=deleted");
            exit();
        }
    }
}

// Messages from redirection
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'created') {
        $alert_msg = 'ڕێنمایی نوێ بە سەرکەوتوویی زیادکرا.';
        $alert_type = 'success';
    } elseif ($_GET['msg'] === 'updated') {
        $alert_msg = 'زانیارییەکانی ڕێنماییەکە بە سەرکەوتوویی دەستکاری کران.';
        $alert_type = 'success';
    } elseif ($_GET['msg'] === 'deleted') {
        $alert_msg = 'ڕێنماییەکە بە سەرکەوتوویی سڕایەوە.';
        $alert_type = 'success';
    }
}

// ==========================================
// FETCH STATS & RECORDS
// ==========================================
$stat_total = 0;
$stat_pdf = 0;
$stat_word = 0;
$stat_img = 0;

$stat_stmt = $conn->prepare("SELECT file_type, COUNT(*) as cnt FROM guidelines WHERE type = ? GROUP BY file_type");
$stat_stmt->bind_param("s", $page_type);
$stat_stmt->execute();
$stat_res = $stat_stmt->get_result();
while ($s = $stat_res->fetch_assoc()) {
    $stat_total += (int)$s['cnt'];
    $ft = strtolower($s['file_type']);
    if ($ft === 'pdf') $stat_pdf += (int)$s['cnt'];
    elseif (in_array($ft, ['doc', 'docx'])) $stat_word += (int)$s['cnt'];
    elseif (in_array($ft, ['jpg', 'jpeg', 'png', 'webp'])) $stat_img += (int)$s['cnt'];
}
$stat_stmt->close();

// Fetch all guidelines of current type
$records = [];
$query = "SELECT g.*, u.username as uploader_name 
          FROM guidelines g 
          LEFT JOIN users u ON g.created_by = u.user_id 
          WHERE g.type = ? 
          ORDER BY g.issue_date DESC, g.id DESC";
$stmt = $conn->prepare($query);
$stmt->bind_param("s", $page_type);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $records[] = $row;
}
$stmt->close();

include 'header.php';
include 'navbar.php';
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

<style>
    :root {
        --font-kurdish: 'Vazirmatn', -apple-system, BlinkMacSystemFont, 'Segoe UI', Tahoma, sans-serif;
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
        --color-primary-600: #4f46e5;
        --color-primary-700: #4338ca;
        --color-teal-600: #0d9488;
        --color-teal-50: #f0fdfa;
        --radius-lg: 16px;
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
    }

    body {
        font-family: var(--font-kurdish);
        background-color: var(--color-slate-50);
        color: var(--color-slate-800);
        direction: rtl;
        text-align: right;
        line-height: 1.7;
    }

    .page-wrapper {
        max-width: 1400px;
        margin: 0 auto;
        padding: 32px 20px 64px;
    }

    /* Top Navigation Tabs between Ministry & Institute */
    .type-switcher {
        display: inline-flex;
        background: #fff;
        border: 1px solid var(--color-slate-200);
        border-radius: 14px;
        padding: 4px;
        margin-bottom: 24px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        gap: 4px;
    }
    .type-tab {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 20px;
        border-radius: 10px;
        font-size: 0.88rem;
        font-weight: 700;
        text-decoration: none;
        color: var(--color-slate-600);
        transition: all 0.15s ease;
    }
    .type-tab:hover {
        color: var(--color-slate-900);
        background: var(--color-slate-100);
        text-decoration: none;
    }
    .type-tab.active {
        background: var(--color-slate-900);
        color: #fff;
        box-shadow: 0 2px 4px rgba(15,23,42,0.15);
    }

    /* Header Banner */
    .header-banner {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        padding: 26px 30px;
        margin-bottom: 24px;
        box-shadow: var(--shadow-card);
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
    }
    .header-info {
        display: flex;
        align-items: center;
        gap: 18px;
    }
    .header-icon {
        width: 56px;
        height: 56px;
        border-radius: 16px;
        background: <?= $is_ministry ? 'linear-gradient(135deg, #10b981, #059669)' : 'linear-gradient(135deg, #f59e0b, #d97706)' ?>;
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        box-shadow: 0 8px 16px <?= $is_ministry ? 'rgba(16,185,129,0.25)' : 'rgba(245,158,11,0.25)' ?>;
        flex-shrink: 0;
    }
    .header-title h1 {
        font-size: 1.45rem;
        font-weight: 800;
        color: var(--color-slate-900);
        margin: 0 0 4px;
    }
    .header-title p {
        margin: 0;
        font-size: 0.88rem;
        color: var(--color-slate-500);
    }
    .header-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .btn-action-primary {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        background: var(--color-primary-600);
        color: #fff;
        padding: 10px 20px;
        border-radius: 12px;
        font-weight: 700;
        font-size: 0.88rem;
        border: none;
        cursor: pointer;
        transition: all 0.15s ease;
        box-shadow: 0 4px 12px rgba(79,70,229,0.25);
        text-decoration: none;
    }
    .btn-action-primary:hover {
        background: var(--color-primary-700);
        color: #fff;
        transform: translateY(-1px);
        text-decoration: none;
    }
    .btn-back {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 9px 18px;
        border-radius: 12px;
        font-size: 0.86rem;
        font-weight: 600;
        color: var(--color-slate-700);
        background: var(--color-slate-100);
        border: 1px solid var(--color-slate-300);
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .btn-back:hover {
        background: #fff;
        color: var(--color-primary-600);
        border-color: var(--color-primary-600);
        text-decoration: none;
    }

    /* Stats Grid */
    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
    }
    .stat-card {
        background: #fff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        padding: 18px 22px;
        box-shadow: var(--shadow-card);
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .stat-card-text span {
        display: block;
        font-size: 0.8rem;
        font-weight: 600;
        color: var(--color-slate-500);
        margin-bottom: 4px;
    }
    .stat-card-text strong {
        font-size: 1.45rem;
        font-weight: 800;
        color: var(--color-slate-900);
    }
    .stat-card-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.15rem;
    }
    .icon-bg-all { background: #eef2ff; color: var(--color-primary-600); }
    .icon-bg-pdf { background: #fee2e2; color: #dc2626; }
    .icon-bg-word { background: #e0f2fe; color: #0284c7; }
    .icon-bg-img { background: #f3e8ff; color: #9333ea; }

    /* Search & Filter Toolbar */
    .toolbar-box {
        background: #fff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        padding: 16px 20px;
        margin-bottom: 24px;
        box-shadow: var(--shadow-card);
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
    }
    .search-wrapper {
        position: relative;
        flex: 1;
        min-width: 260px;
    }
    .search-wrapper i {
        position: absolute;
        top: 50%;
        right: 14px;
        transform: translateY(-50%);
        color: var(--color-slate-400);
        font-size: 0.9rem;
    }
    .search-wrapper input {
        width: 100%;
        padding: 10px 40px 10px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: 10px;
        font-family: var(--font-kurdish);
        font-size: 0.88rem;
        background: var(--color-slate-50);
        color: var(--color-slate-800);
        transition: all 0.15s ease;
    }
    .search-wrapper input:focus {
        outline: none;
        border-color: var(--color-primary-600);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
    }
    .filter-select {
        padding: 10px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: 10px;
        font-family: var(--font-kurdish);
        font-size: 0.88rem;
        background: var(--color-slate-50);
        color: var(--color-slate-800);
        cursor: pointer;
    }
    .filter-select:focus {
        outline: none;
        border-color: var(--color-primary-600);
        background: #fff;
    }

    /* Table & Cards */
    .table-container {
        background: #fff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-card);
        overflow: hidden;
    }
    .guideline-table {
        width: 100%;
        border-collapse: collapse;
        text-align: right;
    }
    .guideline-table th {
        background: var(--color-slate-50);
        padding: 14px 18px;
        font-size: 0.82rem;
        font-weight: 700;
        color: var(--color-slate-600);
        border-bottom: 1px solid var(--color-slate-200);
        white-space: nowrap;
    }
    .guideline-table td {
        padding: 16px 18px;
        border-bottom: 1px solid var(--color-slate-100);
        font-size: 0.88rem;
        vertical-align: middle;
    }
    .guideline-table tr:last-child td {
        border-bottom: none;
    }
    .guideline-table tr:hover td {
        background: #fbfcfe;
    }

    .badge-ref {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: var(--color-slate-100);
        color: var(--color-slate-800);
        border: 1px solid var(--color-slate-300);
        border-radius: 8px;
        padding: 4px 10px;
        font-weight: 700;
        font-size: 0.82rem;
        letter-spacing: 0.3px;
    }
    .subject-title {
        font-weight: 700;
        color: var(--color-slate-900);
        margin-bottom: 2px;
        line-height: 1.5;
    }
    .subject-notes {
        font-size: 0.78rem;
        color: var(--color-slate-500);
        margin: 0;
        line-height: 1.4;
    }

    .file-badge {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 6px 12px;
        border-radius: 10px;
        background: var(--color-slate-50);
        border: 1px solid var(--color-slate-200);
        text-decoration: none;
        color: var(--color-slate-700);
        font-weight: 600;
        font-size: 0.8rem;
        transition: all 0.15s ease;
    }
    .file-badge:hover {
        background: #fff;
        border-color: var(--color-primary-600);
        color: var(--color-primary-600);
        text-decoration: none;
        box-shadow: 0 2px 6px rgba(0,0,0,0.06);
    }
    .file-badge i { font-size: 1rem; }
    .file-badge.ext-pdf i { color: #dc2626; }
    .file-badge.ext-doc i, .file-badge.ext-docx i { color: #0284c7; }
    .file-badge.ext-img i { color: #9333ea; }

    .action-btn {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        border: 1px solid var(--color-slate-200);
        background: #fff;
        color: var(--color-slate-600);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.85rem;
        cursor: pointer;
        transition: all 0.15s ease;
        text-decoration: none;
    }
    .action-btn:hover {
        background: var(--color-slate-900);
        color: #fff;
        border-color: var(--color-slate-900);
        text-decoration: none;
    }
    .action-btn.btn-edit:hover {
        background: var(--color-primary-600);
        border-color: var(--color-primary-600);
        color: #fff;
    }
    .action-btn.btn-del:hover {
        background: #dc2626;
        border-color: #dc2626;
        color: #fff;
    }

    .empty-state {
        text-align: center;
        padding: 56px 20px;
        color: var(--color-slate-400);
    }
    .empty-state i {
        font-size: 3rem;
        margin-bottom: 14px;
        color: var(--color-slate-300);
    }
    .empty-state p {
        font-size: 0.95rem;
        margin: 0;
    }

    /* Modal Styles */
    .modal-overlay {
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.65);
        backdrop-filter: blur(4px);
        display: none;
        align-items: center;
        justify-content: center;
        z-index: 9999;
        padding: 20px;
    }
    .modal-overlay.active {
        display: flex;
    }
    .modal-box {
        background: #fff;
        border-radius: 20px;
        max-width: 600px;
        width: 100%;
        max-height: 90vh;
        overflow-y: auto;
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);
        animation: modalFadeIn 0.18s ease-out;
    }
    @keyframes modalFadeIn {
        from { opacity: 0; transform: scale(0.96); }
        to { opacity: 1; transform: scale(1); }
    }
    .modal-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 20px 24px;
        border-bottom: 1px solid var(--color-slate-100);
    }
    .modal-head h3 {
        font-size: 1.15rem;
        font-weight: 800;
        color: var(--color-slate-900);
        margin: 0;
    }
    .modal-close {
        width: 32px;
        height: 32px;
        border-radius: 8px;
        border: none;
        background: var(--color-slate-100);
        color: var(--color-slate-500);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: all 0.15s ease;
    }
    .modal-close:hover {
        background: var(--color-slate-200);
        color: var(--color-slate-800);
    }
    .modal-body {
        padding: 24px;
    }
    .form-group {
        margin-bottom: 18px;
    }
    .form-group label {
        display: block;
        font-size: 0.84rem;
        font-weight: 700;
        color: var(--color-slate-700);
        margin-bottom: 6px;
    }
    .form-group input,
    .form-group textarea,
    .form-group select {
        width: 100%;
        padding: 11px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: 12px;
        font-size: 0.9rem;
        font-family: var(--font-kurdish);
        background: var(--color-slate-50);
        color: var(--color-slate-900);
        transition: all 0.15s ease;
    }
    .form-group input:focus,
    .form-group textarea:focus,
    .form-group select:focus {
        outline: none;
        border-color: var(--color-primary-600);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
    }

    .dropzone-box {
        position: relative;
        border: 2px dashed var(--color-slate-300);
        border-radius: 14px;
        padding: 20px;
        text-align: center;
        background: var(--color-slate-50);
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .dropzone-box:hover {
        border-color: var(--color-primary-600);
        background: #eef2ff;
    }
    .dropzone-box input[type="file"] {
        position: absolute;
        inset: 0;
        opacity: 0;
        width: 100%;
        height: 100%;
        cursor: pointer;
    }
    .dropzone-icon {
        font-size: 2rem;
        color: var(--color-primary-600);
        margin-bottom: 6px;
    }
    .dropzone-title {
        font-size: 0.88rem;
        font-weight: 700;
        color: var(--color-slate-800);
        display: block;
    }
    .dropzone-hint {
        font-size: 0.74rem;
        color: var(--color-slate-500);
        display: block;
        margin-top: 4px;
    }
    .selected-filename {
        display: none;
        margin-top: 8px;
        font-size: 0.82rem;
        font-weight: 700;
        color: #16a34a;
        word-break: break-all;
    }

    .modal-footer {
        padding: 16px 24px;
        border-top: 1px solid var(--color-slate-100);
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }
    .btn-cancel {
        padding: 10px 18px;
        border-radius: 12px;
        border: 1px solid var(--color-slate-300);
        background: #fff;
        color: var(--color-slate-700);
        font-weight: 600;
        font-size: 0.86rem;
        cursor: pointer;
    }
    .btn-submit {
        padding: 10px 22px;
        border-radius: 12px;
        border: none;
        background: var(--color-primary-600);
        color: #fff;
        font-weight: 700;
        font-size: 0.86rem;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .btn-submit:hover {
        background: var(--color-primary-700);
    }

    .alert {
        padding: 12px 18px;
        border-radius: 12px;
        font-size: 0.88rem;
        font-weight: 600;
        margin-bottom: 20px;
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .alert-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
    .alert-danger { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }

    /* Preview Modal for PDF/Image */
    .preview-modal-box {
        max-width: 900px;
        height: 85vh;
        display: flex;
        flex-direction: column;
    }
    .preview-body {
        flex: 1;
        overflow: hidden;
        padding: 0;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #0f172a;
    }
    .preview-frame {
        width: 100%;
        height: 100%;
        border: none;
    }
    .preview-img {
        max-width: 100%;
        max-height: 100%;
        object-fit: contain;
    }
</style>

<div class="page-wrapper">
    <!-- Top Type Switcher -->
    <div class="type-switcher">
        <a href="ministry_guidelines.php" class="type-tab <?= $is_ministry ? 'active' : '' ?>">
            <i class="fas fa-landmark"></i>
            <span>ڕێنماییەکانی وەزارەت</span>
        </a>
        <a href="institute_guidelines.php" class="type-tab <?= !$is_ministry ? 'active' : '' ?>">
            <i class="fas fa-university"></i>
            <span>ڕێنماییەکانی پەیمانگە</span>
        </a>
    </div>

    <!-- Alert Message -->
    <?php if (!empty($alert_msg)): ?>
        <div class="alert alert-<?= $alert_type ?>">
            <i class="fas <?= $alert_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?>"></i>
            <span><?= htmlspecialchars($alert_msg) ?></span>
        </div>
    <?php endif; ?>

    <!-- Header Banner -->
    <div class="header-banner">
        <div class="header-info">
            <div class="header-icon">
                <i class="fas <?= $type_icon ?>"></i>
            </div>
            <div class="header-title">
                <h1><?= $page_title ?></h1>
                <p><?= $page_subtitle ?></p>
            </div>
        </div>
        <div class="header-actions">
            <?php if ($can_manage): ?>
                <button type="button" class="btn-action-primary" onclick="openCreateModal()">
                    <i class="fas fa-plus-circle"></i>
                    <span>زیادکردنی نووسراو / ڕێنمایی</span>
                </button>
            <?php else: ?>
                <span style="display: inline-flex; align-items: center; gap: 8px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 8px 16px; border-radius: 12px; font-weight: 700; font-size: 0.82rem;">
                    <i class="fas fa-eye"></i>
                    <span>تەنها دەسەڵاتی بینین <?= $is_dean ? '(ڕاگری پەیمانگە)' : '' ?></span>
                </span>
            <?php endif; ?>
            <a href="administration.php" class="btn-back">
                <i class="fas fa-arrow-right"></i>
                <span>گەڕانەوە بۆ بەڕێوەبردن</span>
            </a>
        </div>
    </div>

    <!-- Stats Grid -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-card-text">
                <span>سەرجەم نووسراوەکان</span>
                <strong><?= $stat_total ?></strong>
            </div>
            <div class="stat-card-icon icon-bg-all">
                <i class="fas fa-folder-open"></i>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-text">
                <span>فایلی PDF</span>
                <strong><?= $stat_pdf ?></strong>
            </div>
            <div class="stat-card-icon icon-bg-pdf">
                <i class="fas fa-file-pdf"></i>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-text">
                <span>فایلی Word</span>
                <strong><?= $stat_word ?></strong>
            </div>
            <div class="stat-card-icon icon-bg-word">
                <i class="fas fa-file-word"></i>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-card-text">
                <span>فایلی وێنە</span>
                <strong><?= $stat_img ?></strong>
            </div>
            <div class="stat-card-icon icon-bg-img">
                <i class="fas fa-file-image"></i>
            </div>
        </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="toolbar-box">
        <div class="search-wrapper">
            <i class="fas fa-search"></i>
            <input type="text" id="guidelineSearch" placeholder="گەڕان بەپێی ژمارەی نووسراو یان بابەت..." onkeyup="filterGuidelines()">
        </div>
        <div>
            <select id="typeFilter" class="filter-select" onchange="filterGuidelines()">
                <option value="all">هەموو جۆرەکانی فایل</option>
                <option value="pdf">تەنها فایلی PDF</option>
                <option value="word">تەنها فایلی Word</option>
                <option value="image">تەنها وێنەکان</option>
            </select>
        </div>
    </div>

    <!-- Table of Guidelines -->
    <div class="table-container">
        <?php if (empty($records)): ?>
            <div class="empty-state">
                <i class="fas fa-folder-open"></i>
                <p>هیچ ڕێنمایی یان نووسراوێک تۆمار نەکراوە تا ئێستا.</p>
            </div>
        <?php else: ?>
            <table class="guideline-table" id="guidelineTable">
                <thead>
                    <tr>
                        <th style="width: 60px;">#</th>
                        <th style="width: 150px;">ژمارەی نووسراو</th>
                        <th>بابەت و کورتە</th>
                        <th style="width: 130px;">بەرواری دەرچوون</th>
                        <th style="width: 160px;">پەڕگەی هاوپێچ</th>
                        <th style="width: 130px;">تۆمارکار</th>
                        <th style="width: 120px; text-align: center;">کردارەکان</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $counter = 1;
                    foreach ($records as $r): 
                        $ext = strtolower($r['file_type'] ?? '');
                        $icon = 'fa-file';
                        $class_ext = 'ext-other';
                        $is_previewable = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp']);
                        if ($ext === 'pdf') {
                            $icon = 'fa-file-pdf';
                            $class_ext = 'ext-pdf';
                        } elseif (in_array($ext, ['doc', 'docx'])) {
                            $icon = 'fa-file-word';
                            $class_ext = 'ext-doc';
                        } elseif (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                            $icon = 'fa-file-image';
                            $class_ext = 'ext-img';
                        }
                    ?>
                        <tr class="guideline-row" 
                            data-ref="<?= strtolower(htmlspecialchars($r['ref_number'])) ?>" 
                            data-subject="<?= strtolower(htmlspecialchars($r['subject'])) ?>"
                            data-ext="<?= $ext ?>">
                            <td style="color: var(--color-slate-400); font-weight: 700;"><?= $counter++ ?></td>
                            <td>
                                <span class="badge-ref">
                                    <i class="fas fa-hashtag" style="font-size: 0.72rem; color: var(--color-slate-400);"></i>
                                    <?= htmlspecialchars($r['ref_number']) ?>
                                </span>
                            </td>
                            <td>
                                <div class="subject-title"><?= htmlspecialchars($r['subject']) ?></div>
                                <?php if (!empty($r['notes'])): ?>
                                    <p class="subject-notes"><?= htmlspecialchars($r['notes']) ?></p>
                                <?php endif; ?>
                            </td>
                            <td style="color: var(--color-slate-600); font-size: 0.82rem; font-weight: 600;">
                                <i class="far fa-calendar-alt" style="margin-left: 4px; color: var(--color-slate-400);"></i>
                                <?= !empty($r['issue_date']) ? htmlspecialchars($r['issue_date']) : date('Y-m-d', strtotime($r['created_at'])) ?>
                            </td>
                            <td>
                                <a href="<?= htmlspecialchars($r['file_path']) ?>" 
                                   class="file-badge <?= $class_ext ?>" 
                                   target="_blank" 
                                   title="<?= htmlspecialchars($r['file_name']) ?>">
                                    <i class="fas <?= $icon ?>"></i>
                                    <span><?= strtoupper($ext) ?></span>
                                    <span style="font-size: 0.7rem; color: var(--color-slate-400);">(<?= format_bytes($r['file_size']) ?>)</span>
                                </a>
                            </td>
                            <td style="color: var(--color-slate-500); font-size: 0.8rem;">
                                <i class="far fa-user" style="margin-left: 4px;"></i>
                                <?= htmlspecialchars($r['uploader_name'] ?? 'سیستەم') ?>
                            </td>
                            <td>
                                <div style="display: flex; align-items: center; justify-content: center; gap: 6px;">
                                    <?php if ($is_previewable): ?>
                                        <button type="button" 
                                                class="action-btn" 
                                                title="پێشبینین" 
                                                onclick="previewDoc('<?= htmlspecialchars($r['file_path']) ?>', '<?= $ext ?>', '<?= htmlspecialchars(addslashes($r['subject'])) ?>')">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    <?php endif; ?>
                                    <a href="<?= htmlspecialchars($r['file_path']) ?>" download class="action-btn" title="داگرتنی پەڕگە">
                                        <i class="fas fa-download"></i>
                                    </a>
                                    <?php if ($can_manage): ?>
                                        <button type="button" 
                                                class="action-btn btn-edit" 
                                                title="دەستکاری" 
                                                onclick="openEditModal(<?= htmlspecialchars(json_encode($r)) ?>)">
                                            <i class="fas fa-edit"></i>
                                        </button>
                                        <button type="button" 
                                                class="action-btn btn-del" 
                                                title="سڕینەوە" 
                                                onclick="openDeleteModal(<?= (int)$r['id'] ?>, '<?= htmlspecialchars(addslashes($r['ref_number'])) ?>', '<?= htmlspecialchars(addslashes($r['subject'])) ?>')">
                                            <i class="fas fa-trash-alt"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

<?php if ($can_manage): ?>
<!-- ==========================================
     CREATE MODAL
=========================================== -->
<div class="modal-overlay" id="createModal">
    <div class="modal-box">
        <div class="modal-head">
            <h3><i class="fas fa-plus-circle" style="color: var(--color-primary-600); margin-left: 8px;"></i>زیادکردنی نووسراو / ڕێنمایی</h3>
            <button type="button" class="modal-close" onclick="closeModal('createModal')">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form action="" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="type" value="<?= $page_type ?>">
            <div class="modal-body">
                <div class="form-group">
                    <label>جۆری ڕێنمایی</label>
                    <select name="type">
                        <option value="ministry" <?= $is_ministry ? 'selected' : '' ?>>ڕێنماییەکانی وەزارەت</option>
                        <option value="institute" <?= !$is_ministry ? 'selected' : '' ?>>ڕێنماییەکانی پەیمانگە</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>ژمارەی نووسراو <span style="color: #dc2626;">*</span></label>
                    <input type="text" name="ref_number" placeholder="نموونە: 1245/د یان 2026/89" required>
                </div>
                <div class="form-group">
                    <label>بابەت / ناونیشان <span style="color: #dc2626;">*</span></label>
                    <input type="text" name="subject" placeholder="بابەتی نووسراوەکە یان ناونیشانی ڕێنماییەکە بنووسە..." required>
                </div>
                <div class="form-group">
                    <label>بەرواری دەرچوون</label>
                    <input type="date" name="issue_date" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="form-group">
                    <label>تێبینی / کورتە (ئارەزوومەندانە)</label>
                    <textarea name="notes" rows="2" placeholder="تێبینی دەربارەی نووسراوەکە..."></textarea>
                </div>
                <div class="form-group">
                    <label>پەڕگەی نووسراو (PDF، Word، یان وێنە) <span style="color: #dc2626;">*</span></label>
                    <div class="dropzone-box" onclick="document.getElementById('createFileInput').click()">
                        <input type="file" id="createFileInput" name="document_file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp" required onchange="handleFileSelect(this, 'createFileName')">
                        <div class="dropzone-icon"><i class="fas fa-cloud-upload-alt"></i></div>
                        <span class="dropzone-title">کلیک بکە بۆ دیاریکردنی پەڕگە یان ڕایبکێشە ئێرە</span>
                        <span class="dropzone-hint">فۆرماتە ڕێگەپێدراوەکان: PDF, DOC, DOCX, JPG, PNG, WEBP (تا 25MB)</span>
                        <span id="createFileName" class="selected-filename"></span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeModal('createModal')">پاشگەزبوونەوە</button>
                <button type="submit" class="btn-submit">پاشەکەوتکردن</button>
            </div>
        </form>
    </div>
</div>

<!-- ==========================================
     EDIT MODAL
=========================================== -->
<div class="modal-overlay" id="editModal">
    <div class="modal-box">
        <div class="modal-head">
            <h3><i class="fas fa-edit" style="color: var(--color-primary-600); margin-left: 8px;"></i>دەستکاریکردنی نووسراو / ڕێنمایی</h3>
            <button type="button" class="modal-close" onclick="closeModal('editModal')">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form action="" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" id="editId">
            <div class="modal-body">
                <div class="form-group">
                    <label>جۆری ڕێنمایی</label>
                    <select name="type" id="editType">
                        <option value="ministry">ڕێنماییەکانی وەزارەت</option>
                        <option value="institute">ڕێنماییەکانی پەیمانگە</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>ژمارەی نووسراو <span style="color: #dc2626;">*</span></label>
                    <input type="text" name="ref_number" id="editRefNumber" required>
                </div>
                <div class="form-group">
                    <label>بابەت / ناونیشان <span style="color: #dc2626;">*</span></label>
                    <input type="text" name="subject" id="editSubject" required>
                </div>
                <div class="form-group">
                    <label>بەرواری دەرچوون</label>
                    <input type="date" name="issue_date" id="editIssueDate">
                </div>
                <div class="form-group">
                    <label>تێبینی / کورتە</label>
                    <textarea name="notes" id="editNotes" rows="2"></textarea>
                </div>
                <div class="form-group">
                    <label>گۆڕینی پەڕگە (ئەگەر ناتەوێت بگۆڕدرێت بە بەتاڵی جێیبهێڵە)</label>
                    <div class="dropzone-box" onclick="document.getElementById('editFileInput').click()">
                        <input type="file" id="editFileInput" name="document_file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.webp" onchange="handleFileSelect(this, 'editFileName')">
                        <div class="dropzone-icon"><i class="fas fa-sync-alt"></i></div>
                        <span class="dropzone-title">کلیک بکە بۆ دیاریکردنی پەڕگەی نوێ</span>
                        <span class="dropzone-hint" id="editCurrentFileHint">پەڕگەی ئێستا پارێزراوە</span>
                        <span id="editFileName" class="selected-filename"></span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeModal('editModal')">پاشگەزبوونەوە</button>
                <button type="submit" class="btn-submit">نوێکردنەوە</button>
            </div>
        </form>
    </div>
</div>

<!-- ==========================================
     DELETE CONFIRM MODAL
=========================================== -->
<div class="modal-overlay" id="deleteModal">
    <div class="modal-box" style="max-width: 440px;">
        <div class="modal-head">
            <h3 style="color: #dc2626;"><i class="fas fa-trash-alt" style="margin-left: 8px;"></i>دڵنیابوونەوە لە سڕینەوە</h3>
            <button type="button" class="modal-close" onclick="closeModal('deleteModal')">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <form action="" method="POST">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteId">
            <div class="modal-body" style="padding: 20px 24px;">
                <p style="margin: 0 0 10px; font-size: 0.92rem; color: var(--color-slate-800);">
                    ئایا دڵنیایت لە سڕینەوەی ئەم نووسراوە؟
                </p>
                <div style="background: var(--color-slate-50); border: 1px solid var(--color-slate-200); border-radius: 12px; padding: 12px 14px;">
                    <div style="font-weight: 700; color: var(--color-slate-900); font-size: 0.88rem;" id="deleteRefText"></div>
                    <div style="font-size: 0.82rem; color: var(--color-slate-600); margin-top: 2px;" id="deleteSubjectText"></div>
                </div>
                <p style="margin: 12px 0 0; font-size: 0.78rem; color: #dc2626;">
                    * ئاگاداربە، پەڕگەکە بە یەکجاری لە سێرڤەر دەسڕدرێتەوە.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="closeModal('deleteModal')">پاشگەزبوونەوە</button>
                <button type="submit" class="btn-submit" style="background: #dc2626;">بەڵێ، بسڕەوە</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ==========================================
     PREVIEW MODAL (PDF / IMAGE)
=========================================== -->
<div class="modal-overlay" id="previewModal">
    <div class="modal-box preview-modal-box">
        <div class="modal-head">
            <h3 id="previewTitle"><i class="fas fa-eye" style="margin-left: 8px;"></i>پێشبینینی پەڕگە</h3>
            <button type="button" class="modal-close" onclick="closeModal('previewModal')">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="preview-body" id="previewContainer"></div>
    </div>
</div>

<script>
    function closeModal(modalId) {
        document.getElementById(modalId).classList.remove('active');
    }

    function openCreateModal() {
        document.getElementById('createModal').classList.add('active');
    }

    function openEditModal(data) {
        document.getElementById('editId').value = data.id;
        document.getElementById('editType').value = data.type;
        document.getElementById('editRefNumber').value = data.ref_number;
        document.getElementById('editSubject').value = data.subject;
        document.getElementById('editIssueDate').value = data.issue_date || '';
        document.getElementById('editNotes').value = data.notes || '';
        document.getElementById('editCurrentFileHint').innerText = 'پەڕگەی ئێستا: ' + data.file_name;
        document.getElementById('editFileName').style.display = 'none';
        document.getElementById('editModal').classList.add('active');
    }

    function openDeleteModal(id, ref, subject) {
        document.getElementById('deleteId').value = id;
        document.getElementById('deleteRefText').innerText = 'ژمارەی نووسراو: ' + ref;
        document.getElementById('deleteSubjectText').innerText = subject;
        document.getElementById('deleteModal').classList.add('active');
    }

    function previewDoc(url, ext, title) {
        const container = document.getElementById('previewContainer');
        document.getElementById('previewTitle').innerText = title || 'پێشبینینی پەڕگە';
        container.innerHTML = '';

        if (ext === 'pdf') {
            const iframe = document.createElement('iframe');
            iframe.src = url;
            iframe.className = 'preview-frame';
            container.appendChild(iframe);
        } else if (['jpg', 'jpeg', 'png', 'webp'].includes(ext)) {
            const img = document.createElement('img');
            img.src = url;
            img.className = 'preview-img';
            container.appendChild(img);
        }
        document.getElementById('previewModal').classList.add('active');
    }

    function handleFileSelect(input, displayId) {
        const label = document.getElementById(displayId);
        if (input.files && input.files[0]) {
            label.innerText = 'هەڵبژێردرا: ' + input.files[0].name;
            label.style.display = 'block';
        } else {
            label.style.display = 'none';
        }
    }

    function filterGuidelines() {
        const query = document.getElementById('guidelineSearch').value.toLowerCase().trim();
        const typeFilter = document.getElementById('typeFilter').value;
        const rows = document.querySelectorAll('.guideline-row');

        rows.forEach(row => {
            const ref = row.getAttribute('data-ref') || '';
            const subject = row.getAttribute('data-subject') || '';
            const ext = row.getAttribute('data-ext') || '';

            const matchQuery = !query || ref.includes(query) || subject.includes(query);
            
            let matchType = true;
            if (typeFilter === 'pdf') {
                matchType = (ext === 'pdf');
            } else if (typeFilter === 'word') {
                matchType = ['doc', 'docx'].includes(ext);
            } else if (typeFilter === 'image') {
                matchType = ['jpg', 'jpeg', 'png', 'webp'].includes(ext);
            }

            if (matchQuery && matchType) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    // Close modal on Escape
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay.active').forEach(m => m.classList.remove('active'));
        }
    });

    // Close modal when clicking outside
    document.querySelectorAll('.modal-overlay').forEach(modal => {
        modal.addEventListener('click', function(e) {
            if (e.target === this) {
                this.classList.remove('active');
            }
        });
    });
</script>

<?php include 'footer.php'; ?>
