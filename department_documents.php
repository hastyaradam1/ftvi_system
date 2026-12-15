<?php
// Start session
session_start();

// Include database connection
include 'db_connection.php';

// Authentication check
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role_id = (int) ($_SESSION['role_id'] ?? 0);

// Auto-create tables if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `unit_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `sender_id` int(11) NOT NULL,
  `document_type` enum('نووسراوی فەرمی','ڕێنمایی','ئاگاداری') NOT NULL,
  `doc_number` varchar(100) DEFAULT NULL,
  `issue_date` date DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `file_path` varchar(255) NOT NULL,
  `target_departments` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

// Safe migration for existing unit_documents tables
$col_chk1 = $conn->query("SHOW COLUMNS FROM `unit_documents` LIKE 'doc_number'");
if ($col_chk1 && $col_chk1->num_rows == 0) {
    $conn->query("ALTER TABLE `unit_documents` ADD COLUMN `doc_number` varchar(100) NULL AFTER `document_type`");
}
$col_chk2 = $conn->query("SHOW COLUMNS FROM `unit_documents` LIKE 'issue_date'");
if ($col_chk2 && $col_chk2->num_rows == 0) {
    $conn->query("ALTER TABLE `unit_documents` ADD COLUMN `issue_date` date NULL AFTER `doc_number`");
}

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

// Check user roles & department head status
$is_admin = ($role_id == 8 || $role_id == 1);
$is_dept_head = false;
$headed_departments = [];
$headed_dept_ids = [];
$user_all_depts = [];

$stmt_head = $conn->prepare("SELECT department_id, department_name FROM department WHERE head_user_id = ?");
if ($stmt_head) {
    $stmt_head->bind_param("i", $user_id);
    $stmt_head->execute();
    $res_head = $stmt_head->get_result();
    while ($hr = $res_head->fetch_assoc()) {
        $is_dept_head = true;
        $headed_departments[] = $hr;
        $headed_dept_ids[] = (string) $hr['department_id'];
        $user_all_depts[] = (string) $hr['department_id'];
    }
    $stmt_head->close();
}

// Check if teacher
$res_t = $conn->query("SHOW COLUMNS FROM teachers LIKE 'department_id'");
if ($res_t && $res_t->num_rows > 0) {
    $stmt_t = $conn->prepare("SELECT department_id FROM teachers WHERE user_id = ?");
    if ($stmt_t) {
        $stmt_t->bind_param("i", $user_id);
        $stmt_t->execute();
        $res_t_res = $stmt_t->get_result();
        while ($r = $res_t_res->fetch_assoc()) {
            if (!empty($r['department_id'])) {
                $user_all_depts[] = (string) $r['department_id'];
            }
        }
        $stmt_t->close();
    }
}
$user_all_depts = array_values(array_unique($user_all_depts));

// Targets to exclude (the sender's own department or administrative role)
$user_excluded_targets = array_map('strval', $user_all_depts);
if ($is_admin) {
    $user_excluded_targets[] = 'admin';
}
$user_excluded_targets = array_values(array_unique($user_excluded_targets));

// Can this user send/manage outgoing documents? (Admins and Department Heads)
$can_create_outgoing = ($is_admin || $is_dept_head);

// Fetch all departments for targets & mapping
$dept_map = [
    'admin' => 'بەشی کارگێڕی (Administration)'
];
$all_departments = [];
$res_dept = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
if ($res_dept) {
    while ($r = $res_dept->fetch_assoc()) {
        $dept_map[(string) $r['department_id']] = $r['department_name'];
        $all_departments[] = $r;
    }
}

// Fetch users for sender mapping
$user_map = [];
$res_u = $conn->query("SELECT u.user_id, u.username, t.full_name FROM users u LEFT JOIN teachers t ON u.user_id = t.user_id");
if ($res_u) {
    while ($u = $res_u->fetch_assoc()) {
        $user_map[$u['user_id']] = !empty($u['full_name']) ? $u['full_name'] : $u['username'];
    }
}

$error = "";
$success_msg = "";

// ----------------------------------------------------
// CRUD: 1. CREATE OUTGOING DOCUMENT
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_create'])) {
    if (!$can_create_outgoing) {
        $error = "دەسەڵاتی ناردنی نووسراوت نییە.";
    } else {
        $title = trim($_POST['title'] ?? '');
        $doc_number = trim($_POST['doc_number'] ?? '');
        $issue_date = trim($_POST['issue_date'] ?? '');
        if (empty($issue_date)) {
            $issue_date = date('Y-m-d');
        }
        $document_type = trim($_POST['document_type'] ?? '');
        $targets = isset($_POST['target_departments']) && is_array($_POST['target_departments']) ? $_POST['target_departments'] : [];
        $send_to_all = isset($_POST['send_to_all']) && $_POST['send_to_all'] == '1';

        $valid_types = ['نووسراوی فەرمی', 'ڕێنمایی', 'ئاگاداری'];

        if ($send_to_all) {
            $targets = [];
            if (!in_array('admin', $user_excluded_targets)) {
                $targets[] = 'admin';
            }
            foreach ($all_departments as $d) {
                if (!in_array((string) $d['department_id'], $user_excluded_targets)) {
                    $targets[] = (string) $d['department_id'];
                }
            }
        } else {
            $targets = array_values(array_filter($targets, function ($t) use ($user_excluded_targets) {
                return !in_array((string) $t, $user_excluded_targets);
            }));
        }
        $targets = array_values(array_unique($targets));

        if (empty($title)) {
            $error = "تکایە ناونیشانی نووسراو بنووسە.";
        } elseif (empty($doc_number)) {
            $error = "تکایە ژمارەی نووسراو بنووسە.";
        } elseif (!in_array($document_type, $valid_types, true)) {
            $error = "تکایە جۆری نووسراو بە دروستی هەڵبژێرە.";
        } elseif (empty($targets)) {
            $error = "تکایە لانیکەم یەک بەشی وەرگر هەڵبژێرە (جگە لە بەشی خۆت).";
        } elseif (!isset($_FILES['document_file']) || $_FILES['document_file']['error'] !== UPLOAD_ERR_OK) {
            $error = "تکایە فایلێکی دروست بۆ هاوپێچکردن دیاری بکە.";
        } else {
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
            $max_size = 2 * 1024 * 1024; // 2MB

            if ($_FILES['document_file']['size'] > $max_size) {
                $error = "قەبارەی فایلەکە نابێت لە ۲ مێگابایت (2MB) زیاتر بێت.";
            } elseif (!in_array(strtolower($orig_ext), $allowed_exts)) {
                $error = "جۆری ئەم فایلە ڕێگەپێنەدراوە. تەنها فۆرماتەکانی PDF, Word, Excel, Images, ZIP ڕێگەپێدراون.";
            } else {
                if (move_uploaded_file($_FILES["document_file"]["tmp_name"], $target_file)) {
                    $stmt = $conn->prepare("INSERT INTO unit_documents (sender_id, document_type, doc_number, issue_date, title, file_path, target_departments) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param("issssss", $user_id, $document_type, $doc_number, $issue_date, $title, $target_file, $target_json);
                    if ($stmt->execute()) {
                        $new_doc_id = $conn->insert_id;
                        $stmt->close();

                        // Seed initial pending status for target departments
                        $stmt_st = $conn->prepare("INSERT INTO unit_document_status (document_id, department_id, status, updated_by) VALUES (?, ?, 'pending', ?)");
                        if ($stmt_st) {
                            foreach ($targets as $tid) {
                                $tid_str = (string) $tid;
                                $stmt_st->bind_param("isi", $new_doc_id, $tid_str, $user_id);
                                $stmt_st->execute();
                            }
                            $stmt_st->close();
                        }

                        header("Location: department_documents.php?tab=outgoing&msg=uploaded");
                        exit();
                    } else {
                        $error = "هەڵەی تۆمارکردن لە داتابەیس: " . $conn->error;
                        $stmt->close();
                    }
                } else {
                    $error = "کێشەیەک لە بارکردنی فایلەکە ڕوویدا.";
                }
            }
        }
    }
}

// ----------------------------------------------------
// CRUD: 2. UPDATE / EDIT OUTGOING DOCUMENT
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action_edit'])) {
    $edit_id = (int) ($_POST['document_id'] ?? 0);
    $title = trim($_POST['title'] ?? '');
    $doc_number = trim($_POST['doc_number'] ?? '');
    $issue_date = trim($_POST['issue_date'] ?? '');
    if (empty($issue_date)) {
        $issue_date = date('Y-m-d');
    }
    $document_type = trim($_POST['document_type'] ?? '');
    $targets = isset($_POST['target_departments']) && is_array($_POST['target_departments']) ? $_POST['target_departments'] : [];
    $send_to_all = isset($_POST['send_to_all']) && $_POST['send_to_all'] == '1';

    $valid_types = ['نووسراوی فەرمی', 'ڕێنمایی', 'ئاگاداری'];

    // Verify document exists and user is owner/admin
    $stmt_chk = $conn->prepare("SELECT id, sender_id, file_path FROM unit_documents WHERE id = ?");
    $stmt_chk->bind_param("i", $edit_id);
    $stmt_chk->execute();
    $existing_doc = $stmt_chk->get_result()->fetch_assoc();
    $stmt_chk->close();

    if ($send_to_all) {
        $targets = [];
        if (!in_array('admin', $user_excluded_targets)) {
            $targets[] = 'admin';
        }
        foreach ($all_departments as $d) {
            if (!in_array((string) $d['department_id'], $user_excluded_targets)) {
                $targets[] = (string) $d['department_id'];
            }
        }
    } else {
        $targets = array_values(array_filter($targets, function ($t) use ($user_excluded_targets) {
            return !in_array((string) $t, $user_excluded_targets);
        }));
    }
    $targets = array_values(array_unique($targets));

    if (!$existing_doc) {
        $error = "نووسراوی داواکراو نەدۆزرایەوە.";
    } elseif (!$is_admin && $existing_doc['sender_id'] != $user_id) {
        $error = "دەسەڵاتی دەستکاریکردنی ئەم نووسراوەت نییە.";
    } elseif (empty($title)) {
        $error = "تکایە ناونیشانی نووسراو بنووسە.";
    } elseif (empty($doc_number)) {
        $error = "تکایە ژمارەی نووسراو بنووسە.";
    } elseif (!in_array($document_type, $valid_types, true)) {
        $error = "تکایە جۆری نووسراو بە دروستی دیاری بکە.";
    } elseif (empty($targets)) {
        $error = "تکایە لانیکەم یەک بەشی وەرگر هەڵبژێرە (جگە لە بەشی خۆت).";
    } else {
        $target_json = json_encode($targets, JSON_UNESCAPED_UNICODE);
        $final_file_path = $existing_doc['file_path'];

        // If replacing file
        if (isset($_FILES['document_file']) && $_FILES['document_file']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'unit_documents/';
            $orig_ext = pathinfo($_FILES["document_file"]["name"], PATHINFO_EXTENSION);
            $clean_basename = preg_replace("/[^a-zA-Z0-9_-]/", "_", pathinfo($_FILES["document_file"]["name"], PATHINFO_FILENAME));
            $file_name = time() . '_' . substr($clean_basename, 0, 30) . '.' . strtolower($orig_ext);
            $target_file = $upload_dir . $file_name;

            $allowed_exts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'zip', 'rar', '7z'];
            $max_size = 2 * 1024 * 1024; // 2MB

            if ($_FILES['document_file']['size'] > $max_size) {
                $error = "قەبارەی فایلەکە نابێت لە ۲ مێگابایت (2MB) زیاتر بێت.";
            } elseif (!in_array(strtolower($orig_ext), $allowed_exts)) {
                $error = "جۆری ئەم فایلە ڕێگەپێنەدراوە.";
            } else {
                if (move_uploaded_file($_FILES["document_file"]["tmp_name"], $target_file)) {
                    if (!empty($existing_doc['file_path']) && file_exists($existing_doc['file_path'])) {
                        @unlink($existing_doc['file_path']);
                    }
                    $final_file_path = $target_file;
                } else {
                    $error = "کێشەیەک لە بارکردنی فایلە نوێیەکە ڕوویدا.";
                }
            }
        }

        if (empty($error)) {
            $stmt_up = $conn->prepare("UPDATE unit_documents SET document_type = ?, doc_number = ?, issue_date = ?, title = ?, file_path = ?, target_departments = ? WHERE id = ?");
            $stmt_up->bind_param("ssssssi", $document_type, $doc_number, $issue_date, $title, $final_file_path, $target_json, $edit_id);
            if ($stmt_up->execute()) {
                $stmt_up->close();

                // Ensure new target departments exist in unit_document_status
                $stmt_st = $conn->prepare("INSERT INTO unit_document_status (document_id, department_id, status, updated_by) VALUES (?, ?, 'pending', ?) ON DUPLICATE KEY UPDATE id=id");
                if ($stmt_st) {
                    foreach ($targets as $tid) {
                        $tid_str = (string) $tid;
                        $stmt_st->bind_param("isi", $edit_id, $tid_str, $user_id);
                        $stmt_st->execute();
                    }
                    $stmt_st->close();
                }

                header("Location: department_documents.php?tab=outgoing&msg=updated");
                exit();
            } else {
                $error = "هەڵەی داتابەیس لە دەستکاریکردندا: " . $conn->error;
                $stmt_up->close();
            }
        }
    }
}

// ----------------------------------------------------
// CRUD: 3. DELETE OUTGOING DOCUMENT
// ----------------------------------------------------
if (isset($_GET['delete'])) {
    $del_id = (int) $_GET['delete'];

    $stmt = $conn->prepare("SELECT sender_id, file_path FROM unit_documents WHERE id = ?");
    $stmt->bind_param("i", $del_id);
    $stmt->execute();
    $doc_to_del = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($doc_to_del) {
        if (!$is_admin && $doc_to_del['sender_id'] != $user_id) {
            $error = "دەسەڵاتی سڕینەوەی ئەم نووسراوەت نییە.";
        } else {
            if (!empty($doc_to_del['file_path']) && file_exists($doc_to_del['file_path'])) {
                @unlink($doc_to_del['file_path']);
            }

            $stmt2 = $conn->prepare("DELETE FROM unit_documents WHERE id = ?");
            $stmt2->bind_param("i", $del_id);
            $stmt2->execute();
            $stmt2->close();

            $stmt3 = $conn->prepare("DELETE FROM unit_document_status WHERE document_id = ?");
            $stmt3->bind_param("i", $del_id);
            $stmt3->execute();
            $stmt3->close();

            header("Location: department_documents.php?tab=outgoing&msg=deleted");
            exit();
        }
    }
}

// ----------------------------------------------------
// FETCH ALL STATUSES MAP
// ----------------------------------------------------
$statuses_map = [];
$res_statuses = $conn->query("SELECT document_id, department_id, status, updated_at, updated_by FROM unit_document_status");
if ($res_statuses) {
    while ($st = $res_statuses->fetch_assoc()) {
        $statuses_map[$st['document_id']][$st['department_id']] = $st;
    }
}

// ----------------------------------------------------
// FETCH INCOMING DOCUMENTS (نووسراوی هاتوو)
// ----------------------------------------------------
$incoming_docs = [];
$incoming_official = 0;
$incoming_guidelines = 0;
$incoming_notices = 0;
$incoming_done_count = 0;
$incoming_pending_count = 0;

$res_in = $conn->query("SELECT * FROM unit_documents ORDER BY created_at DESC");
if ($res_in) {
    while ($r = $res_in->fetch_assoc()) {
        // Exclude documents sent by the current user from incoming list
        if ((int)$r['sender_id'] === $user_id) {
            continue;
        }

        $targets = json_decode($r['target_departments'], true);
        if (!is_array($targets))
            $targets = [];
        $str_targets = array_map('strval', $targets);

        $is_incoming_for_user = false;

        // If admin, or target has user's departments or 'all', or is targeted to 'admin' and user is admin
        if ($is_admin) {
            $is_incoming_for_user = true;
        } elseif (in_array('all', $str_targets)) {
            $is_incoming_for_user = true;
        } else {
            $intersect = array_intersect($user_all_depts, $str_targets);
            if (!empty($intersect)) {
                $is_incoming_for_user = true;
            }
        }

        if ($is_incoming_for_user) {
            // Find current status for user's department
            $my_dept_id = '';
            $my_status = 'pending';
            $my_updated_at = '';

            if (!empty($user_all_depts)) {
                $intersect = array_intersect($user_all_depts, $str_targets);
                $my_dept_id = !empty($intersect) ? reset($intersect) : reset($user_all_depts);
            } elseif ($is_admin) {
                $my_dept_id = in_array('admin', $str_targets) ? 'admin' : (reset($str_targets) ?: 'admin');
            }

            if (!empty($my_dept_id) && isset($statuses_map[$r['id']][$my_dept_id])) {
                $my_status = $statuses_map[$r['id']][$my_dept_id]['status'] ?? 'pending';
                $raw_up = $statuses_map[$r['id']][$my_dept_id]['updated_at'] ?? '';
                $my_updated_at = !empty($raw_up) ? date('Y-m-d h:i:s A', strtotime($raw_up)) : '';
            }

            $r['my_dept_id'] = $my_dept_id;
            $r['my_status'] = $my_status;
            $r['my_updated_at'] = $my_updated_at;
            $r['sender_name'] = $user_map[$r['sender_id']] ?? 'بەڕێوەبەرایەتی کارگێڕی';

            $incoming_docs[] = $r;

            if ($r['document_type'] === 'نووسراوی فەرمی')
                $incoming_official++;
            elseif ($r['document_type'] === 'ڕێنمایی')
                $incoming_guidelines++;
            elseif ($r['document_type'] === 'ئاگاداری')
                $incoming_notices++;

            if ($my_status === 'done') {
                $incoming_done_count++;
            } else {
                $incoming_pending_count++;
            }
        }
    }
}

// ----------------------------------------------------
// FETCH OUTGOING DOCUMENTS (نووسراوی ڕۆیشتوو)
// ----------------------------------------------------
$outgoing_docs = [];
$outgoing_official = 0;
$outgoing_guidelines = 0;
$outgoing_notices = 0;

$out_query = $is_admin
    ? "SELECT * FROM unit_documents ORDER BY created_at DESC"
    : "SELECT * FROM unit_documents WHERE sender_id = " . $user_id . " ORDER BY created_at DESC";

$res_out = $conn->query($out_query);
if ($res_out) {
    while ($r = $res_out->fetch_assoc()) {
        $targs = json_decode($r['target_departments'], true);
        if (!is_array($targs))
            $targs = [];
        $targs_str = array_map('strval', $targs);

        $dept_details = [];
        $done_count = 0;
        $total_targets = count($targs_str);

        foreach ($targs_str as $tid) {
            $dname = $dept_map[$tid] ?? ('بەشی #' . $tid);
            $st_val = $statuses_map[$r['id']][$tid]['status'] ?? 'pending';
            $raw_up_at = $statuses_map[$r['id']][$tid]['updated_at'] ?? '';
            $up_at = !empty($raw_up_at) ? date('Y-m-d h:i:s A', strtotime($raw_up_at)) : '';
            if ($st_val === 'done') {
                $done_count++;
            }
            $dept_details[] = [
                'department_id' => $tid,
                'department_name' => $dname,
                'status' => $st_val,
                'updated_at' => $up_at
            ];
        }

        $r['dept_details'] = $dept_details;
        $r['done_count'] = $done_count;
        $r['total_targets'] = $total_targets;
        $r['sender_name'] = $user_map[$r['sender_id']] ?? 'بەڕێوەبەرایەتی';

        $outgoing_docs[] = $r;

        if ($r['document_type'] === 'نووسراوی فەرمی')
            $outgoing_official++;
        elseif ($r['document_type'] === 'ڕێنمایی')
            $outgoing_guidelines++;
        elseif ($r['document_type'] === 'ئاگاداری')
            $outgoing_notices++;
    }
}

$active_tab = isset($_GET['tab']) && $_GET['tab'] === 'outgoing' ? 'outgoing' : 'incoming';

include 'header.php';
include 'navbar.php';
?>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link
    href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap"
    rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    :root {
        --font-kurdish: 'Vazirmatn', system-ui, -apple-system, sans-serif;
        --color-primary: #4f46e5;
        --color-primary-dark: #3730a3;
        --color-primary-light: #eef2ff;
        --color-success: #16a34a;
        --color-success-bg: #dcfce7;
        --color-warning: #d97706;
        --color-warning-bg: #fef3c7;
        --color-danger: #dc2626;
        --color-danger-bg: #fee2e2;
        --color-slate-50: #f8fafc;
        --color-slate-100: #f1f5f9;
        --color-slate-200: #e2e8f0;
        --color-slate-300: #cbd5e1;
        --color-slate-400: #94a3b8;
        --color-slate-600: #475569;
        --color-slate-700: #334155;
        --color-slate-800: #1e293b;
        --color-slate-900: #0f172a;
        --radius-sm: 8px;
        --radius-md: 14px;
        --radius-lg: 20px;
        --shadow-subtle: 0 1px 3px rgba(0, 0, 0, 0.05), 0 1px 2px rgba(0, 0, 0, 0.03);
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
        --shadow-float: 0 20px 25px -5px rgba(0, 0, 0, 0.08), 0 8px 10px -6px rgba(0, 0, 0, 0.04);
    }

    body {
        font-family: var(--font-kurdish);
        background-color: #f4f6fb;
        color: var(--color-slate-800);
        direction: rtl;
        text-align: right;
    }

    .doc-hub-wrapper {
        max-width: 1440px;
        margin: 0 auto;
        padding: 24px 20px 80px;
    }

    /* Top Breadcrumb */
    .hub-breadcrumb {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.875rem;
        color: var(--color-slate-600);
        margin-bottom: 18px;
    }

    .hub-breadcrumb a {
        color: var(--color-slate-600);
        text-decoration: none;
        transition: color 0.15s ease;
    }

    .hub-breadcrumb a:hover {
        color: var(--color-primary);
    }

    /* Header Banner */
    .hub-header {
        background: linear-gradient(135deg, #1e1b4b 0%, #312e81 50%, #4338ca 100%);
        border-radius: var(--radius-lg);
        padding: 32px 36px;
        color: #ffffff;
        margin-bottom: 28px;
        box-shadow: 0 12px 30px -10px rgba(49, 46, 129, 0.4);
        position: relative;
        overflow: hidden;
    }

    .hub-header::before {
        content: '';
        position: absolute;
        width: 350px;
        height: 350px;
        border-radius: 50%;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.12) 0%, rgba(255, 255, 255, 0) 70%);
        top: -100px;
        left: -100px;
        pointer-events: none;
    }

    .hub-header-flex {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 20px;
        position: relative;
        z-index: 2;
    }

    .hub-title {
        font-size: 1.85rem;
        font-weight: 800;
        margin: 0 0 6px 0;
        letter-spacing: -0.02em;
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .hub-title i {
        background: rgba(255, 255, 255, 0.18);
        padding: 10px;
        border-radius: 12px;
        font-size: 1.4rem;
    }

    .hub-subtitle {
        font-size: 0.95rem;
        color: rgba(255, 255, 255, 0.85);
        margin: 0;
        max-width: 650px;
        line-height: 1.6;
    }

    .btn-create-doc {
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
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        cursor: pointer;
        text-decoration: none;
    }

    .btn-create-doc:hover {
        transform: translateY(-2px);
        box-shadow: 0 12px 20px rgba(0, 0, 0, 0.2);
        background: #f8fafc;
        color: var(--color-primary);
    }

    .btn-back-admin {
        background: rgba(255, 255, 255, 0.14);
        color: #ffffff;
        font-weight: 700;
        font-size: 0.92rem;
        padding: 12px 22px;
        border-radius: var(--radius-md);
        border: 1px solid rgba(255, 255, 255, 0.3);
        display: inline-flex;
        align-items: center;
        gap: 8px;
        backdrop-filter: blur(8px);
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        cursor: pointer;
        text-decoration: none;
    }

    .btn-back-admin:hover {
        background: rgba(255, 255, 255, 0.28);
        color: #ffffff;
        transform: translateY(-2px);
        border-color: rgba(255, 255, 255, 0.5);
        box-shadow: 0 8px 16px rgba(0, 0, 0, 0.15);
    }

    /* Metric Cards */
    .metric-deck {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 16px;
        margin-bottom: 28px;
    }

    .metric-card {
        background: #ffffff;
        border-radius: var(--radius-md);
        padding: 18px 20px;
        border: 1px solid var(--color-slate-200);
        box-shadow: var(--shadow-subtle);
        display: flex;
        align-items: center;
        gap: 16px;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }

    .metric-card:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-card);
    }

    .metric-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
        flex-shrink: 0;
    }

    .icon-incoming-all {
        background: #e0e7ff;
        color: #4338ca;
    }

    .icon-incoming-done {
        background: #dcfce7;
        color: #15803d;
    }

    .icon-incoming-pending {
        background: #fef3c7;
        color: #b45309;
    }

    .icon-outgoing-all {
        background: #fae8ff;
        color: #86198f;
    }

    .metric-num {
        font-size: 1.6rem;
        font-weight: 800;
        line-height: 1.1;
        color: var(--color-slate-900);
    }

    .metric-lbl {
        font-size: 0.82rem;
        font-weight: 600;
        color: var(--color-slate-600);
        margin-top: 2px;
    }

    /* Tabs Styling */
    .tab-nav-container {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px;
        border-bottom: 2px solid var(--color-slate-200);
        margin-bottom: 24px;
        padding-bottom: 4px;
    }

    .tab-pills {
        display: flex;
        gap: 10px;
    }

    .tab-pill-btn {
        background: transparent;
        border: none;
        font-family: var(--font-kurdish);
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--color-slate-600);
        padding: 12px 22px;
        border-radius: 12px 12px 0 0;
        display: inline-flex;
        align-items: center;
        gap: 10px;
        cursor: pointer;
        position: relative;
        transition: all 0.2s ease;
        text-decoration: none;
    }

    .tab-pill-btn:hover {
        color: var(--color-primary);
        background: rgba(79, 70, 229, 0.05);
    }

    .tab-pill-btn.active {
        color: var(--color-primary);
        background: #ffffff;
        box-shadow: 0 -3px 10px rgba(0, 0, 0, 0.03);
    }

    .tab-pill-btn.active::after {
        content: '';
        position: absolute;
        bottom: -6px;
        left: 0;
        right: 0;
        height: 3.5px;
        background: var(--color-primary);
        border-radius: 4px 4px 0 0;
    }

    .tab-count-badge {
        font-size: 0.78rem;
        font-weight: 800;
        padding: 2px 8px;
        border-radius: 20px;
        background: var(--color-slate-100);
        color: var(--color-slate-700);
    }

    .tab-pill-btn.active .tab-count-badge {
        background: var(--color-primary-light);
        color: var(--color-primary);
    }

    .badge-alert-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #f59e0b;
        display: inline-block;
    }

    /* Filter & Search Bar */
    .filter-bar {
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

    .search-wrap {
        position: relative;
        flex: 1 1 280px;
    }

    .search-wrap i {
        position: absolute;
        right: 14px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--color-slate-400);
        font-size: 0.95rem;
    }

    .search-input {
        width: 100%;
        padding: 10px 42px 10px 16px;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.9rem;
        font-family: var(--font-kurdish);
        outline: none;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .search-input:focus {
        border-color: var(--color-primary);
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
    }

    .filter-group {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .filter-select {
        padding: 9px 34px 9px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.88rem;
        font-family: var(--font-kurdish);
        background-color: #ffffff;
        color: var(--color-slate-700);
        outline: none;
        cursor: pointer;
    }

    .filter-select:focus {
        border-color: var(--color-primary);
    }

    /* Document Card / Table Elements */
    .docs-table-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-md);
        box-shadow: var(--shadow-subtle);
        overflow: hidden;
    }

    .doc-item-row {
        padding: 20px 24px;
        border-bottom: 1px solid var(--color-slate-100);
        display: grid;
        grid-template-columns: auto 1fr auto auto;
        align-items: center;
        gap: 20px;
        transition: background 0.15s ease;
    }

    .doc-item-row:last-child {
        border-bottom: none;
    }

    .doc-item-row:hover {
        background: var(--color-slate-50);
    }

    .doc-type-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }

    .type-official {
        background: #e0f2fe;
        color: #0284c7;
    }

    .type-guideline {
        background: #fef3c7;
        color: #d97706;
    }

    .type-notice {
        background: #f3e8ff;
        color: #9333ea;
    }

    .doc-main-info {
        min-width: 0;
    }

    .doc-title-text {
        font-size: 1.08rem;
        font-weight: 700;
        color: var(--color-slate-900);
        margin: 0 0 6px 0;
        word-break: break-word;
    }

    .doc-meta-tags {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
        font-size: 0.83rem;
        color: var(--color-slate-600);
    }

    .meta-tag {
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }

    .doc-num-tag {
        background: #f1f5f9;
        border: 1px solid #e2e8f0;
        padding: 2px 8px;
        border-radius: 6px;
        font-weight: 700;
        color: var(--color-slate-800);
        font-size: 0.8rem;
    }

    .doc-date-tag {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        padding: 2px 8px;
        border-radius: 6px;
        color: var(--color-slate-700);
        font-size: 0.8rem;
    }

    .type-badge-pill {
        font-size: 0.75rem;
        font-weight: 700;
        padding: 2px 10px;
        border-radius: 20px;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }

    .type-badge-pill.official {
        background: #e0f2fe;
        color: #0369a1;
    }

    .type-badge-pill.guideline {
        background: #fef3c7;
        color: #b45309;
    }

    .type-badge-pill.notice {
        background: #f3e8ff;
        color: #7e22ce;
    }

    /* Recipient Badges & Status */
    .recipients-wrap {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        max-width: 320px;
    }

    .dept-badge {
        font-size: 0.72rem;
        font-weight: 600;
        padding: 3px 8px;
        border-radius: 6px;
        background: var(--color-slate-100);
        color: var(--color-slate-700);
        border: 1px solid var(--color-slate-200);
        white-space: nowrap;
    }

    /* Outgoing Completion Progress */
    .progress-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 700;
        cursor: pointer;
        transition: all 0.15s ease;
        border: 1px solid transparent;
    }

    .progress-pill.all-done {
        background: var(--color-success-bg);
        color: #15803d;
        border-color: #bbf7d0;
    }

    .progress-pill.has-pending {
        background: var(--color-warning-bg);
        color: #92400e;
        border-color: #fde68a;
    }

    .progress-pill:hover {
        transform: scale(1.03);
    }

    /* Incoming Status Toggle Button */
    .status-toggle-btn {
        border: none;
        padding: 8px 16px;
        border-radius: 20px;
        font-size: 0.84rem;
        font-weight: 700;
        font-family: var(--font-kurdish);
        display: inline-flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    }

    .status-toggle-btn.is-done {
        background: var(--color-success-bg);
        color: #15803d;
        border: 1.5px solid #86efac;
    }

    .status-toggle-btn.is-done:hover {
        background: #bbf7d0;
        box-shadow: 0 4px 10px rgba(22, 163, 74, 0.15);
    }

    .status-toggle-btn.is-pending {
        background: var(--color-warning-bg);
        color: #b45309;
        border: 1.5px solid #fde68a;
    }

    .status-toggle-btn.is-pending:hover {
        background: #fde68a;
        box-shadow: 0 4px 10px rgba(217, 119, 6, 0.15);
    }

    /* Actions Buttons */
    .action-btn-group {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .action-btn {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        border: 1px solid var(--color-slate-200);
        background: #ffffff;
        color: var(--color-slate-700);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.95rem;
        cursor: pointer;
        text-decoration: none;
        transition: all 0.15s ease;
    }

    .action-btn:hover {
        background: var(--color-slate-100);
        color: var(--color-slate-900);
    }

    .action-btn.btn-view:hover {
        background: #e0e7ff;
        color: var(--color-primary);
        border-color: #c7d2fe;
    }

    .action-btn.btn-edit:hover {
        background: #fef3c7;
        color: #b45309;
        border-color: #fde68a;
    }

    .action-btn.btn-delete:hover {
        background: #fee2e2;
        color: #dc2626;
        border-color: #fca5a5;
    }

    /* Empty States */
    .empty-box {
        text-align: center;
        padding: 60px 20px;
        color: var(--color-slate-400);
    }

    .empty-box>i {
        font-size: 3.5rem;
        margin-bottom: 16px;
        color: var(--color-slate-300);
        display: inline-block;
    }

    .empty-box h4 {
        font-size: 1.2rem;
        font-weight: 700;
        color: var(--color-slate-700);
        margin-bottom: 6px;
    }

    /* Modal Kurdish Styles */
    .modal-kurdish {
        direction: rtl;
        text-align: right;
        font-family: var(--font-kurdish);
    }

    .modal-kurdish .modal-content {
        border-radius: var(--radius-lg);
        border: 1px solid var(--color-slate-200);
        box-shadow: var(--shadow-float);
    }

    .modal-kurdish .modal-header {
        border-bottom: 1px solid var(--color-slate-100);
        padding: 20px 24px;
    }

    .modal-kurdish .modal-title {
        font-weight: 800;
        font-size: 1.25rem;
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .modal-kurdish .modal-body {
        padding: 24px;
    }

    .modal-kurdish .modal-footer {
        border-top: 1px solid var(--color-slate-100);
        padding: 16px 24px;
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }

    .btn-close-left {
        margin: -0.5rem auto -0.5rem -0.5rem !important;
    }

    /* Delete Confirmation Modal Styles */
    .delete-icon-wrapper {
        width: 68px;
        height: 68px;
        border-radius: 50%;
        background-color: #fee2e2;
        color: #ef4444;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.75rem;
        box-shadow: 0 0 0 8px rgba(254, 226, 226, 0.4);
        animation: pulseDeleteWarning 2s infinite ease-in-out;
    }

    @keyframes pulseDeleteWarning {
        0%, 100% {
            box-shadow: 0 0 0 6px rgba(254, 226, 226, 0.5);
            transform: scale(1);
        }
        50% {
            box-shadow: 0 0 0 14px rgba(254, 226, 226, 0.18);
            transform: scale(1.03);
        }
    }

    .form-label-kurdish {
        font-size: 0.88rem;
        font-weight: 700;
        color: var(--color-slate-800);
        margin-bottom: 6px;
        display: block;
    }

    .form-control-kurdish {
        width: 100%;
        padding: 10px 14px;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-family: var(--font-kurdish);
        font-size: 0.92rem;
        outline: none;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .form-control-kurdish:focus {
        border-color: var(--color-primary);
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
    }

    /* Radio Cards in Modals */
    .radio-card-group {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 10px;
    }

    .radio-card-label {
        cursor: pointer;
        position: relative;
    }

    .radio-card-label input[type="radio"] {
        position: absolute;
        opacity: 0;
        width: 0;
        height: 0;
    }

    .radio-card-box {
        padding: 12px;
        border: 1.5px solid var(--color-slate-200);
        border-radius: var(--radius-sm);
        text-align: center;
        background: #ffffff;
        font-size: 0.85rem;
        font-weight: 700;
        color: var(--color-slate-700);
        transition: all 0.15s ease;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6px;
    }

    .radio-card-box i {
        font-size: 1.1rem;
    }

    .radio-card-label input[type="radio"]:checked+.radio-card-box {
        border-color: var(--color-primary);
        background: var(--color-primary-light);
        color: var(--color-primary);
    }

    /* Checkbox Department Selector */
    .dept-picker-box {
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        padding: 12px;
        max-height: 200px;
        overflow-y: auto;
        background: var(--color-slate-50);
    }

    .dept-checkbox-item {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 12px;
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: 8px;
        margin-bottom: 6px;
        font-size: 0.85rem;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.15s ease;
    }

    .dept-checkbox-item:hover {
        background: #f8fafc;
    }

    .dept-checkbox-item input[type="checkbox"],
    .dept-checkbox-item-input {
        width: 17px;
        height: 17px;
        margin: 0 !important;
        cursor: pointer;
        accent-color: var(--color-primary);
        flex-shrink: 0;
    }

    /* Toast Notification */
    .hub-toast {
        position: fixed;
        bottom: 24px;
        left: 24px;
        z-index: 99999;
        background: var(--color-slate-900);
        color: #ffffff;
        padding: 14px 20px;
        border-radius: var(--radius-md);
        font-family: var(--font-kurdish);
        font-size: 0.9rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 12px;
        box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.3);
        animation: toastIn 0.3s cubic-bezier(0.16, 1, 0.3, 1);
    }

    .hub-toast.toast-done {
        border-right: 4px solid #22c55e;
    }

    .hub-toast.toast-pending {
        border-right: 4px solid #f59e0b;
    }

    .hub-toast.toast-err {
        border-right: 4px solid #ef4444;
    }

    @keyframes toastIn {
        from {
            opacity: 0;
            transform: translateY(20px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    /* Compact Modern File Dropzone */
    .file-dropzone-wrapper {
        margin-bottom: 0.85rem;
    }

    .custom-file-dropzone {
        border: 1.5px dashed var(--color-slate-300);
        border-radius: var(--radius-sm);
        background: #f8fafc;
        padding: 10px 14px;
        position: relative;
        cursor: pointer;
        transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        overflow: hidden;
    }

    .custom-file-dropzone:hover {
        border-color: var(--color-primary);
        background: #f5f3ff;
    }

    .custom-file-dropzone.is-dragover {
        border-color: var(--color-primary);
        background: #eef2ff;
        transform: scale(1.005);
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
    }

    .custom-file-dropzone.is-invalid {
        border-color: var(--color-danger);
        background: #fef2f2;
    }

    .custom-file-dropzone input[type="file"] {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        opacity: 0;
        cursor: pointer;
        z-index: 5;
    }

    .dropzone-compact-content {
        display: flex;
        align-items: center;
        gap: 12px;
        pointer-events: none;
    }

    .dropzone-compact-icon {
        width: 38px;
        height: 38px;
        border-radius: 8px;
        background: #eef2ff;
        color: var(--color-primary);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.15rem;
        flex-shrink: 0;
        transition: transform 0.2s ease;
    }

    .custom-file-dropzone:hover .dropzone-compact-icon {
        transform: scale(1.08);
    }

    .dropzone-compact-text {
        flex: 1;
        min-width: 0;
        text-align: right;
    }

    .dropzone-compact-title {
        font-weight: 700;
        font-size: 0.85rem;
        color: var(--color-slate-800);
        line-height: 1.3;
    }

    .dropzone-compact-title .browse-link {
        color: var(--color-primary);
        text-decoration: underline;
        font-weight: 700;
    }

    .dropzone-compact-sub {
        font-size: 0.73rem;
        color: var(--color-slate-500);
        margin-top: 1px;
    }

    .dropzone-compact-btn {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        color: var(--color-slate-700);
        padding: 5px 12px;
        border-radius: 6px;
        font-size: 0.78rem;
        font-weight: 700;
        flex-shrink: 0;
        white-space: nowrap;
    }

    /* Selected File Preview Box (Compact) */
    .dropzone-preview-card {
        display: none;
        background: #ffffff;
        border: 1.5px solid #c7d2fe;
        border-radius: var(--radius-sm);
        padding: 8px 12px;
        box-shadow: 0 2px 8px rgba(79, 70, 229, 0.06);
        animation: fadeInScale 0.2s ease;
    }

    @keyframes fadeInScale {
        from {
            opacity: 0;
            transform: translateY(4px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .preview-card-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }

    .preview-file-icon {
        width: 36px;
        height: 36px;
        border-radius: 8px;
        background: #f1f5f9;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.15rem;
        flex-shrink: 0;
    }

    .preview-meta-info {
        flex: 1;
        min-width: 0;
        text-align: right;
    }

    .preview-file-name {
        font-size: 0.83rem;
        font-weight: 700;
        color: var(--color-slate-900);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        direction: ltr;
        text-align: right;
    }

    .preview-file-details {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-top: 1px;
        font-size: 0.73rem;
    }

    .preview-file-size {
        color: var(--color-slate-500);
        font-weight: 600;
    }

    .preview-status-pill {
        font-size: 0.68rem;
        font-weight: 700;
        padding: 1px 7px;
        border-radius: 10px;
    }

    .preview-status-pill.valid {
        background: #dcfce7;
        color: #15803d;
    }

    .preview-status-pill.invalid {
        background: #fee2e2;
        color: #b91c1c;
    }

    .btn-remove-file {
        background: #f8fafc;
        border: 1px solid var(--color-slate-200);
        color: var(--color-slate-600);
        border-radius: 6px;
        padding: 4px 10px;
        font-size: 0.75rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        flex-shrink: 0;
    }

    .btn-remove-file:hover {
        background: #fee2e2;
        border-color: #fca5a5;
        color: #dc2626;
    }

    .dropzone-error-msg {
        display: none;
        color: #dc2626;
        font-size: 0.78rem;
        font-weight: 600;
        margin-top: 4px;
    }

    /* ==========================================================================
       Comprehensive Responsive Design System
       ========================================================================== */

    /* Small Laptops & Large Tablets (max-width: 1200px) */
    @media (max-width: 1200px) {
        .doc-hub-wrapper {
            padding: 20px 16px 60px;
        }

        .hub-header {
            padding: 28px 30px;
        }

        .metric-deck {
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
        }
    }

    /* Tablets (max-width: 992px) */
    @media (max-width: 992px) {
        .hub-header {
            padding: 24px;
        }

        .hub-header-flex {
            flex-direction: column;
            align-items: stretch;
            gap: 18px;
        }

        .hub-header-flex > div:last-child {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        .btn-create-doc,
        .btn-back-admin {
            flex: 1 1 auto;
            justify-content: center;
        }

        .filter-bar {
            flex-direction: column;
            align-items: stretch;
            gap: 12px;
            padding: 14px 16px;
        }

        .search-wrap {
            flex: none;
            width: 100%;
        }

        .filter-group {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
        }

        .filter-select {
            width: 100%;
        }

        .doc-item-row {
            grid-template-columns: auto 1fr auto;
            gap: 16px;
        }
    }

    /* Small Tablets & Mobile Phones (max-width: 768px) */
    @media (max-width: 768px) {
        .doc-hub-wrapper {
            padding: 16px 12px 50px;
        }

        .hub-breadcrumb {
            font-size: 0.8rem;
            margin-bottom: 14px;
            overflow-x: auto;
            white-space: nowrap;
            padding-bottom: 4px;
            -webkit-overflow-scrolling: touch;
        }

        .hub-header {
            padding: 20px 16px;
            border-radius: var(--radius-md);
            margin-bottom: 20px;
        }

        .hub-title {
            font-size: 1.4rem;
            gap: 10px;
        }

        .hub-title i {
            padding: 8px;
            font-size: 1.15rem;
            border-radius: 10px;
        }

        .hub-subtitle {
            font-size: 0.88rem;
            line-height: 1.6;
        }

        .hub-header-flex > div:last-child {
            flex-direction: column;
            gap: 8px;
        }

        .btn-create-doc,
        .btn-back-admin {
            width: 100%;
            padding: 11px 16px;
            font-size: 0.9rem;
            justify-content: center;
        }

        /* Metric Deck (2 columns on mobile) */
        .metric-deck {
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
            margin-bottom: 20px;
        }

        .metric-card {
            padding: 14px 12px;
            gap: 10px;
            border-radius: var(--radius-sm);
        }

        .metric-icon {
            width: 40px;
            height: 40px;
            font-size: 1.15rem;
            border-radius: 10px;
        }

        .metric-num {
            font-size: 1.35rem;
        }

        .metric-lbl {
            font-size: 0.76rem;
        }

        /* Tabs on mobile */
        .tab-nav-container {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
        }

        .tab-pills {
            width: 100%;
            display: flex;
            gap: 6px;
            overflow-x: auto;
            padding-bottom: 4px;
            -webkit-overflow-scrolling: touch;
        }

        .tab-pill-btn {
            flex: 1 1 auto;
            justify-content: center;
            padding: 10px 14px;
            font-size: 0.92rem;
            white-space: nowrap;
        }

        /* Filter Controls on Mobile */
        .filter-bar {
            padding: 12px;
            gap: 10px;
            border-radius: var(--radius-sm);
        }

        .filter-group {
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
        }

        /* Document Item Rows on Mobile */
        .doc-item-row {
            grid-template-columns: 1fr;
            gap: 14px;
            padding: 16px 14px;
        }

        .doc-title-text {
            font-size: 1rem;
        }

        .doc-meta-tags {
            gap: 8px;
            font-size: 0.78rem;
        }

        .recipients-wrap {
            max-width: 100%;
        }

        .radio-card-group {
            grid-template-columns: 1fr;
        }

        /* Modals on Mobile */
        .modal-dialog {
            margin: 12px auto;
            max-width: calc(100% - 24px);
        }

        .modal-content {
            border-radius: var(--radius-md);
        }

        .modal-header {
            padding: 14px 16px;
        }

        .modal-title {
            font-size: 1.05rem;
        }

        .modal-body {
            padding: 16px 14px;
        }

        .modal-footer {
            padding: 12px 14px;
            flex-direction: column-reverse;
            gap: 8px;
        }

        .modal-footer > button,
        .modal-footer > a {
            width: 100%;
            margin: 0 !important;
        }

        /* Toast on mobile */
        .hub-toast {
            left: 12px;
            right: 12px;
            bottom: 16px;
            justify-content: center;
            font-size: 0.85rem;
            padding: 12px 16px;
        }
    }

    /* Extra Small Phones (max-width: 480px) */
    @media (max-width: 480px) {
        .filter-group {
            grid-template-columns: 1fr;
        }

        .metric-deck {
            grid-template-columns: repeat(2, 1fr);
            gap: 8px;
        }

        .metric-card {
            padding: 12px 10px;
            flex-direction: column;
            align-items: flex-start;
            gap: 8px;
        }

        .metric-num {
            font-size: 1.25rem;
        }

        .hub-title {
            font-size: 1.22rem;
        }
    }
</style>

<div class="doc-hub-wrapper">
    <!-- Breadcrumbs -->
    <div class="hub-breadcrumb">
        <?php if ($role_id == 8 || $role_id == 1): ?>
            <a href="admin_dashboard.php"><i class="fas fa-home ms-1"></i> داشبۆرد</a>
        <?php elseif ($role_id == 4): ?>
            <a href="supervisor_dashboard.php"><i class="fas fa-home ms-1"></i> داشبۆرد</a>
        <?php else: ?>
            <a href="teacher_dashboard.php"><i class="fas fa-home ms-1"></i> داشبۆرد</a>
        <?php endif; ?>
        <i class="fas fa-chevron-left text-muted" style="font-size: 0.7rem;"></i>
        <a href="administration.php"><i class="fas fa-building-columns ms-1"></i> بەشی کارگێڕی</a>
        <i class="fas fa-chevron-left text-muted" style="font-size: 0.7rem;"></i>
        <span class="fw-bold text-dark">بەڕێوەبردنی نووسراوەکان (هاتوو و ڕۆیشتوو)</span>
    </div>

    <!-- Header Banner -->
    <div class="hub-header">
        <div class="hub-header-flex">
            <div>
                <h1 class="hub-title">
                    <i class="fas fa-mail-bulk"></i>
                    بەڕێوەبردنی نووسراوەکانی بەش
                </h1>
                <p class="hub-subtitle">
                    پەنجەرەی سەرەکی بۆ بینین و بەدواداچوونی نووسراوی هاتوو لەگەڵ دروستکردن و بەڕێوەبردنی نووسراوی
                    ڕۆیشتوو بۆ بەشەکانی تر و بەڕێوەبەرایەتی.
                </p>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if ($can_create_outgoing): ?>
                    <button type="button" class="btn-create-doc" data-bs-toggle="modal" data-bs-target="#createDocModal">
                        <i class="fas fa-paper-plane text-primary"></i>
                        ناردنی نووسراوی نوێ
                    </button>
                <?php endif; ?>
                <a href="administration.php" class="btn-back-admin" title="گەڕانەوە بۆ بەشی کارگێڕی">
                    <span>گەڕانەوە بۆ کارگێڕی</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- Alerts Feedback -->
    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'uploaded'): ?>
        <div class="alert alert-success alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert"
            style="border-radius: var(--radius-md);">
            <i class="fas fa-check-circle fs-5 ms-2 text-success"></i>
            <div><strong>سەرکەوتوو بوو!</strong> نووسراوی نوێ بە سەرکەوتوویی نێردرا و تۆمار کرا.</div>
            <button type="button" class="btn-close btn-close-left" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'updated'): ?>
        <div class="alert alert-info alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert"
            style="border-radius: var(--radius-md);">
            <i class="fas fa-edit fs-5 ms-2 text-primary"></i>
            <div><strong>سەرکەوتوو بوو!</strong> نووسراوەکە بە سەرکەوتوویی دەستکاری کرا و نوێکرایەوە.</div>
            <button type="button" class="btn-close btn-close-left" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'deleted'): ?>
        <div class="alert alert-warning alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert"
            style="border-radius: var(--radius-md);">
            <i class="fas fa-trash-alt fs-5 ms-2 text-danger"></i>
            <div>نووسراوەکە بە سەرکەوتوویی سڕدرایەوە.</div>
            <button type="button" class="btn-close btn-close-left" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!empty($error)): ?>
        <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center mb-4 shadow-sm" role="alert"
            style="border-radius: var(--radius-md);">
            <i class="fas fa-exclamation-triangle fs-5 ms-2"></i>
            <div><?= htmlspecialchars($error) ?></div>
            <button type="button" class="btn-close btn-close-left" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Summary Metrics -->
    <div class="metric-deck">
        <div class="metric-card">
            <div class="metric-icon icon-incoming-all">
                <i class="fas fa-inbox"></i>
            </div>
            <div>
                <div class="metric-num"><?= count($incoming_docs) ?></div>
                <div class="metric-lbl">کۆی نووسراوی هاتوو</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-incoming-done">
                <i class="fas fa-check-double"></i>
            </div>
            <div>
                <div class="metric-num"><?= $incoming_done_count ?></div>
                <div class="metric-lbl">هاتوو (تەواوکراو)</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-incoming-pending">
                <i class="fas fa-hourglass-half"></i>
            </div>
            <div>
                <div class="metric-num"><?= $incoming_pending_count ?></div>
                <div class="metric-lbl">هاتوو (لە چاوەڕوانیدا)</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon icon-outgoing-all">
                <i class="fas fa-paper-plane"></i>
            </div>
            <div>
                <div class="metric-num"><?= count($outgoing_docs) ?></div>
                <div class="metric-lbl">کۆی نووسراوی ڕۆیشتوو</div>
            </div>
        </div>
    </div>

    <!-- Tab Navigation -->
    <div class="tab-nav-container">
        <div class="tab-pills">
            <a href="?tab=incoming" class="tab-pill-btn <?= $active_tab === 'incoming' ? 'active' : '' ?>">
                <i class="fas fa-inbox"></i>
                <span>نووسراوی هاتوو</span>
                <span class="tab-count-badge"><?= count($incoming_docs) ?></span>
                <?php if ($incoming_pending_count > 0): ?>
                    <span class="badge-alert-dot" title="<?= $incoming_pending_count ?> نووسراو لە چاوەڕوانیدایە"></span>
                <?php endif; ?>
            </a>
            <a href="?tab=outgoing" class="tab-pill-btn <?= $active_tab === 'outgoing' ? 'active' : '' ?>">
                <i class="fas fa-paper-plane"></i>
                <span>نووسراوی ڕۆیشتوو</span>
                <span class="tab-count-badge"><?= count($outgoing_docs) ?></span>
            </a>
        </div>
    </div>

    <!-- ==================================================== -->
    <!-- TAB 1: نووسراوی هاتوو (INCOMING DOCUMENTS) -->
    <!-- ==================================================== -->
    <?php if ($active_tab === 'incoming'): ?>
        <!-- Filter Bar -->
        <div class="filter-bar">
            <div class="search-wrap">
                <i class="fas fa-search"></i>
                <input type="text" id="incomingSearch" class="search-input"
                    placeholder="گەڕان بەپێی ناونیشان، ژمارەی نووسراو یان نێرەر...">
            </div>
            <div class="filter-group">
                <select id="incomingTypeFilter" class="filter-select">
                    <option value="">گشت جۆرەکان</option>
                    <option value="نووسراوی فەرمی">نووسراوی فەرمی</option>
                    <option value="ئاگاداری">ئاگاداری</option>
                </select>
                <select id="incomingStatusFilter" class="filter-select">
                    <option value="">گشت دۆخەکان</option>
                    <option value="done">✅ تەواوکراو</option>
                    <option value="pending">⏳ لە چاوەڕوانیدایە</option>
                </select>
            </div>
        </div>

        <!-- Incoming Documents List -->
        <div class="docs-table-card">
            <?php if (empty($incoming_docs)): ?>
                <div class="empty-box">
                    <i class="fas fa-folder-open"></i>
                    <h4>هیچ نووسراوێکی هاتوو نەدۆزرایەوە</h4>
                    <p>لە ئێستادا هیچ نووسراو یان گشتاندنێک بۆ بەشەکەت نەهاتووە.</p>
                </div>
            <?php else: ?>
                <div id="incomingDocsContainer">
                    <?php foreach ($incoming_docs as $doc):
                        $type_class = 'type-official';
                        $pill_class = 'official';
                        $icon_type = 'fa-stamp';
                        if ($doc['document_type'] === 'ڕێنمایی') {
                            $type_class = 'type-guideline';
                            $pill_class = 'guideline';
                            $icon_type = 'fa-book-bookmark';
                        } elseif ($doc['document_type'] === 'ئاگاداری') {
                            $type_class = 'type-notice';
                            $pill_class = 'notice';
                            $icon_type = 'fa-bullhorn';
                        }
                        $is_done = ($doc['my_status'] === 'done');
                        $file_ext = strtolower(pathinfo($doc['file_path'], PATHINFO_EXTENSION));
                        ?>
                        <div class="doc-item-row incoming-doc-row"
                            data-title="<?= htmlspecialchars(mb_strtolower($doc['title'])) ?>"
                            data-docnum="<?= htmlspecialchars(mb_strtolower($doc['doc_number'] ?? '')) ?>"
                            data-sender="<?= htmlspecialchars(mb_strtolower($doc['sender_name'])) ?>"
                            data-type="<?= htmlspecialchars($doc['document_type']) ?>" data-status="<?= $doc['my_status'] ?>">

                            <!-- Type Icon -->
                            <div class="doc-type-icon <?= $type_class ?>">
                                <i class="fas <?= $icon_type ?>"></i>
                            </div>

                            <!-- Main Info -->
                            <div class="doc-main-info">
                                <h3 class="doc-title-text"><?= htmlspecialchars($doc['title']) ?></h3>
                                <div class="doc-meta-tags">
                                    <span class="type-badge-pill <?= $pill_class ?>">
                                        <i class="fas <?= $icon_type ?>"></i>
                                        <?= htmlspecialchars($doc['document_type']) ?>
                                    </span>
                                    <span class="meta-tag doc-num-tag">
                                        <i class="fas fa-hashtag text-primary"></i>
                                        ژمارە: <strong><?= htmlspecialchars(!empty($doc['doc_number']) ? $doc['doc_number'] : '---') ?></strong>
                                    </span>
                                    <span class="meta-tag doc-date-tag">
                                        <i class="fas fa-calendar-day text-success"></i>
                                        بەرواری دەرچوون: <strong><?= htmlspecialchars(!empty($doc['issue_date']) ? $doc['issue_date'] : date('Y-m-d', strtotime($doc['created_at']))) ?></strong>
                                    </span>
                                    <span class="meta-tag">
                                        <i class="fas fa-user-tie text-muted"></i>
                                        نێرەر: <strong><?= htmlspecialchars($doc['sender_name']) ?></strong>
                                    </span>
                                    <span class="meta-tag">
                                        <i class="fas fa-clock text-muted"></i>
                                        <?= date('Y/m/d - h:i A', strtotime($doc['created_at'])) ?>
                                    </span>
                                </div>
                            </div>

                            <!-- Status Toggle Button -->
                            <div>
                                <button type="button" class="status-toggle-btn <?= $is_done ? 'is-done' : 'is-pending' ?>"
                                    data-doc-id="<?= $doc['id'] ?>" data-dept-id="<?= htmlspecialchars($doc['my_dept_id']) ?>"
                                    data-current-status="<?= $doc['my_status'] ?>" onclick="toggleIncomingStatus(this)">
                                    <i class="fas <?= $is_done ? 'fa-check-circle' : 'fa-clock' ?>"></i>
                                    <span class="status-btn-text"><?= $is_done ? 'تەواوکراو' : 'لە چاوەڕوانیدایە' ?></span>
                                </button>
                            </div>

                            <!-- Action Buttons -->
                            <div class="action-btn-group">
                                <button type="button" class="action-btn btn-view" title="بینین و پیشاندان"
                                    onclick="openPreviewModal('<?= htmlspecialchars(addslashes($doc['title'])) ?>', '<?= htmlspecialchars($doc['file_path']) ?>', '<?= $file_ext ?>', '<?= htmlspecialchars(addslashes($doc['doc_number'] ?? '')) ?>', '<?= htmlspecialchars($doc['issue_date'] ?? '') ?>')">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <a href="<?= htmlspecialchars($doc['file_path']) ?>" download class="action-btn"
                                    title="دابەزاندنی فایل">
                                    <i class="fas fa-download"></i>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ==================================================== -->
    <!-- TAB 2: نووسراوی ڕۆیشتوو (OUTGOING DOCUMENTS) with CRUD -->
    <!-- ==================================================== -->
    <?php if ($active_tab === 'outgoing'): ?>
        <!-- Filter Bar -->
        <div class="filter-bar">
            <div class="search-wrap">
                <i class="fas fa-search"></i>
                <input type="text" id="outgoingSearch" class="search-input"
                    placeholder="گەڕان بەپێی ناونیشان یان ژمارەی نووسراو...">
            </div>
            <div class="filter-group">
                <select id="outgoingTypeFilter" class="filter-select">
                    <option value="">گشت جۆرەکان</option>
                    <option value="نووسراوی فەرمی">نووسراوی فەرمی</option>
                    <option value="ئاگاداری">ئاگاداری</option>
                </select>
                <?php if ($can_create_outgoing): ?>
                    <button type="button" class="btn btn-primary btn-sm px-3 py-2 fw-bold"
                        style="border-radius: var(--radius-sm);" data-bs-toggle="modal" data-bs-target="#createDocModal">
                        <i class="fas fa-plus ms-1"></i> نووسراوی نوێ
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- Outgoing Documents List -->
        <div class="docs-table-card">
            <?php if (empty($outgoing_docs)): ?>
                <div class="empty-box">
                    <i class="fas fa-paper-plane"></i>
                    <h4>هیچ نووسراوێکی ڕۆیشتوو نەدۆزرایەوە</h4>
                    <p>تۆ تا ئێستا هیچ نووسراوێکت ئاراستەی بەشەکان نەکردووە.</p>
                    <?php if ($can_create_outgoing): ?>
                        <button type="button" class="btn btn-outline-primary fw-bold mt-2" data-bs-toggle="modal"
                            data-bs-target="#createDocModal">
                            <i class="fas fa-plus ms-1"></i> یەکەم نووسراو بنێرە
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div id="outgoingDocsContainer">
                    <?php foreach ($outgoing_docs as $doc):
                        $type_class = 'type-official';
                        $pill_class = 'official';
                        $icon_type = 'fa-stamp';
                        if ($doc['document_type'] === 'ڕێنمایی') {
                            $type_class = 'type-guideline';
                            $pill_class = 'guideline';
                            $icon_type = 'fa-book-bookmark';
                        } elseif ($doc['document_type'] === 'ئاگاداری') {
                            $type_class = 'type-notice';
                            $pill_class = 'notice';
                            $icon_type = 'fa-bullhorn';
                        }
                        $all_done = ($doc['total_targets'] > 0 && $doc['done_count'] === $doc['total_targets']);
                        $file_ext = strtolower(pathinfo($doc['file_path'], PATHINFO_EXTENSION));
                        $targets_arr = json_decode($doc['target_departments'], true) ?: [];
                        ?>
                        <div class="doc-item-row outgoing-doc-row"
                            data-title="<?= htmlspecialchars(mb_strtolower($doc['title'])) ?>"
                            data-docnum="<?= htmlspecialchars(mb_strtolower($doc['doc_number'] ?? '')) ?>"
                            data-type="<?= htmlspecialchars($doc['document_type']) ?>">

                            <!-- Type Icon -->
                            <div class="doc-type-icon <?= $type_class ?>">
                                <i class="fas <?= $icon_type ?>"></i>
                            </div>

                            <!-- Main Info -->
                            <div class="doc-main-info">
                                <h3 class="doc-title-text"><?= htmlspecialchars($doc['title']) ?></h3>
                                <div class="doc-meta-tags">
                                    <span class="type-badge-pill <?= $pill_class ?>">
                                        <i class="fas <?= $icon_type ?>"></i>
                                        <?= htmlspecialchars($doc['document_type']) ?>
                                    </span>
                                    <span class="meta-tag doc-num-tag">
                                        <i class="fas fa-hashtag text-primary"></i>
                                        ژمارە: <strong><?= htmlspecialchars(!empty($doc['doc_number']) ? $doc['doc_number'] : '---') ?></strong>
                                    </span>
                                    <span class="meta-tag doc-date-tag">
                                        <i class="fas fa-calendar-day text-success"></i>
                                        بەرواری دەرچوون: <strong><?= htmlspecialchars(!empty($doc['issue_date']) ? $doc['issue_date'] : date('Y-m-d', strtotime($doc['created_at']))) ?></strong>
                                    </span>
                                    <?php if ($is_admin): ?>
                                        <span class="meta-tag">
                                            <i class="fas fa-user-edit text-muted"></i>
                                            نێرەر: <?= htmlspecialchars($doc['sender_name']) ?>
                                        </span>
                                    <?php endif; ?>
                                    <span class="meta-tag">
                                        <i class="fas fa-clock text-muted"></i>
                                        <?= date('Y/m/d - h:i A', strtotime($doc['created_at'])) ?>
                                    </span>
                                </div>
                            </div>

                            <!-- Recipients Tracking Progress Button -->
                            <div>
                                <button type="button" class="progress-pill <?= $all_done ? 'all-done' : 'has-pending' ?>"
                                    onclick="openDeptStatusModal(<?= htmlspecialchars(json_encode($doc['dept_details'])) ?>, '<?= htmlspecialchars(addslashes($doc['title'])) ?>', '<?= htmlspecialchars(addslashes($doc['doc_number'] ?? '')) ?>')">
                                    <i class="fas <?= $all_done ? 'fa-check-circle' : 'fa-tasks' ?>"></i>
                                    <span><?= $doc['done_count'] ?> لە <?= $doc['total_targets'] ?> بەش تەواویان کردووە</span>
                                </button>
                            </div>

                            <!-- Action Buttons (CRUD: Read, Update, Delete) -->
                            <div class="action-btn-group">
                                <!-- View / Preview -->
                                <button type="button" class="action-btn btn-view" title="پێشبینینی نووسراو"
                                    onclick="openPreviewModal('<?= htmlspecialchars(addslashes($doc['title'])) ?>', '<?= htmlspecialchars($doc['file_path']) ?>', '<?= $file_ext ?>', '<?= htmlspecialchars(addslashes($doc['doc_number'] ?? '')) ?>', '<?= htmlspecialchars($doc['issue_date'] ?? '') ?>')">
                                    <i class="fas fa-eye"></i>
                                </button>

                                <!-- Download -->
                                <a href="<?= htmlspecialchars($doc['file_path']) ?>" download class="action-btn"
                                    title="دابەزاندنی فایل">
                                    <i class="fas fa-download"></i>
                                </a>

                                <!-- Edit (Update) -->
                                <?php if ($is_admin || $doc['sender_id'] == $user_id): ?>
                                    <button type="button" class="action-btn btn-edit" title="دەستکاریکردن"
                                        onclick="openEditModal(<?= $doc['id'] ?>, '<?= htmlspecialchars(addslashes($doc['title'])) ?>', '<?= htmlspecialchars(addslashes($doc['doc_number'] ?? '')) ?>', '<?= htmlspecialchars($doc['issue_date'] ?? date('Y-m-d', strtotime($doc['created_at']))) ?>', '<?= htmlspecialchars($doc['document_type']) ?>', <?= htmlspecialchars(json_encode($targets_arr)) ?>)">
                                        <i class="fas fa-pen-to-square"></i>
                                    </button>

                                    <!-- Delete -->
                                    <button type="button" class="action-btn btn-delete" title="سڕینەوەی نووسراو"
                                        onclick="openDeleteModal(<?= $doc['id'] ?>, '<?= htmlspecialchars(addslashes($doc['title'])) ?>', '<?= htmlspecialchars(addslashes($doc['doc_number'] ?? '')) ?>')">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- ==================================================== -->
<!-- MODAL 1: ناردنی نووسراوی نوێ (CREATE OUTGOING) -->
<!-- ==================================================== -->
<div class="modal fade modal-kurdish" id="createDocModal" tabindex="-1" aria-labelledby="createDocModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="createDocModalLabel">
                    <i class="fas fa-paper-plane text-primary"></i>
                    ناردنی نووسراوی نوێ بۆ بەشەکان
                </h5>
                <button type="button" class="btn-close btn-close-left" data-bs-dismiss="modal"
                    aria-label="Close"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action_create" value="1">
                <div class="modal-body">
                    <!-- Title -->
                    <div class="mb-3">
                        <label class="form-label-kurdish" for="createTitle">ناونیشانی نووسراو <span
                                class="text-danger">*</span></label>
                        <input type="text" name="title" id="createTitle" class="form-control-kurdish"
                            placeholder="نموونە: بڕیاری دەستبەکاربوونی مامۆستایان بۆ ساڵی نوێ" required>
                    </div>

                    <!-- Document Number and Issue Date Row -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label-kurdish" for="createDocNumber">
                                ژمارەی نووسراو <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="doc_number" id="createDocNumber" class="form-control-kurdish"
                                placeholder="نموونە: 142/ک" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-kurdish" for="createIssueDate">
                                بەرواری دەرچوون <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="issue_date" id="createIssueDate" class="form-control-kurdish"
                                value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>

                    <!-- Document Type -->
                    <div class="mb-3">
                        <label class="form-label-kurdish">جۆری نووسراو <span class="text-danger">*</span></label>
                        <div class="radio-card-group">
                            <label class="radio-card-label">
                                <input type="radio" name="document_type" value="نووسراوی فەرمی" checked>
                                <div class="radio-card-box">
                                    <i class="fas fa-stamp text-info"></i>
                                    <span>نووسراوی فەرمی</span>
                                </div>
                            </label>
                            <label class="radio-card-label">
                                <input type="radio" name="document_type" value="ئاگاداری">
                                <div class="radio-card-box">
                                    <i class="fas fa-bullhorn text-purple"></i>
                                    <span>ئاگاداری</span>
                                </div>
                            </label>
                        </div>
                    </div>

                    <!-- Target Departments -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label-kurdish mb-0">ناردن بۆ بەشەکانی <span
                                    class="text-danger">*</span></label>
                            <label class="d-inline-flex align-items-center gap-2 mb-0" for="createSendToAll" style="cursor: pointer;">
                                <input type="checkbox" name="send_to_all" value="1"
                                    id="createSendToAll" class="dept-checkbox-item-input" onchange="toggleAllDepts(this, '#createDeptList')">
                                <span class="fw-bold text-primary" style="font-size: 0.82rem; user-select: none;">
                                    ناردن بۆ سەرجەم بەشەکان
                                </span>
                            </label>
                        </div>
                        <div class="dept-picker-box" id="createDeptList">
                            <?php if (!in_array('admin', $user_excluded_targets)): ?>
                                <label class="dept-checkbox-item" style="background-color: #eef2ff; border-color: #c7d2fe;">
                                    <input type="checkbox" name="target_departments[]" value="admin"
                                        class="dept-checkbox-item-input">
                                    <span>بەشی کارگێڕی (Administration)</span>
                                </label>
                            <?php endif; ?>
                            <?php foreach ($all_departments as $dept): ?>
                                <?php if (in_array((string)$dept['department_id'], $user_excluded_targets)) continue; ?>
                                <label class="dept-checkbox-item">
                                    <input type="checkbox" name="target_departments[]" value="<?= $dept['department_id'] ?>"
                                        class="dept-checkbox-item-input">
                                    <span><?= htmlspecialchars($dept['department_name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Attachment File (Custom Modern Dropzone) -->
                    <div class="file-dropzone-wrapper">
                        <label class="form-label-kurdish">
                            فایلی هاوپێچ (PDF, Word, Excel, وێنە) <span class="text-danger">*</span>
                        </label>
                        <div class="custom-file-dropzone" id="createDropzone">
                            <input type="file" name="document_file" id="createFile"
                                accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.jpg,.jpeg,.png,.webp,.zip,.rar"
                                required
                                onchange="handleFileSelect(this, 'createDropzone', 'createFilePreview', 'createErrorMsg')">
                            <div class="dropzone-compact-content">
                                <div class="dropzone-compact-icon">
                                    <i class="fas fa-cloud-arrow-up"></i>
                                </div>
                                <div class="dropzone-compact-text">
                                    <div class="dropzone-compact-title">
                                        فایلەکە لێرە دابنێ یان <span class="browse-link">هەڵبژێرە</span>
                                    </div>
                                    <div class="dropzone-compact-sub">
                                        PDF, Word, Excel, وێنە • زۆرترین ۲ مێگابایت (2MB)
                                    </div>
                                </div>
                                <div class="dropzone-compact-btn">
                                    <i class="fas fa-folder-open ms-1"></i> دیاریکردن
                                </div>
                            </div>
                        </div>

                        <!-- Selected File Preview -->
                        <div class="dropzone-preview-card" id="createFilePreview">
                            <div class="preview-card-inner">
                                <div class="preview-file-icon" id="createPreviewIcon">
                                    <i class="fas fa-file-pdf text-danger"></i>
                                </div>
                                <div class="preview-meta-info">
                                    <div class="preview-file-name" id="createPreviewName">document.pdf</div>
                                    <div class="preview-file-details">
                                        <span class="preview-file-size" id="createPreviewSize">1.2 MB</span>
                                        <span class="preview-status-pill valid" id="createPreviewStatus">قەبارەی
                                            گونجاوە</span>
                                    </div>
                                </div>
                                <button type="button" class="btn-remove-file"
                                    onclick="clearSelectedFile('createFile', 'createDropzone', 'createFilePreview', 'createErrorMsg')">
                                    <i class="fas fa-trash-can"></i> سڕینەوە
                                </button>
                            </div>
                        </div>
                        <div class="dropzone-error-msg" id="createErrorMsg"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light fw-bold" data-bs-dismiss="modal">پاشگەزبوونەوە</button>
                    <button type="submit" class="btn btn-primary fw-bold px-4">
                        <i class="fas fa-paper-plane ms-1"></i> ناردنی نووسراو
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- MODAL 2: دەستکاریکردنی نووسراو (EDIT OUTGOING) -->
<!-- ==================================================== -->
<div class="modal fade modal-kurdish" id="editDocModal" tabindex="-1" aria-labelledby="editDocModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="editDocModalLabel">
                    <i class="fas fa-pen-to-square text-warning"></i>
                    دەستکاریکردنی نووسراوی ڕۆیشتوو
                </h5>
                <button type="button" class="btn-close btn-close-left" data-bs-dismiss="modal"
                    aria-label="Close"></button>
            </div>
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action_edit" value="1">
                <input type="hidden" name="document_id" id="editDocId" value="">
                <div class="modal-body">
                    <!-- Title -->
                    <div class="mb-3">
                        <label class="form-label-kurdish" for="editTitle">ناونیشانی نووسراو <span
                                class="text-danger">*</span></label>
                        <input type="text" name="title" id="editTitle" class="form-control-kurdish" required>
                    </div>

                    <!-- Document Number and Issue Date Row -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label-kurdish" for="editDocNumber">
                                ژمارەی نووسراو <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="doc_number" id="editDocNumber" class="form-control-kurdish" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label-kurdish" for="editIssueDate">
                                بەرواری دەرچوون <span class="text-danger">*</span>
                            </label>
                            <input type="date" name="issue_date" id="editIssueDate" class="form-control-kurdish" required>
                        </div>
                    </div>

                    <!-- Document Type -->
                    <div class="mb-3">
                        <label class="form-label-kurdish">جۆری نووسراو <span class="text-danger">*</span></label>
                        <div class="radio-card-group">
                            <label class="radio-card-label">
                                <input type="radio" name="document_type" value="نووسراوی فەرمی" id="editTypeOfficial">
                                <div class="radio-card-box">
                                    <i class="fas fa-stamp text-info"></i>
                                    <span>نووسراوی فەرمی</span>
                                </div>
                            </label>
                            <label class="radio-card-label">
                                <input type="radio" name="document_type" value="ئاگاداری" id="editTypeNotice">
                                <div class="radio-card-box">
                                    <i class="fas fa-bullhorn text-purple"></i>
                                    <span>ئاگاداری</span>
                                </div>
                            </label>
                        </div>
                    </div>

                    <!-- Target Departments -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="form-label-kurdish mb-0">ناردن بۆ بەشەکانی <span
                                    class="text-danger">*</span></label>
                            <label class="d-inline-flex align-items-center gap-2 mb-0" for="editSendToAll" style="cursor: pointer;">
                                <input type="checkbox" name="send_to_all" value="1"
                                    id="editSendToAll" class="dept-checkbox-item-input" onchange="toggleAllDepts(this, '#editDeptList')">
                                <span class="fw-bold text-primary" style="font-size: 0.82rem; user-select: none;">
                                    ناردن بۆ سەرجەم بەشەکان
                                </span>
                            </label>
                        </div>
                        <div class="dept-picker-box" id="editDeptList">
                            <?php if (!in_array('admin', $user_excluded_targets)): ?>
                                <label class="dept-checkbox-item" style="background-color: #eef2ff; border-color: #c7d2fe;">
                                    <input type="checkbox" name="target_departments[]" value="admin"
                                        class="dept-checkbox-item-input edit-dept-check">
                                    <span>بەشی کارگێڕی (Administration)</span>
                                </label>
                            <?php endif; ?>
                            <?php foreach ($all_departments as $dept): ?>
                                <?php if (in_array((string)$dept['department_id'], $user_excluded_targets)) continue; ?>
                                <label class="dept-checkbox-item">
                                    <input type="checkbox" name="target_departments[]" value="<?= $dept['department_id'] ?>"
                                        class="dept-checkbox-item-input edit-dept-check">
                                    <span><?= htmlspecialchars($dept['department_name']) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Optional Replace Attachment File -->
                    <div class="file-dropzone-wrapper">
                        <label class="form-label-kurdish">
                            گۆڕینی فایلی هاوپێچ <span class="text-muted fw-normal"
                                style="font-size: 0.8rem;">(ئارەزوومەندانە)</span>
                        </label>
                        <div class="custom-file-dropzone" id="editDropzone">
                            <input type="file" name="document_file" id="editFile"
                                accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.ppt,.pptx,.jpg,.jpeg,.png,.webp,.zip,.rar"
                                onchange="handleFileSelect(this, 'editDropzone', 'editFilePreview', 'editErrorMsg')">
                            <div class="dropzone-compact-content">
                                <div class="dropzone-compact-icon" style="background: #fef3c7; color: #d97706;">
                                    <i class="fas fa-cloud-arrow-up"></i>
                                </div>
                                <div class="dropzone-compact-text">
                                    <div class="dropzone-compact-title">
                                        فایلی نوێ لێرە دابنێ یان <span class="browse-link" style="color: #d97706;">هەڵبژێرە</span>
                                    </div>
                                    <div class="dropzone-compact-sub">
                                        PDF, Word, Excel, وێنە • زۆرترین ۲ مێگابایت (2MB)
                                    </div>
                                </div>
                                <div class="dropzone-compact-btn" style="background: #fffbeb; color: #b45309; border-color: #fde68a;">
                                    <i class="fas fa-folder-open ms-1"></i> گۆڕین
                                </div>
                            </div>
                        </div>

                        <!-- Selected File Preview -->
                        <div class="dropzone-preview-card" id="editFilePreview">
                            <div class="preview-card-inner">
                                <div class="preview-file-icon" id="editPreviewIcon">
                                    <i class="fas fa-file-lines text-primary"></i>
                                </div>
                                <div class="preview-meta-info">
                                    <div class="preview-file-name" id="editPreviewName">document.pdf</div>
                                    <div class="preview-file-details">
                                        <span class="preview-file-size" id="editPreviewSize">1.2 MB</span>
                                        <span class="preview-status-pill valid" id="editPreviewStatus">قەبارەی
                                            گونجاوە</span>
                                    </div>
                                </div>
                                <button type="button" class="btn-remove-file"
                                    onclick="clearSelectedFile('editFile', 'editDropzone', 'editFilePreview', 'editErrorMsg')">
                                    <i class="fas fa-trash-can"></i> سڕینەوە
                                </button>
                            </div>
                        </div>
                        <div class="dropzone-error-msg" id="editErrorMsg"></div>
                        <small class="text-muted d-block mt-1">ئەگەر ناتەوێت فایلەکە بگۆڕیت، ئەم خانەیە بە بەتاڵی
                            بەجێبهێڵە.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light fw-bold" data-bs-dismiss="modal">پاشگەزبوونەوە</button>
                    <button type="submit" class="btn btn-warning fw-bold px-4 text-dark">
                        <i class="fas fa-save ms-1"></i> پاشەکەوتکردنی گۆڕانکارییەکان
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- MODAL 3: بەدواداچوونی دۆخی بەشەکان (DEPT STATUS INSPECTOR) -->
<!-- ==================================================== -->
<div class="modal fade modal-kurdish" id="deptStatusModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-clipboard-check text-primary"></i>
                    دۆخی جێبەجێکردنی بەشە وەرگرەکان
                </h5>
                <button type="button" class="btn-close btn-close-left" data-bs-dismiss="modal"
                    aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <span class="text-muted small">ناونیشانی نووسراو:</span>
                    <h6 class="fw-bold text-dark mb-0 mt-1" id="deptStatusDocTitle"></h6>
                </div>
                <hr class="my-2 text-muted">
                <div id="deptStatusList" class="mt-3"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm fw-bold" data-bs-dismiss="modal">داخستن</button>
            </div>
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- MODAL 4: پێشبینینی پەڕگە (PREVIEW MODAL) -->
<!-- ==================================================== -->
<div class="modal fade modal-kurdish" id="previewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content" style="min-height: 550px;">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-file-alt text-primary"></i>
                    <span id="previewDocTitle">پێشبینینی نووسراو</span>
                </h5>
                <div class="d-flex align-items-center gap-2 me-auto ms-3">
                    <a href="#" id="previewDownloadBtn" download class="btn btn-sm btn-outline-primary fw-bold">
                        <i class="fas fa-download ms-1"></i> دابەزاندن
                    </a>
                </div>
                <button type="button" class="btn-close btn-close-left" data-bs-dismiss="modal"
                    aria-label="Close"></button>
            </div>
            <div class="modal-body p-0 d-flex align-items-center justify-content-center bg-light" id="previewContainer"
                style="min-height: 500px;">
                <!-- Dynamically loaded iframe or image -->
            </div>
        </div>
    </div>
</div>

<!-- ==================================================== -->
<!-- MODAL: دڵنیابوونەوە لە سڕینەوە (DELETE CONFIRMATION) -->
<!-- ==================================================== -->
<div class="modal fade modal-kurdish" id="deleteConfirmModal" tabindex="-1" aria-labelledby="deleteConfirmModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 440px;">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px; overflow: hidden;">
            <div class="modal-body text-center p-4 pt-4">
                <div class="delete-icon-wrapper mb-3 mx-auto">
                    <i class="fas fa-trash-can"></i>
                </div>
                <h4 class="fw-bold text-dark mb-2" id="deleteConfirmModalLabel" style="font-size: 1.25rem;">دڵنیایت لە سڕینەوە؟</h4>
                <p class="text-muted mb-3" style="font-size: 0.9rem; line-height: 1.6;">
                    ئایا دڵنیایت لە سڕینەوەی ئەم نووسراوە؟ ئەم کردارە پاشگەزبوونەوەی نییە و پەڕگەکە بە یەکجاری دەسڕدرێتەوە:
                </p>
                <div class="p-3 mb-4 rounded-3 text-end" style="background: #f8fafc; border: 1px dashed #cbd5e1;">
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <i class="fas fa-file-lines text-danger"></i>
                        <span id="deleteDocTitle" class="fw-bold text-dark text-truncate" style="max-width: 320px; font-size: 0.95rem;"></span>
                    </div>
                    <small id="deleteDocNumber" class="text-muted d-block pe-4" style="font-size: 0.82rem;"></small>
                </div>
                <div class="d-flex gap-2 justify-content-center">
                    <button type="button" class="btn btn-light px-4 py-2 fw-bold" data-bs-dismiss="modal" style="border-radius: 10px; border: 1px solid #e2e8f0; min-width: 120px;">
                        پاشگەزبوونەوە
                    </button>
                    <a href="#" id="confirmDeleteBtn" class="btn btn-danger px-4 py-2 fw-bold d-inline-flex align-items-center justify-content-center gap-2 shadow-sm" style="border-radius: 10px; min-width: 130px; background: linear-gradient(135deg, #ef4444, #dc2626); border: none;">
                        <i class="fas fa-trash-can"></i>
                        <span>بەڵێ، بیسڕەوە</span>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    // Search & Filter for Incoming Documents
    const incomingSearch = document.getElementById('incomingSearch');
    const incomingTypeFilter = document.getElementById('incomingTypeFilter');
    const incomingStatusFilter = document.getElementById('incomingStatusFilter');

    function filterIncoming() {
        const q = incomingSearch ? incomingSearch.value.trim().toLowerCase() : '';
        const type = incomingTypeFilter ? incomingTypeFilter.value : '';
        const status = incomingStatusFilter ? incomingStatusFilter.value : '';

        const rows = document.querySelectorAll('.incoming-doc-row');
        rows.forEach(row => {
            const title = row.getAttribute('data-title') || '';
            const docNum = row.getAttribute('data-docnum') || '';
            const sender = row.getAttribute('data-sender') || '';
            const docType = row.getAttribute('data-type') || '';
            const docStatus = row.getAttribute('data-status') || '';

            const matchesQuery = !q || title.includes(q) || sender.includes(q) || docNum.includes(q);
            const matchesType = !type || docType === type;
            const matchesStatus = !status || docStatus === status;

            if (matchesQuery && matchesType && matchesStatus) {
                row.style.display = 'grid';
            } else {
                row.style.display = 'none';
            }
        });
    }

    if (incomingSearch) incomingSearch.addEventListener('input', filterIncoming);
    if (incomingTypeFilter) incomingTypeFilter.addEventListener('change', filterIncoming);
    if (incomingStatusFilter) incomingStatusFilter.addEventListener('change', filterIncoming);

    // Search & Filter for Outgoing Documents
    const outgoingSearch = document.getElementById('outgoingSearch');
    const outgoingTypeFilter = document.getElementById('outgoingTypeFilter');

    function filterOutgoing() {
        const q = outgoingSearch ? outgoingSearch.value.trim().toLowerCase() : '';
        const type = outgoingTypeFilter ? outgoingTypeFilter.value : '';

        const rows = document.querySelectorAll('.outgoing-doc-row');
        rows.forEach(row => {
            const title = row.getAttribute('data-title') || '';
            const docNum = row.getAttribute('data-docnum') || '';
            const docType = row.getAttribute('data-type') || '';

            const matchesQuery = !q || title.includes(q) || docNum.includes(q);
            const matchesType = !type || docType === type;

            if (matchesQuery && matchesType) {
                row.style.display = 'grid';
            } else {
                row.style.display = 'none';
            }
        });
    }

    if (outgoingSearch) outgoingSearch.addEventListener('input', filterOutgoing);
    if (outgoingTypeFilter) outgoingTypeFilter.addEventListener('change', filterOutgoing);

    // Toggle All Departments Checkbox
    function toggleAllDepts(source, listSelector) {
        const list = document.querySelector(listSelector);
        if (!list) return;
        const checkboxes = list.querySelectorAll('.dept-checkbox-item-input');
        checkboxes.forEach(cb => {
            cb.checked = source.checked;
        });
    }

    // Toggle Incoming Status via AJAX
    function toggleIncomingStatus(btn) {
        const docId = btn.getAttribute('data-doc-id');
        const deptId = btn.getAttribute('data-dept-id');
        const currentStatus = btn.getAttribute('data-current-status');
        const newStatus = (currentStatus === 'done') ? 'pending' : 'done';

        btn.disabled = true;
        btn.style.opacity = '0.6';

        fetch('update_document_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                document_id: docId,
                department_id: deptId,
                status: newStatus
            })
        })
            .then(r => r.json())
            .then(data => {
                btn.disabled = false;
                btn.style.opacity = '1';
                if (data.success) {
                    btn.setAttribute('data-current-status', newStatus);
                    const parentRow = btn.closest('.incoming-doc-row');
                    if (parentRow) {
                        parentRow.setAttribute('data-status', newStatus);
                    }

                    if (newStatus === 'done') {
                        btn.className = 'status-toggle-btn is-done';
                        btn.innerHTML = '<i class="fas fa-check-circle"></i> <span class="status-btn-text">تەواوکراو</span>';
                        showToast('دۆخی نووسراوەکە کرا بە تەواوکراو ✅', 'toast-done');
                    } else {
                        btn.className = 'status-toggle-btn is-pending';
                        btn.innerHTML = '<i class="fas fa-clock"></i> <span class="status-btn-text">لە چاوەڕوانیدایە</span>';
                        showToast('دۆخی نووسراوەکە کرا بە چاوەڕوانکراو ⏳', 'toast-pending');
                    }
                } else {
                    showToast(data.message || 'هەڵەیەک ڕوویدا', 'toast-err');
                }
            })
            .catch(err => {
                btn.disabled = false;
                btn.style.opacity = '1';
                showToast('کێشەیەک لە پەیوەندی بە سێرڤەر ڕوویدا', 'toast-err');
            });
    }

    // Open Edit Modal with Prepopulated Data
    function openEditModal(docId, title, docNumber, issueDate, type, targets) {
        document.getElementById('editDocId').value = docId;
        document.getElementById('editTitle').value = title;
        document.getElementById('editDocNumber').value = docNumber || '';
        document.getElementById('editIssueDate').value = issueDate || '';
        clearSelectedFile('editFile', 'editDropzone', 'editFilePreview', 'editErrorMsg');

        if (type === 'نووسراوی فەرمی') {
            document.getElementById('editTypeOfficial').checked = true;
        } else if (type === 'ئاگاداری') {
            document.getElementById('editTypeNotice').checked = true;
        }

        const checks = document.querySelectorAll('.edit-dept-check');
        checks.forEach(cb => {
            cb.checked = targets.includes(cb.value) || targets.includes(String(cb.value));
        });

        const modal = new bootstrap.Modal(document.getElementById('editDocModal'));
        modal.show();
    }

    function format12Hour(dateStr) {
        if (!dateStr) return '';
        if (dateStr.includes('AM') || dateStr.includes('PM')) return dateStr;
        const d = new Date(dateStr.replace(/-/g, '/'));
        if (isNaN(d.getTime())) return dateStr;
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        let h = d.getHours();
        const min = String(d.getMinutes()).padStart(2, '0');
        const s = String(d.getSeconds()).padStart(2, '0');
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12;
        h = h ? h : 12;
        const hStr = String(h).padStart(2, '0');
        return `${y}-${m}-${day} ${hStr}:${min}:${s} ${ampm}`;
    }

    // Open Department Status Details Modal
    function openDeptStatusModal(deptDetails, docTitle, docNumber) {
        let displayTitle = docTitle;
        if (docNumber) {
            displayTitle = `[ژمارە: ${docNumber}] ` + docTitle;
        }
        document.getElementById('deptStatusDocTitle').innerText = displayTitle;
        const container = document.getElementById('deptStatusList');
        container.innerHTML = '';

        if (!deptDetails || deptDetails.length === 0) {
            container.innerHTML = '<div class="text-muted text-center py-3">هیچ بەشێک دیاری نەکراوە.</div>';
        } else {
            deptDetails.forEach(d => {
                const isDone = (d.status === 'done');
                const row = document.createElement('div');
                row.style.display = 'flex';
                row.style.justifyContent = 'space-between';
                row.style.alignItems = 'center';
                row.style.padding = '10px 14px';
                row.style.background = isDone ? '#f0fdf4' : '#fffbeb';
                row.style.border = isDone ? '1px solid #bbf7d0' : '1px solid #fef3c7';
                row.style.borderRadius = '8px';
                row.style.marginBottom = '8px';

                const formattedTime = format12Hour(d.updated_at);
                row.innerHTML = `
                <div>
                    <strong style="color: #1e293b; font-size: 0.9rem;">${escapeHtml(d.department_name)}</strong>
                    ${formattedTime ? `<div style="font-size: 0.75rem; color: #64748b; margin-top: 2px;">دواین گۆڕانکاری: ${escapeHtml(formattedTime)}</div>` : ''}
                </div>
                <div>
                    <span style="font-size: 0.78rem; font-weight: 700; padding: 4px 10px; border-radius: 20px; background: ${isDone ? '#dcfce7' : '#fef3c7'}; color: ${isDone ? '#15803d' : '#b45309'}; display: inline-flex; align-items: center; gap: 4px;">
                        <i class="fas ${isDone ? 'fa-check-circle' : 'fa-clock'}"></i>
                        ${isDone ? 'تەواوکراوە' : 'لە چاوەڕوانیدایە'}
                    </span>
                </div>
            `;
                container.appendChild(row);
            });
        }

        const modal = new bootstrap.Modal(document.getElementById('deptStatusModal'));
        modal.show();
    }

    // Open Document Preview Modal
    function openPreviewModal(title, filePath, ext, docNumber, issueDate) {
        let displayTitle = title;
        if (docNumber) {
            displayTitle = `[ژمارە: ${docNumber}] ` + title;
        }
        if (issueDate) {
            displayTitle += ` (${issueDate})`;
        }
        document.getElementById('previewDocTitle').innerText = displayTitle;
        document.getElementById('previewDownloadBtn').href = filePath;
        const container = document.getElementById('previewContainer');
        container.innerHTML = '';

        if (['pdf'].includes(ext)) {
            container.innerHTML = `<iframe src="${filePath}" style="width: 100%; height: 75vh; border: none; border-radius: 0 0 16px 16px;"></iframe>`;
        } else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) {
            container.innerHTML = `<div class="p-4 text-center"><img src="${filePath}" style="max-width: 100%; max-height: 75vh; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.15);" alt="Preview"></div>`;
        } else {
            container.innerHTML = `
            <div class="text-center p-5">
                <i class="fas fa-file-download text-primary" style="font-size: 4rem; margin-bottom: 16px;"></i>
                <h5 class="fw-bold mb-2">ئەم فایلە بە شێوازی ڕاستەوخۆ لە وێبگەڕدا پیشان نادرێت</h5>
                <p class="text-muted mb-4">فۆرماتی فایلەکە (${ext.toUpperCase()}) پێویستی بە دابەزاندن یان بەرنامەی تایبەت هەیە.</p>
                <a href="${filePath}" download class="btn btn-primary fw-bold px-4 py-2">
                    <i class="fas fa-download ms-1"></i> ئێستا دایبەزێنە
                </a>
            </div>
        `;
        }

        const modal = new bootstrap.Modal(document.getElementById('previewModal'));
        modal.show();
    }

    // Delete Confirmation Modal Helper
    function openDeleteModal(docId, title, docNumber) {
        document.getElementById('deleteDocTitle').textContent = title || '';
        const numElem = document.getElementById('deleteDocNumber');
        if (numElem) {
            if (docNumber) {
                numElem.textContent = 'ژمارەی نووسراو: ' + docNumber;
                numElem.style.display = 'block';
            } else {
                numElem.textContent = '';
                numElem.style.display = 'none';
            }
        }
        document.getElementById('confirmDeleteBtn').href = 'department_documents.php?delete=' + encodeURIComponent(docId);
        const modal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
        modal.show();
    }

    // Fallback confirm dialog if invoked directly
    function confirmDelete(title) {
        return confirm(`ئایا دڵنیایت لە سڕینەوەی نووسراوی "${title}"؟\n\nئەم کردارە پاشگەزبوونەوەی نییە!`);
    }

    // Toast Helper
    function showToast(msg, typeClass) {
        const existing = document.querySelector('.hub-toast');
        if (existing) existing.remove();

        const toast = document.createElement('div');
        toast.className = `hub-toast ${typeClass}`;
        toast.innerHTML = `<i class="fas fa-info-circle"></i> <span>${escapeHtml(msg)}</span>`;
        document.body.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(20px)';
            toast.style.transition = 'all 0.3s ease';
            setTimeout(() => toast.remove(), 300);
        }, 3500);
    }

    function escapeHtml(text) {
        if (!text) return '';
        return String(text).replace(/[&<>"']/g, function (m) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
        });
    }

    // File Upload & Drag-and-drop Handlers
    function formatFileSize(bytes) {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    function getFileIcon(filename) {
        const ext = filename.split('.').pop().toLowerCase();
        if (['pdf'].includes(ext)) {
            return '<i class="fas fa-file-pdf text-danger"></i>';
        } else if (['doc', 'docx'].includes(ext)) {
            return '<i class="fas fa-file-word text-primary"></i>';
        } else if (['xls', 'xlsx', 'csv'].includes(ext)) {
            return '<i class="fas fa-file-excel text-success"></i>';
        } else if (['ppt', 'pptx'].includes(ext)) {
            return '<i class="fas fa-file-powerpoint text-warning"></i>';
        } else if (['jpg', 'jpeg', 'png', 'webp', 'gif'].includes(ext)) {
            return '<i class="fas fa-file-image text-info"></i>';
        } else if (['zip', 'rar', '7z'].includes(ext)) {
            return '<i class="fas fa-file-zipper text-secondary"></i>';
        }
        return '<i class="fas fa-file-lines text-primary"></i>';
    }

    const MAX_FILE_SIZE = 2 * 1024 * 1024; // 2MB

    function handleFileSelect(input, dropzoneId, previewId, errorId) {
        const dropzone = document.getElementById(dropzoneId);
        const preview = document.getElementById(previewId);
        const errorEl = document.getElementById(errorId);

        if (!input.files || input.files.length === 0) {
            clearSelectedFile(input.id, dropzoneId, previewId, errorId);
            return;
        }

        const file = input.files[0];
        const prefix = input.id === 'createFile' ? 'create' : 'edit';

        const previewIcon = document.getElementById(prefix + 'PreviewIcon');
        const previewName = document.getElementById(prefix + 'PreviewName');
        const previewSize = document.getElementById(prefix + 'PreviewSize');
        const previewStatus = document.getElementById(prefix + 'PreviewStatus');

        if (previewIcon) previewIcon.innerHTML = getFileIcon(file.name);
        if (previewName) previewName.textContent = file.name;
        if (previewSize) previewSize.textContent = formatFileSize(file.size);

        if (file.size > MAX_FILE_SIZE) {
            dropzone.classList.add('is-invalid');
            if (previewStatus) {
                previewStatus.className = 'preview-status-pill invalid';
                previewStatus.innerHTML = '<i class="fas fa-triangle-exclamation ms-1"></i> قەبارەی زیاترە لە ۲ مێگابایت!';
            }
            if (errorEl) {
                errorEl.textContent = 'ئاگاداری: قەبارەی فایلەکە لە ۲ مێگابایت (2MB) زیاترە. تکایە فایلێکی بچووکتر دیاری بکە.';
                errorEl.style.display = 'block';
            }
            showToast('قەبارەی فایلەکە نابێت لە ۲ مێگابایت زیاتر بێت!', 'toast-err');
        } else {
            dropzone.classList.remove('is-invalid');
            if (previewStatus) {
                previewStatus.className = 'preview-status-pill valid';
                previewStatus.innerHTML = '<i class="fas fa-check-circle ms-1"></i> قەبارەی گونجاوە';
            }
            if (errorEl) {
                errorEl.style.display = 'none';
                errorEl.textContent = '';
            }
        }

        dropzone.style.display = 'none';
        preview.style.display = 'block';
    }

    function clearSelectedFile(inputId, dropzoneId, previewId, errorId) {
        const input = document.getElementById(inputId);
        const dropzone = document.getElementById(dropzoneId);
        const preview = document.getElementById(previewId);
        const errorEl = document.getElementById(errorId);

        if (input) input.value = '';
        if (dropzone) {
            dropzone.style.display = 'block';
            dropzone.classList.remove('is-invalid', 'is-dragover');
        }
        if (preview) preview.style.display = 'none';
        if (errorEl) {
            errorEl.style.display = 'none';
            errorEl.textContent = '';
        }
    }

    // Drag and drop event animations
    ['createDropzone', 'editDropzone'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        ['dragenter', 'dragover'].forEach(eventName => {
            el.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                el.classList.add('is-dragover');
            }, false);
        });
        ['dragleave', 'drop'].forEach(eventName => {
            el.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                el.classList.remove('is-dragover');
            }, false);
        });
    });

    // Form submit validation to guarantee file size <= 2MB
    document.querySelectorAll('#createDocModal form, #editDocModal form').forEach(form => {
        form.addEventListener('submit', function (e) {
            const fileInput = form.querySelector('input[type="file"]');
            if (fileInput && fileInput.files && fileInput.files.length > 0) {
                if (fileInput.files[0].size > MAX_FILE_SIZE) {
                    e.preventDefault();
                    showToast('قەبارەی فایلەکە دەبێت کەمتر بێت لە ۲ مێگابایت!', 'toast-err');
                    return false;
                }
            }
        });
    });
</script>

<?php include 'footer.php'; ?>