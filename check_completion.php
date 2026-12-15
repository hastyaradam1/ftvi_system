<?php
// check_completion.php - Check if student has completed all modules for semester
// This prevents re-submission
header('Content-Type: application/json; charset=utf-8');

// use db_connection.php (project uses this file for DB connection)
include 'db_connection.php';

$student_id = isset($_POST['student_id']) ? intval($_POST['student_id']) : 0;
$fullname = isset($_POST['fullname']) ? trim($_POST['fullname']) : '';
$dept_id = isset($_POST['department']) ? intval($_POST['department']) : 0;
$stage = isset($_POST['stage']) ? intval($_POST['stage']) : 0;
$semester = isset($_POST['semester']) ? intval($_POST['semester']) : 0;

$completed = false;
$total_modules = 0;
$completed_modules = 0;

function column_exists($conn, $table, $column) {
    static $cache = [];

    $key = $table . '.' . $column;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $stmt = $conn->prepare("
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");

    if (!$stmt) {
        $cache[$key] = false;
        return false;
    }

    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    $result = $stmt->get_result();
    $cache[$key] = $result && $result->num_rows > 0;
    $stmt->close();

    return $cache[$key];
}

function resolve_student_id($conn, $studentId, $fullName, $deptId, $stage) {
    if ($studentId > 0) {
        return $studentId;
    }

    if ($fullName === '' || $deptId <= 0 || $stage <= 0) {
        return 0;
    }

    $stmt = $conn->prepare("SELECT student_id FROM students WHERE full_name = ? AND department_id = ? AND stage = ? LIMIT 1");
    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param("sii", $fullName, $deptId, $stage);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();

    return $row ? (int) $row['student_id'] : 0;
}

function feedback_identity_sql($useStudentId, $useFullNameColumn) {
    if ($useStudentId) {
        if ($useFullNameColumn) {
            return [
                'sql' => "((student_id = ?) OR (student_id IS NULL AND fullname = ?))",
                'types' => "is"
            ];
        }

        return [
            'sql' => "(student_id = ?)",
            'types' => "i"
        ];
    }

    if ($useFullNameColumn) {
        return [
            'sql' => "fullname = ?",
            'types' => "s"
        ];
    }

    return [
        'sql' => "1 = 0",
        'types' => ""
    ];
}

$student_id = resolve_student_id($conn, $student_id, $fullname, $dept_id, $stage);
$feedback_has_student_id = column_exists($conn, 'feedback', 'student_id') && $student_id > 0;
$feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
$feedback_completion_has_student_id = column_exists($conn, 'feedback_completion', 'student_id') && $student_id > 0;
$feedback_completion_has_fullname = column_exists($conn, 'feedback_completion', 'fullname');

if (($student_id > 0 || $fullname) && $dept_id > 0 && $stage > 0 && $semester > 0) {
    $completionIdentity = feedback_identity_sql($feedback_completion_has_student_id, $feedback_completion_has_fullname);
    $completionParams = [];
    if ($feedback_completion_has_student_id) {
        $completionParams[] = $student_id;
        if ($feedback_completion_has_fullname) {
            $completionParams[] = $fullname;
        }
    } elseif ($feedback_completion_has_fullname) {
        $completionParams[] = $fullname;
    }
    $completionTypes = $completionIdentity['types'] . "iii";
    
    // FIRST: Check completion tracking table (fastest way to prevent re-submission)
    $tracking_stmt = $conn->prepare("SELECT id, completed_at FROM feedback_completion 
                                     WHERE {$completionIdentity['sql']} AND department_id = ? AND stage = ? AND semester = ?");
    if (!$tracking_stmt) {
        echo json_encode(['completed' => false, 'error' => true, 'message' => 'db_prepare_failed_tracking', 'db_error' => $conn->error]);
        exit();
    }
    $trackingParams = array_merge($completionParams, [$dept_id, $stage, $semester]);
    $bind = [$completionTypes];
    foreach ($trackingParams as $k => $v) {
        $bind[] = &$trackingParams[$k];
    }
    call_user_func_array([$tracking_stmt, 'bind_param'], $bind);
    $tracking_stmt->execute();
    $tracking_result = $tracking_stmt->get_result();
    
    if ($tracking_result->num_rows > 0) {
        // Student has already completed this semester - BLOCK THEM
        $completion_data = $tracking_result->fetch_assoc();
        $tracking_stmt->close();
        $conn->close();
        
        echo json_encode([
            'completed' => true,
            'blocked' => true,
            'message' => 'تۆ پێشتر فیدباکی ئەم سێمەستەرەت تەواوکردووە',
            'completed_at' => $completion_data['completed_at'],
            'total_modules' => 0,
            'completed_modules' => 0
        ]);
        exit();
    }
    $tracking_stmt->close();
    
    // SECOND: Count total modules available for this selection
    // count courses (modules stored as courses table in this schema)
    $total_stmt = $conn->prepare("SELECT COUNT(*) as total FROM courses 
                                   WHERE department_id = ? AND semester = ? AND state = 1");
    if (!$total_stmt) {
        echo json_encode(['completed' => false, 'error' => true, 'message' => 'db_prepare_failed_total', 'db_error' => $conn->error]);
        exit();
    }
    $total_stmt->bind_param("ii", $dept_id, $semester);
    $total_stmt->execute();
    $total_result = $total_stmt->get_result();
    $total_modules = $total_result->fetch_assoc()['total'];
    $total_stmt->close();
    
    // If no modules exist, student can't proceed
    if ($total_modules == 0) {
        $conn->close();
        echo json_encode([
            'completed' => false,
            'error' => true,
            'message' => 'هیچ مۆدیولێک نییە بۆ ئەم سێمەستەرە',
            'total_modules' => 0,
            'completed_modules' => 0
        ]);
        exit();
    }
    
    // THIRD: Count completed modules by this student
    $feedbackIdentity = feedback_identity_sql($feedback_has_student_id, $feedback_has_fullname);
    $completed_stmt = $conn->prepare("SELECT COUNT(DISTINCT course_id) as completed FROM feedback 
                                      WHERE {$feedbackIdentity['sql']} AND department = ? AND stage = ? AND semester = ?");
    if (!$completed_stmt) {
        echo json_encode(['completed' => false, 'error' => true, 'message' => 'db_prepare_failed_completed', 'db_error' => $conn->error]);
        exit();
    }
    $completedParams = [];
    if ($feedback_has_student_id) {
        $completedParams[] = $student_id;
        if ($feedback_has_fullname) {
            $completedParams[] = $fullname;
        }
    } elseif ($feedback_has_fullname) {
        $completedParams[] = $fullname;
    }
    $completedParams = array_merge($completedParams, [$dept_id, $stage, $semester]);
    $completedTypes = $feedbackIdentity['types'] . "iii";
    $bind = [$completedTypes];
    foreach ($completedParams as $k => $v) {
        $bind[] = &$completedParams[$k];
    }
    call_user_func_array([$completed_stmt, 'bind_param'], $bind);
    $completed_stmt->execute();
    $completed_result = $completed_stmt->get_result();
    $completed_modules = $completed_result->fetch_assoc()['completed'];
    $completed_stmt->close();
    
    // FOURTH: Check if all modules are completed
    if ($total_modules > 0 && $completed_modules >= $total_modules) {
        $completed = true;
        
        // Add to tracking table to prevent future re-submission
        if ($feedback_completion_has_student_id && $feedback_completion_has_fullname) {
            $insert_stmt = $conn->prepare("INSERT IGNORE INTO feedback_completion 
                                           (student_id, fullname, department_id, stage, semester) 
                                           VALUES (?, ?, ?, ?, ?)");
        } elseif ($feedback_completion_has_student_id) {
            $insert_stmt = $conn->prepare("INSERT IGNORE INTO feedback_completion 
                                           (student_id, department_id, stage, semester) 
                                           VALUES (?, ?, ?, ?)");
        } elseif ($feedback_completion_has_fullname) {
            $insert_stmt = $conn->prepare("INSERT IGNORE INTO feedback_completion 
                                           (fullname, department_id, stage, semester) 
                                           VALUES (?, ?, ?, ?)");
        } else {
            $insert_stmt = false;
        }
        if ($insert_stmt) {
            if ($feedback_completion_has_student_id && $feedback_completion_has_fullname) {
                $insert_stmt->bind_param("isiii", $student_id, $fullname, $dept_id, $stage, $semester);
            } elseif ($feedback_completion_has_student_id) {
                $insert_stmt->bind_param("iiii", $student_id, $dept_id, $stage, $semester);
            } else {
                $insert_stmt->bind_param("siii", $fullname, $dept_id, $stage, $semester);
            }
            $insert_stmt->execute();
            $insert_stmt->close();
        }
        
        $conn->close();
        
        echo json_encode([
            'completed' => true,
            'blocked' => true,
            'message' => 'هەموو مۆدیولەکان تەواوکراون',
            'total_modules' => $total_modules,
            'completed_modules' => $completed_modules
        ]);
        exit();
    }
}

$conn->close();

echo json_encode([
    'completed' => $completed,
    'blocked' => false,
    'total_modules' => $total_modules,
    'completed_modules' => $completed_modules,
    'remaining' => $total_modules - $completed_modules,
    'message' => $completed ? 'All modules completed' : 'Modules pending'
]);
?>
