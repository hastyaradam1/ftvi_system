<?php
// Start session
session_start();

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'تکایە سەرەتا بچۆ ژوورەوە.']);
    exit();
}

include 'db_connection.php';

// Auto-create status table if not exists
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

$user_id = (int)$_SESSION['user_id'];
$role_id = (int)($_SESSION['role_id'] ?? 0);

// Get input data (supports JSON body or POST form data)
$raw_input = file_get_contents('php://input');
$json_data = json_decode($raw_input, true);

$doc_id = 0;
$dept_id = '';
$status = '';
$mark_all = false;

if (is_array($json_data)) {
    $doc_id = (int)($json_data['document_id'] ?? 0);
    $dept_id = trim((string)($json_data['department_id'] ?? ''));
    $status = trim((string)($json_data['status'] ?? ''));
    $mark_all = !empty($json_data['mark_all']);
} else {
    $doc_id = (int)($_POST['document_id'] ?? 0);
    $dept_id = trim((string)($_POST['department_id'] ?? ''));
    $status = trim((string)($_POST['status'] ?? ''));
    $mark_all = !empty($_POST['mark_all']);
}

// Validate status
$valid_statuses = ['pending', 'done'];
if (!in_array($status, $valid_statuses, true)) {
    echo json_encode(['success' => false, 'message' => 'دۆخی دیاریکراو نادروستە.']);
    exit();
}

if ($doc_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'نووسراوی دیاریکراو نەدۆزرایەوە.']);
    exit();
}

// Verify document exists
$stmt_doc = $conn->prepare("SELECT id, sender_id, target_departments FROM unit_documents WHERE id = ?");
$stmt_doc->bind_param("i", $doc_id);
$stmt_doc->execute();
$res_doc = $stmt_doc->get_result();
$doc = $res_doc->fetch_assoc();
$stmt_doc->close();

if (!$doc) {
    echo json_encode(['success' => false, 'message' => 'نووسراوەکە لە سیستەمدا بوونی نییە.']);
    exit();
}

$target_depts = json_decode($doc['target_departments'], true);
if (!is_array($target_depts)) {
    $target_depts = [];
}
$target_depts_str = array_map('strval', $target_depts);

// Check user permissions
$is_admin = ($role_id == 8);
$is_sender = ($doc['sender_id'] == $user_id);
$user_depts = [];

// Fetch departments for user
$stmt_head = $conn->prepare("SELECT department_id FROM department WHERE head_user_id = ?");
if ($stmt_head) {
    $stmt_head->bind_param("i", $user_id);
    $stmt_head->execute();
    $res_h = $stmt_head->get_result();
    while ($r = $res_h->fetch_assoc()) {
        $user_depts[] = (string)$r['department_id'];
    }
    $stmt_head->close();
}

// Teachers
$res_t = $conn->query("SHOW COLUMNS FROM teachers LIKE 'department_id'");
if ($res_t && $res_t->num_rows > 0) {
    $stmt_t = $conn->prepare("SELECT department_id FROM teachers WHERE user_id = ?");
    if ($stmt_t) {
        $stmt_t->bind_param("i", $user_id);
        $stmt_t->execute();
        $res_t_res = $stmt_t->get_result();
        while ($r = $res_t_res->fetch_assoc()) {
            if (!empty($r['department_id'])) $user_depts[] = (string)$r['department_id'];
        }
        $stmt_t->close();
    }
}

// Students
$res_s = $conn->query("SHOW COLUMNS FROM students LIKE 'department_id'");
if ($res_s && $res_s->num_rows > 0) {
    $stmt_s = $conn->prepare("SELECT department_id FROM students WHERE user_id = ?");
    if ($stmt_s) {
        $stmt_s->bind_param("i", $user_id);
        $stmt_s->execute();
        $res_s_res = $stmt_s->get_result();
        while ($r = $res_s_res->fetch_assoc()) {
            if (!empty($r['department_id'])) $user_depts[] = (string)$r['department_id'];
        }
        $stmt_s->close();
    }
}

$user_depts = array_unique($user_depts);

// Handle 'mark_all' for admin/sender
if ($mark_all) {
    if (!$is_admin && !$is_sender) {
        echo json_encode(['success' => false, 'message' => 'تەنها نێرەر یان سەرپەرشتیار دەتوانێت دۆخی هەموو بەشەکان بگۆڕێت.']);
        exit();
    }

    $stmt_ins = $conn->prepare("INSERT INTO unit_document_status (document_id, department_id, status, updated_by) 
                                VALUES (?, ?, ?, ?) 
                                ON DUPLICATE KEY UPDATE status = VALUES(status), updated_by = VALUES(updated_by)");
    foreach ($target_depts_str as $tid) {
        $stmt_ins->bind_param("issi", $doc_id, $tid, $status, $user_id);
        $stmt_ins->execute();
    }
    $stmt_ins->close();

    echo json_encode([
        'success' => true,
        'message' => ($status === 'done' ? 'دۆخی هەموو بەشەکان بە سەرکەوتوویی کرا بە تەواوکراو.' : 'دۆخی هەموو بەشەکان بە سەرکەوتوویی کرا بە چاوەڕوانکراو.'),
        'status' => $status,
        'document_id' => $doc_id
    ]);
    exit();
}

// Single department update
if (empty($dept_id)) {
    // If no department specified, pick the user's matching target department or first target
    if (!empty($user_depts)) {
        $common = array_intersect($user_depts, $target_depts_str);
        if (!empty($common)) {
            $dept_id = reset($common);
        } else {
            $dept_id = reset($user_depts);
        }
    } elseif ($is_admin) {
        $dept_id = in_array('admin', $target_depts_str) ? 'admin' : (reset($target_depts_str) ?: 'admin');
    }
}

// Permission check for single department
$has_perm = false;
if ($is_admin || $is_sender) {
    $has_perm = true;
} elseif (!empty($dept_id) && in_array($dept_id, $user_depts)) {
    $has_perm = true;
} elseif (empty($dept_id) && !empty(array_intersect($user_depts, $target_depts_str))) {
    $has_perm = true;
    $dept_id = reset($user_depts);
}

if (!$has_perm) {
    echo json_encode(['success' => false, 'message' => 'دەسەڵاتی گۆڕینی دۆخی ئەم بەشەت نییە.']);
    exit();
}

// Insert or update status
$stmt_up = $conn->prepare("INSERT INTO unit_document_status (document_id, department_id, status, updated_by) 
                           VALUES (?, ?, ?, ?) 
                           ON DUPLICATE KEY UPDATE status = VALUES(status), updated_by = VALUES(updated_by)");
$stmt_up->bind_param("issi", $doc_id, $dept_id, $status, $user_id);
$success = $stmt_up->execute();
$stmt_up->close();

if ($success) {
    $status_label = ($status === 'done') ? 'تەواوکراوە' : 'لە چاوەڕوانیدایە';
    echo json_encode([
        'success' => true,
        'message' => 'دۆخی نووسراوەکە گۆڕدرا بۆ: ' . $status_label,
        'status' => $status,
        'status_label' => $status_label,
        'document_id' => $doc_id,
        'department_id' => $dept_id
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'هەڵەیەک لە نوێکردنەوەی دۆخدا ڕوویدا: ' . $conn->error]);
}
