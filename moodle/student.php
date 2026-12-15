<?php
// =====================================================
// student.php
// Student Portal - Browse & Download (UPDATED for filtering by Academic Details)
// =====================================================

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();
require_once '../db_connection.php';

// Fallback: if some pages set a role string instead of role_id, map it here
if (empty($_SESSION['role_id']) && !empty($_SESSION['role'])) {
    $role_map = [
        'admin' => 1,
        'student' => 2,
        'teacher' => 3,
    ];
    $_SESSION['role_id'] = $role_map[strtolower($_SESSION['role'])] ?? 0;
}

// If not logged in, redirect to parent app's entry
if (!isset($_SESSION['user_id'])) {
    header("Location: ../");
    exit();
}

// If the logged-in user is a teacher (role_id == 3), redirect to the teacher portal
if (isset($_SESSION['role_id']) && (int)$_SESSION['role_id'] === 3) {
    header("Location: index.php");
    exit();
}

// Allow only students (role_id == 2) to access this page. Others go to parent entry.
if (($_SESSION['role_id'] ?? 0) != 2) {
    header("Location: ../");
    exit();
}

// 1. SAFETY CHECK: Constants
if (!defined('UPLOAD_URL')) define('UPLOAD_URL', 'uploads/');

// Helper function to format file sizes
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

$selected_module = isset($_GET['module']) ? intval($_GET['module']) : 0;
$selected_module_name = isset($_GET['module_name']) ? $_GET['module_name'] : '';
$success = '';

// --- NEW: FETCH STUDENT'S ACADEMIC DETAILS ---
$student_info = null;
if (isset($_SESSION['user_id'])) {
    $stmt_user = $conn->prepare("SELECT department_id, stage, full_name, year FROM students WHERE user_id = ?");
    $stmt_user->bind_param("i", $_SESSION['user_id']);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();
    $student_info = $result_user->fetch_assoc();
    $stmt_user->close();
    
    // Update session with correct student name
    if ($student_info && !empty($student_info['full_name'])) {
        $_SESSION['full_name'] = $student_info['full_name'];
    }
}

// Normalize and validate academic details
$student_dept_id = isset($student_info['department_id']) ? intval($student_info['department_id']) : null;
// Stage must be an integer 1..n where mapping is: stage 1 -> semesters 1-2, stage 2 -> semesters 3-4, etc.
$student_stage = isset($student_info['stage']) ? intval($student_info['stage']) : null;
// Use the actual student year when available; default to empty so we can
// optionally remove the year filter from the modules query if not set.
$student_year = $student_info['year'] ?? '';

// Check if student has academic details set and valid
$is_academically_set = ($student_dept_id !== null && $student_dept_id > 0) && ($student_stage !== null && $student_stage > 0);

// Resolve student's department name for display (pick any available name-like column)
$student_dept_name = 'Department';
if (!empty($student_dept_id)) {
    // Determine the real department table and id column using information_schema
    $dbName = null;
    $dbRes = $conn->query("SELECT DATABASE() AS dbname");
    if ($dbRes) {
        $rowdb = $dbRes->fetch_assoc();
        $dbName = $rowdb['dbname'] ?? null;
    }

    $candidateTables = ['department', 'departments'];
    $candidateIdCols = ['id','department_id','dept_id','deptid'];
    $foundTable = null;
    $foundIdCol = null;

    if ($dbName) {
        foreach ($candidateTables as $tbl) {
            foreach ($candidateIdCols as $col) {
                $chk = $conn->prepare("SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?");
                if (!$chk) continue;
                $chk->bind_param("sss", $dbName, $tbl, $col);
                $chk->execute();
                $cres = $chk->get_result();
                $chk->close();
                if ($cres && $cres->num_rows > 0) {
                    $cr = $cres->fetch_assoc();
                    if (intval($cr['c']) > 0) {
                        $foundTable = $tbl;
                        $foundIdCol = $col;
                        break 2;
                    }
                }
            }
        }
    }

    // If we didn't find table/column via information_schema, try simple fallbacks
    if (!$foundTable) {
        $tryTables = ['department','departments'];
        foreach ($tryTables as $t) {
            $test = $conn->query("SHOW COLUMNS FROM `" . $conn->real_escape_string($t) . "`");
            if ($test && $test->num_rows > 0) {
                $foundTable = $t;
                break;
            }
        }
    }

    // If we have a table, try to find a name-like column
    if ($foundTable) {
        $deptRow = null;
        // Attempt to select the row using each candidate id column
        $nameCandidates = ['name','department_name','dept_name','title','dept','label'];
        $idColsToTry = $foundIdCol ? [$foundIdCol] : ['id','department_id','dept_id','deptid','department_id'];
        foreach ($idColsToTry as $idCol) {
            // verify column exists in table
            $colChk = $conn->prepare("SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?");
            if ($colChk && $dbName) {
                $colChk->bind_param("sss", $dbName, $foundTable, $idCol);
                $colChk->execute();
                $cres = $colChk->get_result();
                $colChk->close();
                if (!($cres && $cres->num_rows > 0 && intval($cres->fetch_assoc()['c']) > 0)) {
                    continue;
                }
            }

            $sql = "SELECT * FROM `" . $conn->real_escape_string($foundTable) . "` WHERE `" . $conn->real_escape_string($idCol) . "` = ? LIMIT 1";
            $stmt = $conn->prepare($sql);
            if (!$stmt) continue;
            $stmt->bind_param("i", $student_dept_id);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $res->num_rows > 0) {
                $deptRow = $res->fetch_assoc();
                $stmt->close();
                break;
            }
            $stmt->close();
        }

        if ($deptRow) {
            foreach ($nameCandidates as $col) {
                if (isset($deptRow[$col]) && trim($deptRow[$col]) !== '') {
                    $student_dept_name = $deptRow[$col];
                    break;
                }
            }
            if ($student_dept_name === 'Department') {
                foreach ($deptRow as $val) {
                    if (is_string($val) && trim($val) !== '') {
                        $student_dept_name = $val;
                        break;
                    }
                }
            }
        }
    }
}

// 2. FETCH MODULES (Groups by module name to get counts efficiently)
// Build explicit SQL variants (with-year and no-year) to avoid fragile string replacement
$modules_result = false; // Initialize to false
$modules_stmt = null;

if ($is_academically_set) {
    // Calculate semester range based on stage
    $semester_start = ($student_stage * 2) - 1;
    $semester_end = $student_stage * 2;

    // Fetch latest available course year for this department & semester range
    $latest_course_year = null;
    $used_latest_year = false;
    $latest_stmt = $conn->prepare("SELECT c.year FROM courses c WHERE c.department_id = ? AND c.semester BETWEEN ? AND ? AND c.year IS NOT NULL AND c.state = 1 ORDER BY c.year DESC LIMIT 1");
    if ($latest_stmt) {
        $latest_stmt->bind_param("iii", $student_dept_id, $semester_start, $semester_end);
        $latest_stmt->execute();
        $latest_res = $latest_stmt->get_result();
        if ($latest_res && $latest_res->num_rows > 0) {
            $r = $latest_res->fetch_assoc();
            $latest_course_year = $r['year'];
        }
        $latest_stmt->close();
    }

    // If student year is empty but there is a latest course year, use it for filtering
    if (empty($student_year) && !empty($latest_course_year)) {
        $student_year = $latest_course_year;
        $used_latest_year = true;
    }

    // Base query (no year)
    $modules_query_base = "SELECT c.course_id, c.course_name AS module_name, COUNT(l.id) AS file_count 
                            FROM courses c
                            LEFT JOIN lectures l ON c.course_id = l.module_id
                            WHERE c.department_id = ? AND c.semester BETWEEN ? AND ? AND c.state = 1";

    $modules_query_with_year = $modules_query_base . " AND c.year = ? GROUP BY c.course_id, c.course_name ORDER BY c.course_name ASC";
    $modules_query_no_year = $modules_query_base . " GROUP BY c.course_id, c.course_name ORDER BY c.course_name ASC";

    // Log the parameters for debugging when no modules show up for stage-2
    error_log("Modules query params: dept={$student_dept_id}, sem_start={$semester_start}, sem_end={$semester_end}, year=" . ($student_year !== '' ? $student_year : 'NULL'));

    // Prepare and execute the appropriate query
    if (!empty($student_year)) {
        $modules_stmt = $conn->prepare($modules_query_with_year);
        $modules_stmt->bind_param("iiis", $student_dept_id, $semester_start, $semester_end, $student_year);
        $modules_stmt->execute();
        $modules_result = $modules_stmt->get_result();

        // If the query with the student's year returned no rows, prefer the latest course year if available.
        if ($modules_result && $modules_result->num_rows === 0) {
            if (!empty($latest_course_year) && $latest_course_year != $student_year) {
                error_log("No modules found for dept={$student_dept_id}, semesters={$semester_start}-{$semester_end}, year={$student_year}. Retrying with latest course year {$latest_course_year}.");
                $modules_stmt->close();
                $student_year = $latest_course_year;
                $used_latest_year = true;
                $modules_stmt = $conn->prepare($modules_query_with_year);
                $modules_stmt->bind_param("iiis", $student_dept_id, $semester_start, $semester_end, $student_year);
                $modules_stmt->execute();
                $modules_result = $modules_stmt->get_result();
                // If still empty, fall back to no-year but do not surface the warning to the user.
                if ($modules_result && $modules_result->num_rows === 0) {
                    $modules_stmt->close();
                    $modules_stmt = $conn->prepare($modules_query_no_year);
                    $modules_stmt->bind_param("iii", $student_dept_id, $semester_start, $semester_end);
                    $modules_stmt->execute();
                    $modules_result = $modules_stmt->get_result();
                }
            } else {
                // No alternate year available — silently fall back to no-year query.
                $modules_stmt->close();
                $modules_stmt = $conn->prepare($modules_query_no_year);
                $modules_stmt->bind_param("iii", $student_dept_id, $semester_start, $semester_end);
                $modules_stmt->execute();
                $modules_result = $modules_stmt->get_result();
            }
        }
    } else {
        $modules_stmt = $conn->prepare($modules_query_no_year);
        $modules_stmt->bind_param("iii", $student_dept_id, $semester_start, $semester_end);
        $modules_stmt->execute();
        $modules_result = $modules_stmt->get_result();
        $year_fallback = false;
    }
} else {
    // If student details are missing, construct an empty result (handled in template)
    $modules_result = false;
}

// 3. FETCH LECTURES (Only if a module is selected)
$lectures = null;
$access_denied_module = false;
if ($selected_module) {
    // Validate the selected module belongs to the student's department and stage
    $semester_start = ($student_stage * 2) - 1;
    $semester_end = $student_stage * 2;

    if (!empty($student_dept_id) && !empty($student_stage)) {
        if (empty($student_year)) {
            $vsql = "SELECT course_name FROM courses WHERE course_id = ? AND department_id = ? AND semester BETWEEN ? AND ? AND state = 1 LIMIT 1";
            $vstmt = $conn->prepare($vsql);
            $vstmt->bind_param("iiii", $selected_module, $student_dept_id, $semester_start, $semester_end);
        } else {
            $vsql = "SELECT course_name FROM courses WHERE course_id = ? AND department_id = ? AND semester BETWEEN ? AND ? AND year = ? AND state = 1 LIMIT 1";
            $vstmt = $conn->prepare($vsql);
            $vstmt->bind_param("iiiis", $selected_module, $student_dept_id, $semester_start, $semester_end, $student_year);
        }

        $vstmt->execute();
        $vres = $vstmt->get_result();
        if ($vres && $vres->num_rows > 0) {
            $course_row = $vres->fetch_assoc();
            // Use authoritative course name from DB instead of trusting GET param
            $selected_module_name = $course_row['course_name'];
            $vstmt->close();

            // Fetch lectures for the validated module
            $stmt = $conn->prepare("SELECT l.*, t.full_name as teacher_name 
                                    FROM lectures l 
                                    LEFT JOIN teachers t ON l.uploaded_by = t.user_id 
                                    WHERE l.module_id = ? 
                                    ORDER BY l.upload_date DESC");
            $stmt->bind_param("i", $selected_module);
            $stmt->execute();
            $lectures = $stmt->get_result();
            // Fetch announcements for this course
            $announcements = [];
            $stmt_ann = $conn->prepare("SELECT a.*, t.full_name AS teacher_name FROM announcements a LEFT JOIN teachers t ON t.user_id = a.teacher_id WHERE a.course_id = ? ORDER BY a.created_at DESC");
            if ($stmt_ann) {
                $stmt_ann->bind_param("i", $selected_module);
                $stmt_ann->execute();
                $ann_res = $stmt_ann->get_result();
                if ($ann_res) {
                    $announcements = $ann_res->fetch_all(MYSQLI_ASSOC);
                }
                $stmt_ann->close();
            }
            $stmt->close();
        } else {
            // Module does not belong to student's academic path
            $vstmt->close();
            $access_denied_module = true;
            $selected_module = 0; // reset selection to prevent accidental exposure
        }
    } else {
        $access_denied_module = true;
        $selected_module = 0;
    }
}
if ($modules_stmt) $modules_stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Portal - IT Department</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
    <style> body { font-family: 'Inter', sans-serif; } </style>
</head>
<body class="bg-gray-50 text-gray-800 min-h-screen flex flex-col">

    <header class="bg-blue-900 text-white shadow-lg border-b-4 border-blue-700">
        <div class="container mx-auto px-4 py-4">
            <div class="flex flex-col md:flex-row justify-between items-center gap-4">
                <div class="text-center md:text-left">
                    <h1 class="text-xl md:text-2xl font-bold uppercase tracking-wide"><?php echo htmlspecialchars($student_dept_name); ?></h1>
                    <div class="flex items-center justify-center md:justify-start gap-2 mt-1">
                        <span class="bg-green-600 text-xs px-2 py-0.5 rounded border border-green-400">STUDENT</span>
                        <p class="text-blue-100 text-sm">Welcome, <?php echo htmlspecialchars($_SESSION['full_name']); ?></p>
                    </div>
                </div>
                <?php if(isset($_GET['debug']) && $_GET['debug'] === '1'): ?>
                <?php
                    // Debug helper: show courses for the student's department and
                    // semester range while ignoring the year filter. Only runs
                    // when ?debug=1 is present in the URL.
                    $dbg_res = null;
                    if (!empty($student_stage) && !empty($student_dept_id)) {
                        $dbg_sem_start = ($student_stage * 2) - 1;
                        $dbg_sem_end = $student_stage * 2;
                        $dbg_stmt = $conn->prepare("SELECT c.course_id, c.course_name, c.semester FROM courses c WHERE c.department_id = ? AND c.semester BETWEEN ? AND ? AND c.state = 1 ORDER BY c.course_name");
                        $dbg_stmt->bind_param("iii", $student_dept_id, $dbg_sem_start, $dbg_sem_end);
                        $dbg_stmt->execute();
                        $dbg_res = $dbg_stmt->get_result();
                        $dbg_stmt->close();
                    }
                    // Additionally show the actual modules query results using the same filters
                    $dbg_modules_res = null;
                    if (!empty($student_dept_id) && !empty($student_stage)) {
                        if (!empty($student_year)) {
                            $dbg_sql = "SELECT c.course_id, c.course_name, c.semester, COUNT(l.id) AS file_count FROM courses c LEFT JOIN lectures l ON c.course_id = l.module_id WHERE c.department_id = ? AND c.semester BETWEEN ? AND ? AND c.year = ? AND c.state = 1 GROUP BY c.course_id, c.course_name ORDER BY c.course_name";
                            $dbg_m = $conn->prepare($dbg_sql);
                            $dbg_m->bind_param("iiis", $student_dept_id, $dbg_sem_start, $dbg_sem_end, $student_year);
                        } else {
                            $dbg_sql = "SELECT c.course_id, c.course_name, c.semester, COUNT(l.id) AS file_count FROM courses c LEFT JOIN lectures l ON c.course_id = l.module_id WHERE c.department_id = ? AND c.semester BETWEEN ? AND ? AND c.state = 1 GROUP BY c.course_id, c.course_name ORDER BY c.course_name";
                            $dbg_m = $conn->prepare($dbg_sql);
                            $dbg_m->bind_param("iii", $student_dept_id, $dbg_sem_start, $dbg_sem_end);
                        }
                        $dbg_m->execute();
                        $dbg_modules_res = $dbg_m->get_result();
                        $dbg_m->close();
                    }
                ?>
                <div class="mt-4 p-4 bg-gray-100 border rounded text-sm">
                    <strong>Debug:</strong> courses query (ignoring year filter)
                    <div class="mt-2 text-sm text-gray-700">
                        <?php if (!empty($latest_course_year)): ?>
                            <div>Latest course year detected: <strong><?php echo htmlspecialchars($latest_course_year); ?></strong><?php if(!empty($used_latest_year)) echo ' (used)'; ?></div>
                        <?php else: ?>
                            <div>No course year detected for the selected semesters.</div>
                        <?php endif; ?>
                        <div class="mt-2">Computed values: <strong>stage=<?php echo htmlspecialchars($student_stage); ?></strong>, <strong>semester_start=<?php echo htmlspecialchars($dbg_sem_start ?? ($student_stage*2-1)); ?></strong>, <strong>semester_end=<?php echo htmlspecialchars($dbg_sem_end ?? ($student_stage*2)); ?></strong>, <strong>student_year=<?php echo htmlspecialchars($student_year !== '' ? $student_year : 'NULL'); ?></strong></div>
                    </div>
                    <?php if ($dbg_res && $dbg_res->num_rows > 0): ?>
                        <div class="mt-2">Found <?php echo $dbg_res->num_rows; ?> course(s):</div>
                        <ul class="list-disc pl-5 mt-1">
                        <?php while ($c = $dbg_res->fetch_assoc()): ?>
                            <li><?php echo htmlspecialchars($c['course_name']); ?> (Semester <?php echo htmlspecialchars($c['semester']); ?>)</li>
                        <?php endwhile; ?>
                        </ul>
                    <?php else: ?>
                        <div class="mt-2">No courses found when ignoring the year filter.</div>
                    <?php endif; ?>
                    <?php if ($dbg_modules_res && $dbg_modules_res->num_rows > 0): ?>
                        <div class="mt-3 font-medium">Modules query results (with current filters):</div>
                        <ul class="list-disc pl-5 mt-1 text-sm">
                        <?php while ($m = $dbg_modules_res->fetch_assoc()): ?>
                            <li><?php echo htmlspecialchars($m['course_name']); ?> — Semester <?php echo htmlspecialchars($m['semester']); ?> — <?php echo intval($m['file_count']); ?> files</li>
                        <?php endwhile; ?>
                        </ul>
                    <?php else: ?>
                        <div class="mt-2">Modules query returned no rows with the current filters.</div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="text-center md:text-right">
                    <a href="logout.php" class="text-xs bg-blue-800 hover:bg-blue-700 px-4 py-2 rounded text-white transition">Log Out</a>
                </div>
            </div>
        </div>
    </header>

    <main class="container mx-auto px-4 py-8 max-w-6xl flex-grow">

        <div class="mb-8">
            <h2 class="text-xl font-bold text-gray-800 mb-4 flex items-center gap-2">
                <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path></svg>
                Select a Module
            </h2>

            <?php if (!$is_academically_set): ?>
                <div class="bg-red-100 text-red-800 p-4 rounded border border-red-300">
                    <p class="font-bold">Account Error:</p>
                    <p>Your academic details (Department, Stage) are missing. Please contact your administrator to set them up.</p>
                </div>
            <?php elseif ($modules_result && $modules_result->num_rows > 0): ?>
            
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <?php while ($mod = $modules_result->fetch_assoc()): 
                    $isActive = ($selected_module == $mod['course_id']);
                    $cardClass = $isActive 
                        ? 'bg-blue-900 text-white ring-4 ring-blue-200 transform scale-105 shadow-xl' 
                        : 'bg-white hover:bg-blue-50 text-gray-800 border border-gray-200 hover:border-blue-300 shadow-sm';
                    $textClass = $isActive ? 'text-blue-200' : 'text-gray-500';
                ?>
                <a href="?module=<?php echo $mod['course_id']; ?>&module_name=<?php echo urlencode($mod['module_name']); ?>" 
                   class="block p-5 rounded-lg transition-all duration-200 <?php echo $cardClass; ?>">
                    <h3 class="font-bold text-lg truncate"><?php echo htmlspecialchars($mod['module_name']); ?></h3>
                    <p class="text-sm mt-1 <?php echo $textClass; ?>"><?php echo $mod['file_count']; ?> Resources</p>
                </a>
                <?php endwhile; ?>
            </div>
            <?php else: ?>
                <div class="bg-yellow-50 text-yellow-800 p-4 rounded border border-yellow-200">
                    No courses are assigned to your current academic path (Department ID: <?php echo htmlspecialchars($student_dept_id); ?>, Stage: <?php echo htmlspecialchars($student_stage); ?>) or no content has been uploaded for them yet.
                </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($access_denied_module)): ?>
            <div class="mb-4 p-3 bg-red-50 text-red-800 rounded border border-red-200">
                <strong>Access Denied:</strong> You don't have permission to view the selected module's resources.
            </div>
        <?php endif; ?>

        <?php if ($selected_module): ?>
        <div class="bg-white rounded-lg shadow-md border border-gray-200 overflow-hidden animate-fade-in">
            <div class="bg-gray-50 px-6 py-4 border-b border-gray-200 flex flex-col md:flex-row justify-between md:items-center gap-2">
                <div>
                    <h2 class="text-lg font-bold text-gray-800">Class Resources</h2>
                    <p class="text-sm text-gray-500">Showing files for: <span class="font-semibold text-blue-700"><?php echo htmlspecialchars($selected_module_name); ?></span></p>
                </div>
            </div>

            <?php if (!empty($announcements)): ?>
            <div class="px-6 py-4 border-b border-gray-100 bg-white">
                <h3 class="text-md font-semibold text-gray-800 mb-3">Recent Announcements</h3>
                <div class="space-y-3">
                    <?php foreach ($announcements as $ann): ?>
                    <div class="p-3 bg-gray-50 rounded border border-gray-100">
                        <div class="flex justify-between items-start">
                            <div>
                                <h4 class="font-bold text-gray-900"><?php echo htmlspecialchars($ann['title']); ?></h4>
                                <p class="text-sm text-gray-700 mt-1 whitespace-pre-wrap"><?php echo nl2br(htmlspecialchars($ann['description'])); ?></p>
                                <p class="text-xs text-gray-500 mt-2">Posted by <?php echo htmlspecialchars($ann['teacher_name'] ?? 'Instructor'); ?> on <?php echo date('M d, Y', strtotime($ann['created_at'])); ?></p>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($lectures && $lectures->num_rows > 0): ?>
                
                <div class="block md:hidden">
                    <?php while ($row = $lectures->fetch_assoc()): 
                        $downloadLink = UPLOAD_URL . $row['file_name'];
                    ?>
                    <div class="p-5 border-b border-gray-100 last:border-0">
                        <div class="flex justify-between items-start mb-2">
                            <h3 class="font-bold text-gray-800"><?php echo htmlspecialchars($row['title']); ?></h3>
                            <span class="text-xs font-mono bg-blue-50 text-blue-600 px-2 py-1 rounded border border-blue-100">
                                <?php echo strtoupper(pathinfo($row['file_name'], PATHINFO_EXTENSION)); ?>
                            </span>
                        </div>
                        
                        <?php if($row['description']): ?>
                        <p class="text-sm text-gray-600 mb-3 bg-gray-50 p-2 rounded italic">"<?php echo htmlspecialchars($row['description']); ?>"</p>
                        <?php endif; ?>
                        
                        <div class="flex flex-col gap-1 text-xs text-gray-500 mb-4">
                            <span>Prof. <?php echo htmlspecialchars($row['teacher_name']); ?></span>
                            <span><?php echo date('M d, Y', strtotime($row['upload_date'])); ?></span>
                            <span><?php echo formatFileSize($row['file_size']); ?></span>
                        </div>
                        
                        <a href="<?php echo htmlspecialchars($downloadLink); ?>" download 
                           class="block w-full bg-blue-600 text-white text-center py-2 rounded font-medium hover:bg-blue-700 transition shadow-sm">
                            Download File
                        </a>
                    </div>
                    <?php endwhile; ?>
                </div>

                <div class="hidden md:block overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-gray-50 text-gray-600 text-xs uppercase tracking-wider border-b border-gray-200">
                                <th class="px-6 py-4 font-bold w-5/12">Resource Details</th>
                                <th class="px-6 py-4 font-bold">Instructor</th>
                                <th class="px-6 py-4 font-bold">Uploaded</th>
                                <th class="px-6 py-4 font-bold text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php 
                            $lectures->data_seek(0);
                            while ($row = $lectures->fetch_assoc()): 
                                $downloadLink = UPLOAD_URL . $row['file_name'];
                                $ext = pathinfo($row['file_name'], PATHINFO_EXTENSION);
                            ?>
                            <tr class="hover:bg-blue-50 transition duration-150 group">
                                <td class="px-6 py-4 align-top">
                                    <div class="flex items-start gap-3">
                                            <div class="bg-blue-100 text-blue-600 p-2 rounded text-xs font-bold uppercase w-12 text-center">
                                                <?php echo htmlspecialchars($ext); ?>
                                            </div>
                                        <div>
                                            <p class="font-bold text-gray-800 text-base"><?php echo htmlspecialchars($row['title']); ?></p>
                                            <?php if($row['description']): ?>
                                            <p class="text-sm text-gray-500 mt-1"><?php echo htmlspecialchars($row['description']); ?></p>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-600">
                                    <?php echo htmlspecialchars($row['teacher_name']); ?>
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-500">
                                    <div class="flex flex-col">
                                        <span><?php echo date('M d, Y', strtotime($row['upload_date'])); ?></span>
                                        <span class="text-xs text-gray-400"><?php echo formatFileSize($row['file_size']); ?></span>
                                    </div>
                                </td>
                                <td class="px-6 py-4 text-right">
                                    <a href="<?php echo htmlspecialchars($downloadLink); ?>" download 
                                       class="inline-flex items-center gap-2 bg-white border border-blue-600 text-blue-600 hover:bg-blue-600 hover:text-white px-4 py-2 rounded transition font-semibold text-sm shadow-sm">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                                        Download
                                    </a>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>

            <?php else: ?>
                <div class="p-12 text-center">
                    <div class="bg-gray-100 w-16 h-16 rounded-full flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 13h6m-3-3v6m5 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    </div>
                    <h3 class="text-lg font-medium text-gray-900">No lectures found</h3>
                    <p class="text-gray-500 mt-1">Select a different module or check back later.</p>
                </div>
            <?php endif; ?>
        </div>
        <?php elseif($modules_result && mysqli_num_rows($modules_result) > 0): ?>
            <div class="bg-blue-50 border border-blue-200 rounded-lg p-8 text-center">
                <p class="text-blue-800 text-lg">Please select a module from the list above to view available files.</p>
            </div>
        <?php endif; ?>

    </main>

    <footer class="bg-gray-800 text-gray-400 py-6 text-center text-sm border-t border-gray-700 mt-auto">
        <p>Department of Information Technology</p>
        <p class="mt-1">&copy; <?php echo date('Y'); ?> Lecture Management System</p>
    </footer>

</body>
</html>