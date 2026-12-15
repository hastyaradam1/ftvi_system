<?php
// =====================================================
// index.php - TEACHER DASHBOARD (Final Version for Multi-Module & Isolation)
// =====================================================
// Start session
session_start();
require_once '../db_connection.php';
// Check if the user is logged in and is a teacher (role id 3)
// Fallback: if some pages set a role string instead of role_id, map it here
if (empty($_SESSION['role_id']) && !empty($_SESSION['role'])) {
    $role_map = [
        'admin' => 1,
        'teacher' => 3,
        'student' => 2,
    ];
    $_SESSION['role_id'] = $role_map[strtolower($_SESSION['role'])] ?? 0;
}

// If not logged in, send user to parent app's entry (avoid redirect loop)
if (!isset($_SESSION['user_id'])) {
    header("Location: ../");
    exit();
}

// If the logged-in user is a student (role_id == 2), redirect to the student portal
if (isset($_SESSION['role_id']) && (int)$_SESSION['role_id'] === 2) {
    header("Location: student.php");
    exit();
}

// Allow only teachers (role_id == 3) to access this page. Others go to parent entry.
if (($_SESSION['role_id'] ?? 0) != 3) {
    header("Location: ../");
    exit();
}

// =====================================================
// 1. VARIABLE INITIALIZATION & REDIRECTION CHECKS
// =====================================================

// Initialize variables to prevent "Undefined variable" warnings in the HTML
$compound_module_key = $_SESSION['current_module'] ?? null; // legacy: compound key string
$current_module_id = $_SESSION['current_module_id'] ?? null; // preferred: numeric course_id
$current_module = 'N/A';
$current_department = 'N/A';
$available_modules = $_SESSION['teacher_modules'] ?? [];
$user_id = $_SESSION['user_id'];
$compound_to_course_id = [];
$course_id_to_compound = [];
$selected_module_id = 0;

// If the logged-in user is a teacher (role_id == 3), attempt to fetch their assigned courses
if (isset($_SESSION['role_id']) && $_SESSION['role_id'] == 3) {
    $available_map = []; // compound_key => course_id (0 if unknown)

    // Determine the teacher's internal ID from the `teachers` table using session user_id
    $teacher_db_id = null;
    $stmt_t = $conn->prepare("SELECT teacher_id, full_name FROM teachers WHERE user_id = ? LIMIT 1");
    $stmt_t->bind_param('i', $user_id);
    $stmt_t->execute();
    $res_t = $stmt_t->get_result();
    if ($rowt = $res_t->fetch_assoc()) {
        $teacher_db_id = (int)$rowt['teacher_id'];
        // update greeting name if not already set
        if (empty($_SESSION['full_name'])) $_SESSION['full_name'] = $rowt['full_name'];
    }
    $stmt_t->close();

    // Try several common mapping approaches to find courses assigned to this teacher.
    // 1) Mapping table(s) like 'assign_teachers_courses' (your schema) or similar
    $mapping_tables = ['assign_teachers_courses','teacher_courses','teachers_courses','course_teachers','teacher_course','teachers_to_courses','teacher_to_course'];
    $found = false;
    $used_mapping = '';
    foreach ($mapping_tables as $mt) {
        $res_check = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($mt) . "'");
        if ($res_check && $res_check->num_rows > 0) {
            // Expect columns teacher_id and course_id
            if ($mt === 'assign_teachers_courses') {
                // Fetch active courses assigned to this teacher
                $sql = "SELECT DISTINCT c.course_id, CONCAT(c.course_name, ' - ', d.department_name, ' (Sem ', COALESCE(c.semester, 'N/A'), ')') as compound_key 
                        FROM assign_teachers_courses tc 
                        JOIN courses c ON tc.course_id = c.course_id 
                        LEFT JOIN department d ON c.department_id = d.department_id 
                        WHERE tc.teacher_id = ? 
                          AND c.state = 1 
                          AND (tc.suspended = 0 OR tc.suspended IS NULL)
                        ORDER BY c.course_name ASC";
            } else {
                $sql = "SELECT DISTINCT c.course_id, CONCAT(c.course_name, ' - ', d.department_name, ' (Sem ', COALESCE(c.semester, 'N/A'), ')') as compound_key 
                        FROM " . $mt . " tc 
                        JOIN courses c ON tc.course_id = c.course_id 
                        LEFT JOIN department d ON c.department_id = d.department_id 
                        WHERE tc.teacher_id = ? 
                          AND c.state = 1 
                        ORDER BY c.course_name ASC";
            }
            $stmt = $conn->prepare($sql);
            $stmt->bind_param('i', $teacher_db_id);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $available_map[$r['compound_key']] = (int)($r['course_id'] ?? 0);
                }
            }
            $stmt->close();

            // Fallback: if no active courses found, load all assigned courses
            if (empty($available_map)) {
                $sql_fallback = "SELECT DISTINCT c.course_id, CONCAT(c.course_name, ' - ', d.department_name, ' (Sem ', COALESCE(c.semester, 'N/A'), ')') as compound_key 
                                 FROM " . $mt . " tc 
                                 JOIN courses c ON tc.course_id = c.course_id 
                                 LEFT JOIN department d ON c.department_id = d.department_id 
                                 WHERE tc.teacher_id = ? 
                                 ORDER BY c.course_name ASC";
                $stmt_fb = $conn->prepare($sql_fallback);
                $stmt_fb->bind_param('i', $teacher_db_id);
                if ($stmt_fb->execute()) {
                    $res_fb = $stmt_fb->get_result();
                    while ($r = $res_fb->fetch_assoc()) {
                        $available_map[$r['compound_key']] = (int)($r['course_id'] ?? 0);
                    }
                }
                $stmt_fb->close();
            }

            $found = true;
            $used_mapping = $mt;
            break;
        }
    }

    // 2) If no mapping table found, check if `courses` table has a `teacher_id` column
    if (!$found) {
        $col_check = $conn->query("SHOW COLUMNS FROM courses LIKE 'teacher_id'");
        if ($col_check && $col_check->num_rows > 0 && $teacher_db_id) {
            $stmt = $conn->prepare("SELECT DISTINCT c.course_id, CONCAT(c.course_name, ' - ', d.department_name, ' (Sem ', COALESCE(c.semester, 'N/A'), ')') as compound_key FROM courses c LEFT JOIN department d ON c.department_id = d.department_id WHERE c.teacher_id = ? AND c.state = 1 ORDER BY c.course_name ASC");
            $stmt->bind_param('i', $teacher_db_id);
            if ($stmt->execute()) {
                $res = $stmt->get_result();
                while ($r = $res->fetch_assoc()) {
                    $available_map[$r['compound_key']] = (int)($r['course_id'] ?? 0);
                }
            }
            $stmt->close();
            $found = true;
        }
    }

    // 3) As a last resort, if teacher has a user_id in teachers table but no mapping, try to find courses uploaded by this user
    if (!$found && $user_id) {
        $stmt = $conn->prepare("SELECT DISTINCT CONCAT(l.module_name, '') as compound_key FROM lectures l WHERE l.uploaded_by = ? ORDER BY l.module_name ASC");
        $stmt->bind_param('i', $user_id);
            if ($stmt->execute()) {
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $available_map[$r['compound_key']] = 0; // unknown course_id
            }
        }
        $stmt->close();
    }

    // Convert map into ordered list and expose mapping for later use
    $available_modules = array_values(array_keys($available_map));
    $compound_to_course_id = $available_map; // compound_key => course_id
    // Build inverse map: course_id => compound_key
    $course_id_to_compound = [];
    foreach ($compound_to_course_id as $ck => $cid) {
        if ($cid) $course_id_to_compound[(int)$cid] = $ck;
    }

    // If a numeric module id was stored in session, prefer it
    $selected_module_id = 0;
    if (!empty($current_module_id)) {
        $selected_module_id = (int)$current_module_id;
        // derive compound key for display
        $compound_module_key = $course_id_to_compound[$selected_module_id] ?? $compound_module_key;
    } else {
        // fallback: resolve selected_module_id from compound key if possible
        if (isset($compound_to_course_id[$compound_module_key])) {
            $selected_module_id = (int)$compound_to_course_id[$compound_module_key];
        }
    }
}
$success = '';
$error = '';

// 1. SAFETY CHECK: Define constants if missing
// Prefer a local `uploads/` folder next to this file. If not present,
// fall back to `re/moodle/uploads/` (to support different deployment layouts).
if (!defined('UPLOAD_DIR') || !defined('UPLOAD_URL')) {
    $local_dir = __DIR__ . '/uploads/';
    $nested_dir = __DIR__ . '/uploads/';
    if (is_dir($local_dir)) {
        define('UPLOAD_DIR', $local_dir);
        define('UPLOAD_URL', '/moodle/uploads/');
    } elseif (is_dir($nested_dir)) {
        define('UPLOAD_DIR', $nested_dir);
        define('UPLOAD_URL', '/moodle/uploads/');
    } else {
        // Default to local uploads path even if it doesn't exist yet
        define('UPLOAD_DIR', $local_dir);
        define('UPLOAD_URL', '/moodle/uploads/');
    }
}

// // Check if the user has a list of modules
// if (empty($available_modules)) {
//     die('Error: No modules assigned to your account. Please contact the Admin.');
// }


// =====================================================
// 2. MULTI-MODULE LOGIC SETUP & PARSING
// =====================================================

// Handle Module Switch POST/GET request
if (isset($_REQUEST['module'])) {
    $raw = trim($_REQUEST['module']);
    // If numeric -> treat as course_id (preferred)
    if (ctype_digit($raw)) {
        $id = (int)$raw;
        $_SESSION['current_module_id'] = $id;
        $current_module_id = $id;
        // derive compound key if mapping exists
        if (isset($course_id_to_compound[$id])) {
            $compound_module_key = $course_id_to_compound[$id];
        }
    } else {
        // Backwards-compatible: accept compound key string
        if (in_array($raw, $available_modules)) {
            $_SESSION['current_module'] = $raw;
            $compound_module_key = $raw;
            // resolve id if possible
            if (isset($compound_to_course_id[$raw])) {
                $_SESSION['current_module_id'] = (int)$compound_to_course_id[$raw];
                $current_module_id = (int)$compound_to_course_id[$raw];
            }
        }
    }
}

// Ensure a current module is selected
if (empty($current_module_id) || !isset($course_id_to_compound[$current_module_id])) {
    if (!empty($compound_module_key) && isset($compound_to_course_id[$compound_module_key])) {
        $current_module_id = (int)$compound_to_course_id[$compound_module_key];
    } elseif (!empty($course_id_to_compound)) {
        $first_cid = array_key_first($course_id_to_compound);
        $current_module_id = (int)$first_cid;
        $compound_module_key = $course_id_to_compound[$first_cid];
    }
    $_SESSION['current_module_id'] = $current_module_id;
    $_SESSION['current_module'] = $compound_module_key;
}

if (!empty($current_module_id) && isset($course_id_to_compound[$current_module_id])) {
    $compound_module_key = $course_id_to_compound[$current_module_id];
}

// CRITICAL FIX: Ensure selected_module_id matches current_module_id after module selection
$selected_module_id = (int)($current_module_id ?? 0);

// CRITICAL FIX: Parse Compound Module Key (Name - Department)
// Example: 'Computer Essential - IT Support and Repair'
if (!empty($compound_module_key)) {
    $parts = explode(' - ', $compound_module_key, 2); 
    $current_module = $parts[0] ?? 'N/A'; // Module Name
    $current_department = $parts[1] ?? 'N/A'; // Department Name
} else {
    $current_module = 'N/A';
    $current_department = 'N/A';
}

// The $compound_module_key is used for ALL database interactions to ensure isolation.
// ----------------------------------------------------------------------------


// =====================================================
// 3. PRG - Handle messages from session after redirect
// =====================================================
if (isset($_SESSION['success'])) {
    $success = $_SESSION['success'];
    unset($_SESSION['success']);
}
if (isset($_SESSION['error'])) {
    $error = $_SESSION['error'];
    unset($_SESSION['error']);
}
// --------------------------------------------------------


// =====================================================
// 4. HANDLE ANNOUNCEMENT CREATE (PRG implemented)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_announcement'])) {
    $announcement_title = trim($_POST['announcement_title']);
    $announcement_description = trim($_POST['announcement_description']);
    
    if (empty($compound_module_key)) {
        $_SESSION['error'] = 'Cannot create announcement. You are not assigned to any valid course.';
    }
    elseif (!empty($announcement_title) && !empty($announcement_description)) {
        $selected_module_id = isset($_POST['module_id']) ? (int)$_POST['module_id'] : (int)($compound_to_course_id[$compound_module_key] ?? 0);
        
        if (empty($selected_module_id)) {
            $_SESSION['error'] = 'Invalid course information.';
        } else {
            $stmt = $conn->prepare("INSERT INTO announcements (teacher_id, course_id, title, description) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("iiss", $user_id, $selected_module_id, $announcement_title, $announcement_description);
            
            if ($stmt->execute()) {
                $_SESSION['success'] = "Announcement '{$announcement_title}' created successfully for course '{$current_module}'!";
                header('Location: index.php?module=' . (int)($current_module_id ?? $selected_module_id));
                exit();
            } else {
                $_SESSION['error'] = "Database error: " . $stmt->error;
            }
            $stmt->close();
        }
    } else {
        $_SESSION['error'] = "Please provide both title and description for the announcement.";
    }
    
    if (isset($_SESSION['error'])) {
        header('Location: index.php?module=' . urlencode($compound_module_key));
        exit();
    }
}

// =====================================================
// 5. HANDLE UPLOAD (PRG implemented)
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload'])) {
    $title = trim($_POST['title']);
    $desc = trim($_POST['description']);
    
    // Check if the current module is valid before uploading
    if (empty($compound_module_key)) {
        $_SESSION['error'] = 'Cannot upload. You are not assigned to any valid course.';
    }
    // Perform standard checks
    elseif (!empty($title) && isset($_FILES['file']) && $_FILES['file']['error'] === 0) {
        $file = $_FILES['file'];
        $allowed = ['pdf', 'ppt', 'pptx', 'doc', 'docx', 'zip', 'rar', 'xlsx', 'xls'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        if (!in_array($ext, $allowed)) {
            $_SESSION['error'] = "File type not allowed. Please use: " . implode(', ', $allowed);
        } else {
            $safe_filename = time() . '_' . basename($file['name']);
            $target_file = UPLOAD_DIR . $safe_filename;
            
            // Move file to uploads directory
            if (move_uploaded_file($file['tmp_name'], $target_file)) {
                // Determine selected course/module id for the current compound key.
                // Prefer explicit POSTed module_id (hidden input), fallback to server mapping.
                $selected_module_id = isset($_POST['module_id']) ? (int)$_POST['module_id'] : (int)($compound_to_course_id[$compound_module_key] ?? 0);

                // Use module_id and module_name in lectures table
                $stmt = $conn->prepare("INSERT INTO lectures (module_id, title, module_name, description, file_name, file_path, file_size, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $file_url = UPLOAD_URL . $safe_filename;
                $stmt->bind_param("isssssii", $selected_module_id, $title, $compound_module_key, $desc, $safe_filename, $file_url, $file['size'], $user_id);

                if ($stmt->execute()) {
                    // --- PRG IMPLEMENTATION: SUCCESS REDIRECT ---
                    $_SESSION['success'] = "Lecture '{$title}' uploaded successfully for course '{$current_module}' in '{$current_department}'!";
                    header('Location: index.php?module=' . (int)($current_module_id ?? $selected_module_id));
                    exit(); 
                    // --------------------------------------------
                } else {
                    $_SESSION['error'] = "Database error: " . $stmt->error;
                    if (file_exists($target_file)) {
                        unlink($target_file);
                    }
                }
                $stmt->close();
            } else {
                $_SESSION['error'] = "Error moving the uploaded file.";
            }
        }
    } else {
        $_SESSION['error'] = "Please provide a title and select a file.";
        if (isset($_FILES['file']) && $_FILES['file']['error'] !== 0) {
            $_SESSION['error'] .= " (Upload Error Code: " . $_FILES['file']['error'] . ")";
        }
    }

    // If an error occurred during POST, redirect to display it and clear the form resubmission warning
    if (isset($_SESSION['error'])) {
        header('Location: index.php?module=' . urlencode($compound_module_key));
        exit(); 
    }
}

// =====================================================
// 6. HANDLE ANNOUNCEMENT DELETE (PRG implemented)
// =====================================================
if (isset($_GET['action']) && $_GET['action'] === 'delete_announcement' && isset($_GET['id'])) {
    $announcement_id = (int)$_GET['id'];
    
    // Ensure the user owns the announcement and it belongs to the current module
    if (!empty($selected_module_id)) {
        $stmt = $conn->prepare("SELECT announcement_id FROM announcements WHERE announcement_id = ? AND teacher_id = ? AND course_id = ?");
        $stmt->bind_param("iii", $announcement_id, $user_id, $selected_module_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result && $result->num_rows === 1) {
            $delete_stmt = $conn->prepare("DELETE FROM announcements WHERE announcement_id = ?");
            $delete_stmt->bind_param("i", $announcement_id);
            
            if ($delete_stmt->execute()) {
                $_SESSION['success'] = 'Announcement deleted successfully.';
            } else {
                $_SESSION['error'] = "Database error during deletion: " . $delete_stmt->error;
            }
            $delete_stmt->close();
        } else {
            $_SESSION['error'] = "Announcement not found or you do not have permission to delete it.";
        }
        $stmt->close();
    } else {
        $_SESSION['error'] = "Invalid course or teacher information.";
    }
    
    header("Location: index.php?module=" . (int)($current_module_id ?? $selected_module_id));
    exit();
}

// =====================================================
// 7. HANDLE DELETE (PRG implemented)
// =====================================================
if (isset($_GET['action']) && $_GET['action'] === 'delete' && isset($_GET['id'])) {
    $lecture_id = (int)$_GET['id'];

    // 1. Fetch file path and ensure the user owns the file and it belongs to the current compound key
    if (!empty($selected_module_id)) {
        $stmt = $conn->prepare("SELECT file_path, file_name FROM lectures WHERE id = ? AND uploaded_by = ? AND module_id = ?");
        $stmt->bind_param("iii", $lecture_id, $user_id, $selected_module_id);
    } else {
        $stmt = $conn->prepare("SELECT file_path, file_name FROM lectures WHERE id = ? AND uploaded_by = ? AND module_name = ?");
        $stmt->bind_param("iss", $lecture_id, $user_id, $compound_module_key);
    }
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows === 1) {
        $lecture = $result->fetch_assoc();
        $file_name = basename($lecture['file_path']);
        $full_file_path = UPLOAD_DIR . $file_name;

        // 2. Delete file from file system
        if (file_exists($full_file_path)) {
            if (unlink($full_file_path)) {
                // 3. Delete record from database
                $delete_stmt = $conn->prepare("DELETE FROM lectures WHERE id = ?");
                $delete_stmt->bind_param("i", $lecture_id);
                
                if (!$delete_stmt->execute()) {
                    $_SESSION['error'] = "Database error during record deletion: " . $delete_stmt->error;
                }
                $delete_stmt->close();
            } else {
                $_SESSION['error'] = "Could not delete file from the server. Check file permissions.";
            }
        } else {
            // File not found on disk, but delete DB record to clean up
            $delete_stmt = $conn->prepare("DELETE FROM lectures WHERE id = ?");
            $delete_stmt->bind_param("i", $lecture_id);
            $delete_stmt->execute();
            $delete_stmt->close();
            $_SESSION['success'] = "Lecture record deleted. File was already missing on server.";
            header("Location: index.php?module=" . (int)($current_module_id ?? $selected_module_id));
            exit();
        }
    } else {
        $_SESSION['error'] = "Lecture not found or you do not have permission to delete it for this course/department combination.";
    }
    $stmt->close();

    // Redirect to prevent form resubmission on refresh for DELETE (PRG)
    if (empty($_SESSION['error'])) {
        $_SESSION['success'] = 'Lecture deleted successfully.';
    }
    header("Location: index.php?module=" . (int)($current_module_id ?? $selected_module_id));
    exit();
}


// =====================================================
// 8. FETCH ANNOUNCEMENTS FOR CURRENT MODULE/DEPARTMENT
// =====================================================

$announcements_array = [];

if ($compound_module_key && $selected_module_id > 0) {
    // Fetch announcements by course_id
    $stmt_ann = $conn->prepare("SELECT * FROM announcements WHERE course_id = ? ORDER BY created_at DESC");
    $stmt_ann->bind_param("i", $selected_module_id);
    $stmt_ann->execute();
    $announcements_result = $stmt_ann->get_result();
    if ($announcements_result) {
        $announcements_array = $announcements_result->fetch_all(MYSQLI_ASSOC);
    }
    $stmt_ann->close();
}

// =====================================================
// 9. FETCH LECTURES FOR CURRENT MODULE/DEPARTMENT
// =====================================================

$lectures = null;
$lectures_array = [];

if ($compound_module_key) {
    // If we don't have a module_id for this compound key, try to resolve it from the courses table
    if (empty($selected_module_id)) {
        $parts = explode(' - ', $compound_module_key, 2);
        $course_name = trim($parts[0]);
        $department_name = isset($parts[1]) ? trim($parts[1]) : null;

        if ($department_name) {
            $stmt_res = $conn->prepare("SELECT c.course_id FROM courses c LEFT JOIN department d ON c.department_id = d.department_id WHERE c.course_name = ? AND d.department_name = ? ORDER BY c.year DESC LIMIT 1");
            $stmt_res->bind_param('ss', $course_name, $department_name);
        } else {
            $stmt_res = $conn->prepare("SELECT c.course_id FROM courses c WHERE c.course_name = ? ORDER BY c.year DESC LIMIT 1");
            $stmt_res->bind_param('s', $course_name);
        }
        if ($stmt_res->execute()) {
            $res_r = $stmt_res->get_result();
            if ($res_r && $row_r = $res_r->fetch_assoc()) {
                $selected_module_id = (int)$row_r['course_id'];
                // update mapping so hidden input and future logic see the id
                $compound_to_course_id[$compound_module_key] = $selected_module_id;
            }
        }
        $stmt_res->close();
    }

    // Always prefer fetching by module_id when we have one
    if ($selected_module_id > 0) {
        $stmt = $conn->prepare("SELECT * FROM lectures WHERE uploaded_by = ? AND module_id = ? ORDER BY upload_date DESC");
        $stmt->bind_param("ii", $user_id, $selected_module_id);
    } else {
        // If we still don't have module_id, fall back to module_name (legacy)
        $stmt = $conn->prepare("SELECT * FROM lectures WHERE uploaded_by = ? AND module_name = ? ORDER BY upload_date DESC");
        $stmt->bind_param("is", $user_id, $compound_module_key);
    }
    $stmt->execute();
    $lectures = $stmt->get_result();
    // Fetch all rows into an array so we can both render and pass to JS
    $lectures_array = [];
    if ($lectures) {
        $lectures_array = $lectures->fetch_all(MYSQLI_ASSOC);
    }
}

// Helper function to format file size
function formatFileSize($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 2) . ' KB';
    } else {
        return $bytes . ' bytes';
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Teacher Panel - <?php echo htmlspecialchars($current_module); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f4f7f9; }
        .tab-content.active { display: block; }
        .tab-content { display: none; }
        .tab-button.active { border-bottom: 3px solid #1e3a8a; font-weight: 600; color: #1e3a8a; }
    </style>
</head>
<body>

<div class="min-h-screen flex flex-col">
    <header class="bg-blue-900 shadow-md">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-4 flex justify-between items-center">
            <h1 class="text-2xl font-bold text-white">Teacher Panel</h1>
            <nav class="flex items-center space-x-4">
                <?php 
                if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') : ?>
                     <a href="admin_panel.php" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-2 rounded-md text-sm font-medium">Admin Panel</a>
                <?php endif; ?>
                <span class="text-white text-sm">Hello, <?php echo htmlspecialchars($_SESSION['full_name']); ?></span>
                <a href="logout.php" class="bg-red-600 hover:bg-red-700 text-white px-3 py-2 rounded-md text-sm font-medium">Logout</a>
            </nav>
        </div>
    </header>

    <main class="flex-grow max-w-7xl mx-auto w-full p-4 sm:p-6 lg:p-8">

        <div class="mb-6 flex flex-wrap justify-between items-center bg-white p-4 rounded-lg shadow-md">
            <h2 class="text-xl sm:text-2xl font-bold text-gray-800 mr-4">
                <?php if ($current_department && $current_department !== 'N/A'): ?>
                    Department: <span class="text-green-600"><?php echo htmlspecialchars($current_department); ?></span> / 
                <?php endif; ?>
                Course: <span class="text-blue-600"><?php echo htmlspecialchars($current_module); ?></span>
            </h2>

            <?php if (!empty($course_id_to_compound) && count($course_id_to_compound) > 1): ?>
            <form method="GET" action="index.php" class="flex items-center mt-3 sm:mt-0">
                <label for="module-select" class="text-sm font-medium text-gray-700 mr-2 hidden sm:block">Switch Course:</label>
                <select name="module" id="module-select" onchange="this.form.submit()"
                        class="block w-64 md:w-80 max-w-full py-2 px-3 border border-gray-300 bg-white rounded-md shadow-sm focus:outline-none focus:ring-blue-500 focus:border-blue-500 text-sm font-medium text-gray-800">
                    <?php foreach ($course_id_to_compound as $cid => $compound_key): ?>
                        <option value="<?php echo (int)$cid; ?>" 
                                <?php echo ((int)$cid === (int)($current_module_id ?? 0)) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($compound_key); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <?php endif; ?>
        </div>
        
        <div class="bg-white shadow-xl rounded-lg overflow-hidden">
            <div class="flex border-b border-gray-200">
                <button class="tab-button p-4 text-gray-600 hover:text-blue-900 transition duration-150 active" data-tab="upload">
                    Upload New Lecture
                </button>
                <button class="tab-button p-4 text-gray-600 hover:text-blue-900 transition duration-150" data-tab="view">
                    View & Manage Lectures
                </button>
                <button class="tab-button p-4 text-gray-600 hover:text-blue-900 transition duration-150" data-tab="announcements">
                    Announcements
                </button>
            </div>

            <div class="p-6 sm:p-8">
                <?php if ($success): ?>
                    <div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6" role="alert">
                        <p class="font-bold">Success!</p>
                        <p><?php echo $success; ?></p>
                    </div>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div class="bg-red-100 border-l-4 border-red-500 text-red-700 p-4 mb-6" role="alert">
                        <p class="font-bold">Error!</p>
                        <p><?php echo $error; ?></p>
                    </div>
                <?php endif; ?>

                <div id="upload" class="tab-content active">
                    <h2 class="text-2xl font-extrabold text-gray-900 mb-6">Upload Lecture for 
                        <span class="text-blue-600"><?php echo htmlspecialchars($current_module); ?></span>
                        <?php if ($current_department && $current_department !== 'N/A'): ?>
                            (<?php echo htmlspecialchars($current_department); ?>)
                        <?php endif; ?>
                    </h2>
                    
                    <form action="index.php?module=<?php echo (int)($current_module_id ?? 0); ?>" method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="module_id" id="module_id" value="<?php echo (int)($current_module_id ?? ($compound_to_course_id[$compound_module_key] ?? 0)); ?>">
                        
                        <div class="mb-4">
                            <label for="title" class="block text-sm font-medium text-gray-700">Lecture Title</label>
                            <input type="text" name="title" id="title" required
                                   class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                        </div>

                        <div class="mb-4">
                            <label for="description" class="block text-sm font-medium text-gray-700">Description (Optional)</label>
                            <textarea name="description" id="description" rows="3"
                                     class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500"></textarea>
                        </div>
                        
                        <div class="mb-6">
                            <label for="file" class="block text-sm font-medium text-gray-700">Select File</label>
                            <div class="mt-1 flex items-center">
                                <input type="file" name="file" id="file" required
                                       class="block w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-semibold file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100">
                            </div>
                            <p class="mt-2 text-xs text-gray-500">Allowed types: pdf, ppt, pptx, doc, docx, zip, rar, xlsx, xls.</p>
                        </div>

                        <button type="submit" name="upload"
                                class="w-full inline-flex justify-center py-3 px-4 border border-transparent shadow-sm text-base font-medium rounded-md text-white bg-blue-900 hover:bg-blue-800 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500 transition duration-150 ease-in-out">
                            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"></path></svg>
                            Upload Lecture
                        </button>
                    </form>
                </div>

                <div id="view" class="tab-content">
                    <h2 class="text-2xl font-extrabold text-gray-900 mb-6">
                        Lectures for 
                        <span class="text-blue-600"><?php echo htmlspecialchars($current_module); ?></span>
                        <?php if ($current_department && $current_department !== 'N/A'): ?>
                            (<?php echo htmlspecialchars($current_department); ?>)
                        <?php endif; ?>
                    </h2>
                    
                    <?php if (!empty($lectures_array)): ?>
                        <div class="overflow-x-auto shadow-md rounded-lg">
                            <table class="min-w-full divide-y divide-gray-200">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            Title
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                            File
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider hidden sm:table-cell">
                                            Size
                                        </th>
                                        <th scope="col" class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider hidden md:table-cell">
                                            Date
                                        </th>
                                        <th scope="col" class="relative px-6 py-3">
                                            <span class="sr-only">Actions</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="bg-white divide-y divide-gray-200">
                                    <?php foreach ($lectures_array as $lecture): ?>
                                    <tr>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                            <?php echo htmlspecialchars($lecture['title']); ?>
                                            <p class="text-xs text-gray-500 mt-1 sm:hidden"><?php echo formatFileSize($lecture['file_size']); ?></p>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-blue-600 hover:text-blue-800">
                                            <a href="<?php echo htmlspecialchars($lecture['file_path']); ?>" target="_blank" class="flex items-center">
                                                <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                                                <?php echo htmlspecialchars($lecture['file_name']); ?>
                                            </a>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 hidden sm:table-cell">
                                            <?php echo formatFileSize($lecture['file_size']); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500 hidden md:table-cell">
                                            <?php echo date("Y-m-d", strtotime($lecture['upload_date'])); ?>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                                            <div class="flex justify-end space-x-3">
                                                                <a href="index.php?action=delete&id=<?php echo $lecture['id']; ?>&module=<?php echo (int)($current_module_id ?? 0); ?>" 
                                                   onclick="return confirm('Are you sure you want to delete this lecture? This action cannot be undone.');"
                                                   class="text-red-600 hover:text-red-900 flex items-center"
                                                   title="Delete">
                                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                                    <span class="ml-1 hidden sm:inline">Delete</span>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                    <?php else: ?>
                        <div class="p-10 text-center flex flex-col items-center">
                            <div class="bg-blue-50 p-4 rounded-full mb-3">
                                <svg class="w-8 h-8 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"></path></svg>
                            </div>
                            <h3 class="text-lg font-medium text-gray-900">No lectures uploaded yet</h3>
                            <p class="text-gray-500 mt-1">Start by uploading your first lecture using the "Upload New Lecture" tab.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div id="announcements" class="tab-content">
                    <h2 class="text-2xl font-extrabold text-gray-900 mb-6">Announcements Management</h2>
                    
                    <!-- Create Announcement Form -->
                    <div class="bg-gray-50 p-6 rounded-lg mb-8">
                        <h3 class="text-xl font-bold text-gray-800 mb-4">Create New Announcement</h3>
                        <form action="index.php?module=<?php echo (int)($current_module_id ?? 0); ?>" method="POST">
                            <input type="hidden" name="module_id" value="<?php echo (int)($current_module_id ?? ($compound_to_course_id[$compound_module_key] ?? 0)); ?>">
                            
                            <div class="mb-4">
                                <label for="announcement_title" class="block text-sm font-medium text-gray-700">Announcement Title</label>
                                <input type="text" name="announcement_title" id="announcement_title" required
                                       class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500">
                            </div>

                            <div class="mb-4">
                                <label for="announcement_description" class="block text-sm font-medium text-gray-700">Description</label>
                                <textarea name="announcement_description" id="announcement_description" rows="5" required
                                         class="mt-1 block w-full border border-gray-300 rounded-md shadow-sm py-2 px-3 focus:outline-none focus:ring-blue-500 focus:border-blue-500"></textarea>
                            </div>

                            <button type="submit" name="create_announcement"
                                    class="w-full inline-flex justify-center py-3 px-4 border border-transparent shadow-sm text-base font-medium rounded-md text-white bg-green-600 hover:bg-green-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-green-500 transition duration-150 ease-in-out">
                                <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z"></path></svg>
                                Post Announcement
                            </button>
                        </form>
                    </div>

                    <!-- View Announcements -->
                    <div>
                        <h3 class="text-xl font-bold text-gray-800 mb-4">Recent Announcements for 
                            <span class="text-blue-600"><?php echo htmlspecialchars($current_module); ?></span>
                        </h3>
                        
                        <?php if (!empty($announcements_array)): ?>
                            <div class="space-y-4">
                                <?php foreach ($announcements_array as $announcement): ?>
                                <div class="bg-white border border-gray-200 rounded-lg p-5 shadow-sm hover:shadow-md transition duration-150">
                                    <div class="flex justify-between items-start">
                                        <div class="flex-1">
                                            <h4 class="text-lg font-bold text-gray-900 mb-2"><?php echo htmlspecialchars($announcement['title']); ?></h4>
                                            <p class="text-gray-700 mb-3 whitespace-pre-wrap"><?php echo nl2br(htmlspecialchars($announcement['description'])); ?></p>
                                            <p class="text-xs text-gray-500">
                                                <svg class="w-4 h-4 inline mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                                                Posted on <?php echo date("F j, Y \a\t g:i A", strtotime($announcement['created_at'])); ?>
                                            </p>
                                        </div>
                                        <div class="ml-4">
                                            <a href="index.php?action=delete_announcement&id=<?php echo $announcement['announcement_id']; ?>&module=<?php echo (int)($current_module_id ?? 0); ?>"
                                               onclick="return confirm('Are you sure you want to delete this announcement?');"
                                               class="text-red-600 hover:text-red-900 flex items-center"
                                               title="Delete Announcement">
                                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="p-10 text-center flex flex-col items-center bg-gray-50 rounded-lg">
                                <div class="bg-blue-50 p-4 rounded-full mb-3">
                                    <svg class="w-8 h-8 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5.882V19.24a1.76 1.76 0 01-3.417.592l-2.147-6.15M18 13a3 3 0 100-6M5.436 13.683A4.001 4.001 0 017 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 01-1.564-.317z"></path></svg>
                                </div>
                                <h3 class="text-lg font-medium text-gray-900">No announcements yet</h3>
                                <p class="text-gray-500 mt-1">Create your first announcement using the form above.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </main>

</div>

<script>
    // Tab switching functionality
    document.addEventListener('DOMContentLoaded', () => {
        const tabs = document.querySelectorAll('.tab-button');
        const contents = document.querySelectorAll('.tab-content');

        tabs.forEach(tab => {
            tab.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                
                const targetId = tab.getAttribute('data-tab');
                const targetEl = targetId ? document.getElementById(targetId) : null;

                if (!targetEl) return;

                // Remove active class from all tabs and content
                tabs.forEach(t => t.classList.remove('active'));
                contents.forEach(c => c.classList.remove('active'));

                // Add active class to the clicked tab and corresponding content
                tab.classList.add('active');
                targetEl.classList.add('active');
            });
        });
    });
</script>
</body>
</html>