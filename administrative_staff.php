<?php
session_start();

if (!isset($_SESSION['user_id']) || !in_array((int)$_SESSION['role_id'], [8, 10])) {
    header("Location: administration.php");
    exit();
}

$user_role = (int)$_SESSION['role_id'];
$is_dean = ($user_role === 10);
$can_manage = ($user_role === 8);

include 'db_connection.php';

// Auto-create staff_documents table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `staff_documents` (
  `document_id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `document_name` varchar(200) NOT NULL,
  `document_path` varchar(255) NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`document_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

// Ensure display_priority column exists in users table
$col_check = $conn->query("SHOW COLUMNS FROM `users` LIKE 'display_priority'");
if ($col_check && $col_check->num_rows === 0) {
    $conn->query("ALTER TABLE `users` ADD COLUMN `display_priority` int(11) NOT NULL DEFAULT 0 AFTER `created_at`");
}

// Administrative staff = every role except Teacher (3) and Student (2)
const STAFF_WHERE = "u.role_id NOT IN (2,3)";

// Helper: ensure every staff member has a unique sequential priority
function normalize_priorities($conn) {
    $res = $conn->query("SELECT u.user_id FROM users u WHERE " . STAFF_WHERE . " ORDER BY u.display_priority ASC, u.username ASC");
    $i = 1;
    if ($res) {
        $stmt = $conn->prepare("UPDATE users SET display_priority = ? WHERE user_id = ?");
        while ($row = $res->fetch_assoc()) {
            $stmt->bind_param("ii", $i, $row['user_id']);
            $stmt->execute();
            $i++;
        }
        $stmt->close();
    }
}

// Helper: ordered list of displayed staff members, priority first
function visible_staff_ids($conn) {
    $ids = [];
    $res = $conn->query("SELECT u.user_id FROM users u WHERE " . STAFF_WHERE . " ORDER BY u.display_priority ASC, u.username ASC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $ids[] = intval($row['user_id']);
        }
    }
    return $ids;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!$can_manage) {
        $is_ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest' || isset($_GET['ajax']);
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'تەنها دەسەڵاتی بینین هەیە.']);
            exit();
        }
        header("Location: administrative_staff.php");
        exit();
    }
    $action = $_POST['action'];

    if ($action === 'move' && isset($_POST['user_id'], $_POST['direction'])) {
        normalize_priorities($conn);
        $user_id = intval($_POST['user_id']);
        $direction = $_POST['direction'] === 'up' ? 'up' : 'down';

        $current = null;
        $stmt = $conn->prepare("SELECT display_priority FROM users u WHERE u.user_id = ? AND " . STAFF_WHERE);
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->bind_result($current);
        $stmt->fetch();
        $stmt->close();

        $is_ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || isset($_GET['ajax']);

        if ($current !== null) {
            $swap_id = null;
            if ($direction === 'up') {
                $stmt = $conn->prepare("SELECT u.user_id FROM users u WHERE " . STAFF_WHERE . " AND u.display_priority < ? ORDER BY u.display_priority DESC LIMIT 1");
            } else {
                $stmt = $conn->prepare("SELECT u.user_id FROM users u WHERE " . STAFF_WHERE . " AND u.display_priority > ? ORDER BY u.display_priority ASC LIMIT 1");
            }
            $stmt->bind_param("i", $current);
            $stmt->execute();
            $stmt->bind_result($swap_id);
            $stmt->fetch();
            $stmt->close();

            if ($swap_id) {
                $conn->begin_transaction();
                $u1 = $conn->prepare("UPDATE users SET display_priority = ? WHERE user_id = ?");
                $new_pri = ($direction === 'up') ? $current - 1 : $current + 1;
                $u1->bind_param("ii", $new_pri, $user_id);
                $u1->execute();
                $u1->close();
                $u2 = $conn->prepare("UPDATE users SET display_priority = ? WHERE user_id = ?");
                $u2->bind_param("ii", $current, $swap_id);
                $u2->execute();
                $u2->close();
                $conn->commit();

                if ($is_ajax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => true, 'swap_id' => (int)$swap_id]);
                    exit();
                }
            } elseif ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'swap_id' => null]);
                exit();
            }
        } elseif ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'swap_id' => null]);
            exit();
        }
        header("Location: administrative_staff.php");
        exit();

    } elseif ($action === 'reorder' && isset($_POST['order'])) {
        header('Content-Type: application/json');

        // Only staff ids are accepted; anything else is dropped, and staff
        // members missing from the payload keep their current relative order.
        $current_order = visible_staff_ids($conn);
        $posted = array_values(array_unique(array_filter(array_map('intval', explode(',', $_POST['order'])))));
        $posted = array_values(array_filter($posted, function ($id) use ($current_order) {
            return in_array($id, $current_order, true);
        }));
        $final_order = array_merge($posted, array_values(array_diff($current_order, $posted)));

        $i = 1;
        $ok = $final_order ? true : false;
        if ($ok) {
            $stmt = $conn->prepare("UPDATE users u SET u.display_priority = ? WHERE u.user_id = ? AND u.role_id NOT IN (2,3)");
            foreach ($final_order as $id) {
                $stmt->bind_param("ii", $i, $id);
                if (!$stmt->execute()) {
                    $ok = false;
                }
                $i++;
            }
            $stmt->close();
        }
        echo json_encode(['success' => $ok]);
        exit();

    } elseif ($action === 'set_priority' && isset($_POST['user_id'], $_POST['priority'])) {
        header('Content-Type: application/json');

        $user_id = intval($_POST['user_id']);
        $priority = intval($_POST['priority']);

        normalize_priorities($conn);
        $ids = visible_staff_ids($conn);
        $count = count($ids);

        $fail = function ($msg) use ($ids) {
            echo json_encode(['success' => false, 'message' => $msg, 'order' => $ids]);
            exit();
        };

        if ($count === 0) {
            $fail('هیچ ستافێک نەدۆزرایەوە.');
        }
        if (!in_array($user_id, $ids, true)) {
            $fail('ستافەکە نەدۆزرایەوە.');
        }
        if ($priority < 1 || $priority > $count) {
            $fail('ژمارەی ڕیزبەندی دەبێت لە نێوان 1 و ' . $count . ' بێت.');
        }

        $target_id = $ids[$priority - 1];
        $changed = ($target_id !== $user_id);

        if ($changed) {
            $stmt = $conn->prepare("SELECT display_priority FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->bind_result($my_pri);
            $stmt->fetch();
            $stmt->close();

            $stmt = $conn->prepare("SELECT display_priority FROM users WHERE user_id = ?");
            $stmt->bind_param("i", $target_id);
            $stmt->execute();
            $stmt->bind_result($target_pri);
            $stmt->fetch();
            $stmt->close();

            if ($my_pri === null || $target_pri === null) {
                $fail('ڕیزبەندی ستافەکە نەدۆزرایەوە.');
            }

            $conn->begin_transaction();
            $u1 = $conn->prepare("UPDATE users SET display_priority = ? WHERE user_id = ?");
            $u1->bind_param("ii", $target_pri, $user_id);
            $ok1 = $u1->execute();
            $u1->close();
            $u2 = $conn->prepare("UPDATE users SET display_priority = ? WHERE user_id = ?");
            $u2->bind_param("ii", $my_pri, $target_id);
            $ok2 = $u2->execute();
            $u2->close();

            if ($ok1 && $ok2) {
                $conn->commit();
                normalize_priorities($conn);
                $ids = visible_staff_ids($conn);
            } else {
                $conn->rollback();
                $ids = visible_staff_ids($conn);
                $fail('گۆڕینی ڕیزبەندی سەرکەوتوو نەبوو.');
            }
        }

        echo json_encode([
            'success' => true,
            'changed' => $changed,
            'order' => $ids,
            'message' => $changed
                ? 'ڕیزبەندی بە سەرکەوتوویی نوێکرایەوە.'
                : 'ئەم ستافە پێشتر ڕیزەدایە؛ هیچ گۆڕانکاریەک ڕووی نەدا.'
        ]);
        exit();

    } elseif ($action === 'upload' && isset($_POST['user_id'])) {
        header('Content-Type: application/json');
        $user_id = intval($_POST['user_id']);
        $out = ['success' => false, 'message' => ''];

        $exists = false;
        $stmt = $conn->prepare("SELECT u.user_id FROM users u WHERE u.user_id = ? AND " . STAFF_WHERE);
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->store_result();
        $exists = $stmt->num_rows > 0;
        $stmt->close();

        if (!$exists) {
            $out['message'] = "ئەم ستافە نەدۆزرایەوە.";
        } elseif (!isset($_FILES['document']) || $_FILES['document']['error'] !== UPLOAD_ERR_OK) {
            $out['message'] = "هیچ فایلێک هەڵنەبژێردرا یان هەڵەیەک ڕوویدا.";
        } elseif ($_FILES['document']['size'] > 10 * 1024 * 1024) {
            $out['message'] = "قەبارەی فایلەکە لە 10MB زیاترە.";
        } else {
            $ext = strtolower(pathinfo($_FILES['document']['name'], PATHINFO_EXTENSION));
            $allowed = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'png', 'jpg', 'jpeg', 'webp', 'zip'];
            if (!in_array($ext, $allowed)) {
                $out['message'] = "شێوازی فایلەکە گونجاو نییە. تێدەپەڕێندرێت: " . implode(', ', $allowed);
            } else {
                $document_name = basename($_FILES['document']['name']);
                $upload_dir = 'uploads/administrative_staff/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }
                $file_path = $upload_dir . uniqid('doc_', true) . '.' . $ext;
                if (move_uploaded_file($_FILES['document']['tmp_name'], $file_path)) {
                    $stmt = $conn->prepare("INSERT INTO staff_documents (user_id, document_name, document_path, uploaded_at) VALUES (?, ?, ?, NOW())");
                    $stmt->bind_param("iss", $user_id, $document_name, $file_path);
                    if ($stmt->execute()) {
                        $doc_id = $stmt->insert_id;
                        $stmt->close();
                        $out['success'] = true;
                        $out['message'] = "نووسراوەکە بە سەرکەوتوویی ئەپلۆدکرا.";
                        $out['doc'] = [
                            'id' => (int)$doc_id,
                            'user_id' => $user_id,
                            'name' => $document_name,
                            'path' => $file_path,
                            'date' => date('Y-m-d · H:i'),
                        ];
                    } else {
                        $stmt->close();
                        @unlink($file_path);
                        $out['message'] = "ئەپلۆدکردنی فایلەکە سەرکەوتوو نەبوو.";
                    }
                } else {
                    $out['message'] = "بارکردنی فایلەکە سەرکەوتوو نەبوو.";
                }
            }
        }

        echo json_encode($out);
        exit();

    } elseif ($action === 'delete' && isset($_POST['document_id'])) {
        header('Content-Type: application/json');
        $document_id = intval($_POST['document_id']);

        $doc_path = null;
        $stmt = $conn->prepare("SELECT document_path FROM staff_documents WHERE document_id = ? AND document_path LIKE 'uploads/administrative\\_staff/%'");
        $stmt->bind_param("i", $document_id);
        $stmt->execute();
        $stmt->bind_result($doc_path);
        $stmt->fetch();
        $stmt->close();

        if ($doc_path === null) {
            echo json_encode(['success' => false]);
            exit();
        }

        if (file_exists($doc_path)) {
            @unlink($doc_path);
        }

        $stmt = $conn->prepare("DELETE FROM staff_documents WHERE document_id = ? AND document_path LIKE 'uploads/administrative\\_staff/%'");
        $stmt->bind_param("i", $document_id);
        $ok = $stmt->execute();
        $stmt->close();

        echo json_encode(['success' => (bool)$ok]);
        exit();
    }
}

// Fetch administrative staff (all roles except Teacher & Student), ordered by display priority
$staff = [];
$result = $conn->query("
    SELECT u.user_id, u.username, u.email, u.role_id, r.role_name
    FROM users u
    JOIN roles r ON u.role_id = r.role_id
    WHERE " . STAFF_WHERE . "
    ORDER BY u.display_priority ASC, u.username ASC
");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $staff[$row['user_id']] = $row;
    }
}

// Fetch uploaded documents grouped by staff member
$staff_docs = [];
if ($staff) {
    $ids = implode(',', array_map('intval', array_keys($staff)));
    $docs_result = $conn->query("SELECT document_id, user_id, document_name, document_path, uploaded_at
        FROM staff_documents
        WHERE user_id IN ($ids) AND document_path LIKE 'uploads/administrative\\_staff/%'
        ORDER BY uploaded_at DESC, document_id DESC");
    if ($docs_result) {
        while ($row = $docs_result->fetch_assoc()) {
            $staff_docs[$row['user_id']][] = $row;
        }
    }
}

// Distinct roles present in the staff list (for the filter dropdown)
$role_options = [];
foreach ($staff as $s) {
    $rid = (int)$s['role_id'];
    if (!isset($role_options[$rid])) {
        $role_options[$rid] = ['name' => $s['role_name'], 'count' => 0];
    }
    $role_options[$rid]['count']++;
}
ksort($role_options);

include 'header.php';
include 'navbar.php';
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

<style>
    :root {
        --font-kurdish: 'Vazirmatn', 'Segoe UI', Tahoma, sans-serif;
        --slate-50: #f8fafc;
        --slate-100: #f1f5f9;
        --slate-200: #e2e8f0;
        --slate-300: #cbd5e1;
        --slate-400: #94a3b8;
        --slate-500: #64748b;
        --slate-600: #475569;
        --slate-700: #334155;
        --slate-800: #1e293b;
        --slate-900: #0f172a;
        --primary-600: #4f46e5;
        --primary-700: #4338ca;
        --green-600: #16a34a;
        --green-50: #f0fdf4;
        --red-600: #dc2626;
        --red-50: #fef2f2;
        --radius-lg: 16px;
        --shadow-card: 0 4px 6px -1px rgba(0,0,0,0.05), 0 2px 4px -2px rgba(0,0,0,0.05);
    }

    body {
        font-family: var(--font-kurdish);
        background: var(--slate-50);
        color: var(--slate-800);
        direction: rtl;
        text-align: right;
        line-height: 1.7;
    }

    .page-wrapper {
        max-width: 1200px;
        margin: 0 auto;
        padding: 32px 20px 64px;
    }

    .page-header-box {
        background: #fff;
        border: 1px solid var(--slate-200);
        border-radius: var(--radius-lg);
        padding: 26px 30px;
        margin-bottom: 28px;
        box-shadow: var(--shadow-card);
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px;
    }
    .page-header-box h1 {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--slate-900);
        margin: 0 0 4px;
    }
    .page-header-box p {
        color: var(--slate-500);
        font-size: 0.9rem;
        margin: 0;
    }
    .btn-back {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 7px 16px;
        border-radius: 9999px;
        font-size: 0.875rem;
        font-weight: 600;
        color: var(--slate-700);
        background: var(--slate-100);
        border: 1px solid var(--slate-300);
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .btn-back:hover {
        background: #fff;
        color: var(--primary-600);
        border-color: var(--primary-600);
        text-decoration: none;
    }

    .search-bar {
        position: relative;
        width: 100%;
        max-width: 420px;
    }
    .search-bar i {
        position: absolute;
        top: 50%;
        right: 16px;
        transform: translateY(-50%);
        color: var(--slate-400);
        font-size: 0.9rem;
        pointer-events: none;
    }
    .search-bar input {
        width: 100%;
        padding: 12px 44px 12px 16px;
        border: 1px solid var(--slate-300);
        border-radius: 12px;
        font-size: 0.92rem;
        font-family: var(--font-kurdish);
        background: var(--slate-50);
        color: var(--slate-800);
        transition: all 0.15s ease;
    }
    .search-bar input:focus {
        outline: none;
        border-color: var(--primary-600);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
    }
    .search-bar input::placeholder { color: var(--slate-400); }

    .filter-group {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
        width: 100%;
        max-width: 640px;
    }
    .filter-group .search-bar {
        flex: 1;
        min-width: 200px;
        max-width: none;
    }
    .role-filter {
        min-height: 44px;
        padding: 10px 14px;
        border: 1px solid var(--slate-300);
        border-radius: 12px;
        font-family: var(--font-kurdish);
        font-size: 0.88rem;
        background: var(--slate-50);
        color: var(--slate-800);
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .role-filter:hover { border-color: var(--slate-400); }
    .role-filter:focus {
        outline: none;
        border-color: var(--primary-600);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
    }

    .staff-card {
        background: #fff;
        border: 1px solid var(--slate-200);
        border-radius: var(--radius-lg);
        margin-bottom: 20px;
        box-shadow: var(--shadow-card);
        overflow: hidden;
        transition: box-shadow 0.15s ease, opacity 0.15s ease;
    }
    .staff-card.dragging {
        opacity: 0.45;
        border-style: dashed;
        border-color: var(--primary-600);
    }
    .staff-card.drop-target {
        box-shadow: 0 -3px 0 0 var(--primary-600), var(--shadow-card);
    }
    .staff-card.hidden-search { display: none; }
    .drag-handle {
        width: 34px;
        height: 44px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: var(--slate-400);
        cursor: grab;
        border-radius: 8px;
        flex-shrink: 0;
        user-select: none;
        transition: all 0.15s ease;
    }
    .drag-handle:hover {
        background: var(--slate-100);
        color: var(--primary-600);
    }
    .drag-handle:active { cursor: grabbing; }
    .staff-head {
        display: flex;
        align-items: center;
        gap: 16px;
        padding: 18px 22px;
        border-bottom: 1px solid var(--slate-100);
        flex-wrap: wrap;
    }
    .rank-badge {
        min-width: 44px;
        height: 44px;
        border-radius: 12px;
        background: var(--slate-900);
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        font-size: 1rem;
    }
    .staff-avatar {
        width: 52px;
        height: 52px;
        border-radius: 12px;
        background: linear-gradient(135deg, var(--primary-600), var(--primary-700));
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 700;
        font-size: 1.3rem;
        flex-shrink: 0;
    }
    .staff-meta { flex: 1; min-width: 180px; }
    .staff-meta h3 {
        font-size: 1.1rem;
        font-weight: 700;
        color: var(--slate-900);
        margin: 0 0 2px;
    }
    .staff-meta p {
        margin: 0;
        font-size: 0.83rem;
        color: var(--slate-500);
    }
    .role-pill {
        display: inline-block;
        background: #eef2ff;
        color: var(--primary-700);
        border: 1px solid #c7d2fe;
        border-radius: 9999px;
        padding: 1px 10px;
        font-size: 0.72rem;
        font-weight: 700;
        margin-inline-end: 6px;
    }
    .order-controls {
        display: flex;
        gap: 6px;
    }
    .order-btn {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        border: 1px solid var(--slate-300);
        background: #fff;
        color: var(--slate-600);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 0.15s ease;
        font-size: 0.95rem;
    }
    .order-btn:hover:not(:disabled) {
        background: var(--slate-900);
        color: #fff;
        border-color: var(--slate-900);
    }
    .order-btn:disabled {
        opacity: 0.35;
        cursor: not-allowed;
    }

    .staff-body {
        padding: 18px 22px 22px;
        display: grid;
        grid-template-columns: 1fr;
        gap: 18px;
    }
    .upload-form {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: stretch;
    }

    .file-drop {
        position: relative;
        flex: 1;
        min-width: 220px;
        display: flex;
        flex-direction: row;
        align-items: center;
        justify-content: flex-start;
        gap: 12px;
        padding: 10px 16px;
        background: linear-gradient(135deg, var(--slate-50), #eef2ff);
        border: 2px dashed var(--slate-300);
        border-radius: 14px;
        cursor: pointer;
        text-align: right;
        transition: all 0.18s ease;
        min-height: 56px;
    }
    .file-drop:hover,
    .file-drop.dragover {
        border-color: var(--primary-600);
        background: linear-gradient(135deg, #eef2ff, #e0e7ff);
        transform: translateY(-1px);
    }
    .file-drop:focus-within {
        border-color: var(--primary-600);
        box-shadow: 0 0 0 3px rgba(79,70,229,0.14);
    }
    .file-drop.has-file {
        border-style: solid;
        border-color: var(--green-600);
        background: linear-gradient(135deg, var(--green-50), #ecfdf5);
    }
    .file-drop input[type="file"] {
        position: absolute;
        inset: 0;
        opacity: 0;
        width: 100%;
        height: 100%;
        cursor: pointer;
    }
    .file-drop-icon {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        background: #fff;
        color: var(--primary-600);
        border: 1px solid var(--slate-200);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
        box-shadow: var(--shadow-card);
        flex-shrink: 0;
    }
    .file-drop.has-file .file-drop-icon {
        color: var(--green-600);
        border-color: #bbf7d0;
    }
    .file-drop-text {
        font-size: 0.82rem;
        font-weight: 700;
        color: var(--slate-700);
        display: block;
        line-height: 1.4;
    }
    .file-drop-hint {
        font-size: 0.7rem;
        color: var(--slate-400);
        display: block;
        line-height: 1.4;
    }
    .file-drop-label {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }
    .file-drop-name {
        max-width: 100%;
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--green-600);
        word-break: break-all;
        display: none;
    }
    .file-drop.has-file .file-drop-name { display: block; }
    .file-drop.has-file .file-drop-text { display: none; }

    .btn-upload {
        background: var(--primary-600);
        color: #fff;
        border: none;
        padding: 0 26px;
        min-height: 56px;
        border-radius: 14px;
        font-weight: 700;
        font-size: 0.9rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: all 0.15s ease;
        font-family: var(--font-kurdish);
        box-shadow: 0 4px 12px rgba(79,70,229,0.25);
    }
    .btn-upload:hover { background: var(--primary-700); transform: translateY(-1px); }
    .btn-upload:active { transform: translateY(0); }
    .btn-upload:disabled {
        opacity: 0.55;
        cursor: not-allowed;
        transform: none;
    }

    .empty-state {
        text-align: center;
        padding: 3rem 1rem;
        background: #fff;
        border: 1px dashed var(--slate-300);
        border-radius: var(--radius-lg);
        color: var(--slate-400);
    }
    .empty-state i { font-size: 2.5rem; margin-bottom: 12px; display: block; }

    .priority-tool {
        background: #fff;
        border: 1px solid var(--slate-200);
        border-radius: var(--radius-lg);
        padding: 20px 22px;
        margin-bottom: 24px;
        box-shadow: var(--shadow-card);
    }
    .priority-tool-head {
        display: flex;
        align-items: flex-start;
        gap: 14px;
        margin-bottom: 16px;
    }
    .priority-tool-icon {
        width: 40px;
        height: 40px;
        border-radius: 12px;
        background: var(--slate-900);
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.95rem;
    }
    .priority-tool-text h2 {
        font-size: 1rem;
        font-weight: 800;
        color: var(--slate-900);
        margin: 0 0 2px;
    }
    .priority-tool-text p {
        margin: 0;
        font-size: 0.82rem;
        color: var(--slate-500);
        line-height: 1.6;
    }
    .priority-form {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        align-items: flex-end;
    }
    .priority-field {
        display: flex;
        flex-direction: column;
        gap: 6px;
        flex: 1;
        min-width: 180px;
    }
    .priority-field-num { max-width: 180px; }
    .priority-field label {
        font-size: 0.78rem;
        font-weight: 700;
        color: var(--slate-600);
    }
    .priority-field select,
    .priority-field input {
        width: 100%;
        padding: 11px 14px;
        border: 1px solid var(--slate-300);
        border-radius: 12px;
        font-size: 0.9rem;
        font-family: var(--font-kurdish);
        background: var(--slate-50);
        color: var(--slate-800);
        transition: all 0.15s ease;
        min-height: 46px;
    }
    .priority-field select:focus,
    .priority-field input:focus {
        outline: none;
        border-color: var(--primary-600);
        background: #fff;
        box-shadow: 0 0 0 3px rgba(79,70,229,0.12);
    }
    .priority-field-combo { position: relative; }
    .combo { position: relative; }
    .combo-icon {
        position: absolute;
        top: 50%;
        inset-inline-start: 14px;
        transform: translateY(-50%);
        color: var(--slate-400);
        font-size: 0.82rem;
        pointer-events: none;
        z-index: 1;
    }
    #priStaffText {
        padding-inline-start: 38px !important;
        padding-inline-end: 40px !important;
        cursor: text;
    }
    #priStaffText::placeholder { color: var(--slate-400); }
    .combo-toggle {
        position: absolute;
        top: 50%;
        inset-inline-end: 8px;
        transform: translateY(-50%);
        width: 28px;
        height: 28px;
        border: none;
        background: transparent;
        color: var(--slate-500);
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        font-size: 0.75rem;
        transition: all 0.15s ease;
        z-index: 1;
    }
    .combo-toggle:hover { background: var(--slate-100); color: var(--slate-800); }
    .combo.open .combo-toggle i { transform: rotate(180deg); }
    .combo-list {
        display: none;
        position: absolute;
        z-index: 60;
        top: calc(100% + 6px);
        inset-inline: 0;
        max-height: 262px;
        overflow-y: auto;
        background: #fff;
        border: 1px solid var(--slate-300);
        border-radius: 12px;
        box-shadow: 0 12px 28px rgba(15,23,42,0.14);
        padding: 6px;
    }
    .combo.open .combo-list { display: block; }
    .combo-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 10px;
        border-radius: 9px;
        cursor: pointer;
        font-size: 0.87rem;
        transition: background 0.12s ease;
    }
    .combo-item:hover,
    .combo-item.active { background: var(--slate-100); }
    .combo-item.selected { background: #eef2ff; }
    .combo-item.selected .combo-name { color: var(--primary-600); font-weight: 700; }
    .combo-rank {
        min-width: 26px;
        height: 26px;
        padding: 0 5px;
        border-radius: 8px;
        background: var(--slate-900);
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 0.72rem;
        font-weight: 800;
        flex-shrink: 0;
    }
    .combo-name {
        flex: 1;
        min-width: 0;
        color: var(--slate-700);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .combo-empty {
        padding: 16px 10px;
        text-align: center;
        font-size: 0.8rem;
        color: var(--slate-400);
    }
    .btn-priority {
        background: var(--primary-600);
        color: #fff;
        border: none;
        padding: 0 24px;
        min-height: 46px;
        border-radius: 12px;
        font-weight: 700;
        font-size: 0.88rem;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-family: var(--font-kurdish);
        box-shadow: 0 4px 12px rgba(79,70,229,0.25);
        transition: all 0.15s ease;
        flex-shrink: 0;
    }
    .btn-priority:hover { background: var(--primary-700); transform: translateY(-1px); }
    .btn-priority:active { transform: translateY(0); }
    .btn-priority:disabled { opacity: 0.55; cursor: not-allowed; transform: none; }
    .priority-msg {
        margin-top: 14px;
        border-radius: 12px;
        padding: 0.7rem 1rem;
        font-size: 0.85rem;
        font-weight: 600;
        border: 1px solid transparent;
    }
    .priority-msg.success { background: var(--green-50); color: #166534; border-color: #bbf7d0; }
    .priority-msg.error { background: var(--red-50); color: #991b1b; border-color: #fecaca; }

    .docs-section {
        border-top: 1px solid var(--slate-100);
        padding-top: 16px;
    }
    .docs-head {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 12px;
        font-size: 0.82rem;
        font-weight: 700;
        color: var(--slate-600);
    }
    .docs-head-icon {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        background: var(--slate-900);
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 0.75rem;
        flex-shrink: 0;
    }
    .docs-count {
        margin-inline-start: auto;
        background: var(--slate-100);
        color: var(--slate-600);
        border-radius: 9999px;
        padding: 2px 10px;
        font-size: 0.72rem;
        font-weight: 800;
    }
    .docs-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .doc-item {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 10px 12px;
        background: var(--slate-50);
        border: 1px solid var(--slate-200);
        border-radius: 12px;
        transition: border-color 0.15s ease, background 0.15s ease;
    }
    .doc-item:hover {
        border-color: var(--primary-600);
        background: #fff;
    }
    .doc-icon {
        width: 34px;
        height: 34px;
        border-radius: 9px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        background: #fff;
        border: 1px solid var(--slate-200);
        font-size: 0.9rem;
    }
    .doc-icon.pdf { color: var(--red-600); }
    .doc-icon.word { color: #2563eb; }
    .doc-icon.excel { color: var(--green-600); }
    .doc-icon.image { color: #9333ea; }
    .doc-icon.zip { color: #d97706; }
    .doc-icon.file { color: var(--primary-600); }
    .doc-name {
        flex: 1;
        min-width: 0;
        font-size: 0.83rem;
        font-weight: 600;
        color: var(--slate-800);
        text-decoration: none;
        word-break: break-all;
    }
    .doc-name:hover { color: var(--primary-600); text-decoration: underline; }
    .doc-date {
        font-size: 0.7rem;
        color: var(--slate-400);
        white-space: nowrap;
        direction: ltr;
    }
    .doc-del {
        width: 32px;
        height: 32px;
        border-radius: 9px;
        border: 1px solid var(--slate-300);
        background: #fff;
        color: var(--red-600);
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 0.82rem;
        transition: all 0.15s ease;
    }
    .doc-del:hover {
        background: var(--red-600);
        color: #fff;
        border-color: var(--red-600);
    }
    .docs-empty {
        margin: 0;
        text-align: center;
        font-size: 0.8rem;
        color: var(--slate-400);
        background: var(--slate-50);
        border: 1px dashed var(--slate-300);
        border-radius: 12px;
        padding: 14px;
    }

    .confirm-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.55);
        backdrop-filter: blur(3px);
        z-index: 1000;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .confirm-overlay.active { display: flex; }
    .confirm-box {
        background: #fff;
        border: 1px solid var(--slate-200);
        border-radius: 20px;
        padding: 30px 26px 24px;
        max-width: 400px;
        width: 100%;
        text-align: center;
        box-shadow: 0 25px 60px rgba(15, 23, 42, 0.35);
        animation: confirmPop 0.2s ease;
    }
    .confirm-icon {
        width: 60px;
        height: 60px;
        margin: 0 auto 16px;
        border-radius: 50%;
        background: var(--red-50);
        border: 1px solid #fecaca;
        color: var(--red-600);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
    }
    .confirm-title {
        margin: 0 0 8px;
        font-size: 1.15rem;
        font-weight: 800;
        color: var(--slate-900);
    }
    .confirm-text {
        margin: 0;
        font-size: 0.9rem;
        line-height: 1.9;
        color: var(--slate-500);
    }
    .confirm-error {
        margin: 12px 0 0;
        font-size: 0.8rem;
        font-weight: 700;
        color: var(--red-600);
        background: var(--red-50);
        border: 1px solid #fecaca;
        border-radius: 10px;
        padding: 8px 12px;
    }
    .confirm-actions {
        display: flex;
        gap: 10px;
        margin-top: 22px;
    }
    .confirm-btn {
        flex: 1;
        min-height: 46px;
        border-radius: 12px;
        font-weight: 700;
        font-size: 0.88rem;
        font-family: inherit;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        border: 1px solid transparent;
        transition: all 0.15s ease;
    }
    .confirm-btn:focus-visible {
        outline: none;
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.3);
    }
    .confirm-btn:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
    .confirm-cancel {
        background: var(--slate-100);
        color: var(--slate-700);
        border-color: var(--slate-300);
    }
    .confirm-cancel:hover:not(:disabled) { background: #fff; border-color: var(--slate-400); }
    .confirm-ok {
        background: var(--red-600);
        color: #fff;
        box-shadow: 0 4px 12px rgba(220, 38, 38, 0.25);
    }
    .confirm-ok:hover:not(:disabled) {
        background: #b91c1c;
        transform: translateY(-1px);
    }
    @keyframes confirmPop {
        from { opacity: 0; transform: translateY(10px) scale(0.97); }
        to { opacity: 1; transform: translateY(0); }
    }
    @media (prefers-reduced-motion: reduce) {
        .confirm-box { animation: none; }
        .confirm-ok:hover:not(:disabled) { transform: none; }
    }

    .ss-toast-wrap {
        position: fixed;
        top: 18px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 1200;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 8px;
        width: max-content;
        max-width: calc(100vw - 32px);
        pointer-events: none;
    }
    .ss-toast {
        display: flex;
        width: auto;
        align-items: center;
        gap: 10px;
        border-radius: 14px;
        padding: 12px 18px;
        font-size: 0.87rem;
        font-weight: 700;
        box-shadow: 0 14px 34px rgba(15, 23, 42, 0.18);
        animation: ssToastIn 0.25s ease;
        border: 1px solid transparent;
    }
    .ss-toast i { font-size: 0.95rem; flex-shrink: 0; }
    .ss-toast-success {
        background: var(--green-50);
        color: #166534;
        border-color: #bbf7d0;
    }
    .ss-toast-error {
        background: var(--red-50);
        color: #991b1b;
        border-color: #fecaca;
    }
    .ss-toast.out {
        opacity: 0;
        transform: translateY(-8px);
        transition: opacity 0.3s ease, transform 0.3s ease;
    }
    @keyframes ssToastIn {
        from { opacity: 0; transform: translateY(-10px); }
        to { opacity: 1; transform: translateY(0); }
    }
    @media (prefers-reduced-motion: reduce) {
        .ss-toast { animation: none; }
        .ss-toast.out { transition: none; }
    }

    @media (max-width: 640px) {
        .staff-head { padding: 14px 16px; }
        .staff-body { padding: 14px 16px 18px; }
        .upload-form { flex-direction: column; align-items: stretch; }
        .btn-upload { justify-content: center; }
        .priority-form { flex-direction: column; align-items: stretch; }
        .priority-field, .priority-field-num { max-width: none; width: 100%; }
        .btn-priority { justify-content: center; }
    }
</style>

<div class="page-wrapper" dir="rtl">
    <div class="page-header-box">
        <div>
            <h1>ستافی کارگێڕی</h1>
            <p>لیستی تەواوی ستافی کارگێڕی (هەموو ڕۆلەکان بەبێ مامۆستا و خوێنکەر) لەگەڵ ڕیزبەندی و ئەپلۆدکردنی نووسراو.</p>
        </div>
        <div class="filter-group">
            <div class="search-bar">
                <i class="fas fa-search"></i>
                <input type="search" id="staffSearch" placeholder="گەڕان بە ناو، ڕۆل یان ئیمەیل..."
                       oninput="applyFilters()" autocomplete="off">
            </div>
            <select id="roleFilter" class="role-filter" onchange="applyFilters()" aria-label="پاڵێوی ڕۆل">
                <option value="all">هەموو ڕۆلەکان (<?= count($staff) ?>)</option>
                <?php foreach ($role_options as $rid => $ro): ?>
                    <option value="<?= $rid ?>"><?= htmlspecialchars($ro['name']) ?> (<?= $ro['count'] ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <?php if ($is_dean): ?>
                <span style="display: inline-flex; align-items: center; gap: 6px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 6px 14px; border-radius: 9999px; font-weight: 700; font-size: 0.8rem;">
                    <i class="fas fa-user-shield"></i>
                    <span>ڕاگری پەیمانگە (تەنها بینین)</span>
                </span>
            <?php endif; ?>
            <a href="administration.php" class="btn-back">
                <i class="fas fa-arrow-right"></i>
                <span>گەڕانەوە بۆ بەشی کارگێڕی</span>
            </a>
        </div>
    </div>

    <?php if ($can_manage): ?>
    <div class="priority-tool">
        <div class="priority-tool-head">
            <span class="priority-tool-icon"><i class="fas fa-arrow-right-arrow-left"></i></span>
            <div class="priority-tool-text">
                <h2>گۆڕینی ڕیزبەندی</h2>
                <p>ستاف هەڵبژێرە و ژمارەی ڕیزبەندی نوێ بنووسە؛ ئەگەر لەو ڕیزەدا ستافێک هەبوو، لەگەڵی دەگۆڕدرێت.</p>
            </div>
        </div>
        <form id="priorityForm" class="priority-form" autocomplete="off">
            <div class="priority-field priority-field-combo">
                <label for="priStaffText">ستاف</label>
                <div class="combo" id="priCombo">
                    <span class="combo-icon"><i class="fas fa-magnifying-glass"></i></span>
                    <input type="text" id="priStaffText" role="combobox"
                           aria-expanded="false" aria-controls="priComboList" aria-autocomplete="list"
                           placeholder="گەڕان بە ناو یان ژمارەی ڕیز..." autocomplete="off">
                    <input type="hidden" name="user_id" id="priStaff" value="">
                    <button type="button" class="combo-toggle" id="priComboToggle"
                            aria-label="پیشاندانی لیست" tabindex="-1"><i class="fas fa-chevron-down"></i></button>
                    <div class="combo-list" id="priComboList" role="listbox">
                        <?php $pr = 1; foreach ($staff as $sid => $s): ?>
                            <?php $nm = $s['username'] !== '' ? $s['username'] : '(بێ ناو)'; ?>
                            <div class="combo-item" role="option" tabindex="-1"
                                 data-value="<?= $sid ?>" data-rank="<?= $pr ?>"
                                 data-name="<?= htmlspecialchars($nm) ?>">
                                <span class="combo-rank"><?= $pr++ ?></span>
                                <span class="combo-name"><?= htmlspecialchars($nm) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="combo-empty" id="priComboEmpty" style="display:none;">هیچ ئەنجامێک نییە.</div>
                    </div>
                </div>
            </div>
            <div class="priority-field priority-field-num">
                <label for="priValue">ڕیزبەندی نوێ</label>
                <input type="number" id="priValue" name="priority" min="1"
                       max="<?= count($staff) ?>" placeholder="1 تا <?= count($staff) ?>" required>
            </div>
            <button type="submit" class="btn-priority" id="priBtn">
                <i class="fas fa-arrows-rotate"></i> جێبەجێکردن
            </button>
        </form>
        <div id="priorityMsg" class="priority-msg" style="display:none;" role="status" aria-live="polite"></div>
    </div>
    <?php endif; ?>

    <?php if (empty($staff)): ?>
        <div class="empty-state">
            <i class="fas fa-user-tie"></i>
            هیچ ستافێک نەدۆزرایەوە.
        </div>
    <?php else: ?>
        <div id="staffList">
        <?php $rank = 1; foreach ($staff as $sid => $s): ?>
            <div class="staff-card" data-staff-id="<?= $sid ?>" data-role="<?= (int)$s['role_id'] ?>"
                 data-search="<?= htmlspecialchars(mb_strtolower($s['username'] . ' ' . $s['role_name'] . ' ' . ($s['email'] ?? ''))) ?>">
                <div class="staff-head">
                    <?php if ($can_manage): ?>
                        <div class="drag-handle" title="ڕاندن بۆ گۆڕینی ڕیزبەندی"><i class="fas fa-grip-vertical"></i></div>
                    <?php endif; ?>
                    <div class="rank-badge"><?= $rank++ ?></div>
                    <div class="staff-avatar">
                        <?= htmlspecialchars(mb_strtoupper(mb_substr(trim($s['username']) !== '' ? $s['username'] : '؟', 0, 1))) ?>
                    </div>
                    <div class="staff-meta">
                        <h3><?= htmlspecialchars($s['username'] !== '' ? $s['username'] : '(بێ ناو)') ?></h3>
                        <p>
                            <span class="role-pill"><?= htmlspecialchars($s['role_name']) ?></span>
                            <?php if (!empty($s['email'])): ?>
                                <span dir="ltr"><?= htmlspecialchars($s['email']) ?></span>
                            <?php endif; ?>
                        </p>
                    </div>
                    <?php if ($can_manage): ?>
                    <div class="order-controls">
                        <button type="button" class="order-btn" title="بەرەو سەرەوە"
                                onclick="moveStaff(<?= $sid ?>, 'up', this)" <?= $rank === 2 ? 'disabled' : '' ?>>
                            <i class="fas fa-chevron-up"></i>
                        </button>
                        <button type="button" class="order-btn" title="بەرەو خوارەوە"
                                onclick="moveStaff(<?= $sid ?>, 'down', this)" <?= $rank - 1 === count($staff) ? 'disabled' : '' ?>>
                            <i class="fas fa-chevron-down"></i>
                        </button>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="staff-body">
                    <?php if ($can_manage): ?>
                    <div>
                        <form method="POST" enctype="multipart/form-data" class="upload-form">
                            <input type="hidden" name="action" value="upload">
                            <input type="hidden" name="user_id" value="<?= $sid ?>">
                            <label class="file-drop" for="file_<?= $sid ?>">
                                <input type="file" id="file_<?= $sid ?>" name="document" required
                                       accept=".pdf,.doc,.docx,.xls,.xlsx,.png,.jpg,.jpeg,.webp,.zip"
                                       onchange="filePicked(this)"
                                       ondragover="dragState(this, true)"
                                       ondragleave="dragState(this, false)"
                                       ondrop="dragState(this, false)">
                                <span class="file-drop-icon"><i class="fas fa-cloud-arrow-up"></i></span>
                                <span class="file-drop-label">
                                    <span class="file-drop-text">فایلێک هەڵبژێرە یان ڕایبکێشەو بیخەرە ئێرەوە</span>
                                    <span class="file-drop-name"></span>
                                    <span class="file-drop-hint">PDF، Word، Excel، وێنە یان ZIP — تا 10MB</span>
                                </span>
                            </label>
                            <button type="submit" class="btn-upload">
                                <i class="fas fa-upload"></i> بارکردن
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>

                    <?php $docs = $staff_docs[$sid] ?? []; ?>
                    <div class="docs-section">
                        <div class="docs-head">
                            <span class="docs-head-icon"><i class="fas fa-folder-open"></i></span>
                            <span>نووسراوەکان</span>
                            <span class="docs-count" id="docsCount_<?= $sid ?>"><?= count($docs) ?></span>
                        </div>
                        <div class="docs-body" id="docsBody_<?= $sid ?>">
                            <?php if ($docs): ?>
                                <ul class="docs-list">
                                    <?php foreach ($docs as $doc):
                                        $ext = strtolower(pathinfo($doc['document_name'], PATHINFO_EXTENSION));
                                        if ($ext === 'pdf') { $icon = 'fa-file-pdf'; $tone = 'pdf'; }
                                        elseif (in_array($ext, ['doc', 'docx'])) { $icon = 'fa-file-word'; $tone = 'word'; }
                                        elseif (in_array($ext, ['xls', 'xlsx'])) { $icon = 'fa-file-excel'; $tone = 'excel'; }
                                        elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'])) { $icon = 'fa-file-image'; $tone = 'image'; }
                                        elseif ($ext === 'zip') { $icon = 'fa-file-zipper'; $tone = 'zip'; }
                                        else { $icon = 'fa-file'; $tone = 'file'; }
                                    ?>
                                        <li class="doc-item" data-doc-id="<?= $doc['document_id'] ?>">
                                            <span class="doc-icon doc-<?= $tone ?>"><i class="fas <?= $icon ?>"></i></span>
                                            <a class="doc-name" href="<?= htmlspecialchars($doc['document_path']) ?>" target="_blank" rel="noopener">
                                                <?= htmlspecialchars($doc['document_name']) ?>
                                            </a>
                                            <span class="doc-date"><?= date('Y-m-d · H:i', strtotime($doc['uploaded_at'])) ?></span>
                                            <?php if ($can_manage): ?>
                                            <button type="button" class="doc-del" title="سڕینەوەی نووسراوە"
                                                    onclick="deleteDoc(<?= $doc['document_id'] ?>, this.closest('.doc-item'))">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                            <?php endif; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <p class="docs-empty">هیچ نووسراوەیەک بار نەکردووە.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <div id="noSearchResults" class="empty-state" style="display:none;">
            <i class="fas fa-search"></i>
            هیچ ستافێک بەو پێڕۆیارە نەدۆزرایەوە.
        </div>
    <?php endif; ?>
    </div>

<div class="ss-toast-wrap" id="ssToastWrap" aria-live="polite"></div>

<div class="confirm-overlay" id="confirmOverlay" role="dialog" aria-modal="true"
     aria-labelledby="confirmTitle" aria-describedby="confirmText">
    <div class="confirm-box">
        <div class="confirm-icon"><i class="fas fa-trash-alt"></i></div>
        <h3 class="confirm-title" id="confirmTitle">نووسراوە بسڕدرێتەوە؟</h3>
        <p class="confirm-text" id="confirmText">دڵنیایت لە سڕینەوەی ئەم نووسراوە؟ ئەم کردارە ناتوانرێت بگەڕێندرێتەوە.</p>
        <p class="confirm-error" id="confirmError" style="display:none;" role="alert">سڕینەوە سەرکەوتوو نەبوو؛ تکایە دووبارە هەوڵ بدەرەوە.</p>
        <div class="confirm-actions">
            <button type="button" class="confirm-btn confirm-cancel" id="confirmCancel">هەڵوەشاندنەوە</button>
            <button type="button" class="confirm-btn confirm-ok" id="confirmOk"><i class="fas fa-trash"></i> بەڵێ، بسڕەوە</button>
        </div>
    </div>
</div>

<script>
    function moveStaff(userId, direction, btn) {
        const card = btn.closest('.staff-card');
        const sibling = direction === 'up' ? card.previousElementSibling : card.nextElementSibling;
        if (!sibling || !sibling.classList.contains('staff-card')) return;

        const list = card.parentElement;
        const buttons = list.querySelectorAll('.order-btn');
        buttons.forEach(b => b.disabled = true);

        const body = new FormData();
        body.append('action', 'move');
        body.append('user_id', userId);
        body.append('direction', direction);

        fetch('administrative_staff.php?ajax=1', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                if (direction === 'up') {
                    list.insertBefore(card, sibling);
                } else {
                    list.insertBefore(sibling, card);
                }
                refreshRanks();
            } else {
                showToast('error', 'گۆڕینی ڕیزبەندی سەرکەوتوو نەبوو.');
            }
        })
        .catch(() => showToast('error', 'هەڵەیەک ڕوویدا؛ تکایە دووبارە هەوڵ بدەرەوە.'))
        .finally(() => {
            list.querySelectorAll('.order-btn').forEach(b => b.disabled = false);
            refreshRanks();
        });
    }

    function refreshRanks() {
        const cards = document.querySelectorAll('#staffList .staff-card');
        cards.forEach((card, i) => {
            const badge = card.querySelector('.rank-badge');
            if (badge) badge.textContent = i + 1;
            const btns = card.querySelectorAll('.order-btn');
            if (btns[0]) btns[0].disabled = (i === 0);
            if (btns[1]) btns[1].disabled = (i === cards.length - 1);
        });
    }

    /* ---------- Priority swap ---------- */
    function showPriorityMsg(type, text) {
        const box = document.getElementById('priorityMsg');
        if (!box) return;
        box.className = 'priority-msg ' + type;
        box.textContent = text;
        box.style.display = '';
    }

    function applyOrder(order) {
        const list = document.getElementById('staffList');
        if (!list) return;
        order.forEach(id => {
            const card = list.querySelector('.staff-card[data-staff-id="' + id + '"]');
            if (card) list.appendChild(card);
        });
        refreshRanks();
        refreshPriorityOptions(order);
    }

    function refreshPriorityOptions(order) {
        const listEl = document.getElementById('priComboList');
        if (!listEl) return;
        const empty = document.getElementById('priComboEmpty');
        const items = Array.from(listEl.querySelectorAll('.combo-item'));
        const byId = {};
        items.forEach(it => { byId[String(it.dataset.value)] = it; });
        items.forEach(it => listEl.removeChild(it));
        order.forEach((id, i) => {
            const it = byId[String(id)];
            if (!it) return;
            it.dataset.rank = i + 1;
            const badge = it.querySelector('.combo-rank');
            if (badge) badge.textContent = i + 1;
            listEl.insertBefore(it, empty);
        });
        items.forEach(it => { if (!it.parentNode) listEl.insertBefore(it, empty); });
    }

    /* ---------- Staff combobox with search ---------- */
    (function () {
        const wrap = document.getElementById('priCombo');
        if (!wrap) return;
        const text = document.getElementById('priStaffText');
        const hidden = document.getElementById('priStaff');
        const listEl = document.getElementById('priComboList');
        const empty = document.getElementById('priComboEmpty');
        const toggle = document.getElementById('priComboToggle');
        let active = -1;
        let selectedName = '';

        const allItems = () => Array.from(listEl.querySelectorAll('.combo-item'));
        const visibleItems = () => allItems().filter(x => x.style.display !== 'none');

        function open() {
            wrap.classList.add('open');
            text.setAttribute('aria-expanded', 'true');
        }
        function close() {
            wrap.classList.remove('open');
            text.setAttribute('aria-expanded', 'false');
            setActive(-1);
        }
        function setActive(i) {
            const vis = visibleItems();
            active = i;
            allItems().forEach(x => x.classList.remove('active'));
            if (i >= 0 && vis[i]) {
                vis[i].classList.add('active');
                vis[i].scrollIntoView({ block: 'nearest' });
            }
        }
        function filter() {
            let q = text.value.trim().toLowerCase();
            if (q === selectedName.trim().toLowerCase()) q = '';
            let count = 0;
            allItems().forEach(it => {
                const name = (it.dataset.name || '').toLowerCase();
                const rank = (it.dataset.rank || '').toString();
                const match = !q || name.indexOf(q) !== -1 || rank === q;
                it.style.display = match ? '' : 'none';
                it.classList.toggle('selected', it.dataset.value === hidden.value);
                if (match) count++;
            });
            if (empty) empty.style.display = count ? 'none' : '';
            setActive(-1);
        }
        function select(it) {
            hidden.value = it.dataset.value;
            selectedName = it.dataset.name || '';
            text.value = selectedName;
            filter();
            close();
            document.getElementById('priValue').focus();
        }

        text.addEventListener('focus', () => { open(); filter(); });
        text.addEventListener('click', () => { open(); filter(); });
        text.addEventListener('input', () => {
            if (text.value.trim() !== selectedName.trim()) hidden.value = '';
            open();
            filter();
        });
        text.addEventListener('keydown', function (e) {
            const vis = visibleItems();
            if (e.key === 'Escape') { close(); return; }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!wrap.classList.contains('open')) { open(); filter(); return; }
                let i = active;
                i += (e.key === 'ArrowDown' ? 1 : -1);
                if (i < 0) i = vis.length - 1;
                if (i >= vis.length) i = 0;
                setActive(i);
                return;
            }
            if (e.key === 'Enter' && wrap.classList.contains('open')) {
                const pick = active >= 0 ? vis[active] : (vis.length === 1 ? vis[0] : null);
                if (pick) { e.preventDefault(); select(pick); }
            }
        });
        text.addEventListener('blur', () => setTimeout(close, 140));

        toggle.addEventListener('mousedown', e => e.preventDefault());
        toggle.addEventListener('click', () => {
            if (wrap.classList.contains('open')) { close(); }
            else { text.focus(); open(); filter(); }
        });

        listEl.addEventListener('mousedown', e => e.preventDefault());
        listEl.addEventListener('click', e => {
            const it = e.target.closest('.combo-item');
            if (it) select(it);
        });

        document.addEventListener('click', e => {
            if (!wrap.contains(e.target)) close();
        });
    })();

    (function () {
        const form = document.getElementById('priorityForm');
        if (!form) return;
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            const sel = document.getElementById('priStaff');
            const txt = document.getElementById('priStaffText');
            const inp = document.getElementById('priValue');
            const btn = document.getElementById('priBtn');
            const max = parseInt(inp.max, 10) || 0;
            const userId = parseInt(sel.value, 10);
            const priority = parseInt(inp.value, 10);

            if (!userId) {
                showPriorityMsg('error', 'تکایە ستافێک هەڵبژێرە.');
                if (txt) txt.focus();
                return;
            }
            if (!priority || priority < 1 || priority > max) {
                showPriorityMsg('error', 'ژمارەی پێشینەیی دەبێت لە نێوان 1 و ' + max + ' بێت.');
                inp.focus();
                return;
            }

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جێبەجێکردن...';

            const body = new FormData();
            body.append('action', 'set_priority');
            body.append('user_id', userId);
            body.append('priority', priority);

            fetch('administrative_staff.php?ajax=1', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: body
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    if (data.order && data.order.length) applyOrder(data.order);
                    showPriorityMsg('success', data.message || 'ڕیزبەندی بە سەرکەوتوویی نوێکرایەوە.');
                    if (data.changed) inp.value = '';
                } else {
                    showPriorityMsg('error', data.message || 'هەڵەیەک ڕوویدا.');
                }
            })
            .catch(() => showPriorityMsg('error', 'هەڵەیەک ڕوویدا؛ تکایە دووبارە هەوڵ بدەرەوە.'))
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-arrows-rotate"></i> جێبەجێکردن';
            });
        });
    })();

    /* ---------- Search + role filter ---------- */
    function applyFilters() {
        const searchEl = document.getElementById('staffSearch');
        const roleEl = document.getElementById('roleFilter');
        const q = ((searchEl && searchEl.value) || '').trim().toLowerCase();
        const role = (roleEl && roleEl.value) || 'all';
        const cards = document.querySelectorAll('#staffList .staff-card');
        let visible = 0;
        cards.forEach(card => {
            const matchQ = !q || (card.dataset.search || '').indexOf(q) !== -1;
            const matchR = role === 'all' || card.dataset.role === role;
            const match = matchQ && matchR;
            card.classList.toggle('hidden-search', !match);
            if (match) visible++;
        });
        const none = document.getElementById('noSearchResults');
        if (none) none.style.display = visible === 0 ? '' : 'none';
    }

    /* ---------- Drag & drop reorder ---------- */
    (function () {
        const list = document.getElementById('staffList');
        if (!list) return;
        let dragCard = null;

        list.addEventListener('mousedown', function (e) {
            const handle = e.target.closest('.drag-handle');
            list.querySelectorAll('.staff-card[draggable="true"]')
                .forEach(c => c.removeAttribute('draggable'));
            if (handle) handle.closest('.staff-card').setAttribute('draggable', 'true');
        });

        list.addEventListener('dragstart', function (e) {
            const card = e.target.closest('.staff-card');
            if (!card || !card.hasAttribute('draggable') || card.classList.contains('hidden-search')) {
                e.preventDefault();
                return;
            }
            dragCard = card;
            card.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
            try { e.dataTransfer.setData('text/plain', card.dataset.staffId); } catch (err) {}
        });

        list.addEventListener('dragover', function (e) {
            if (!dragCard) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const over = e.target.closest('.staff-card');
            if (!over || over === dragCard || over.classList.contains('hidden-search')) return;
            list.querySelectorAll('.drop-target').forEach(c => c.classList.remove('drop-target'));
            over.classList.add('drop-target');
            const rect = over.getBoundingClientRect();
            const after = (e.clientY - rect.top) > rect.height / 2;
            list.insertBefore(dragCard, after ? over.nextSibling : over);
        });

        list.addEventListener('dragleave', function (e) {
            const card = e.target.closest('.staff-card');
            if (card) card.classList.remove('drop-target');
        });

        list.addEventListener('drop', function (e) {
            e.preventDefault();
        });

        list.addEventListener('dragend', function () {
            list.querySelectorAll('.drop-target').forEach(c => c.classList.remove('drop-target'));
            if (!dragCard) return;
            dragCard.classList.remove('dragging');
            dragCard.removeAttribute('draggable');
            dragCard = null;
            refreshRanks();
            saveOrder();
        });

        function saveOrder() {
            const ids = Array.from(list.querySelectorAll('.staff-card'))
                .map(c => c.dataset.staffId);
            const body = new FormData();
            body.append('action', 'reorder');
            body.append('order', ids.join(','));
            fetch('administrative_staff.php?ajax=1', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: body
            })
            .then(r => r.json())
            .then(data => {
                if (!data.success) showToast('error', 'پاشکەوتنی ڕیزبەندی سەرکەوتوو نەبوو.');
            })
            .catch(() => showToast('error', 'هەڵەیەک ڕوویدا؛ تکایە دووبارە هەوڵ بدەرەوە.'));
        }
    })();

    function filePicked(input) {
        const wrap = input.closest('.file-drop');
        const nameEl = wrap.querySelector('.file-drop-name');
        if (input.files && input.files[0]) {
            const f = input.files[0];
            const kb = f.size / 1024;
            const size = kb > 1024 ? (kb / 1024).toFixed(1) + ' MB' : Math.max(1, Math.round(kb)) + ' KB';
            nameEl.textContent = f.name + ' (' + size + ')';
            wrap.classList.add('has-file');
        } else {
            nameEl.textContent = '';
            wrap.classList.remove('has-file');
        }
    }

    function dragState(input, on) {
        input.closest('.file-drop').classList.toggle('dragover', on);
    }

    let pendingDoc = null;
    const confirmOverlay = document.getElementById('confirmOverlay');
    const confirmOk = document.getElementById('confirmOk');
    const confirmCancel = document.getElementById('confirmCancel');
    const confirmError = document.getElementById('confirmError');

    function resetConfirmBtns() {
        confirmOk.disabled = false;
        confirmCancel.disabled = false;
        confirmOk.innerHTML = '<i class="fas fa-trash"></i> بەڵێ، بسڕەوە';
        confirmError.style.display = 'none';
    }

    function openConfirm() {
        resetConfirmBtns();
        confirmOverlay.classList.add('active');
        confirmCancel.focus();
    }

    function closeConfirm() {
        confirmOverlay.classList.remove('active');
        pendingDoc = null;
    }

    function deleteDoc(docId, item) {
        if (!item) return;
        pendingDoc = { docId: docId, item: item };
        openConfirm();
    }

    function confirmDeleteDoc() {
        if (!pendingDoc) return;
        const docId = pendingDoc.docId;
        const item = pendingDoc.item;

        confirmOk.disabled = true;
        confirmCancel.disabled = true;
        confirmOk.innerHTML = '<i class="fas fa-spinner fa-spin"></i> دەسڕێتەوە...';
        confirmError.style.display = 'none';

        const body = new FormData();
        body.append('action', 'delete');
        body.append('document_id', docId);

        fetch('administrative_staff.php?ajax=1', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) throw new Error('delete failed');
            closeConfirm();
            showToast('success', 'نووسراوەکە بە سەرکەوتوویی سڕایەوە.');
            const section = item.closest('.docs-section');
            const list = item.closest('.docs-list');
            item.style.transition = 'all 0.25s ease';
            item.style.opacity = '0';
            item.style.transform = 'scale(0.95)';
            setTimeout(() => {
                item.remove();
                const remaining = list ? list.querySelectorAll('.doc-item').length : 0;
                const countEl = section ? section.querySelector('.docs-count') : null;
                if (countEl) countEl.textContent = remaining;
                if (list && remaining === 0) {
                    const empty = document.createElement('p');
                    empty.className = 'docs-empty';
                    empty.textContent = 'هیچ نووسراوەیەک بار نەکردووە.';
                    list.replaceWith(empty);
                }
            }, 250);
        })
        .catch(() => {
            confirmOk.disabled = false;
            confirmCancel.disabled = false;
            confirmOk.innerHTML = '<i class="fas fa-trash"></i> بەڵێ، بسڕەوە';
            confirmError.style.display = '';
            showToast('error', 'سڕینەوە سەرکەوتوو نەبوو؛ تکایە دووبارە هەوڵ بدەرەوە.');
        });
    }

    confirmOk.addEventListener('click', confirmDeleteDoc);
    confirmCancel.addEventListener('click', closeConfirm);
    confirmOverlay.addEventListener('mousedown', function (e) {
        if (e.target === confirmOverlay) this.dataset.clickStart = 'overlay';
        else this.dataset.clickStart = 'box';
    });
    confirmOverlay.addEventListener('mouseup', function (e) {
        if (e.target === confirmOverlay && this.dataset.clickStart === 'overlay') closeConfirm();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && confirmOverlay.classList.contains('active')) closeConfirm();
    });

    function showToast(type, text) {
        const wrap = document.getElementById('ssToastWrap');
        if (!wrap) return;
        const t = document.createElement('div');
        t.className = 'ss-toast ss-toast-' + (type === 'error' ? 'error' : 'success');
        t.setAttribute('role', type === 'error' ? 'alert' : 'status');
        t.innerHTML = '<i class="fas ' + (type === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check') + '"></i><span></span>';
        t.querySelector('span').textContent = text;
        wrap.appendChild(t);
        setTimeout(() => {
            t.classList.add('out');
            setTimeout(() => t.remove(), 320);
        }, 3500);
    }

    function appendDoc(form, doc) {
        const card = form.closest('.staff-card');
        if (!card) return;
        const bodyEl = card.querySelector('.docs-body');
        const countEl = card.querySelector('.docs-count');
        let list = bodyEl ? bodyEl.querySelector('.docs-list') : null;
        if (bodyEl && !list) {
            bodyEl.innerHTML = '<ul class="docs-list"></ul>';
            list = bodyEl.querySelector('.docs-list');
        }
        if (!list) return;

        const ext = (doc.name.split('.').pop() || '').toLowerCase();
        let icon = 'fa-file', tone = 'file';
        if (ext === 'pdf') { icon = 'fa-file-pdf'; tone = 'pdf'; }
        else if (ext === 'doc' || ext === 'docx') { icon = 'fa-file-word'; tone = 'word'; }
        else if (ext === 'xls' || ext === 'xlsx') { icon = 'fa-file-excel'; tone = 'excel'; }
        else if (ext === 'png' || ext === 'jpg' || ext === 'jpeg' || ext === 'webp') { icon = 'fa-file-image'; tone = 'image'; }
        else if (ext === 'zip') { icon = 'fa-file-zipper'; tone = 'zip'; }

        const li = document.createElement('li');
        li.className = 'doc-item';
        li.dataset.docId = doc.id;
        li.innerHTML =
            '<span class="doc-icon doc-' + tone + '"><i class="fas ' + icon + '"></i></span>' +
            '<a class="doc-name" target="_blank" rel="noopener"></a>' +
            '<span class="doc-date"></span>' +
            '<button type="button" class="doc-del" title="سڕینەوەی نووسراوە"><i class="fas fa-trash"></i></button>';
        const link = li.querySelector('.doc-name');
        link.href = doc.path;
        link.textContent = doc.name;
        li.querySelector('.doc-date').textContent = doc.date;
        li.querySelector('.doc-del').addEventListener('click', function () {
            deleteDoc(doc.id, li);
        });

        list.insertBefore(li, list.firstChild);
        if (countEl) countEl.textContent = list.querySelectorAll('.doc-item').length;
    }

    document.querySelectorAll('.upload-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            const btn = form.querySelector('.btn-upload');
            const fileInput = form.querySelector('input[name="document"]');
            const dropWrap = form.querySelector('.file-drop');
            const btnHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> بارکردن...';

            fetch('administrative_staff.php?ajax=1', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form)
            })
            .then(r => r.json())
            .then(data => {
                if (data.success && data.doc) {
                    appendDoc(form, data.doc);
                    showToast('success', data.message || 'نووسراوەکە بە سەرکەوتوویی ئەپلۆدکرا.');
                    form.reset();
                    if (dropWrap) dropWrap.classList.remove('has-file');
                    const nameEl = dropWrap ? dropWrap.querySelector('.file-drop-name') : null;
                    if (nameEl) nameEl.textContent = '';
                } else {
                    showToast('error', data.message || 'هەڵەیەک ڕوویدا.');
                }
            })
            .catch(() => showToast('error', 'هەڵەیەک ڕوویدا؛ تکایە دووبارە هەوڵ بدەرەوە.'))
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = btnHtml;
                if (fileInput) fileInput.value = '';
            });
        });
    });
</script>

<?php include 'footer.php'; ?>
