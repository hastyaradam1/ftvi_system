<?php
session_start();
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role_id']) || $_SESSION['role_id'] != 2) {
  header("Location: index.php");
  exit();
}

// Database connection
include 'db_connection.php';

$student_feedback_stage_visibility = [
  1 => 1,
  2 => 1
];

try {
  $settings_stmt = $conn->prepare("SELECT student_feedback_stage1_visible, student_feedback_stage2_visible FROM settings LIMIT 1");
  if ($settings_stmt) {
    $settings_stmt->execute();
    $settings_row = $settings_stmt->get_result()->fetch_assoc();
    if ($settings_row) {
      $student_feedback_stage_visibility[1] = isset($settings_row['student_feedback_stage1_visible']) ? (int) $settings_row['student_feedback_stage1_visible'] : 1;
      $student_feedback_stage_visibility[2] = isset($settings_row['student_feedback_stage2_visible']) ? (int) $settings_row['student_feedback_stage2_visible'] : 1;
    }
    $settings_stmt->close();
  }
} catch (Exception $e) {
  $student_feedback_stage_visibility = [
    1 => 1,
    2 => 1
  ];
}

// Get student's information from `students` using session user_id
$uid = intval($_SESSION['user_id']);
$stmt = $conn->prepare("SELECT student_id, full_name AS fullname, department_id AS department, stage FROM students WHERE user_id = ?");
$stmt->bind_param("i", $uid);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

$student_id = $user ? (int) $user['student_id'] : 0;
$fullname = $user ? $user['fullname'] : null;
$user_department_id = $user ? $user['department'] : null;
$user_stage = $user ? $user['stage'] : null;
// students table has no semester column; default semester based on stage (stage1 -> 1, stage2 -> 3)
if ($user) {
  // use the fetched $user array (was incorrectly using undefined $student)
  $user_stage = isset($user['stage']) ? $user['stage'] : null;
  // normalize stage to integer: accept 'stage1', '1', or integer 1
  if (is_string($user_stage) && strpos($user_stage, 'stage') === 0) {
    $user_stage = (int) filter_var($user_stage, FILTER_SANITIZE_NUMBER_INT);
  } else {
    $user_stage = (int) $user_stage;
  }

  $user_semester = 1;
  if ($user_stage === 2) {
    $user_semester = 3;
  }
} else {
  $user_semester = 1;
}

if (!$user || !isset($student_feedback_stage_visibility[$user_stage]) || (int) $student_feedback_stage_visibility[$user_stage] !== 1) {
  header("Location: student_dashboard.php");
  exit();
}

// Fetch all departments from `department` table
$departments = [];
$res = $conn->query("SELECT department_id AS id, department_name AS name FROM department ORDER BY department_name");
if ($res) {
    $departments = $res->fetch_all(MYSQLI_ASSOC);
}

/**
 * Pick the latest academic year for the selected department/semester.
 */
function get_course_scope($conn, $dept, $semester) {
  $scope = ['year' => null, 'active_only' => true];

  $yearStmt = $conn->prepare("SELECT year, state FROM courses WHERE department_id = ? AND semester = ? ORDER BY year DESC LIMIT 1");
  if (!$yearStmt) return $scope;
  $yearStmt->bind_param('ii', $dept, $semester);
  $yearStmt->execute();
  $yearRow = $yearStmt->get_result()->fetch_assoc();
  $yearStmt->close();

  if (!$yearRow || empty($yearRow['year'])) return $scope;
  if ((int) ($yearRow['state'] ?? 0) !== 1) {
    $scope['active_only'] = false;
    return $scope;
  }

  $scope['year'] = $yearRow['year'];
  return $scope;
}

function get_feedback_target_total($conn, $dept, $semester, $year) {
  $total = 0;
  $sql = "SELECT COUNT(*) AS total
          FROM (
            SELECT c.course_id, a.teacher_id
            FROM courses c
            LEFT JOIN assign_teachers_courses a ON a.course_id = c.course_id
            WHERE c.department_id = ? AND c.semester = ? AND c.year = ? AND c.state = 1
            GROUP BY c.course_id, a.teacher_id
          ) targets";

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return $total;
  }

  $stmt->bind_param('iis', $dept, $semester, $year);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $row ? (int) $row['total'] : 0;
}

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

  $stmt->bind_param('ss', $table, $column);
  $stmt->execute();
  $result = $stmt->get_result();
  $cache[$key] = $result && $result->num_rows > 0;
  $stmt->close();

  return $cache[$key];
}

function bind_dynamic_params($stmt, $types, $params) {
  if ($types === '' || empty($params)) {
    return;
  }

  $bind = [$types];
  foreach ($params as $index => $value) {
    $bind[] = &$params[$index];
  }

  call_user_func_array([$stmt, 'bind_param'], $bind);
}

function feedback_identity_filter($useStudentId, $studentId, $fullName, $studentColumn = 'student_id', $nameColumn = 'fullname', $useNameColumn = true) {
  if ($useStudentId && $studentId > 0) {
    if ($useNameColumn && $fullName !== null && $fullName !== '') {
      return [
        'sql' => "((" . $studentColumn . " = ?) OR (" . $studentColumn . " IS NULL AND " . $nameColumn . " = ?))",
        'types' => 'is',
        'params' => [$studentId, $fullName]
      ];
    }

    return [
      'sql' => $studentColumn . " = ?",
      'types' => 'i',
      'params' => [$studentId]
    ];
  }

  if ($useNameColumn && $fullName !== null && $fullName !== '') {
    return [
      'sql' => $nameColumn . " = ?",
      'types' => 's',
      'params' => [$fullName]
    ];
  }

  return [
    'sql' => "1 = 0",
    'types' => '',
    'params' => []
  ];
}

function find_feedback_completion_row($conn, $studentId, $fullName, $dept, $stage, $semester, $useStudentId, $useNameColumn) {
  $identity = feedback_identity_filter($useStudentId, $studentId, $fullName, 'student_id', 'fullname', $useNameColumn);
  $sql = "SELECT id FROM feedback_completion
          WHERE " . $identity['sql'] . "
            AND department_id = ?
            AND stage = ?
            AND semester = ?
          LIMIT 1";

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return null;
  }

  $types = $identity['types'] . 'iii';
  $params = array_merge($identity['params'], [(int) $dept, (int) $stage, (int) $semester]);
  bind_dynamic_params($stmt, $types, $params);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return $row ?: null;
}

function save_feedback_completion($conn, $studentId, $fullName, $dept, $stage, $semester, $useStudentId, $useNameColumn) {
  $existing = find_feedback_completion_row($conn, $studentId, $fullName, $dept, $stage, $semester, $useStudentId, $useNameColumn);

  if ($existing) {
    if ($useStudentId && $studentId > 0 && $useNameColumn) {
      $upd = $conn->prepare("UPDATE feedback_completion SET student_id = ?, fullname = ?, completed_at = NOW() WHERE id = ?");
      if (!$upd) return false;
      $id = (int) $existing['id'];
      $upd->bind_param('isi', $studentId, $fullName, $id);
    } elseif ($useStudentId && $studentId > 0) {
      $upd = $conn->prepare("UPDATE feedback_completion SET student_id = ?, completed_at = NOW() WHERE id = ?");
      if (!$upd) return false;
      $id = (int) $existing['id'];
      $upd->bind_param('ii', $studentId, $id);
    } elseif ($useNameColumn) {
      $upd = $conn->prepare("UPDATE feedback_completion SET fullname = ?, completed_at = NOW() WHERE id = ?");
      if (!$upd) return false;
      $id = (int) $existing['id'];
      $upd->bind_param('si', $fullName, $id);
    } else {
      $upd = $conn->prepare("UPDATE feedback_completion SET completed_at = NOW() WHERE id = ?");
      if (!$upd) return false;
      $id = (int) $existing['id'];
      $upd->bind_param('i', $id);
    }

    $ok = $upd->execute();
    $upd->close();
    return $ok;
  }

  if ($useStudentId && $studentId > 0 && $useNameColumn) {
    $ins = $conn->prepare("INSERT INTO feedback_completion (student_id, fullname, department_id, stage, semester, completed_at) VALUES (?, ?, ?, ?, ?, NOW())");
    if (!$ins) return false;
    $ins->bind_param('isiii', $studentId, $fullName, $dept, $stage, $semester);
  } elseif ($useStudentId && $studentId > 0) {
    $ins = $conn->prepare("INSERT INTO feedback_completion (student_id, department_id, stage, semester, completed_at) VALUES (?, ?, ?, ?, NOW())");
    if (!$ins) return false;
    $ins->bind_param('iiii', $studentId, $dept, $stage, $semester);
  } elseif ($useNameColumn) {
    $ins = $conn->prepare("INSERT INTO feedback_completion (fullname, department_id, stage, semester, completed_at) VALUES (?, ?, ?, ?, NOW())");
    if (!$ins) return false;
    $ins->bind_param('siii', $fullName, $dept, $stage, $semester);
  } else {
    return false;
  }

  $ok = $ins->execute();
  $ins->close();
  return $ok;
}

function count_completed_feedback_targets($conn, $studentId, $fullName, $dept, $stage, $semester, $useStudentId, $useNameColumn) {
  $identity = feedback_identity_filter($useStudentId, $studentId, $fullName, 'student_id', 'fullname', $useNameColumn);
  $sql = "SELECT COUNT(DISTINCT CONCAT(course_id, '|', COALESCE(teacher_id, 0))) AS completed
          FROM feedback
          WHERE " . $identity['sql'] . "
            AND department = ?
            AND stage = ?
            AND semester = ?";

  $stmt = $conn->prepare($sql);
  if (!$stmt) {
    return 0;
  }

  $types = $identity['types'] . 'iii';
  $params = array_merge($identity['params'], [(int) $dept, (int) $stage, (int) $semester]);
  bind_dynamic_params($stmt, $types, $params);
  $stmt->execute();
  $row = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  return (int) ($row['completed'] ?? 0);
}

$feedback_has_student_id = column_exists($conn, 'feedback', 'student_id');
$feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
$feedback_completion_has_student_id = column_exists($conn, 'feedback_completion', 'student_id');
$feedback_completion_has_fullname = column_exists($conn, 'feedback_completion', 'fullname');

// Check if user has already completed feedback for selected criteria
$already_completed = false;
if (isset($_POST['check_completion'])) {
    $dept = (int) $_POST['department'];
    $stage = (int) $_POST['stage'];
    $semester = (int) $_POST['semester'];
    
    // Get all modules for this selection
    $scope = get_course_scope($conn, (int) $dept, (int) $semester);
    $total_modules = !empty($scope['year'])
      ? get_feedback_target_total($conn, (int) $dept, (int) $semester, $scope['year'])
      : 0;
    
    // Check how many modules this student has completed
    $completed_modules = count_completed_feedback_targets(
      $conn,
      $student_id,
      $fullname,
      $dept,
      $stage,
      $semester,
      $feedback_has_student_id,
      $feedback_has_fullname
    );
    
    if ($completed_modules >= $total_modules && $total_modules > 0) {
        $_SESSION['already_completed'] = true;
        header("Location: " . strtok($_SERVER["REQUEST_URI"], '?'));
        exit();
    }
}

$already_completed = isset($_SESSION['already_completed']) ? $_SESSION['already_completed'] : false;
unset($_SESSION['already_completed']);

// Success message
$success = isset($_SESSION['all_feedback_success']) ? $_SESSION['all_feedback_success'] : false;
unset($_SESSION['all_feedback_success']);

// AJAX: Check completion and mark completed (use same file, no separate pages)
if (isset($_GET['action']) && $_GET['action'] === 'check_completion') {
  header('Content-Type: application/json; charset=utf-8');
  $dept = isset($_POST['department']) ? intval($_POST['department']) : (isset($_POST['dept']) ? intval($_POST['dept']) : 0);
  $stage = isset($_POST['stage']) ? intval($_POST['stage']) : 0;
  $semester = isset($_POST['semester']) ? intval($_POST['semester']) : 0;

  if ($student_id <= 0 || !$fullname || $dept <= 0 || $stage <= 0 || $semester <= 0) {
    echo json_encode(['error' => 'missing_params']);
    exit();
  }

  // If already marked completed in DB, honor it immediately.
  $fcRow = find_feedback_completion_row(
    $conn,
    $student_id,
    $fullname,
    $dept,
    $stage,
    $semester,
    $feedback_completion_has_student_id,
    $feedback_completion_has_fullname
  );
  if ($fcRow) {
    echo json_encode([
      'completed' => true,
      'total' => 0,
      'completed_count' => 0
    ]);
    exit();
  }

  $scope = get_course_scope($conn, $dept, $semester);
  $total = 0;
  if (!empty($scope['year'])) {
    $total = get_feedback_target_total($conn, $dept, $semester, $scope['year']);
  }

  // completed distinct course/teacher targets by this student
  $completed = count_completed_feedback_targets(
    $conn,
    $student_id,
    $fullname,
    $dept,
    $stage,
    $semester,
    $feedback_has_student_id,
    $feedback_has_fullname
  );

  $all_done = ($total > 0 && $completed >= $total);
  if ($all_done) {
    save_feedback_completion(
      $conn,
      $student_id,
      $fullname,
      $dept,
      $stage,
      $semester,
      $feedback_completion_has_student_id,
      $feedback_completion_has_fullname
    );
  }

  echo json_encode([
    'completed' => $all_done,
    'total' => $total,
    'completed_count' => $completed
  ]);
  exit();
}

if (isset($_GET['action']) && $_GET['action'] === 'mark_completed') {
  header('Content-Type: application/json; charset=utf-8');
  $dept_mark = isset($_POST['department']) ? intval($_POST['department']) : 0;
  $stage_mark = isset($_POST['stage']) ? intval($_POST['stage']) : 0;
  $semester_mark = isset($_POST['semester']) ? intval($_POST['semester']) : 0;
  if ($student_id > 0 && $fullname && $dept_mark > 0 && $stage_mark > 0 && $semester_mark > 0) {
    save_feedback_completion(
      $conn,
      $student_id,
      $fullname,
      $dept_mark,
      $stage_mark,
      $semester_mark,
      $feedback_completion_has_student_id,
      $feedback_completion_has_fullname
    );
  }
  $_SESSION['all_feedback_success'] = true;
  echo json_encode(['success' => true]);
  exit();
}

// If this is an AJAX request for modules, return JSON and exit (no separate file required)
if (isset($_GET['action']) && $_GET['action'] === 'get_modules') {
  header('Content-Type: application/json; charset=utf-8');
  $dept = isset($_GET['dept_id']) ? intval($_GET['dept_id']) : 0;
  $semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
  $stage_get = isset($_GET['stage']) ? intval($_GET['stage']) : 0;
  $scope = get_course_scope($conn, $dept, $semester);
  // Debug: log filter values
  error_log('get_modules filters: dept=' . $dept . ', semester=' . $semester . ', student_id=' . $student_id . ', stage=' . $stage_get . ', year=' . ($scope['year'] ?? 'null') . ', active_only=' . ($scope['active_only'] ? '1' : '0'));

  if ($dept <= 0 || $semester <= 0 || empty($scope['year'])) {
    echo json_encode([]);
    exit();
  }

  try {
    $identity = feedback_identity_filter($feedback_has_student_id, $student_id, $fullname, 'f.student_id', 'f.fullname', $feedback_has_fullname);
    // Return only modules that the student hasn't already submitted feedback for
        $sql = "SELECT c.course_id AS id, c.course_name AS name, a.teacher_id, COALESCE(t.full_name, u.username) AS teacher_name
          FROM courses c
          LEFT JOIN assign_teachers_courses a ON a.course_id = c.course_id
          LEFT JOIN teachers t ON a.teacher_id = t.teacher_id
          LEFT JOIN users u ON t.user_id = u.user_id
          LEFT JOIN feedback f ON f.course_id = c.course_id
            AND " . $identity['sql'] . "
            AND f.department = ?
            AND f.stage = ?
            AND f.semester = ?
            AND (
              (f.teacher_id = a.teacher_id)
              OR (f.teacher_id IS NULL AND a.teacher_id IS NULL)
            )
            WHERE c.department_id = ? AND c.semester = ? AND c.year = ? AND c.state = 1 AND f.course_id IS NULL
          ORDER BY c.course_name ASC, teacher_name ASC";

    $mstmt = $conn->prepare($sql);
    if (!$mstmt) {
      echo json_encode([]);
      exit();
    }
    $types = $identity['types'] . "iiiiis";
    $params = array_merge($identity['params'], [$dept, $stage_get, $semester, $dept, $semester, $scope['year']]);
    bind_dynamic_params($mstmt, $types, $params);
    $mstmt->execute();
    $mres = $mstmt->get_result();
    $modules = [];
    while ($row = $mres->fetch_assoc()) {
      $modules[] = ['id' => (int)$row['id'], 'name' => $row['name'], 'teacher_name' => $row['teacher_name'] ? $row['teacher_name'] : null, 'teacher_id' => $row['teacher_id'] ? (int)$row['teacher_id'] : null];
    }
    echo json_encode($modules);
    $mstmt->close();
  } catch (Exception $e) {
    echo json_encode([]);
  }
  exit();
}

  // Handle AJAX POST submission of feedback in the same file (no separate page)
  if (isset($_GET['action']) && $_GET['action'] === 'submit_feedback') {
    header('Content-Type: application/json; charset=utf-8');

    // required fields
    $required = ['department','stage','module','module_id'];
    foreach ($required as $r) {
      if (!isset($_POST[$r])) {
        echo json_encode(['success' => false, 'error' => "missing_$r"]);
        exit;
      }
    }

    $department = intval($_POST['department']);
    $stage = intval($_POST['stage']);
    $semester = isset($_POST['semester']) && $_POST['semester'] !== '' ? intval($_POST['semester']) : null;
    $module = trim($_POST['module']);
    $module_id = intval($_POST['module_id']);
    $teacher_id = isset($_POST['teacher_id']) && $_POST['teacher_id'] !== '' ? intval($_POST['teacher_id']) : null;
    $comment = isset($_POST['comment']) ? trim($_POST['comment']) : null;

    if ($student_id <= 0 || !$fullname || $department <= 0 || $stage <= 0 || $semester === null || $module === '') {
      echo json_encode(['success' => false, 'error' => 'invalid_student_context']);
      exit;
    }

    $answers = [];
    for ($i = 0; $i < 12; $i++) {
      $key = 'q' . $i;
      if (!isset($_POST[$key]) || $_POST[$key] === '') {
        echo json_encode(['success' => false, 'error' => 'missing_answers']);
        exit;
      }
      $answers[$i] = intval($_POST[$key]);
    }

    $sum = array_sum($answers);
    $average = round($sum / count($answers), 2);

    $submission_stage = 'transaction_start';
    $transaction_started = false;

    try {
      // Keep the feedback row and completion update atomic where the tables use InnoDB.
      $conn->begin_transaction();
      $transaction_started = true;

      // Prevent duplicate submission for the same student/course/teacher.
      $submission_stage = 'duplicate_check';
      $identity = feedback_identity_filter($feedback_has_student_id, $student_id, $fullname, 'student_id', 'fullname', $feedback_has_fullname);
      $duplicateSql = "SELECT COUNT(*) AS cnt FROM feedback
                       WHERE " . $identity['sql'] . " AND department = ? AND stage = ? AND semester = ? AND course_id = ?";
      $duplicateParams = array_merge($identity['params'], [$department, $stage, $semester, $module_id]);
      $duplicateTypes = $identity['types'] . 'iiii';
      if ($teacher_id === null) {
        $duplicateSql .= " AND teacher_id IS NULL";
      } else {
        $duplicateSql .= " AND teacher_id = ?";
        $duplicateParams[] = $teacher_id;
        $duplicateTypes .= 'i';
      }

      $existsStmt = $conn->prepare($duplicateSql);
      if (!$existsStmt) {
        throw new RuntimeException('Could not prepare duplicate-check query: ' . $conn->error);
      }
      bind_dynamic_params($existsStmt, $duplicateTypes, $duplicateParams);
      $existsStmt->execute();
      $duplicateRow = $existsStmt->get_result()->fetch_assoc();
      $cnt = (int) ($duplicateRow['cnt'] ?? 0);
      $existsStmt->close();

      if ($cnt > 0) {
        $conn->rollback();
        $transaction_started = false;
        echo json_encode(['success' => false, 'error' => 'already_submitted']);
        exit;
      }

      // Insert the submitted answers.
      $submission_stage = 'feedback_insert_prepare';
      if ($feedback_has_student_id) {
        $stmt = $conn->prepare("INSERT INTO feedback
          (student_id, department, stage, semester, course_id, module, q0,q1,q2,q3,q4,q5,q6,q7,q8,q9,q10,q11, comment, average_rating, submission_date, teacher_id)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)");
        $params = [
          $student_id, $department, $stage, $semester, $module_id, $module,
          $answers[0],$answers[1],$answers[2],$answers[3],$answers[4],$answers[5],$answers[6],$answers[7],$answers[8],$answers[9],$answers[10],$answers[11],
          $comment, $average, $teacher_id
        ];
        $types = 'iiiiis' . str_repeat('i', 12) . 'sdi';
      } else {
        $stmt = $conn->prepare("INSERT INTO feedback
          (department, stage, semester, course_id, module, q0,q1,q2,q3,q4,q5,q6,q7,q8,q9,q10,q11, comment, average_rating, submission_date, teacher_id)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)");
        $params = [
          $department, $stage, $semester, $module_id, $module,
          $answers[0],$answers[1],$answers[2],$answers[3],$answers[4],$answers[5],$answers[6],$answers[7],$answers[8],$answers[9],$answers[10],$answers[11],
          $comment, $average, $teacher_id
        ];
        $types = 'iiiis' . str_repeat('i', 12) . 'sdi';
      }

      if (!$stmt) {
        throw new RuntimeException('Could not prepare feedback INSERT: ' . $conn->error);
      }

      $submission_stage = 'feedback_insert_execute';
      bind_dynamic_params($stmt, $types, $params);
      if (!$stmt->execute()) {
        $insertError = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Feedback INSERT failed: ' . $insertError);
      }
      $stmt->close();

      // Recalculate progress after the new feedback row has been inserted.
      $submission_stage = 'course_scope_lookup';
      $scope = get_course_scope($conn, $department, $semester);

      $submission_stage = 'feedback_target_count';
      $total = 0;
      if (!empty($scope['year'])) {
        $total = get_feedback_target_total($conn, $department, $semester, $scope['year']);
      }

      $submission_stage = 'completed_feedback_count';
      $completed = count_completed_feedback_targets(
        $conn,
        $student_id,
        $fullname,
        $department,
        $stage,
        $semester,
        $feedback_has_student_id,
        $feedback_has_fullname
      );

      $all_completed = ($total > 0 && $completed >= $total);
      if ($all_completed) {
        $submission_stage = 'save_completion_record';
        $completionSaved = save_feedback_completion(
          $conn,
          $student_id,
          $fullname,
          $department,
          $stage,
          $semester,
          $feedback_completion_has_student_id,
          $feedback_completion_has_fullname
        );

        if (!$completionSaved) {
          throw new RuntimeException('Could not save feedback completion record.');
        }
      }

      $submission_stage = 'transaction_commit';
      $conn->commit();
      $transaction_started = false;

      echo json_encode(['success' => true, 'all_completed' => $all_completed]);
    } catch (Throwable $e) {
      // Roll back the feedback INSERT if a later step fails, preventing partial submissions.
      if ($transaction_started) {
        try {
          $conn->rollback();
        } catch (Throwable $rollbackError) {
          error_log('[std_feedback] Rollback failed: ' . $rollbackError->getMessage());
        }
      }

      // Keep full diagnostics on the server only. Never expose SQL or filesystem details to students.
      $error_id = uniqid('feedback_', true);
      $exceptionClass = get_class($e);
      $sqlState = ($e instanceof mysqli_sql_exception) ? $e->getSqlState() : 'n/a';
      error_log(sprintf(
        '[std_feedback:%s] Submission failed at stage=%s; exception=%s; code=%s; sql_state=%s; student_id=%d; department=%d; stage_value=%d; semester=%s; module_id=%d; teacher_id=%s; message=%s; location=%s:%d; trace=%s',
        $error_id,
        $submission_stage,
        $exceptionClass,
        (string) $e->getCode(),
        $sqlState,
        $student_id,
        $department,
        $stage,
        $semester === null ? 'null' : (string) $semester,
        $module_id,
        $teacher_id === null ? 'null' : (string) $teacher_id,
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
        preg_replace('/\\s+/', ' ', $e->getTraceAsString())
      ));

      http_response_code(500);
      echo json_encode([
        'success' => false,
        'error' => 'submission_failed',
        'error_id' => $error_id,
        'stage' => $submission_stage
      ]);
    }

    exit();
  }
?>

<!DOCTYPE html>
<html lang="ckb" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>فۆرمی هەڵسەنگاندنی خوێندکار</title>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.tailwindcss.com"></script>
<style>
.dropdown { transition: all 0.25s ease-in-out; transform-origin: top right; }
.dropdown.hidden { opacity:0; transform:translateY(-10px) scale(0.95); pointer-events:none; }
.dropdown.visible { opacity:1; transform:translateY(0) scale(1); pointer-events:auto; }
.fade-in { animation: fadeIn 0.5s ease-in; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
</style>
</head>
<body class="bg-gradient-to-br from-indigo-50 to-blue-50 min-h-screen font-sans">

<div class="max-w-5xl mx-auto mt-10 bg-white rounded-2xl shadow-xl p-8">
  <!-- Header -->
  <div class="flex justify-between items-center mb-6">
    <h2 class="text-3xl font-bold text-gray-800">فۆڕمی هەڵسەنگاندن</h2>
    <div class="relative">
      <div class="flex items-center gap-3 cursor-pointer" id="logoBtn">
        <div class="text-right">
          <p class="font-semibold text-gray-800"><?= htmlspecialchars($fullname) ?></p>
          <p class="text-xs text-gray-500">خوێندکار</p>
        </div>
        <img src="assets/fam.png" alt="Logo" class="w-16 h-16 rounded-full hover:shadow-lg transition border-2 border-indigo-200">
      </div>
      <div id="dropdownMenu" class="dropdown hidden absolute left-0 mt-2 w-44 bg-white rounded-lg shadow-xl border-2 border-gray-200 text-right z-10">
        <a href="logout.php" class="block px-4 py-3 text-red-600 hover:bg-red-50 rounded-lg font-semibold">
          <svg class="w-5 h-5 inline ml-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
          </svg>
          دەرچوون
        </a>
      </div>
    </div>
  </div>

  <!-- Success Message -->
  <?php if ($success): ?>
  <div class="mb-6 bg-green-100 border-2 border-green-400 text-green-700 px-4 py-3 rounded-lg text-right animate-pulse" role="alert">
    <strong class="font-bold">زۆر باش!</strong> هەڵسەنگاندنی هەموو مۆدیولەکانت بە سەرکەوتوویی تەواوکرا! ✓
  </div>
  <?php endif; ?>

  <!-- Already Completed Message -->
  <?php if ($already_completed): ?>
  <div class="mb-6 bg-blue-100 border-2 border-blue-400 text-blue-700 px-4 py-3 rounded-lg text-right" role="alert">
    <strong class="font-bold">تێبینی:</strong> تۆ پێشتر فیدباکی هەموو مۆدیولەکانی ئەم سێمەستەرەت تەواوکردووە. ناتوانیت دووبارە فیدباک بنێریت.
  </div>
  <?php endif; ?>

  <!-- Progress Bar -->
  <div id="progressBar" class="hidden mb-6">
    <div class="flex justify-between items-center mb-2">
      <span class="text-sm text-gray-600" id="progressText">0 لە 0</span>
      <span class="text-sm font-semibold text-gray-700">پێشکەوتنی هەڵسەنگاندن</span>
    </div>
    <div class="w-full bg-gray-200 rounded-full h-4">
      <div id="progressFill" class="bg-gradient-to-r from-indigo-500 to-blue-500 h-4 rounded-full transition-all duration-500" style="width: 0%"></div>
    </div>
  </div>

  <!-- Selection Section -->
  <div id="selectionSection" class="space-y-6">
    <div class="bg-yellow-50 border-2 border-yellow-300 rounded-lg p-4 mb-4">
      <p class="text-gray-700 text-right">
        <strong>گرنگ:</strong>   <strong>هەموو مۆدیولەکان</strong> پڕبکەیتەوە. ناتوانیت هیچ مۆدیولێک تێپەڕ بکەیت.
      </p>
    </div>
    
    <div class="grid md:grid-cols-3 gap-4">
      <div>
        <label class="block text-gray-700 font-semibold mb-2 text-right">بەش</label>
        <select id="department" disabled
                class="w-full border-2 border-gray-300 rounded-lg p-3 text-right focus:ring-2 focus:ring-indigo-400">
          <option value="">بەشی خۆت هەڵبژێرە</option>
          <?php foreach ($departments as $dept): ?>
            <option value="<?= $dept['id'] ?>" 
              <?= ($user_department_id == $dept['id']) ? 'selected' : '' ?>>
              <?= htmlspecialchars($dept['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label class="block text-gray-700 font-semibold mb-2 text-right">قۆناغ</label>
        <select id="stage" disabled 
                class="w-full border-2 border-gray-300 rounded-lg p-3 text-right focus:ring-2 focus:ring-indigo-400">
          <option value="">قۆناغەکەت هەڵبژێرە</option>
          <option value="1" <?= ($user_stage == 1) ? 'selected' : '' ?>>قۆناغی یەکەم</option>
          <option value="2" <?= ($user_stage == 2) ? 'selected' : '' ?>>قۆناغی دووەم</option>
        </select>
      </div>

      <div>
        <label class="block text-gray-700 font-semibold mb-2 text-right">سێمەستەر</label>
        <select id="semester" 
                class="w-full border-2 border-gray-300 rounded-lg p-3 text-right focus:ring-2 focus:ring-indigo-400">
          <option value="">سێمەستەرەکەت هەڵبژێرە</option>
          <?php if ($user_stage == 1): ?>
            <option value="1" <?= ($user_semester == 1) ? 'selected' : '' ?>>سێمەستەری یەکەم</option>
            <option value="2" <?= ($user_semester == 2) ? 'selected' : '' ?>>سێمەستەری دووەم</option>
          <?php elseif ($user_stage == 2): ?>
            <option value="3" <?= ($user_semester == 3) ? 'selected' : '' ?>>سێمەستەری سێیەم</option>
            <option value="4" <?= ($user_semester == 4) ? 'selected' : '' ?>>سێمەستەری چوارەم</option>
          <?php else: ?>
            <option value="1" <?= ($user_semester == 1) ? 'selected' : '' ?>>سێمەستەری یەکەم</option>
            <option value="2" <?= ($user_semester == 2) ? 'selected' : '' ?>>سێمەستەری دووەم</option>
            <option value="3" <?= ($user_semester == 3) ? 'selected' : '' ?>>سێمەستەری سێیەم</option>
            <option value="4" <?= ($user_semester == 4) ? 'selected' : '' ?>>سێمەستەری چوارەم</option>
          <?php endif; ?>
        </select>
      </div>
    </div>

    <div class="text-right mt-6">
      <button type="button" id="startBtn" <?= ($user_department_id && $user_stage) ? '' : 'disabled' ?>
              class="bg-indigo-600 text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition-all disabled:bg-gray-400 disabled:cursor-not-allowed font-semibold">
        دەستپێکردنی هەڵسەنگاندن
      </button>
    </div>
  </div>

  <!-- Feedback Form Section -->
  <div id="feedbackSection" class="hidden">
    <form id="feedbackForm" class="space-y-6">
      <input type="hidden" id="currentModuleId" name="module_id">
      <input type="hidden" id="currentTeacherIdInput" name="teacher_id">
      <input type="hidden" id="currentDept" name="department">
      <input type="hidden" id="currentStage" name="stage">
      <input type="hidden" id="currentSemester" name="semester">
      <input type="hidden" id="currentModule" name="module">
      <input type="hidden" name="student_id" value="<?= (int) $student_id ?>">
      <input type="hidden" name="fullname" value="<?= htmlspecialchars($fullname) ?>">

      <!-- Current Module Info -->
      <div class="bg-gradient-to-r from-indigo-100 to-blue-100 border-2 border-indigo-300 rounded-xl p-6">
        <div class="flex justify-between items-start">
          <div class="text-left">
            <span class="bg-indigo-600 text-white px-3 py-1 rounded-full text-sm font-semibold" id="moduleCounter">1 / 1</span>
          </div>
          <div class="text-right">
            <h3 class="text-2xl font-bold text-gray-800 mb-2" id="currentModuleName">مۆدیول</h3>
            <div class="flex gap-4 text-sm">
              <div>
                <span class="text-gray-600">مامۆستا: </span>
                <span class="font-semibold" id="currentTeacher">-</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Warning -->
      <div class="bg-red-50 border-2 border-red-300 rounded-lg p-4">
        <p class="text-red-700 text-right font-semibold">
          ⚠ ناتوانیت ئەم مۆدیولە تێپەڕ بکەیت. پێویستە هەموو پرسیارەکان وەڵام بدەیتەوە.
        </p>
      </div>

      <!-- Questions -->
      <div class="bg-blue-50 border-2 border-blue-200 rounded-lg p-4">
        <p class="text-gray-700 text-right">
          <strong>تێبینی:</strong> تکایە بە ڕاستگۆیی وەڵامی هەموو پرسیارەکان بدەرەوە. نمرەکان لە ١ (زۆر خراپ) تا ٥ (زۆر باش)
        </p>
      </div>

      <?php
      $questions = [
        "پەیام و ئامانجی کۆرسەکە ڕوون و ئاشکرا بوون",
        "ناوەڕۆکی بابەتەکان سودبەخش بوون؟ پەیوەندی بە ئاماجی سەرەکی کۆرسەکەوە هەبوو؟",
        "مامۆستای وانبێژ خۆی بە پەرتووکی کۆرسەکەوە ماندوو کردبوو؟",
        "مامۆستا لە کاتی وانبێژیدا هەوڵیدا پرەنسیپ و ناوەڕۆک و خاڵە گرینگەکانی بابەتەکە بەجوانی و بە سادەیی شیبکاتەوە؟",
        "مامۆستا لە کاتی خۆیدا هاتە وانەکە و لە کاتی خۆیدا وانەکەی تەواوکرد؟",
        "دەرفەتی تەواو و جیاواز بۆ خوێندکاران ڕەخسابوو بۆ ئەنجامدان و پێشکەش کرنی هەڵسەنگاندنی جۆراوجۆر.",
        "لەکاتی وانەگوتنەوەدا مامۆستا بە هێمنی و نەرمی ڕێزلێنانەوە هەڵسوکەوتی کرد؟",
        "مامۆستا کاتی پرسیارکردنی هێشتەوە و هەوڵیدا بە تێر و تەسەلی وەڵام بداتەوە؟",
        "مامۆستا گرنگی بە ڕەخنە و گلەیی خوێندکارەکان دەدات",
        "بابەتە پەیوەندارەکان بە وانەکە لە سەر پلاتفۆرمی موودڵ دانرابوون؟",
        "پرسیارەکانی تاقیکردنەوەکان ڕەنگدانەوەی ناوڕۆکی کۆرسەکە بوون؟",
        "سەرچاوەکانی خوێندنەوە نوێن و لەگەڵ ناوەڕؤکی بابەتەکە دەگونجێن؟"
      ];

      foreach ($questions as $index => $q) {
        echo '<div class="bg-white border-2 border-gray-200 rounded-lg p-4 hover:border-indigo-300 transition">';
        echo '<label class="block text-gray-700 text-right font-semibold mb-3">'.($index+1).". $q</label>";
        echo '<div class="flex justify-end gap-4">';
        for ($i=1; $i<=5; $i++) {
          echo '<label class="flex flex-col items-center text-sm cursor-pointer hover:scale-110 transition">';
          echo "<input type='radio' name='q$index' value='$i' required class='accent-indigo-600 w-5 h-5'>";
          echo "<span class='mt-1 font-semibold text-gray-700'>$i</span>";
          echo '</label>';
        }
        echo '</div></div>';
      }
      ?>

      <div>
        <label class="block text-gray-700 text-right font-semibold mb-2">
          ئەگەر هەر شتێکی تر هەیە و پەیوەندی بە مامۆستا و وانەکەوە هەیە تکایە لە خوارە ئاماژەی پێبدە.
        </label>
        <textarea name="comment" rows="4"
                  class="w-full border-2 border-gray-300 rounded-lg p-3 text-right focus:ring-2 focus:ring-indigo-400"
                  placeholder="ڕەخنە یان ڕێنماییەکەت بنووسە..."></textarea>
      </div>

      <div class="text-right">
        <button type="submit" id="submitBtn" class="bg-green-600 text-white px-8 py-3 rounded-lg hover:bg-green-700 transition font-bold text-lg">
          ناردن و بەردەوامبوون →
        </button>
      </div>
    </form>
  </div>

  <!-- Completion Section -->
  <div id="completionSection" class="hidden text-center py-12 fade-in">
    <div class="text-6xl mb-4">🎉</div>
    <h2 class="text-3xl font-bold text-green-600 mb-4">زۆر باش! تەواو بوو</h2>
    <p class="text-lg text-gray-700 mb-2">تۆ هەڵسەنگاندنی هەموو مۆدیولەکانت تەواوکرد</p>
    <p class="text-sm text-gray-600 mb-6">سوپاس بۆ بەشداریکردنت</p>
    <button onclick="location.reload()" class="bg-indigo-600 text-white px-8 py-3 rounded-lg hover:bg-indigo-700 transition">
      گەڕانەوە بۆ سەرەتا
    </button>
  </div>
</div>

<footer class="text-center text-sm text-gray-500 mt-10 mb-4">
    Copyright © 2025 , designed & developed by Shallaw

</footer>

<script>
let allModules = [];
let currentModuleIndex = 0;
let selectedDept, selectedStage, selectedSemester;
const studentId = <?= (int) $student_id ?>;
const fullname = "<?= htmlspecialchars($fullname) ?>";

// Dropdown
$('#logoBtn').click(() => $('#dropdownMenu').toggleClass('hidden visible'));
$(document).click((e) => {
  if (!$(e.target).closest('#logoBtn, #dropdownMenu').length) {
    $('#dropdownMenu').addClass('hidden').removeClass('visible');
  }
});

// Enable start button
$('#department, #stage, #semester').change(function() {
  if ($('#department').val() && $('#stage').val() && $('#semester').val()) {
    $('#startBtn').prop('disabled', false);
  } else {
    $('#startBtn').prop('disabled', true);
  }
});

// Start feedback
$('#startBtn').click(function() {
  selectedDept = $('#department').val();
  selectedStage = $('#stage').val();
  selectedSemester = $('#semester').val();
  
  if (!selectedDept || !selectedStage || !selectedSemester) {
    alert('تکایە هەموو خانەکان هەڵبژێرە');
    return;
  }
  
  // First check if already completed
  $.ajax({
    url: 'std_feedback.php?action=check_completion',
    type: 'POST',
    data: { 
      student_id: studentId,
      fullname: fullname,
      department: selectedDept, 
      stage: selectedStage, 
      semester: selectedSemester 
    },
    dataType: 'json',
    success: function(response) {
      if (response.completed) {
        alert('تۆ پێشتر فیدباکی هەموو مۆدیولەکانی ئەم سێمەستەرەت تەواوکردووە.');
        return;
      }
      
      // Load modules
      loadModules();
    },
    error: function(xhr, status, error) {
      console.error('Error checking completion:', error);
      // Continue to load modules even if check fails
      loadModules();
    }
  });
});

function loadModules() {
  $.ajax({
    url: 'std_feedback.php?action=get_modules',
    type: 'GET',
    data: { 
      fullname: fullname,
      dept_id: selectedDept, 
      stage: selectedStage, 
      semester: selectedSemester 
    },
    dataType: 'json',
    success: function(modules) {
      if (modules.length === 0) {
        alert('هیچ مۆدیولێک نەماوە بۆ هەڵسەنگاندن');
        return;
      }
      
      allModules = modules;
      currentModuleIndex = 0;
      
      $('#selectionSection').addClass('hidden');
      $('#feedbackSection').removeClass('hidden').addClass('fade-in');
      $('#progressBar').removeClass('hidden');
      
      loadModule(currentModuleIndex);
    },
    error: function(xhr, status, error) {
      console.error('Error loading modules:', error);
      alert('هەڵە لە بارکردنی مۆدیولەکان. تکایە دووبارە هەوڵ بدەرەوە.');
    }
  });
}

function loadModule(index) {
  if (index >= allModules.length) {
    showCompletion();
    return;
  }
  
  const module = allModules[index];
  $('#currentModuleId').val(module.id);
  $('#currentTeacherIdInput').val(module.teacher_id || '');
  $('#currentDept').val(selectedDept);
  $('#currentStage').val(selectedStage);
  $('#currentSemester').val(selectedSemester);
  $('#currentModule').val(module.name);
  $('#currentModuleName').text(module.name);
  $('#currentTeacher').text(module.teacher_name || '-');
  $('#moduleCounter').text(`${index + 1} / ${allModules.length}`);
  
  updateProgress();
  
  // Reset form but preserve hidden inputs
  $('#feedbackForm')[0].reset();
  $('#currentModuleId').val(module.id);
  $('#currentTeacherIdInput').val(module.teacher_id || '');
  $('#currentDept').val(selectedDept);
  $('#currentStage').val(selectedStage);
  $('#currentSemester').val(selectedSemester);
  $('#currentModule').val(module.name);
  
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function updateProgress() {
  const total = allModules.length;
  const completed = currentModuleIndex;
  const percentage = (completed / total) * 100;
  
  $('#progressFill').css('width', percentage + '%');
  $('#progressText').text(`${completed} لە ${total}`);
}

// Replace the submit handler in index.php with this:

$('#feedbackForm').submit(function(e) {
  e.preventDefault();
  
  // Validate all questions are answered
  let allAnswered = true;
  for (let i = 0; i < 12; i++) {
    if (!$(`input[name="q${i}"]:checked`).length) {
      allAnswered = false;
      break;
    }
  }
  
  if (!allAnswered) {
    alert('تکایە وەڵامی هەموو پرسیارەکان بدەرەوە');
    return;
  }
  
  $('#submitBtn').prop('disabled', true).text('تکایە چاوەڕێ بکە...');
  
  $.ajax({
    url: 'std_feedback.php?action=submit_feedback',
    type: 'POST',
    data: $(this).serialize(),
    dataType: 'json',  // ADDED: Expect JSON response
    success: function(response) {
      if (response.success) {
        currentModuleIndex++;
        
        // Check if all modules completed
        if (currentModuleIndex >= allModules.length || response.all_completed) {
          showCompletion();
        } else {
          loadModule(currentModuleIndex);
        }
      } else {
        if (response.error === 'submission_failed') {
          alert('نەتوانرا فیدباکەکەت بنێردرێت. تکایە دووبارە هەوڵ بدەرەوە. ئەگەر کێشەکە بەردەوام بوو، پەیوەندی بە بەڕێوەبەرەوە بکە.');
          if (response.error_id) {
            console.error('Feedback submission error ID:', response.error_id);
          }
        } else {
          alert('هەڵە: ' + (response.error || 'Unknown error'));
        }
      }
      $('#submitBtn').prop('disabled', false).text('ناردن و بەردەوامبوون →');
    },
    error: function(xhr, status, error) {
      console.error('Error submitting feedback:', error);
      console.error('Response:', xhr.responseText);
      const errorResponse = xhr.responseJSON || {};
      if (errorResponse.error_id) {
        console.error('Feedback submission error ID:', errorResponse.error_id);
      }
      if (errorResponse.stage) {
        console.error('Feedback submission failed at stage:', errorResponse.stage);
      }
      alert('هەڵە لە ناردنی فیدباک. تکایە دووبارە هەوڵ بدەرەوە. کۆدی هەڵە: ' + (errorResponse.error_id || 'نەزانراو') + '. ئەگەر کێشەکە بەردەوام بوو، پەیوەندی بە بەڕێوەبەرەوە بکە.');
      $('#submitBtn').prop('disabled', false).text('ناردن و بەردەوامبوون →');
    }
  });
});

function showCompletion() {
  $('#feedbackSection').addClass('hidden');
  $('#progressBar').addClass('hidden');
  $('#completionSection').removeClass('hidden');
  
  // Notify backend
  $.post('std_feedback.php?action=mark_completed', {
    student_id: studentId,
    fullname: fullname,
    department: selectedDept,
    stage: selectedStage,
    semester: selectedSemester
  });
}
</script>
</body>
</html>
