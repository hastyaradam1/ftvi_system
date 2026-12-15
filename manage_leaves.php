<?php
// Start session
session_start();

// Check user login and role (Role 1: Super Admin, Role 8: Administration, Role 3: Teacher, Role 4: Supervisor)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 3, 4, 8, 10])) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
$user_id = $_SESSION['user_id'];
$role_id = $_SESSION['role_id'];
$is_admin = in_array((int)$role_id, [1, 8]);
$is_dean = ((int)$role_id === 10);
$can_manage = !$is_dean;

// Create table if not exists
$conn->query("
    CREATE TABLE IF NOT EXISTS `employee_leaves` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `employee_name` VARCHAR(255) NOT NULL,
        `employee_type` ENUM('ستافی زانستی', 'ستافی کارگێڕی') NOT NULL DEFAULT 'ستافی کارگێڕی',
        `department_name` VARCHAR(255) DEFAULT NULL,
        `leave_type` VARCHAR(100) NOT NULL,
        `start_date` DATE NOT NULL,
        `end_date` DATE NOT NULL,
        `days_count` INT(11) NOT NULL DEFAULT 1,
        `reason` TEXT DEFAULT NULL,
        `status` ENUM('پەسەندکراو', 'چاوەڕوانکراو', 'ڕەتکراوە') NOT NULL DEFAULT 'پەسەندکراو',
        `attachment_path` VARCHAR(255) DEFAULT NULL,
        `created_by` INT(11) NOT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_emp_type` (`employee_type`),
        KEY `idx_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
");

// Ensure upload directory exists
$upload_dir = __DIR__ . '/uploads/leaves/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0777, true);
}

$alert_message = '';
$alert_type = '';

if (isset($_SESSION['alert_message'])) {
    $alert_message = $_SESSION['alert_message'];
    $alert_type = $_SESSION['alert_type'];
    unset($_SESSION['alert_message'], $_SESSION['alert_type']);
}

// Handle Delete
if (isset($_POST['action']) && $_POST['action'] === 'delete') {
    if (!$is_admin) {
        $_SESSION['alert_message'] = 'تەنها بەڕێوەبەر دەسەڵاتی سڕینەوەی هەیە.';
        $_SESSION['alert_type'] = 'danger';
        header("Location: manage_leaves.php");
        exit();
    }
    $leave_id = intval($_POST['leave_id']);
    $stmt = $conn->prepare("SELECT attachment_path FROM employee_leaves WHERE id = ?");
    $stmt->bind_param("i", $leave_id);
    $stmt->execute();
    $stmt->bind_result($existing_file);
    if ($stmt->fetch()) {
        $stmt->close();
        if (!empty($existing_file) && file_exists(__DIR__ . '/' . $existing_file)) {
            @unlink(__DIR__ . '/' . $existing_file);
        }
        $del_stmt = $conn->prepare("DELETE FROM employee_leaves WHERE id = ?");
        $del_stmt->bind_param("i", $leave_id);
        if ($del_stmt->execute()) {
            $_SESSION['alert_message'] = 'مۆڵەتەکە بە سەرکەوتوویی سڕایەوە.';
            $_SESSION['alert_type'] = 'success';
        } else {
            $_SESSION['alert_message'] = 'سڕینەوە سەرکەوتوو نەبوو.';
            $_SESSION['alert_type'] = 'danger';
        }
        $del_stmt->close();
    } else {
        $stmt->close();
    }
    header("Location: manage_leaves.php");
    exit();
}

// Handle Add / Edit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['create', 'update'])) {
    if ($is_dean) {
        header("Location: manage_leaves.php");
        exit();
    }
    $emp_name = trim($_POST['employee_name'] ?? '');
    $emp_type = trim($_POST['employee_type'] ?? 'ستافی کارگێڕی');
    $dept_name = trim($_POST['department_name'] ?? '');
    $leave_type = trim($_POST['leave_type'] ?? 'مۆڵەتی ئاسایی');
    $start_date = trim($_POST['start_date'] ?? '');
    $end_date = trim($_POST['end_date'] ?? '');
    $days_count = intval($_POST['days_count'] ?? 1);
    $status = trim($_POST['status'] ?? 'پەسەندکراو');
    $reason = trim($_POST['reason'] ?? '');
    if ($role_id != 8) {
        if ($_POST['action'] === 'create') {
            $status = 'چاوەڕوانکراو';
        } elseif ($_POST['action'] === 'update') {
            $leave_id_temp = intval($_POST['leave_id'] ?? 0);
            $st_query = $conn->prepare("SELECT status, reason, employee_name FROM employee_leaves WHERE id = ?");
            if ($st_query) {
                $st_query->bind_param("i", $leave_id_temp);
                $st_query->execute();
                $st_query->bind_result($cur_st, $cur_reason, $cur_emp_name);
                if ($st_query->fetch()) {
                    $status = $cur_st;
                    $emp_name = $cur_emp_name;
                    if ($cur_st !== 'چاوەڕوانکراو') {
                        $reason = $cur_reason;
                    }
                } else {
                    $status = 'چاوەڕوانکراو';
                }
                $st_query->close();
            } else {
                $status = 'چاوەڕوانکراو';
            }
        }
    }

    if (empty($emp_name) || empty($dept_name) || empty($start_date) || empty($end_date)) {
        $alert_message = 'تکایە هەموو خانە پێویستەکان پڕبکەرەوە.';
        $alert_type = 'danger';
    } else {
        $attachment_path = null;

        // Handle file upload
        if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            $file_tmp = $_FILES['attachment']['tmp_name'];
            $file_name = basename($_FILES['attachment']['name']);
            $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
            $allowed_ext = ['pdf', 'jpg', 'jpeg', 'png', 'docx'];

            if (in_array($file_ext, $allowed_ext)) {
                $new_filename = 'leave_' . time() . '_' . uniqid() . '.' . $file_ext;
                $target_path = $upload_dir . $new_filename;
                if (move_uploaded_file($file_tmp, $target_path)) {
                    $attachment_path = 'uploads/leaves/' . $new_filename;
                }
            }
        }

        if ($_POST['action'] === 'create') {
            if (!$is_admin) {
                $cd_check = $conn->prepare("
                    SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed_sec 
                    FROM employee_leaves 
                    WHERE created_by = ? OR (employee_name = ? AND employee_name != '')
                    ORDER BY created_at DESC, id DESC 
                    LIMIT 1
                ");
                if ($cd_check) {
                    $cd_check->bind_param("is", $user_id, $emp_name);
                    $cd_check->execute();
                    $cd_check->bind_result($post_elapsed_sec);
                    if ($cd_check->fetch() && $post_elapsed_sec !== null && $post_elapsed_sec < 86400) {
                        $rem_sec = 86400 - $post_elapsed_sec;
                        $h_rem = floor($rem_sec / 3600);
                        $m_rem = ceil(($rem_sec % 3600) / 60);
                        $time_str = ($h_rem > 0) ? "{$h_rem} کاتژمێر و {$m_rem} خولەک" : "{$m_rem} خولەک";
                        $_SESSION['alert_message'] = "تەنها دوای ٢٤ کاتژمێر لە تۆمارکردنی دواین مۆڵەت دەتوانیت مۆڵەتی نوێ تۆمار بکەیت. ($time_str ماوە)";
                        $_SESSION['alert_type'] = 'danger';
                        $cd_check->close();
                        header("Location: manage_leaves.php");
                        exit();
                    }
                    $cd_check->close();
                }
            }

            $stmt = $conn->prepare("
                INSERT INTO employee_leaves 
                (employee_name, employee_type, department_name, leave_type, start_date, end_date, days_count, status, reason, attachment_path, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("ssssssisssi", 
                $emp_name, $emp_type, $dept_name, $leave_type, $start_date, $end_date, 
                $days_count, $status, $reason, $attachment_path, $user_id
            );
            if ($stmt->execute()) {
                $_SESSION['alert_message'] = 'مۆڵەتەکە بە سەرکەوتوویی تۆمارکرا.';
                $_SESSION['alert_type'] = 'success';
                $stmt->close();
                header("Location: manage_leaves.php");
                exit();
            } else {
                $alert_message = 'هەڵەیەک ڕوویدا لە تۆمارکردندا: ' . $stmt->error;
                $alert_type = 'danger';
                $stmt->close();
            }
        } elseif ($_POST['action'] === 'update') {
            $leave_id = intval($_POST['leave_id']);

            if ($attachment_path) {
                // Delete previous file
                $check_stmt = $conn->prepare("SELECT attachment_path FROM employee_leaves WHERE id = ?");
                $check_stmt->bind_param("i", $leave_id);
                $check_stmt->execute();
                $check_stmt->bind_result($old_file);
                if ($check_stmt->fetch() && !empty($old_file) && file_exists(__DIR__ . '/' . $old_file)) {
                    @unlink(__DIR__ . '/' . $old_file);
                }
                $check_stmt->close();

                $stmt = $conn->prepare("
                    UPDATE employee_leaves 
                    SET employee_name = ?, employee_type = ?, department_name = ?, leave_type = ?, 
                        start_date = ?, end_date = ?, days_count = ?, 
                        status = ?, reason = ?, attachment_path = ?
                    WHERE id = ?
                ");
                $stmt->bind_param("ssssssisssi", 
                    $emp_name, $emp_type, $dept_name, $leave_type, $start_date, $end_date, 
                    $days_count, $status, $reason, $attachment_path, $leave_id
                );
            } else {
                $stmt = $conn->prepare("
                    UPDATE employee_leaves 
                    SET employee_name = ?, employee_type = ?, department_name = ?, leave_type = ?, 
                        start_date = ?, end_date = ?, days_count = ?, 
                        status = ?, reason = ?
                    WHERE id = ?
                ");
                $stmt->bind_param("ssssssissi", 
                    $emp_name, $emp_type, $dept_name, $leave_type, $start_date, $end_date, 
                    $days_count, $status, $reason, $leave_id
                );
            }

            if ($stmt->execute()) {
                $_SESSION['alert_message'] = 'زانیاری مۆڵەتەکە بە سەرکەوتوویی نوێکرایەوە.';
                $_SESSION['alert_type'] = 'success';
                $stmt->close();
                header("Location: manage_leaves.php");
                exit();
            } else {
                $alert_message = 'هەڵەیەک ڕوویدا لە نوێکردنەوەدا: ' . $stmt->error;
                $alert_type = 'danger';
                $stmt->close();
            }
        }
    }
}

// Fetch departments for dropdown
$departments = [];
$dept_query = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name ASC");
if ($dept_query) {
    while ($d = $dept_query->fetch_assoc()) {
        $departments[] = $d['department_name'];
    }
}
$past_depts_query = $conn->query("SELECT DISTINCT department_name FROM employee_leaves WHERE department_name IS NOT NULL AND TRIM(department_name) != ''");
if ($past_depts_query) {
    while ($pd = $past_depts_query->fetch_assoc()) {
        $pdName = trim($pd['department_name'] ?? '');
        if (!empty($pdName) && !in_array($pdName, $departments)) {
            $departments[] = $pdName;
        }
    }
    sort($departments);
}

// Fetch all teachers and other staff users for dropdown (use full_name if available, else username)
$all_teachers = [];
$seen_names = [];
$seen_user_ids = [];

// 1. Fetch teachers from teachers table
$teachers_query = $conn->query("
    SELECT 
        t.teacher_id,
        t.user_id,
        t.full_name,
        u.username,
        COALESCE(
            (SELECT d.department_name 
             FROM assign_teachers_courses atc 
             JOIN courses c ON atc.course_id = c.course_id 
             JOIN department d ON c.department_id = d.department_id 
             WHERE atc.teacher_id = t.teacher_id 
             LIMIT 1),
            (SELECT d2.department_name 
             FROM department d2 
             WHERE d2.head_user_id = t.user_id 
             LIMIT 1),
            ''
        ) AS dept_name
    FROM teachers t
    LEFT JOIN users u ON t.user_id = u.user_id
    ORDER BY COALESCE(NULLIF(TRIM(t.full_name), ''), u.username) ASC
");
if ($teachers_query) {
    while ($trow = $teachers_query->fetch_assoc()) {
        $fullName = trim($trow['full_name'] ?? '');
        $uName = trim($trow['username'] ?? '');
        $finalName = !empty($fullName) ? $fullName : $uName;
        if (!empty($finalName)) {
            $all_teachers[] = [
                'teacher_id' => $trow['teacher_id'],
                'user_id' => !empty($trow['user_id']) ? (int)$trow['user_id'] : null,
                'name' => $finalName,
                'dept' => trim($trow['dept_name'] ?? ''),
                'type' => 'ستافی زانستی',
                'role' => 'Teacher',
                'role_display' => 'مامۆستا',
                'is_teacher' => true
            ];
            $seen_names[mb_strtolower($finalName)] = true;
            if (!empty($trow['user_id'])) {
                $seen_user_ids[(int)$trow['user_id']] = true;
            }
        }
    }
}

// 2. Fetch other non-teacher staff users (administration, finance, supervisor, etc. - STRICTLY EXCLUDING STUDENTS)
$other_users_query = $conn->query("
    SELECT 
        u.user_id,
        u.username,
        u.role_id,
        COALESCE(r.role_name, '') AS role_name,
        COALESCE(
            (SELECT d2.department_name 
             FROM department d2 
             WHERE d2.head_user_id = u.user_id 
             LIMIT 1),
            ''
        ) AS dept_name
    FROM users u
    LEFT JOIN roles r ON u.role_id = r.role_id
    WHERE u.role_id != 2 
      AND (r.role_name IS NULL OR LOWER(r.role_name) != 'student')
      AND u.user_id NOT IN (SELECT s.user_id FROM students s WHERE s.user_id IS NOT NULL)
    ORDER BY u.username ASC
");
if ($other_users_query) {
    while ($urow = $other_users_query->fetch_assoc()) {
        $uid = (int)$urow['user_id'];
        $uName = trim($urow['username'] ?? '');
        if (empty($uName)) continue;

        // Skip if already in list (from teachers table)
        if (isset($seen_user_ids[$uid]) || isset($seen_names[mb_strtolower($uName)])) {
            continue;
        }

        $isTeacherRole = ((int)$urow['role_id'] === 3);
        $empType = $isTeacherRole ? 'ستافی زانستی' : 'ستافی کارگێڕی';
        $rName = trim($urow['role_name'] ?? '');

        $all_teachers[] = [
            'teacher_id' => null,
            'user_id' => $uid,
            'name' => $uName,
            'dept' => trim($urow['dept_name'] ?? ''),
            'type' => $empType,
            'role' => $rName,
            'is_teacher' => $isTeacherRole
        ];
        $seen_names[mb_strtolower($uName)] = true;
        $seen_user_ids[$uid] = true;
    }
}

// Sort all teachers and staff alphabetically by name
usort($all_teachers, function($a, $b) {
    return strcasecmp($a['name'], $b['name']);
});

// Check if logged-in user is a teacher and auto-fetch their name & department
$logged_in_teacher_name = '';
$logged_in_teacher_dept = '';
$is_logged_in_teacher = ($role_id == 3);

if ($is_logged_in_teacher) {
    // 1. Fetch teacher full_name from teachers
    $t_stmt = $conn->prepare("SELECT teacher_id, full_name FROM teachers WHERE user_id = ? LIMIT 1");
    if ($t_stmt) {
        $t_stmt->bind_param("i", $user_id);
        $t_stmt->execute();
        $t_res = $t_stmt->get_result();
        if ($tr = $t_res->fetch_assoc()) {
            $logged_in_teacher_name = trim($tr['full_name'] ?? '');
            $tid = (int) $tr['teacher_id'];

            // 2. Fetch teacher's department via courses if available
            $d_stmt = $conn->prepare("
                SELECT d.department_name 
                FROM assign_teachers_courses atc 
                JOIN courses c ON atc.course_id = c.course_id 
                JOIN department d ON c.department_id = d.department_id 
                WHERE atc.teacher_id = ? 
                LIMIT 1
            ");
            if ($d_stmt) {
                $d_stmt->bind_param("i", $tid);
                $d_stmt->execute();
                $d_res = $d_stmt->get_result();
                if ($dr = $d_res->fetch_assoc()) {
                    $logged_in_teacher_dept = trim($dr['department_name'] ?? '');
                }
                $d_stmt->close();
            }
        }
        $t_stmt->close();
    }

    // Check if head of a department
    if (empty($logged_in_teacher_dept)) {
        $hd_stmt = $conn->prepare("SELECT department_name FROM department WHERE head_user_id = ? LIMIT 1");
        if ($hd_stmt) {
            $hd_stmt->bind_param("i", $user_id);
            $hd_stmt->execute();
            $hd_res = $hd_stmt->get_result();
            if ($hdr = $hd_res->fetch_assoc()) {
                $logged_in_teacher_dept = trim($hdr['department_name'] ?? '');
            }
            $hd_stmt->close();
        }
    }

    if (empty($logged_in_teacher_name)) {
        $u_stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
        if ($u_stmt) {
            $u_stmt->bind_param("i", $user_id);
            $u_stmt->execute();
            $u_stmt->bind_result($uname);
            if ($u_stmt->fetch()) {
                $logged_in_teacher_name = $uname;
            }
            $u_stmt->close();
        }
    }
}

// Check if user can add a new leave (all users except admin must wait 24h since their last created leave)
$can_add_leave = true;
$leave_cooldown_message = '';
$hours_remaining = 0;
$minutes_remaining = 0;

if (!$is_admin) {
    if ($is_logged_in_teacher && !empty($logged_in_teacher_name)) {
        $cd_stmt = $conn->prepare("SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed_sec FROM employee_leaves WHERE (created_by = ? OR employee_name = ?) ORDER BY created_at DESC, id DESC LIMIT 1");
        $cd_stmt->bind_param("is", $user_id, $logged_in_teacher_name);
    } else {
        $cd_stmt = $conn->prepare("SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) AS elapsed_sec FROM employee_leaves WHERE created_by = ? ORDER BY created_at DESC, id DESC LIMIT 1");
        $cd_stmt->bind_param("i", $user_id);
    }

    if ($cd_stmt) {
        $cd_stmt->execute();
        $cd_stmt->bind_result($elapsed_sec);
        if ($cd_stmt->fetch() && $elapsed_sec !== null && $elapsed_sec < 86400) {
            $can_add_leave = false;
            $rem_sec = 86400 - $elapsed_sec;
            $hours_remaining = floor($rem_sec / 3600);
            $minutes_remaining = ceil(($rem_sec % 3600) / 60);
            if ($hours_remaining > 0) {
                $leave_cooldown_message = "تەنها دوای ٢٤ کاتژمێر لە تۆمارکردنی مۆڵەتی پێشوو دەتوانیت مۆڵەتی نوێ تۆمار بکەیت. ({$hours_remaining} کاتژمێر و {$minutes_remaining} خولەک ماوە)";
            } else {
                $leave_cooldown_message = "تەنها دوای ٢٤ کاتژمێر لە تۆمارکردنی مۆڵەتی پێشوو دەتوانیت مۆڵەتی نوێ تۆمار بکەیت. ({$minutes_remaining} خولەک ماوە)";
            }
        }
        $cd_stmt->close();
    }
}

// Fetch stats & leaves (restricted to own leaves if user is a teacher)
$total_count = 0;
$academic_count = 0;
$admin_count = 0;
$approved_count = 0;
$pending_count = 0;
$leaves = [];

if ($is_logged_in_teacher) {
    if (!empty($logged_in_teacher_name)) {
        $where_clause = " WHERE (created_by = ? OR employee_name = ?)";
        $types = "is";
        $params = [$user_id, $logged_in_teacher_name];
    } else {
        $where_clause = " WHERE created_by = ?";
        $types = "i";
        $params = [$user_id];
    }

    $stat_sql = "
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN employee_type = 'ستافی زانستی' THEN 1 ELSE 0 END) as academic_cnt,
            SUM(CASE WHEN employee_type = 'ستافی کارگێڕی' THEN 1 ELSE 0 END) as admin_cnt,
            SUM(CASE WHEN status = 'پەسەندکراو' THEN 1 ELSE 0 END) as approved_cnt,
            SUM(CASE WHEN status = 'چاوەڕوانکراو' THEN 1 ELSE 0 END) as pending_cnt
        FROM employee_leaves
        $where_clause
    ";
    $stmt_stat = $conn->prepare($stat_sql);
    if ($stmt_stat) {
        $stmt_stat->bind_param($types, ...$params);
        $stmt_stat->execute();
        $stat_res = $stmt_stat->get_result();
        if ($st = $stat_res->fetch_assoc()) {
            $total_count = (int)($st['total'] ?? 0);
            $academic_count = (int)($st['academic_cnt'] ?? 0);
            $admin_count = (int)($st['admin_cnt'] ?? 0);
            $approved_count = (int)($st['approved_cnt'] ?? 0);
            $pending_count = (int)($st['pending_cnt'] ?? 0);
        }
        $stmt_stat->close();
    }

    $leaves_sql = "SELECT * FROM employee_leaves $where_clause ORDER BY id DESC";
    $stmt_l = $conn->prepare($leaves_sql);
    if ($stmt_l) {
        $stmt_l->bind_param($types, ...$params);
        $stmt_l->execute();
        $res_l = $stmt_l->get_result();
        while ($row = $res_l->fetch_assoc()) {
            $leaves[] = $row;
        }
        $stmt_l->close();
    }
} else {
    $stat_res = $conn->query("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN employee_type = 'ستافی زانستی' THEN 1 ELSE 0 END) as academic_cnt,
            SUM(CASE WHEN employee_type = 'ستافی کارگێڕی' THEN 1 ELSE 0 END) as admin_cnt,
            SUM(CASE WHEN status = 'پەسەندکراو' THEN 1 ELSE 0 END) as approved_cnt,
            SUM(CASE WHEN status = 'چاوەڕوانکراو' THEN 1 ELSE 0 END) as pending_cnt
        FROM employee_leaves
    ");
    if ($stat_res && $st = $stat_res->fetch_assoc()) {
        $total_count = (int)($st['total'] ?? 0);
        $academic_count = (int)($st['academic_cnt'] ?? 0);
        $admin_count = (int)($st['admin_cnt'] ?? 0);
        $approved_count = (int)($st['approved_cnt'] ?? 0);
        $pending_count = (int)($st['pending_cnt'] ?? 0);
    }

    $leaves_query = $conn->query("SELECT * FROM employee_leaves ORDER BY id DESC");
    if ($leaves_query) {
        while ($row = $leaves_query->fetch_assoc()) {
            $leaves[] = $row;
        }
    }
}

$html_dir = 'rtl';
$html_lang = 'ku';
include 'header.php';
include 'navbar.php';
?>

<!-- Google Fonts & Font Awesome -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800;900&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<!-- Select2 CSS -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />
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

    .btn-action-cooldown {
        background: #64748b !important;
        color: #ffffff !important;
        border: 1px solid #64748b !important;
        cursor: not-allowed !important;
        opacity: 0.9 !important;
        box-shadow: none !important;
        transform: none !important;
    }
    .btn-action-cooldown:hover {
        background: #64748b !important;
        color: #ffffff !important;
        transform: none !important;
        box-shadow: none !important;
    }
    .btn-action-cooldown * {
        color: #ffffff !important;
    }

    .btn-action-success {
        background: #10b981;
        color: #ffffff;
        font-weight: 700;
        font-size: 0.95rem;
        padding: 12px 22px;
        border-radius: var(--radius-md);
        border: 1px solid rgba(255, 255, 255, 0.2);
        display: inline-flex;
        align-items: center;
        gap: 10px;
        box-shadow: 0 8px 16px rgba(16, 185, 129, 0.25);
        transition: all 0.2s ease;
        cursor: pointer;
        text-decoration: none;
    }
    .btn-action-success:hover {
        transform: translateY(-2px);
        background: #059669;
        color: #ffffff;
        box-shadow: 0 12px 20px rgba(16, 185, 129, 0.35);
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
    .icon-box-all { background: #e0e7ff; color: #4338ca; }
    .icon-box-academic { background: #ede9fe; color: #7c3aed; }
    .icon-box-admin { background: #fce7f3; color: #db2777; }
    .icon-box-approved { background: #dcfce7; color: #15803d; }
    .icon-box-pending { background: #fef3c7; color: #b45309; }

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
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .filter-select {
        padding: 9px 14px 9px 36px !important;
        background-position: left 10px center !important;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        font-size: 0.88rem;
        font-family: var(--font-main);
        background-color: #ffffff;
        color: var(--color-slate-700);
        outline: none;
        cursor: pointer;
        transition: border-color 0.15s ease;
    }
    .filter-select:focus {
        border-color: var(--color-primary);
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
        gap: 12px;
    }
    .table-luxury-header h3 {
        font-size: 1.15rem;
        font-weight: 800;
        color: var(--color-slate-900);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 8px;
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

    #leavesTable {
        border-collapse: separate !important;
        border-spacing: 0 !important;
        margin-bottom: 0 !important;
        width: 100% !important;
        min-width: 960px;
        table-layout: auto !important;
    }

    #leavesTable thead th {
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
    }

    #leavesTable tbody td {
        padding: 16px 16px !important;
        vertical-align: middle !important;
        border-bottom: 1px solid var(--color-slate-100) !important;
        font-size: 0.9rem;
        color: var(--color-slate-800);
    }

    #leavesTable tbody tr:hover {
        background-color: #f8fafc !important;
    }

    /* Avatar & Staff Column */
    .staff-cell {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .staff-avatar {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        background: #eef2ff;
        color: var(--color-primary);
        font-weight: 800;
        font-size: 0.95rem;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .staff-avatar.academic {
        background: #ede9fe;
        color: #7c3aed;
    }
    .staff-info-box .name {
        font-weight: 700;
        color: var(--color-slate-900);
        margin: 0;
        font-size: 0.95rem;
    }
    .staff-info-box .sub {
        font-size: 0.78rem;
        color: var(--color-slate-500);
        margin-top: 2px;
    }

    /* Pills & Badges */
    .pill-leave-type {
        font-size: 0.78rem;
        font-weight: 700;
        padding: 4px 10px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .leave-normal { background: #e0e7ff; color: #3730a3; }
    .leave-sick { background: #fee2e2; color: #991b1b; }
    .leave-maternity { background: #fce7f3; color: #9d174d; }
    .leave-unpaid { background: #fef3c7; color: #92400e; }
    .leave-hajj { background: #ecfdf5; color: #065f46; }
    .leave-other { background: #f1f5f9; color: #475569; }

    .duration-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #f8fafc;
        border: 1px solid var(--color-slate-200);
        padding: 4px 10px;
        border-radius: 20px;
        font-weight: 700;
        font-size: 0.82rem;
        color: var(--color-slate-800);
    }
    .duration-pill i {
        color: var(--color-amber);
    }

    .order-badge-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #f1f5f9;
        border: 1px solid var(--color-slate-300);
        padding: 3px 8px;
        border-radius: 6px;
        font-size: 0.8rem;
        font-weight: 600;
        color: var(--color-slate-700);
    }

    .status-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.78rem;
        font-weight: 700;
        padding: 5px 12px;
        border-radius: 30px;
    }
    .status-pill.approved { background: #dcfce7; color: #15803d; }
    .status-pill.pending { background: #fef3c7; color: #b45309; }
    .status-pill.rejected { background: #fee2e2; color: #b91c1c; }

    .status-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
    }
    .status-pill.approved .status-dot { background: #16a34a; }
    .status-pill.pending .status-dot { background: #d97706; }
    .status-pill.rejected .status-dot { background: #dc2626; }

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
    .btn-icon-action.view { background: #eef2ff; color: #4f46e5; }
    .btn-icon-action.view:hover { background: #4f46e5; color: #ffffff; }
    .btn-icon-action.edit { background: #f0fdf4; color: #16a34a; }
    .btn-icon-action.edit:hover { background: #16a34a; color: #ffffff; }
    .btn-icon-action.del { background: #fef2f2; color: #dc2626; }
    .btn-icon-action.del:hover { background: #dc2626; color: #ffffff; }

    .btn-attach {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.8rem;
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
    .form-label {
        font-weight: 700;
        font-size: 0.85rem;
        color: var(--color-slate-700);
        margin-bottom: 6px;
    }
    .form-control {
        font-family: var(--font-main);
        border-radius: 10px;
        border: 1px solid var(--color-slate-300);
        font-size: 0.92rem;
        padding: 10px 14px;
        background-color: #ffffff;
        transition: all 0.15s ease;
    }
    .form-select {
        font-family: var(--font-main);
        border-radius: 10px;
        border: 1px solid var(--color-slate-300);
        font-size: 0.92rem;
        padding: 10px 14px 10px 38px !important;
        background-position: left 0.95rem center !important;
        background-size: 16px 12px !important;
        background-color: #ffffff;
        transition: all 0.15s ease;
    }
    .form-control:focus, .form-select:focus {
        border-color: var(--color-primary);
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
    }

    /* Details List in View Modal */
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

    /* Table Footer Bar & Pagination Fix */
    .table-luxury-footer {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        padding: 16px 24px !important;
        background: #f8fafc !important;
        border-top: 1px solid var(--color-slate-200) !important;
        flex-wrap: wrap !important;
        gap: 14px !important;
    }

    .footer-info-section .dataTables_info {
        padding: 0 !important;
        margin: 0 !important;
        font-size: 0.88rem !important;
        color: var(--color-slate-600) !important;
        font-weight: 600 !important;
    }

    .footer-pagination-section .dataTables_paginate {
        padding: 0 !important;
        margin: 0 !important;
    }

    .footer-pagination-section .pagination {
        margin: 0 !important;
        display: flex !important;
        align-items: center !important;
        gap: 6px !important;
    }

    .footer-pagination-section .page-item .page-link,
    .dataTables_paginate .paginate_button {
        border-radius: 8px !important;
        padding: 6px 14px !important;
        font-size: 0.85rem !important;
        font-weight: 600 !important;
        font-family: var(--font-main) !important;
        color: var(--color-slate-700) !important;
        background: #ffffff !important;
        border: 1px solid var(--color-slate-300) !important;
        transition: all 0.15s ease !important;
        box-shadow: 0 1px 2px rgba(0,0,0,0.03) !important;
        text-decoration: none !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        cursor: pointer !important;
    }

    .footer-pagination-section .page-item.active .page-link,
    .dataTables_paginate .paginate_button.current {
        background: var(--color-primary) !important;
        border-color: var(--color-primary) !important;
        color: #ffffff !important;
    }

    .footer-pagination-section .page-item.disabled .page-link,
    .dataTables_paginate .paginate_button.disabled {
        background: #f1f5f9 !important;
        color: var(--color-slate-400) !important;
        border-color: var(--color-slate-200) !important;
        cursor: not-allowed !important;
        opacity: 0.6 !important;
    }

    .footer-pagination-section .page-item:not(.disabled):not(.active) .page-link:hover,
    .dataTables_paginate .paginate_button:not(.disabled):not(.current):hover {
        background: var(--color-slate-100) !important;
        border-color: var(--color-slate-400) !important;
        color: var(--color-primary) !important;
    }

    /* Polished Empty State inside DataTables */
    td.dataTables_empty {
        padding: 60px 20px !important;
        text-align: center !important;
        background-color: #fafafa !important;
    }

    .empty-state-box {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 20px 0;
    }
    .empty-state-icon {
        width: 72px;
        height: 72px;
        border-radius: 50%;
        background: #f1f5f9;
        color: var(--color-slate-400);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 2rem;
        margin-bottom: 16px;
        border: 1px solid var(--color-slate-200);
    }
    .empty-state-title {
        font-size: 1.15rem;
        font-weight: 800;
        color: var(--color-slate-800);
        margin-bottom: 6px;
    }
    .empty-state-desc {
        font-size: 0.9rem;
        color: var(--color-slate-500);
        margin-bottom: 20px;
        max-width: 460px;
        line-height: 1.6;
    }

    /* Select2 Custom Styling */
    .select2-container {
        width: 100% !important;
    }
    .select2-container--bootstrap-5 .select2-selection {
        font-family: var(--font-main) !important;
        border-radius: 10px !important;
        border: 1px solid var(--color-slate-300) !important;
        min-height: 44px !important;
        height: 44px !important;
        display: flex !important;
        align-items: center !important;
        font-size: 0.92rem !important;
        padding-left: 12px !important;
        padding-right: 12px !important;
        background-color: #ffffff !important;
        direction: rtl !important;
    }
    .select2-container--bootstrap-5 .select2-selection--single .select2-selection__rendered {
        padding-left: 0 !important;
        padding-right: 0 !important;
        color: var(--color-slate-800) !important;
        line-height: 42px !important;
    }
    .select2-container--bootstrap-5.select2-container--focus .select2-selection,
    .select2-container--bootstrap-5.select2-container--open .select2-selection {
        border-color: var(--color-primary) !important;
        box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15) !important;
    }
    .select2-dropdown {
        font-family: var(--font-main) !important;
        border-radius: 12px !important;
        border: 1px solid var(--color-slate-200) !important;
        box-shadow: 0 15px 30px rgba(0, 0, 0, 0.15) !important;
        z-index: 99999 !important;
        overflow: hidden !important;
    }
    .select2-search--dropdown {
        padding: 10px 12px !important;
        background: #f8fafc !important;
        border-bottom: 1px solid var(--color-slate-200) !important;
    }
    .select2-search--dropdown .select2-search__field {
        font-family: var(--font-main) !important;
        border-radius: 8px !important;
        border: 1px solid var(--color-slate-300) !important;
        padding: 8px 12px !important;
        font-size: 0.9rem !important;
        direction: rtl !important;
        text-align: right !important;
    }
    .select2-search--dropdown .select2-search__field:focus {
        border-color: var(--color-primary) !important;
        outline: none !important;
        box-shadow: 0 0 0 2px rgba(79, 70, 229, 0.15) !important;
    }
    .select2-results__options {
        max-height: 250px !important;
        direction: rtl !important;
        text-align: right !important;
        overflow-y: auto !important;
    }
    .select2-results__option {
        font-family: var(--font-main) !important;
        padding: 9px 14px !important;
        font-size: 0.9rem !important;
        text-align: right !important;
        position: static !important;
    }
    .select2-results__option--highlighted[aria-selected] {
        background-color: var(--color-primary) !important;
        color: #ffffff !important;
    }

    /* ==========================================================================
       Comprehensive Responsive Design System
       ========================================================================== */

    /* Small Laptops & Large Tablets (max-width: 1200px) */
    @media (max-width: 1200px) {
        .hub-container {
            padding: 20px 16px 60px;
        }
        .executive-header {
            padding: 28px 30px;
        }
        .metric-deck {
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 14px;
        }
    }

    /* Tablets (max-width: 992px) */
    @media (max-width: 992px) {
        .executive-header {
            padding: 24px;
        }
        .header-content-flex {
            flex-direction: column;
            align-items: stretch;
            gap: 18px;
        }
        .header-actions {
            width: 100%;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .header-actions .btn-action-primary,
        .header-actions .btn-action-success,
        .header-actions .btn-action-ghost {
            flex: 1 1 auto;
            justify-content: center;
        }
        .controls-card {
            flex-direction: column;
            align-items: stretch;
            gap: 12px;
            padding: 14px 16px;
        }
        .search-box-wrap {
            flex: none;
            width: 100%;
        }
        .filters-group {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
        }
        .filter-select {
            width: 100%;
        }
    }

    /* Small Tablets & Mobile Phones (max-width: 768px) */
    @media (max-width: 768px) {
        .hub-container {
            padding: 16px 12px 50px;
        }
        .hub-breadcrumbs {
            font-size: 0.8rem;
            margin-bottom: 14px;
            overflow-x: auto;
            white-space: nowrap;
            padding-bottom: 4px;
        }
        .executive-header {
            padding: 20px 16px;
            border-radius: var(--radius-md);
            margin-bottom: 20px;
        }
        .header-title-box h1 {
            font-size: 1.45rem;
            gap: 10px;
        }
        .header-icon-badge {
            width: 42px;
            height: 42px;
            font-size: 1.2rem;
            border-radius: 10px;
        }
        .header-title-box p {
            font-size: 0.88rem;
            line-height: 1.6;
        }
        .header-actions {
            flex-direction: column;
            gap: 8px;
        }
        .header-actions .btn-action-primary,
        .header-actions .btn-action-success,
        .header-actions .btn-action-ghost {
            width: 100%;
            padding: 11px 16px;
            font-size: 0.9rem;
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
            font-size: 0.76rem;
        }

        /* Table Card */
        .table-luxury-card {
            border-radius: var(--radius-md);
        }
        .table-luxury-header {
            padding: 14px 16px;
            flex-direction: column;
            align-items: flex-start;
            gap: 6px;
        }
        .table-luxury-header h3 {
            font-size: 1.05rem;
        }

        /* Compact Table on Mobile */
        #leavesTable thead th {
            padding: 11px 10px !important;
            font-size: 0.78rem !important;
        }
        #leavesTable tbody td {
            padding: 12px 10px !important;
            font-size: 0.84rem !important;
        }
        .staff-cell {
            gap: 8px;
        }
        .staff-avatar {
            width: 34px;
            height: 34px;
            font-size: 0.85rem;
            border-radius: 8px;
        }
        .staff-info-box .name {
            font-size: 0.88rem;
        }
        .staff-info-box .sub {
            font-size: 0.72rem;
        }
        .btn-icon-action {
            width: 32px;
            height: 32px;
            font-size: 0.82rem;
        }

        /* Footer & Pagination */
        .table-luxury-footer {
            flex-direction: column !important;
            align-items: center !important;
            text-align: center !important;
            gap: 12px !important;
            padding: 14px 16px !important;
        }
        .footer-info-section,
        .footer-pagination-section {
            width: 100%;
            display: flex;
            justify-content: center;
        }
        .footer-pagination-section .pagination {
            flex-wrap: wrap;
            justify-content: center;
            gap: 4px !important;
        }
        .footer-pagination-section .page-item .page-link,
        .dataTables_paginate .paginate_button {
            padding: 5px 10px !important;
            font-size: 0.8rem !important;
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
            padding: 16px 18px;
        }
        .modal-title {
            font-size: 1.05rem;
        }
        .modal-body {
            padding: 18px 16px;
        }
        .modal-footer {
            padding: 12px 16px;
            flex-direction: column-reverse;
            gap: 8px;
        }
        .modal-footer > button,
        .modal-footer > a {
            width: 100%;
            margin: 0 !important;
        }
    }

    /* Extra Small Phones (max-width: 480px) */
    @media (max-width: 480px) {
        .filters-group {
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
        .metric-number {
            font-size: 1.25rem;
        }
        .header-title-box h1 {
            font-size: 1.25rem;
        }
    }
</style>

<div class="hub-container">
    <!-- Breadcrumbs -->
    <div class="hub-breadcrumbs">
        <a href="index.php"><i class="fas fa-home"></i> دەستپێک</a>
        <span class="separator"><i class="fas fa-chevron-left"></i></span>
        <a href="administration.php">بەشی کارگێڕی</a>
        <span class="separator"><i class="fas fa-chevron-left"></i></span>
        <span>بەڕێوەبردنی مۆڵەتەکان</span>
    </div>

    <!-- Executive Header -->
    <div class="executive-header">
        <div class="header-content-flex">
            <div class="header-title-box">
                <h1>
                    <span class="header-icon-badge"><i class="fas fa-calendar-check"></i></span>
                    بەڕێوەبردنی مۆڵەتەکان
                </h1>
                <p>تۆمارکردن، دەستکاریکردن، بەدواداچوونی مۆڵەتە فەرمییەکانی ستافی زانستی و فەرمانبەرانی کارگێڕی بە فەرمانی کارگێڕی و هاوپێچەکان.</p>
            </div>
            <div class="header-actions">
                <?php if ($is_dean): ?>
                    <span style="display: inline-flex; align-items: center; gap: 6px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 6px 14px; border-radius: 9999px; font-weight: 700; font-size: 0.8rem;">
                        <i class="fas fa-user-shield"></i>
                        <span>ڕاگری پەیمانگە (تەنها بینین)</span>
                    </span>
                <?php elseif ($can_add_leave): ?>
                    <button type="button" class="btn-action-primary" data-bs-toggle="modal" data-bs-target="#createLeaveModal">
                        <i class="fas fa-plus-circle"></i>
                        <span>تۆمارکردنی مۆڵەتی نوێ</span>
                    </button>
                <?php else: ?>
                    <button type="button" class="btn-action-primary btn-action-cooldown" style="color: #ffffff !important;" title="<?= htmlspecialchars($leave_cooldown_message) ?>" onclick="showLeaveCooldownAlert(<?= (int)$hours_remaining ?>, <?= (int)$minutes_remaining ?>)">
                        <i class="fas fa-clock" style="color: #ffffff !important;"></i>
                        <span style="color: #ffffff !important;">تۆمارکردنی مۆڵەت (<?= $hours_remaining > 0 ? "{$hours_remaining} کاتژمێر ماوە" : "{$minutes_remaining} خولەک ماوە" ?>)</span>
                    </button>
                <?php endif; ?>
                <?php if ($is_admin || $is_dean): ?>
                    <button type="button" class="btn-action-success" data-bs-toggle="modal" data-bs-target="#exportLeavesModal">
                        <i class="fas fa-file-excel"></i>
                        <span>دەرکردنی ڕاپۆرت (Excel)</span>
                    </button>
                <?php endif; ?>
                <a href="administration.php" class="btn-action-ghost">
                    <i class="fas fa-arrow-left"></i>
                    <span>گەڕانەوە بۆ کارگێڕی</span>
                </a>
            </div>
        </div>
    </div>

    <?php if (!empty($alert_message)): ?>
        <div class="alert alert-<?= $alert_type ?> alert-dismissible fade show shadow-sm border-0 mb-4" role="alert" style="border-radius: var(--radius-md);">
            <div class="d-flex align-items-center gap-2">
                <i class="fas <?= $alert_type === 'success' ? 'fa-check-circle fs-5' : 'fa-exclamation-circle fs-5' ?>"></i>
                <strong><?= htmlspecialchars($alert_message) ?></strong>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!$is_admin && !$can_add_leave): ?>
        <div class="alert alert-warning alert-dismissible fade show shadow-sm border-0 mb-4" role="alert" style="border-radius: var(--radius-md); background: #fffbeb; border-right: 4px solid #f59e0b !important; color: #92400e;">
            <div class="d-flex align-items-center gap-2">
                <i class="fas fa-hourglass-half fs-5 text-warning"></i>
                <div>
                    <strong>ئاگاداری:</strong> <?= htmlspecialchars($leave_cooldown_message) ?>
                </div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- Metric Deck -->
    <div class="metric-deck">
        <div class="metric-card">
            <div class="metric-icon-box icon-box-all">
                <i class="fas fa-layer-group"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($total_count) ?></div>
                <div class="metric-label">کۆی گشتی مۆڵەتەکان</div>
            </div>
        </div>

        <?php if ($is_admin): ?>
            <div class="metric-card">
                <div class="metric-icon-box icon-box-academic">
                    <i class="fas fa-chalkboard-teacher"></i>
                </div>
                <div class="metric-data">
                    <div class="metric-number"><?= number_format($academic_count) ?></div>
                    <div class="metric-label">ستافی زانستی (مامۆستایان)</div>
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-icon-box icon-box-admin">
                    <i class="fas fa-user-tie"></i>
                </div>
                <div class="metric-data">
                    <div class="metric-number"><?= number_format($admin_count) ?></div>
                    <div class="metric-label">ستافی کارگێڕی (فەرمانبەران)</div>
                </div>
            </div>
        <?php endif; ?>

        <div class="metric-card">
            <div class="metric-icon-box icon-box-approved">
                <i class="fas fa-check-double"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($approved_count) ?></div>
                <div class="metric-label">مۆڵەتی پەسەندکراو</div>
            </div>
        </div>

        <div class="metric-card">
            <div class="metric-icon-box icon-box-pending">
                <i class="fas fa-hourglass-half"></i>
            </div>
            <div class="metric-data">
                <div class="metric-number"><?= number_format($pending_count) ?></div>
                <div class="metric-label">لە چاوەڕوانیدا</div>
            </div>
        </div>
    </div>

    <!-- Filter & Search Controls -->
    <div class="controls-card">
        <?php if ($is_admin): ?>
            <div class="search-box-wrap">
                <i class="fas fa-search"></i>
                <input type="text" id="customSearch" class="search-box-input" placeholder="گەڕان بەپێی ناوی ستاف یان بەش..." autocomplete="off">
            </div>
        <?php endif; ?>
        <div class="filters-group">
            <?php if ($is_admin): ?>
                <select id="filterDepartment" class="filter-select" autocomplete="off">
                    <option value="">هەموو بەشەکان</option>
                    <?php foreach ($departments as $dname): ?>
                        <option value="<?= htmlspecialchars($dname) ?>"><?= htmlspecialchars($dname) ?></option>
                    <?php endforeach; ?>
                </select>

                <select id="filterStaffType" class="filter-select" autocomplete="off">
                    <option value="">هەموو ستافەکان</option>
                    <option value="ستافی زانستی">ستافی زانستی</option>
                    <option value="ستافی کارگێڕی">ستافی کارگێڕی</option>
                </select>
            <?php endif; ?>

            <select id="filterLeaveType" class="filter-select" autocomplete="off">
                <option value="">هەموو جۆرەکانی مۆڵەت</option>
                <option value="مۆڵەتی ئاسایی">مۆڵەتی ئاسایی</option>
                <option value="مۆڵەتی نەخۆشی">مۆڵەتی نەخۆشی</option>
                <option value="مۆڵەتی تر">مۆڵەتی تر</option>
            </select>

            <select id="filterStatus" class="filter-select" autocomplete="off">
                <option value="">هەموو دۆخەکان</option>
                <option value="پەسەندکراو">پەسەندکراو</option>
                <option value="چاوەڕوانکراو">چاوەڕوانکراو</option>
                <option value="ڕەتکراوە">ڕەتکراوە</option>
            </select>
        </div>
    </div>

    <!-- Data Table Card -->
    <div class="table-luxury-card">
        <div class="table-luxury-header">
            <h3><i class="fas fa-list-ul text-primary"></i> <?= $is_logged_in_teacher ? 'مۆڵەتەکانی من' : 'تۆماری گشتی مۆڵەتەکان' ?></h3>
            <span class="text-muted small">کۆی پیشاندراو: <strong id="displayedCount"><?= count($leaves) ?></strong> مۆڵەت</span>
        </div>

        <?php if (empty($leaves)): ?>
            <div class="empty-state-box py-5">
                <div class="empty-state-icon"><i class="fas fa-calendar-times"></i></div>
                <div class="empty-state-title"><?= $is_logged_in_teacher ? 'هیچ مۆڵەتێکت تۆمار نەکردووە' : 'هیچ مۆڵەتێک تۆمار نەکراوە' ?></div>
                <div class="empty-state-desc"><?= $is_logged_in_teacher ? 'تائێستا هیچ داواکارییەکی مۆڵەتت تۆمار نەکردووە. دەتوانیت لە ڕێگەی دوگمەی خوارەوە داوای مۆڵەتی نوێ بکەیت.' : 'تائێستا هیچ مۆڵەتێک بۆ کارمەند یان مامۆستایان تۆمار نەکراوە. دەتوانیت لە ڕێگەی دوگمەی خوارەوە یەکەم مۆڵەت تۆماربکەیت.' ?></div>
                <?php if ($can_add_leave): ?>
                    <button type="button" class="btn btn-primary px-4 py-2 rounded-pill fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#createLeaveModal">
                        <i class="fas fa-plus-circle me-1"></i> تۆمارکردنی مۆڵەتی نوێ
                    </button>
                <?php else: ?>
                    <button type="button" class="btn btn-secondary px-4 py-2 rounded-pill fw-bold shadow-sm" disabled title="<?= htmlspecialchars($leave_cooldown_message) ?>">
                        <i class="fas fa-clock me-1"></i> مۆڵەتی نوێ (<?= $hours_remaining > 0 ? "{$hours_remaining} کاتژمێر ماوە" : "{$minutes_remaining} خولەک ماوە" ?>)
                    </button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table id="leavesTable" class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width: 48px; text-align: center;">#</th>
                            <th style="min-width: 220px;">کارمەند / مامۆستا</th>
                            <th style="white-space: nowrap;">جۆری ستاف</th>
                            <th style="min-width: 170px;">بەش / یەکە</th>
                            <th style="white-space: nowrap;">جۆری مۆڵەت</th>
                            <th style="white-space: nowrap;">ماوە و بەروار</th>
                            <th style="white-space: nowrap;">دۆخ</th>
                            <th style="width: 80px; white-space: nowrap;" class="text-center">بەڵگەنامە</th>
                            <th style="width: 110px; white-space: nowrap;" class="text-center">کردارەکان</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($leaves as $idx => $row): 
                            $firstChar = mb_substr(trim($row['employee_name']), 0, 1, 'UTF-8');
                            $isAcademic = ($row['employee_type'] === 'ستافی زانستی');
                            
                            $leaveTypeClass = 'leave-other';
                            if (str_contains($row['leave_type'], 'ئاسایی')) $leaveTypeClass = 'leave-normal';
                            elseif (str_contains($row['leave_type'], 'نەخۆشی')) $leaveTypeClass = 'leave-sick';
                        ?>
                            <tr class="leave-row" 
                                style="<?= $idx >= 15 ? 'display: none;' : '' ?>"
                                data-name="<?= htmlspecialchars(mb_strtolower($row['employee_name'])) ?>" 
                                data-dept="<?= htmlspecialchars($row['department_name'] ?: '') ?>" 
                                data-staff="<?= htmlspecialchars($row['employee_type']) ?>" 
                                data-leave="<?= htmlspecialchars($row['leave_type']) ?>" 
                                data-status="<?= htmlspecialchars($row['status']) ?>">
                                <td class="text-muted small text-center"><?= $idx + 1 ?></td>
                                <td>
                                    <div class="staff-cell">
                                        <div class="staff-avatar <?= $isAcademic ? 'academic' : '' ?>">
                                            <?= htmlspecialchars($firstChar) ?>
                                        </div>
                                        <div class="staff-info-box">
                                            <p class="name"><?= htmlspecialchars($row['employee_name']) ?></p>
                                            <div class="sub"><i class="far fa-clock me-1"></i> تۆمارکراو: <?= date('Y/m/d', strtotime($row['created_at'])) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border">
                                        <i class="fas <?= $isAcademic ? 'fa-graduation-cap text-purple' : 'fa-briefcase text-secondary' ?> me-1"></i>
                                        <?= htmlspecialchars($row['employee_type']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="fw-semibold text-slate-700"><?= htmlspecialchars($row['department_name'] ?: 'دیارینەکراو') ?></span>
                                </td>
                                <td>
                                    <span class="pill-leave-type <?= $leaveTypeClass ?>">
                                        <i class="fas fa-tag"></i>
                                        <?= htmlspecialchars($row['leave_type']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div>
                                        <span class="duration-pill mb-1">
                                            <i class="fas fa-calendar-day"></i>
                                            <?= intval($row['days_count']) ?> ڕۆژ
                                        </span>
                                        <div class="text-muted small" dir="ltr" style="font-size: 0.8rem;">
                                            <?= htmlspecialchars($row['start_date']) ?> → <?= htmlspecialchars($row['end_date']) ?>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if ($row['status'] === 'پەسەندکراو'): ?>
                                        <span class="status-pill approved"><span class="status-dot"></span> پەسەندکراو</span>
                                    <?php elseif ($row['status'] === 'چاوەڕوانکراو'): ?>
                                        <span class="status-pill pending"><span class="status-dot"></span> لە چاوەڕوانیدا</span>
                                    <?php else: ?>
                                        <span class="status-pill rejected"><span class="status-dot"></span> ڕەتکراوە</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if (!empty($row['attachment_path'])): ?>
                                        <a href="<?= htmlspecialchars($row['attachment_path']) ?>" target="_blank" class="btn-attach" title="بینین یان داگرتنی فایل">
                                            <i class="fas fa-paperclip text-primary"></i>
                                            <span>فایل</span>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">نییە</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <button type="button" class="btn-icon-action view" onclick='viewLeave(<?= json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' title="پیشاندانی وردەکاری">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                        <?php if (!$is_dean): ?>
                                        <button type="button" class="btn-icon-action edit" onclick='editLeave(<?= json_encode($row, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' title="دەستکاریکردن">
                                            <i class="fas fa-pen"></i>
                                        </button>
                                        <?php if ($is_admin): ?>
                                            <button type="button" class="btn-icon-action del" onclick="confirmDelete(<?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['employee_name'])) ?>')" title="سڕینەوە">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="noMatchRow" style="display: none;">
                            <td colspan="9" class="text-center py-5">
                                <div class="empty-state-box py-2">
                                    <div class="empty-state-icon"><i class="fas fa-search-minus"></i></div>
                                    <div class="empty-state-title">هیچ ئەنجامێک نەدۆزرایەوە</div>
                                    <div class="empty-state-desc">هیچ مۆڵەتێک بەپێی ئەم گەڕان و فلتەرانە نەدۆزرایەوە.</div>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="table-luxury-footer">
                <div class="footer-info-section">
                    <span id="pageInfoText">پیشاندانی ۱ تا <?= min(15, count($leaves)) ?> لە کۆی <?= count($leaves) ?> مۆڵەت</span>
                </div>
                <div class="footer-pagination-section" <?= count($leaves) <= 15 ? 'style="display:none;"' : '' ?>>
                    <div class="pagination align-items-center">
                        <button type="button" id="btnPrev" class="page-link" disabled><i class="fas fa-chevron-right me-1"></i> پێشوو</button>
                        <span id="currentPageBadge" class="badge bg-white text-dark border px-3 py-2 mx-1">پەڕەی ۱</span>
                        <button type="button" id="btnNext" class="page-link"><i class="fas fa-chevron-left ms-1"></i> دواتر</button>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Modal: Cooldown Alert (Fallback) -->
<div class="modal fade" id="cooldownAlertModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 450px;">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px; overflow: hidden; font-family: var(--font-main);">
            <div class="modal-body text-center p-4">
                <div style="width: 76px; height: 76px; margin: 0 auto 16px; border-radius: 50%; background: #fffbeb; border: 2px solid #fef3c7; display: flex; align-items: center; justify-content: center; box-shadow: 0 10px 25px -5px rgba(245, 158, 11, 0.25);">
                    <i class="fas fa-hourglass-half" style="font-size: 34px; color: #d97706;"></i>
                </div>
                <h3 style="font-size: 1.45rem; font-weight: 800; color: #0f172a; margin-bottom: 10px;">ئاگاداری مۆڵەت</h3>
                <p style="font-size: 0.98rem; color: #475569; line-height: 1.8; margin-bottom: 22px;">
                    تەنها دوای <strong style="color: #4f46e5; font-weight: 700;">٢٤ کاتژمێر</strong> لە تۆمارکردنی مۆڵەتی پێشوو دەتوانیت مۆڵەتی نوێ تۆمار بکەیت.
                </p>
                <div style="background: linear-gradient(135deg, #f8fafc, #f1f5f9); border: 1.5px dashed #cbd5e1; border-radius: 16px; padding: 16px 22px; display: inline-flex; align-items: center; gap: 14px; box-shadow: 0 2px 8px rgba(0,0,0,0.03);">
                    <div style="width: 44px; height: 44px; border-radius: 12px; background: #ffffff; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 8px rgba(0,0,0,0.06); color: #d97706; font-size: 1.25rem;">
                        <i class="far fa-clock"></i>
                    </div>
                    <div style="text-align: right;">
                        <div style="font-size: 0.8rem; color: #64748b; font-weight: 600; margin-bottom: 2px;">کاتی ماوە بۆ مۆڵەتی نوێ:</div>
                        <div style="font-size: 1.15rem; font-weight: 800; color: #0f172a;"><?= $hours_remaining > 0 ? "{$hours_remaining} کاتژمێر و {$minutes_remaining} خولەک" : "{$minutes_remaining} خولەک" ?> ماوە</div>
                    </div>
                </div>
                <div class="mt-4">
                    <button type="button" class="btn btn-primary px-5 py-2 fw-bold shadow-sm" data-bs-dismiss="modal" style="border-radius: 12px;">
                        <i class="fas fa-check ms-1"></i> تێگەیشتم
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Create Leave -->
<div class="modal fade" id="createLeaveModal" tabindex="-1" aria-labelledby="createLeaveModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form action="manage_leaves.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="create">
                <div class="modal-header">
                    <h5 class="modal-title" id="createLeaveModalLabel">
                        <i class="fas fa-calendar-plus text-primary"></i>
                        تۆمارکردنی مۆڵەتی نوێ
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if (!$can_add_leave): ?>
                        <div class="alert alert-warning mb-3">
                            <i class="fas fa-exclamation-triangle me-1"></i> <?= htmlspecialchars($leave_cooldown_message) ?>
                        </div>
                    <?php endif; ?>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0"><i class="fas fa-user text-primary me-1"></i> ناوی کارمەند یان مامۆستا <span class="text-danger">*</span></label>
                                <?php if (!$is_logged_in_teacher): ?>
                                    <button type="button" class="btn btn-link p-0 text-decoration-none fw-semibold" id="toggleNameModeBtn" style="font-size: 0.8rem;" onclick="toggleNameInputMode()">
                                        <i class="fas fa-plus-circle me-1"></i><span id="toggleNameModeText">ناوی نوێ (لە داتابەیس نییە)</span>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <?php if ($is_logged_in_teacher): ?>
                                <input type="text" name="employee_name" class="form-control" value="<?= htmlspecialchars($logged_in_teacher_name) ?>" readonly style="background-color: #f8fafc;" required>
                            <?php else: ?>
                                <div id="teacherSelectBoxWrapper">
                                    <select name="employee_name" id="teacher_select_input" class="form-select" dir="rtl" onchange="onTeacherSelected(this)" required>
                                        <option value="">-- مامۆستایەک هەڵبژێرە (<?= count($all_teachers) ?> مامۆستا) --</option>
                                        <option value="__NEW_EMPLOYEE__" class="text-primary fw-bold">➕ نووسینی ناوی نوێ (کارمەندی تر / لە داتابەیس نییە)...</option>
                                        <?php foreach ($all_teachers as $t): ?>
                                            <option value="<?= htmlspecialchars($t['name']) ?>" data-dept="<?= htmlspecialchars($t['dept']) ?>" data-type="<?= htmlspecialchars($t['type']) ?>">
                                                <?= htmlspecialchars($t['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div id="customNameInputWrapper" style="display: none;">
                                    <div class="input-group">
                                        <span class="input-group-text bg-light"><i class="fas fa-user-edit text-primary"></i></span>
                                        <input type="text" id="custom_name_input" class="form-control" placeholder="ناوی سیانی یان چواری بنووسە...">
                                        <button type="button" class="btn btn-outline-secondary" onclick="toggleNameInputMode(false)" title="گەڕانەوە بۆ لیستی مامۆستایان">
                                            <i class="fas fa-list me-1"></i> مامۆستایان
                                        </button>
                                    </div>
                                    <div class="form-text text-muted small mt-1">
                                        <i class="fas fa-info-circle text-primary me-1"></i> ئەم ناوە تەنها بۆ ئەم مۆڵەتە تۆمار دەکرێت و بۆ لیستی مامۆستایان زیاد نابێت.
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><i class="fas fa-id-badge text-primary me-1"></i> جۆری ستاف <span class="text-danger">*</span></label>
                            <select name="employee_type" class="form-select" required>
                                <option value="ستافی زانستی" <?= $is_logged_in_teacher ? 'selected' : '' ?>>ستافی زانستی (مامۆستا)</option>
                                <option value="ستافی کارگێڕی" <?= !$is_logged_in_teacher ? 'selected' : '' ?>>ستافی کارگێڕی (فەرمانبەر)</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0"><i class="fas fa-building text-primary me-1"></i> بەش یان یەکە <span class="text-danger">*</span></label>
                                <button type="button" class="btn btn-link p-0 text-decoration-none fw-semibold" id="toggleDeptModeBtn" style="font-size: 0.8rem;" onclick="toggleDeptInputMode()">
                                    <i class="fas fa-plus-circle me-1"></i><span id="toggleDeptModeText">بەش/یەکەی نوێ</span>
                                </button>
                            </div>
                            <div id="deptSelectBoxWrapper">
                                <select name="department_name" id="department_select_input" class="form-select" onchange="onDeptSelected(this)" required>
                                    <option value="">-- بەش یان یەکە هەڵبژێرە --</option>
                                    <option value="__NEW_DEPARTMENT__" class="text-primary fw-bold">➕ نووسینی بەش یان یەکەی نوێ...</option>
                                    <?php foreach ($departments as $dname): ?>
                                        <option value="<?= htmlspecialchars($dname) ?>"><?= htmlspecialchars($dname) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div id="customDeptInputWrapper" style="display: none;">
                                <div class="input-group">
                                    <span class="input-group-text bg-light"><i class="fas fa-building text-primary"></i></span>
                                    <input type="text" id="custom_dept_input" class="form-control" placeholder="ناوی بەش یان یەکە بنووسە...">
                                    <button type="button" class="btn btn-outline-secondary" onclick="toggleDeptInputMode(false)" title="گەڕانەوە بۆ لیستی بەشەکان">
                                        <i class="fas fa-list me-1"></i> بەشەکان
                                    </button>
                                </div>
                                <div class="form-text text-muted small mt-1">
                                    <i class="fas fa-info-circle text-primary me-1"></i> ئەم ناوە تەنها بۆ ئەم مۆڵەتە تۆمار دەکرێت.
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-tags text-primary me-1"></i> جۆری مۆڵەت <span class="text-danger">*</span></label>
                            <select name="leave_type" class="form-select" required>
                                <option value="مۆڵەتی ئاسایی">مۆڵەتی ئاسایی</option>
                                <option value="مۆڵەتی نەخۆشی">مۆڵەتی نەخۆشی</option>
                                <option value="مۆڵەتی تر">مۆڵەتی تر</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-tasks text-primary me-1"></i> دۆخی مۆڵەت</label>
                            <?php if ($role_id != 8): ?>
                                <input type="text" class="form-control bg-light" value="چاوەڕوانکراو" readonly>
                                <input type="hidden" name="status" value="چاوەڕوانکراو">
                            <?php else: ?>
                                <select name="status" class="form-select">
                                    <option value="پەسەندکراو" selected>پەسەندکراو</option>
                                    <option value="چاوەڕوانکراو">چاوەڕوانکراو</option>
                                    <option value="ڕەتکراوە">ڕەتکراوە</option>
                                </select>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label"><i class="far fa-calendar-alt text-primary me-1"></i> بەرواری دەستپێک <span class="text-danger">*</span></label>
                            <input type="date" name="start_date" id="add_start_date" class="form-control" required onchange="calculateDays('add')">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="far fa-calendar-check text-primary me-1"></i> بەرواری کۆتایی <span class="text-danger">*</span></label>
                            <input type="date" name="end_date" id="add_end_date" class="form-control" required onchange="calculateDays('add')">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-calculator text-primary me-1"></i> ماوە (ڕۆژ)</label>
                            <input type="number" name="days_count" id="add_days_count" class="form-control" value="1" min="1" required>
                        </div>

                        <div class="col-12">
                            <label class="form-label"><i class="fas fa-comment-alt text-primary me-1"></i> هۆکار و تێبینی</label>
                            <textarea name="reason" class="form-control" rows="2" placeholder="تێبینی یان هۆکاری مۆڵەت بنووسە..."></textarea>
                        </div>

                        <div class="col-12">
                            <label class="form-label"><i class="fas fa-file-upload text-primary me-1"></i> بەڵگەنامە / نوسراو (PDF یان وێنە)</label>
                            <input type="file" name="attachment" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.docx">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">پاشگەزبوونەوە</button>
                    <button type="submit" class="btn btn-primary px-4 fw-bold" <?= !$can_add_leave ? 'disabled' : '' ?>><i class="fas fa-save me-1"></i> تۆمارکردنی مۆڵەت</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: Edit Leave -->
<div class="modal fade" id="editLeaveModal" tabindex="-1" aria-labelledby="editLeaveModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <form action="manage_leaves.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="leave_id" id="edit_leave_id">
                <div class="modal-header">
                    <h5 class="modal-title" id="editLeaveModalLabel">
                        <i class="fas fa-edit text-success"></i>
                        دەستکاریکردنی مۆڵەت
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><i class="fas fa-user text-primary me-1"></i> ناوی کارمەند یان مامۆستا <span class="text-danger">*</span></label>
                            <input type="text" name="employee_name" id="edit_employee_name" list="editTeachersDatalist" class="form-control <?= ($role_id != 8) ? 'bg-light' : '' ?>" <?= ($role_id != 8) ? 'readonly' : '' ?> placeholder="ناوی مامۆستا یان کارمەند بنووسە..." required>
                            <datalist id="editTeachersDatalist">
                                <?php foreach ($all_teachers as $t): ?>
                                    <option value="<?= htmlspecialchars($t['name']) ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><i class="fas fa-id-badge text-primary me-1"></i> جۆری ستاف <span class="text-danger">*</span></label>
                            <select name="employee_type" id="edit_employee_type" class="form-select" required>
                                <option value="ستافی کارگێڕی">ستافی کارگێڕی (فەرمانبەر)</option>
                                <option value="ستافی زانستی">ستافی زانستی (مامۆستا)</option>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-building text-primary me-1"></i> بەش یان یەکە <span class="text-danger">*</span></label>
                            <select name="department_name" id="edit_department_name" class="form-select" required>
                                <option value="">-- بەش یان یەکە هەڵبژێرە --</option>
                                <?php foreach ($departments as $dname): ?>
                                    <option value="<?= htmlspecialchars($dname) ?>"><?= htmlspecialchars($dname) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-tags text-primary me-1"></i> جۆری مۆڵەت <span class="text-danger">*</span></label>
                            <select name="leave_type" id="edit_leave_type" class="form-select" required>
                                <option value="مۆڵەتی ئاسایی">مۆڵەتی ئاسایی</option>
                                <option value="مۆڵەتی نەخۆشی">مۆڵەتی نەخۆشی</option>
                                <option value="مۆڵەتی تر">مۆڵەتی تر</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-tasks text-primary me-1"></i> دۆخی مۆڵەت</label>
                            <?php if ($role_id != 8): ?>
                                <input type="text" id="edit_status_display" class="form-control bg-light" readonly>
                                <input type="hidden" name="status" id="edit_status">
                            <?php else: ?>
                                <select name="status" id="edit_status" class="form-select">
                                    <option value="پەسەندکراو">پەسەندکراو</option>
                                    <option value="چاوەڕوانکراو">چاوەڕوانکراو</option>
                                    <option value="ڕەتکراوە">ڕەتکراوە</option>
                                </select>
                            <?php endif; ?>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label"><i class="far fa-calendar-alt text-primary me-1"></i> بەرواری دەستپێک <span class="text-danger">*</span></label>
                            <input type="date" name="start_date" id="edit_start_date" class="form-control" required onchange="calculateDays('edit')">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="far fa-calendar-check text-primary me-1"></i> بەرواری کۆتایی <span class="text-danger">*</span></label>
                            <input type="date" name="end_date" id="edit_end_date" class="form-control" required onchange="calculateDays('edit')">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><i class="fas fa-calculator text-primary me-1"></i> ماوە (ڕۆژ)</label>
                            <input type="number" name="days_count" id="edit_days_count" class="form-control" min="1" required>
                        </div>

                        <div class="col-12">
                            <label class="form-label"><i class="fas fa-comment-alt text-primary me-1"></i> هۆکار و تێبینی</label>
                            <textarea name="reason" id="edit_reason" class="form-control" rows="2"></textarea>
                        </div>

                        <div class="col-12">
                            <label class="form-label"><i class="fas fa-file-upload text-primary me-1"></i> گۆڕینی فایلی هاوپێچ (ئارەزوومەندانە)</label>
                            <input type="file" name="attachment" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.docx">
                            <div id="edit_current_file" class="mt-2 text-muted small"></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">پاشگەزبوونەوە</button>
                    <button type="submit" class="btn btn-success px-4 fw-bold"><i class="fas fa-check me-1"></i> نوێکردنەوەی مۆڵەت</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: View Details -->
<div class="modal fade" id="viewLeaveModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="fas fa-info-circle text-primary"></i>
                    تەواوی وردەکارییەکانی مۆڵەت
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-user me-1"></i> ناوی کارمەند:</span>
                    <span class="val" id="view_emp_name"></span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-id-badge me-1"></i> جۆری ستاف:</span>
                    <span class="val" id="view_emp_type"></span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-building me-1"></i> بەش / یەکە:</span>
                    <span class="val" id="view_dept"></span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-tag me-1"></i> جۆری مۆڵەت:</span>
                    <span class="val text-primary" id="view_leave_type"></span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-calendar-alt me-1"></i> ماوەی مۆڵەت:</span>
                    <span class="val"><span id="view_days"></span> ڕۆژ (<span id="view_dates" dir="ltr"></span>)</span>
                </div>
                <div class="detail-card-row">
                    <span class="label"><i class="fas fa-check-circle me-1"></i> دۆخی مۆڵەت:</span>
                    <span class="val" id="view_status"></span>
                </div>
                <div class="detail-card-row flex-column align-items-start">
                    <span class="label mb-2"><i class="fas fa-align-left me-1"></i> هۆکار / تێبینی:</span>
                    <div id="view_reason" class="text-slate-700 small w-100 p-2 bg-light rounded"></div>
                </div>
                <div class="detail-card-row" id="view_file_row">
                    <span class="label"><i class="fas fa-paperclip me-1"></i> فایلی هاوپێچ:</span>
                    <a id="view_file_link" href="#" target="_blank" class="btn btn-sm btn-primary">
                        <i class="fas fa-external-link-alt me-1"></i> بینین / داگرتن
                    </a>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">داخستن</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Delete Confirmation -->
<div class="modal fade" id="deleteConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <form action="manage_leaves.php" method="POST">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="leave_id" id="delete_leave_id">
                <div class="modal-body text-center p-4">
                    <div class="text-danger mb-3">
                        <i class="fas fa-exclamation-triangle fa-3x"></i>
                    </div>
                    <h6 class="fw-bold mb-2">دڵنیایت لە سڕینەوە؟</h6>
                    <p class="text-muted small mb-0">ئایا دڵنیایت دەتەوێت مۆڵەتی <strong id="delete_emp_name"></strong> بسڕیتەوە؟ ئەم کردارە ناگەڕێتەوە.</p>
                </div>
                <div class="modal-footer justify-content-center border-0 pt-0">
                    <button type="button" class="btn btn-light px-3" data-bs-dismiss="modal">نەخێر</button>
                    <button type="submit" class="btn btn-danger px-4 fw-bold">بەڵێ، بسڕەوە</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($is_admin): ?>
<!-- Modal: Export Leaves to Excel -->
<div class="modal fade" id="exportLeavesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg border-0" style="border-radius: 16px; overflow: hidden;">
            <div class="modal-header text-white" style="background: linear-gradient(135deg, #065f46 0%, #059669 100%); padding: 18px 24px;">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2 m-0">
                    <i class="fas fa-file-excel fs-4 text-warning"></i>
                    <span>دەرکردنی ڕاپۆرتی مۆڵەتەکان (Excel)</span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="export_leaves_excel.php" method="GET" target="_blank">
                <div class="modal-body p-4">
                    <p class="text-muted small mb-4">
                        فایلی ئەکسێل گشت زانیارییەکانی مۆڵەت لەخۆدەگرێت، لەگەڵ هەژمارکردنی سەرجەمی ڕۆژەکانی مۆڵەتی پەسەندکراو لە خوارەوە.
                    </p>

                    <div class="mb-4">
                        <label class="form-label fw-bold text-dark mb-2">
                            <i class="fas fa-filter text-success me-1"></i>
                            دیاریکردنی جۆری ڕاپۆرت:
                        </label>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="export-scope-card p-3 border rounded text-center d-block position-relative h-100" id="scopeCardAll" style="cursor: pointer; transition: all 0.2s; border-color: #059669 !important; background-color: #ecfdf5;">
                                    <input type="radio" name="export_scope" value="all" id="scope_all" class="visually-hidden" checked onchange="handleExportScopeChange('all')">
                                    <i class="fas fa-users fa-2x mb-2 d-block" style="color: #059669;"></i>
                                    <strong class="d-block text-dark">هەموو مامۆستایان</strong>
                                    <span class="text-muted small">گشت ستاف و فەرمانبەران</span>
                                </label>
                            </div>
                            <div class="col-6">
                                <label class="export-scope-card p-3 border rounded text-center d-block position-relative h-100" id="scopeCardSpecific" style="cursor: pointer; transition: all 0.2s; border-color: #cbd5e1; background-color: #ffffff;">
                                    <input type="radio" name="export_scope" value="specific" id="scope_specific" class="visually-hidden" onchange="handleExportScopeChange('specific')">
                                    <i class="fas fa-user-tie fa-2x mb-2 d-block text-secondary"></i>
                                    <strong class="d-block text-dark">مامۆستای دیاریکراو</strong>
                                    <span class="text-muted small">هەڵبژاردنی کەسی</span>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Specific Teacher Select Box -->
                    <div class="mb-3" id="exportSpecificTeacherWrapper" style="display: none;">
                        <label class="form-label fw-bold text-dark">
                            <i class="fas fa-chalkboard-teacher text-primary me-1"></i>
                            ناوی مامۆستا یان فەرمانبەر: <span class="text-danger">*</span>
                        </label>
                        <select name="teacher_name" id="export_teacher_select" class="form-select" style="width: 100%;">
                            <option value="">-- مامۆستا / فەرمانبەر هەڵبژێرە --</option>
                            <?php foreach ($all_teachers as $t): ?>
                                <option value="<?= htmlspecialchars($t['name']) ?>">
                                    <?= htmlspecialchars($t['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Additional Filters -->
                    <div class="row g-2 pt-3 border-top">
                        <div class="col-6">
                            <label class="form-label small text-muted"><i class="fas fa-tasks me-1"></i> دۆخی مۆڵەت:</label>
                            <select name="status" class="form-select form-select-sm">
                                <option value="all">هەموو دۆخەکان</option>
                                <option value="پەسەندکراو">پەسەندکراو</option>
                                <option value="چاوەڕوانکراو">چاوەڕوانکراو</option>
                                <option value="ڕەتکراوە">ڕەتکراوە</option>
                            </select>
                        </div>
                        <div class="col-6">
                            <label class="form-label small text-muted"><i class="fas fa-tags me-1"></i> جۆری مۆڵەت:</label>
                            <select name="leave_type" class="form-select form-select-sm">
                                <option value="all">هەموو جۆرەکان</option>
                                <option value="مۆڵەتی ئاسایی">مۆڵەتی ئاسایی</option>
                                <option value="مۆڵەتی نەخۆشی">مۆڵەتی نەخۆشی</option>
                                <option value="مۆڵەتی تر">مۆڵەتی تر</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light p-3 border-0">
                    <button type="button" class="btn btn-light px-3" data-bs-dismiss="modal">داخستن</button>
                    <button type="submit" class="btn btn-success px-4 fw-bold d-flex align-items-center gap-2" style="background-color: #059669; border-color: #059669;">
                        <i class="fas fa-file-excel"></i>
                        <span>داگرتنی پەڕگەی Excel (.xlsx)</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- JQuery & Select2 JS -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>

<script>
(function() {
    let currentPage = 1;
    const pageSize = 15;

    const searchInput = document.getElementById('customSearch');
    const deptSelect = document.getElementById('filterDepartment');
    const staffSelect = document.getElementById('filterStaffType');
    const leaveSelect = document.getElementById('filterLeaveType');
    const statusSelect = document.getElementById('filterStatus');
    const noMatchRow = document.getElementById('noMatchRow');
    const displayedCount = document.getElementById('displayedCount');
    const pageInfoText = document.getElementById('pageInfoText');
    const currentPageBadge = document.getElementById('currentPageBadge');
    const btnPrev = document.getElementById('btnPrev');
    const btnNext = document.getElementById('btnNext');
    const footerPagination = document.querySelector('.footer-pagination-section');
    const tableFooter = document.querySelector('.table-luxury-footer');

    // Reset controls to clean state on load
    if (searchInput) searchInput.value = '';
    if (deptSelect) deptSelect.value = '';
    if (staffSelect) staffSelect.value = '';
    if (leaveSelect) leaveSelect.value = '';
    if (statusSelect) statusSelect.value = '';

    function applyFilters() {
        const rows = document.querySelectorAll('#leavesTable tbody tr.leave-row');
        if (!rows.length) return;

        const searchVal = (searchInput ? searchInput.value : '').toLowerCase().trim();
        const deptVal = deptSelect ? deptSelect.value : '';
        const staffVal = staffSelect ? staffSelect.value : '';
        const leaveVal = leaveSelect ? leaveSelect.value : '';
        const statusVal = statusSelect ? statusSelect.value : '';

        const matched = [];

        rows.forEach(r => {
            const name = (r.getAttribute('data-name') || '').toLowerCase();
            const dept = r.getAttribute('data-dept') || '';
            const staff = r.getAttribute('data-staff') || '';
            const leave = r.getAttribute('data-leave') || '';
            const status = r.getAttribute('data-status') || '';

            const mSearch = !searchVal || name.includes(searchVal) || dept.toLowerCase().includes(searchVal);
            const mDept = !deptVal || dept === deptVal;
            const mStaff = !staffVal || staff === staffVal;
            const mLeave = !leaveVal || leave.includes(leaveVal);
            const mStatus = !statusVal || status === statusVal;

            if (mSearch && mDept && mStaff && mLeave && mStatus) {
                matched.push(r);
            } else {
                r.style.display = 'none';
            }
        });

        const total = matched.length;
        if (displayedCount) displayedCount.textContent = total;

        if (total === 0) {
            if (noMatchRow) noMatchRow.style.display = '';
            if (tableFooter) tableFooter.style.display = 'none';
            return;
        } else {
            if (noMatchRow) noMatchRow.style.display = 'none';
        }

        const totalPages = Math.ceil(total / pageSize) || 1;
        if (currentPage > totalPages) currentPage = 1;

        const start = (currentPage - 1) * pageSize;
        const end = start + pageSize;

        matched.forEach((r, idx) => {
            if (idx >= start && idx < end) {
                r.style.display = '';
            } else {
                r.style.display = 'none';
            }
        });

        if (pageInfoText) {
            pageInfoText.textContent = `پیشاندانی ${start + 1} تا ${Math.min(end, total)} لە کۆی ${total} مۆڵەت`;
        }
        if (currentPageBadge) {
            currentPageBadge.textContent = `پەڕەی ${currentPage} لە ${totalPages}`;
        }
        if (btnPrev) btnPrev.disabled = (currentPage <= 1);
        if (btnNext) btnNext.disabled = (currentPage >= totalPages);

        if (footerPagination) {
            footerPagination.style.display = (totalPages <= 1) ? 'none' : '';
        }
        if (tableFooter) tableFooter.style.display = '';
    }

    if (searchInput) {
        searchInput.addEventListener('input', function() {
            currentPage = 1;
            applyFilters();
        });
    }

    [deptSelect, staffSelect, leaveSelect, statusSelect].forEach(el => {
        if (el) {
            el.addEventListener('change', function() {
                currentPage = 1;
                applyFilters();
            });
        }
    });

    if (btnPrev) {
        btnPrev.addEventListener('click', function() {
            if (currentPage > 1) {
                currentPage--;
                applyFilters();
            }
        });
    }

    if (btnNext) {
        btnNext.addEventListener('click', function() {
            currentPage++;
            applyFilters();
        });
    }
})();

function calculateDays(prefix) {
    const sDate = document.getElementById(prefix + '_start_date').value;
    const eDate = document.getElementById(prefix + '_end_date').value;
    if (sDate && eDate) {
        const start = new Date(sDate);
        const end = new Date(eDate);
        const diffTime = end - start;
        const diffDays = Math.round(diffTime / (1000 * 60 * 60 * 24));
        if (diffDays > 0) {
            document.getElementById(prefix + '_days_count').value = diffDays;
        }
    }
}

function editLeave(data) {
    document.getElementById('edit_leave_id').value = data.id;
    document.getElementById('edit_employee_name').value = data.employee_name;
    document.getElementById('edit_employee_type').value = data.employee_type;
    const editDept = document.getElementById('edit_department_name');
    if (editDept) {
        editDept.value = data.department_name || '';
        if (data.department_name && editDept.value !== data.department_name) {
            const opt = new Option(data.department_name, data.department_name, true, true);
            editDept.add(opt);
            editDept.value = data.department_name;
        }
    }
    document.getElementById('edit_leave_type').value = data.leave_type;
    document.getElementById('edit_start_date').value = data.start_date;
    document.getElementById('edit_end_date').value = data.end_date;
    document.getElementById('edit_days_count').value = data.days_count;
    document.getElementById('edit_status').value = data.status;
    const statusDisp = document.getElementById('edit_status_display');
    if (statusDisp) {
        statusDisp.value = data.status;
    }
    const editReason = document.getElementById('edit_reason');
    editReason.value = data.reason || '';

    const canManageAll = <?= ($role_id == 8) ? 'true' : 'false' ?>;
    if (!canManageAll && data.status !== 'چاوەڕوانکراو') {
        editReason.disabled = true;
        editReason.classList.add('bg-light');
    } else {
        editReason.disabled = false;
        editReason.classList.remove('bg-light');
    }

    const currentFileDiv = document.getElementById('edit_current_file');
    if (data.attachment_path) {
        currentFileDiv.innerHTML = `<i class="fas fa-paperclip text-primary me-1"></i> فایلی پێشوو: <a href="${data.attachment_path}" target="_blank" class="fw-bold">بینین</a>`;
    } else {
        currentFileDiv.innerHTML = 'هیچ فایلێک هاوپێچ نەکراوە.';
    }

    const editModal = new bootstrap.Modal(document.getElementById('editLeaveModal'));
    editModal.show();
}

function viewLeave(data) {
    document.getElementById('view_emp_name').textContent = data.employee_name;
    document.getElementById('view_emp_type').textContent = data.employee_type;
    document.getElementById('view_dept').textContent = data.department_name || 'دیارینەکراو';
    document.getElementById('view_leave_type').textContent = data.leave_type;
    document.getElementById('view_days').textContent = data.days_count;
    document.getElementById('view_dates').textContent = data.start_date + ' تا ' + data.end_date;
    document.getElementById('view_status').textContent = data.status;
    document.getElementById('view_reason').textContent = data.reason || 'هیچ تێبینییەک نییە.';

    const fileRow = document.getElementById('view_file_row');
    if (data.attachment_path) {
        document.getElementById('view_file_link').href = data.attachment_path;
        fileRow.style.display = 'flex';
    } else {
        fileRow.style.display = 'none';
    }

    const viewModal = new bootstrap.Modal(document.getElementById('viewLeaveModal'));
    viewModal.show();
}

function confirmDelete(id, name) {
    document.getElementById('delete_leave_id').value = id;
    document.getElementById('delete_emp_name').textContent = name;
    const delModal = new bootstrap.Modal(document.getElementById('deleteConfirmModal'));
    delModal.show();
}

function showLeaveCooldownAlert(hours, minutes) {
    const timeText = hours > 0 
        ? `${hours} کاتژمێر و ${minutes} خولەک`
        : `${minutes} خولەک`;

    if (typeof Swal !== 'undefined') {
        Swal.fire({
            html: `
                <div style="font-family: 'Vazirmatn', sans-serif; direction: rtl; text-align: center; padding: 12px 6px;">
                    <div style="width: 76px; height: 76px; margin: 0 auto 16px; border-radius: 50%; background: #fffbeb; border: 2px solid #fef3c7; display: flex; align-items: center; justify-content: center; box-shadow: 0 10px 25px -5px rgba(245, 158, 11, 0.25);">
                        <i class="fas fa-hourglass-half" style="font-size: 34px; color: #d97706;"></i>
                    </div>
                    <h3 style="font-size: 1.45rem; font-weight: 800; color: #0f172a; margin-bottom: 10px;">ئاگاداری مۆڵەت</h3>
                    <p style="font-size: 0.98rem; color: #475569; line-height: 1.8; margin-bottom: 22px;">
                        تەنها دوای <strong style="color: #4f46e5; font-weight: 700;">٢٤ کاتژمێر</strong> لە تۆمارکردنی مۆڵەتی پێشوو دەتوانیت مۆڵەتی نوێ تۆمار بکەیت.
                    </p>
                    <div style="background: linear-gradient(135deg, #f8fafc, #f1f5f9); border: 1.5px dashed #cbd5e1; border-radius: 16px; padding: 16px 22px; display: inline-flex; align-items: center; gap: 14px; box-shadow: 0 2px 8px rgba(0,0,0,0.03);">
                        <div style="width: 44px; height: 44px; border-radius: 12px; background: #ffffff; display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 8px rgba(0,0,0,0.06); color: #d97706; font-size: 1.25rem;">
                            <i class="far fa-clock"></i>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 0.8rem; color: #64748b; font-weight: 600; margin-bottom: 2px;">کاتی ماوە بۆ مۆڵەتی نوێ:</div>
                            <div style="font-size: 1.15rem; font-weight: 800; color: #0f172a;">${timeText} ماوە</div>
                        </div>
                    </div>
                </div>
            `,
            showConfirmButton: true,
            confirmButtonText: '<i class="fas fa-check ms-1"></i> تێگەیشتم',
            buttonsStyling: false,
            customClass: {
                popup: 'rounded-4 shadow-lg border-0',
                confirmButton: 'btn btn-primary px-5 py-2 fw-bold shadow-sm'
            },
            backdrop: 'rgba(15, 23, 42, 0.65)',
            padding: '24px 20px',
            width: '450px'
        });
    } else {
        const modal = new bootstrap.Modal(document.getElementById('cooldownAlertModal'));
        modal.show();
    }
}

let isCustomNameMode = false;

function toggleNameInputMode(forceCustom) {
    const selWrapper = document.getElementById('teacherSelectBoxWrapper');
    const customWrapper = document.getElementById('customNameInputWrapper');
    const selInput = document.getElementById('teacher_select_input');
    const customInput = document.getElementById('custom_name_input');
    const toggleText = document.getElementById('toggleNameModeText');

    if (!selWrapper || !customWrapper) return;

    if (forceCustom !== undefined) {
        isCustomNameMode = forceCustom;
    } else {
        isCustomNameMode = !isCustomNameMode;
    }

    if (isCustomNameMode) {
        selWrapper.style.display = 'none';
        customWrapper.style.display = 'block';
        if (selInput) {
            selInput.removeAttribute('name');
            selInput.removeAttribute('required');
            $(selInput).val('').trigger('change.select2');
        }
        if (customInput) {
            customInput.setAttribute('name', 'employee_name');
            customInput.setAttribute('required', 'required');
            customInput.focus();
        }
        if (toggleText) toggleText.textContent = 'هەڵبژاردن لە لیستی مامۆستایان';
    } else {
        customWrapper.style.display = 'none';
        selWrapper.style.display = 'block';
        if (customInput) {
            customInput.removeAttribute('name');
            customInput.removeAttribute('required');
        }
        if (selInput) {
            selInput.setAttribute('name', 'employee_name');
            selInput.setAttribute('required', 'required');
            if (selInput.value === '__NEW_EMPLOYEE__') {
                $(selInput).val('').trigger('change.select2');
            }
        }
        if (toggleText) toggleText.textContent = 'ناوی نوێ (لە داتابەیس نییە)';
    }
}

let isCustomDeptMode = false;

function toggleDeptInputMode(forceCustom) {
    const selWrapper = document.getElementById('deptSelectBoxWrapper');
    const customWrapper = document.getElementById('customDeptInputWrapper');
    const selInput = document.getElementById('department_select_input');
    const customInput = document.getElementById('custom_dept_input');
    const toggleText = document.getElementById('toggleDeptModeText');

    if (!selWrapper || !customWrapper) return;

    if (forceCustom !== undefined) {
        isCustomDeptMode = forceCustom;
    } else {
        isCustomDeptMode = !isCustomDeptMode;
    }

    if (isCustomDeptMode) {
        selWrapper.style.display = 'none';
        customWrapper.style.display = 'block';
        if (selInput) {
            selInput.removeAttribute('name');
            selInput.removeAttribute('required');
            selInput.value = '';
        }
        if (customInput) {
            customInput.setAttribute('name', 'department_name');
            customInput.setAttribute('required', 'required');
            customInput.focus();
        }
        if (toggleText) toggleText.textContent = 'هەڵبژاردن لە لیستی بەشەکان';
    } else {
        customWrapper.style.display = 'none';
        selWrapper.style.display = 'block';
        if (customInput) {
            customInput.removeAttribute('name');
            customInput.removeAttribute('required');
        }
        if (selInput) {
            selInput.setAttribute('name', 'department_name');
            selInput.setAttribute('required', 'required');
            if (selInput.value === '__NEW_DEPARTMENT__') {
                selInput.value = '';
            }
        }
        if (toggleText) toggleText.textContent = 'بەش/یەکەی نوێ';
    }
}

function onDeptSelected(sel) {
    if (!sel) return;
    if (sel.value === '__NEW_DEPARTMENT__') {
        toggleDeptInputMode(true);
    }
}

function onTeacherSelected(sel) {
    if (!sel) return;
    if (sel.value === '__NEW_EMPLOYEE__') {
        toggleNameInputMode(true);
        return;
    }
    if (!sel.value) return;

    const opt = sel.options[sel.selectedIndex];
    const empType = opt ? opt.getAttribute('data-type') : '';
    const dept = opt ? opt.getAttribute('data-dept') : '';

    // Auto-select staff type if available
    const empTypeSelect = document.querySelector('#createLeaveModal select[name="employee_type"]');
    if (empTypeSelect) {
        if (empType) {
            empTypeSelect.value = empType;
        } else {
            empTypeSelect.value = 'ستافی زانستی';
        }
    }
}

$(document).ready(function() {
    const $teacherSelect = $('#teacher_select_input');
    if ($teacherSelect.length) {
        $teacherSelect.select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#createLeaveModal'),
            dir: 'rtl',
            width: '100%',
            placeholder: '-- مامۆستایەک هەڵبژێرە --',
            language: {
                noResults: function() {
                    return "هیچ مامۆستایەک نەدۆزرایەوە";
                },
                searching: function() {
                    return "دەگەڕێت...";
                }
            }
        });

        // Trigger onTeacherSelected when Select2 changes
        $teacherSelect.on('select2:select change', function() {
            onTeacherSelected(this);
        });

        // Auto-focus search input inside Select2 dropdown when opened
        $(document).on('select2:open', function() {
            setTimeout(function() {
                const searchField = document.querySelector('.select2-container--open .select2-search__field');
                if (searchField) {
                    searchField.focus();
                }
            }, 50);
        });
    }

    const $exportTeacherSelect = $('#export_teacher_select');
    if ($exportTeacherSelect.length) {
        $exportTeacherSelect.select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#exportLeavesModal'),
            dir: 'rtl',
            width: '100%',
            placeholder: '-- مامۆستا / فەرمانبەر هەڵبژێرە --',
            language: {
                noResults: function() {
                    return "هیچ ناوێک نەدۆزرایەوە";
                },
                searching: function() {
                    return "دەگەڕێت...";
                }
            }
        });
    }

    const createModalEl = document.getElementById('createLeaveModal');
    if (createModalEl) {
        createModalEl.addEventListener('hidden.bs.modal', function() {
            toggleNameInputMode(false);
            const customInput = document.getElementById('custom_name_input');
            if (customInput) customInput.value = '';
            const selInput = document.getElementById('teacher_select_input');
            if (selInput) {
                $(selInput).val('').trigger('change.select2');
            }

            toggleDeptInputMode(false);
            const customDept = document.getElementById('custom_dept_input');
            if (customDept) customDept.value = '';
            const selDept = document.getElementById('department_select_input');
            if (selDept) selDept.value = '';
        });
    }
});

function handleExportScopeChange(scope) {
    const cardAll = document.getElementById('scopeCardAll');
    const cardSpecific = document.getElementById('scopeCardSpecific');
    const teacherWrap = document.getElementById('exportSpecificTeacherWrapper');
    const teacherSelect = document.getElementById('export_teacher_select');

    if (scope === 'specific') {
        if (cardAll) {
            cardAll.style.borderColor = '#cbd5e1';
            cardAll.style.backgroundColor = '#ffffff';
            const icon = cardAll.querySelector('i');
            if (icon) {
                icon.className = 'fas fa-users fa-2x mb-2 d-block text-secondary';
                icon.style.color = '';
            }
        }
        if (cardSpecific) {
            cardSpecific.style.borderColor = '#059669';
            cardSpecific.style.backgroundColor = '#ecfdf5';
            const icon = cardSpecific.querySelector('i');
            if (icon) {
                icon.className = 'fas fa-user-tie fa-2x mb-2 d-block';
                icon.style.color = '#059669';
            }
        }
        if (teacherWrap) {
            teacherWrap.style.display = 'block';
        }
        if (teacherSelect) {
            teacherSelect.setAttribute('required', 'required');
        }
    } else {
        if (cardSpecific) {
            cardSpecific.style.borderColor = '#cbd5e1';
            cardSpecific.style.backgroundColor = '#ffffff';
            const icon = cardSpecific.querySelector('i');
            if (icon) {
                icon.className = 'fas fa-user-tie fa-2x mb-2 d-block text-secondary';
                icon.style.color = '';
            }
        }
        if (cardAll) {
            cardAll.style.borderColor = '#059669';
            cardAll.style.backgroundColor = '#ecfdf5';
            const icon = cardAll.querySelector('i');
            if (icon) {
                icon.className = 'fas fa-users fa-2x mb-2 d-block';
                icon.style.color = '#059669';
            }
        }
        if (teacherWrap) {
            teacherWrap.style.display = 'none';
        }
        if (teacherSelect) {
            teacherSelect.removeAttribute('required');
            $(teacherSelect).val('').trigger('change');
        }
    }
}
</script>

<?php include 'footer.php'; ?>
