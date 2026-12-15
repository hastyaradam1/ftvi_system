<?php
// Error reporting settings
ini_set('display_errors', 0);
ini_set('log_errors', 1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

define('DELETE_STUDENT_HANDLER_VERSION', '2026-03-28-v6');

// Start session
session_start();

// Check if the user is logged in and has the appropriate role (Admin)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1])) {
    header("Location: index.php");
    exit();
}

// Validate CSRF token
$token = $_POST['token'] ?? $_GET['token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    $_SESSION['delete_error'] = 'Security validation failed (Invalid or missing CSRF token)';
    header("Location: manage_students.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Get filter parameters to preserve them after deletion
$department_filter = isset($_GET['department_filter']) ? $_GET['department_filter'] : '';
$stage_filter = isset($_GET['stage_filter']) ? $_GET['stage_filter'] : '';

// Build redirect URL with filters
$redirect_url = "manage_students.php";
$params = [];
if (!empty($department_filter)) {
    $params[] = "department_filter=" . urlencode($department_filter);
}
if (!empty($stage_filter)) {
    $params[] = "stage_filter=" . urlencode($stage_filter);
}
if (!empty($params)) {
    $redirect_url .= "?" . implode("&", $params);
}

// Check if student_id is provided
if (!isset($_GET['student_id'])) {
    $_SESSION['delete_error'] = 'No student ID provided';
    header("Location: " . $redirect_url);
    exit();
}

$student_id = (int) $_GET['student_id'];

if ($student_id <= 0) {
    $_SESSION['delete_error'] = 'Invalid student ID';
    header("Location: " . $redirect_url);
    exit();
}

// Try to get student info first
$stmt = $conn->prepare("SELECT user_id, full_name, department_id, stage FROM students WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();
    $_SESSION['delete_error'] = 'Student not found';
    header("Location: " . $redirect_url);
    exit();
}

$row = $result->fetch_assoc();
$user_id = $row['user_id'];
$student_full_name = $row['full_name'];
$student_department_id = isset($row['department_id']) ? (int) $row['department_id'] : 0;
$student_stage = isset($row['stage']) ? (int) $row['stage'] : 0;
$stmt->close();

// Check if trying to delete yourself
if ($user_id && $user_id == $_SESSION['user_id']) {
    $_SESSION['delete_error'] = 'You cannot delete your own account';
    header("Location: " . $redirect_url);
    exit();
}

function quote_identifier($identifier)
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function column_exists($conn, $tableName, $columnName)
{
    try {
        $escapedColumn = $conn->real_escape_string($columnName);
        $result = $conn->query("SHOW COLUMNS FROM " . quote_identifier($tableName) . " LIKE '" . $escapedColumn . "'");
        if (!$result) {
            return false;
        }
        $exists = $result->num_rows > 0;
        $result->close();
        return $exists;
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return false;
        }
        return false;
    }
}

function count_rows_if_table_exists($conn, $tableName, $columnName, $value)
{
    try {
        $sql = "SELECT COUNT(*) AS total FROM " . quote_identifier($tableName) . " WHERE " . quote_identifier($columnName) . " = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $value);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        $stmt->close();

        return (int) ($row['total'] ?? 0);
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return 0;
        }

        throw $e;
    }
}

function delete_rows_if_table_exists($conn, $tableName, $columnName, $value)
{
    try {
        $sql = "DELETE FROM " . quote_identifier($tableName) . " WHERE " . quote_identifier($columnName) . " = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $value);
        $stmt->execute();
        $affectedRows = $stmt->affected_rows;
        $stmt->close();

        return $affectedRows;
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return 0;
        }

        throw $e;
    }
}

function delete_rows_by_text_if_table_exists($conn, $tableName, $columnName, $value)
{
    try {
        $sql = "DELETE FROM " . quote_identifier($tableName) . " WHERE " . quote_identifier($columnName) . " = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("s", $value);
        $stmt->execute();
        $affectedRows = $stmt->affected_rows;
        $stmt->close();

        return $affectedRows;
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return 0;
        }

        throw $e;
    }
}

function delete_feedback_rows_if_possible($conn, $studentId, $fullName, $departmentId, $stage)
{
    try {
        $feedback_has_fullname = column_exists($conn, 'feedback', 'fullname');
        $feedback_completion_has_fullname = column_exists($conn, 'feedback_completion', 'fullname');

        if ($studentId > 0) {
            delete_rows_if_table_exists($conn, 'feedback', 'student_id', $studentId);
            delete_rows_if_table_exists($conn, 'feedback_completion', 'student_id', $studentId);
        }

        if (($fullName === null || $fullName === '') || (!$feedback_has_fullname && !$feedback_completion_has_fullname)) {
            return;
        }

        if ($departmentId > 0 && $stage > 0) {
            if ($feedback_has_fullname) {
                $stmt = $conn->prepare("DELETE FROM feedback WHERE fullname = ? AND department = ? AND stage = ?");
                $stmt->bind_param("sii", $fullName, $departmentId, $stage);
                $stmt->execute();
                $stmt->close();
            }

            if ($feedback_completion_has_fullname) {
                $stmt = $conn->prepare("DELETE FROM feedback_completion WHERE fullname = ? AND department_id = ? AND stage = ?");
                $stmt->bind_param("sii", $fullName, $departmentId, $stage);
                $stmt->execute();
                $stmt->close();
            }
            return;
        }

        if ($feedback_has_fullname) {
            delete_rows_by_text_if_table_exists($conn, 'feedback', 'fullname', $fullName);
        }

        if ($feedback_completion_has_fullname) {
            delete_rows_by_text_if_table_exists($conn, 'feedback_completion', 'fullname', $fullName);
        }
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return;
        }

        throw $e;
    }
}

function get_student_document_paths($conn, $studentId)
{
    $paths = [];

    $stmt = $conn->prepare("SELECT document_path FROM documents WHERE student_id = ?");
    if (!$stmt) {
        return $paths;
    }

    $stmt->bind_param("i", $studentId);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        if (!empty($row['document_path'])) {
            $paths[] = $row['document_path'];
        }
    }

    $stmt->close();
    return $paths;
}

function get_student_upload_paths($conn, $studentId)
{
    $paths = [];
    try {
        $stmt = $conn->prepare("SELECT stored_path FROM student_uploads WHERE student_id = ?");
        if (!$stmt) {
            return $paths;
        }
        $stmt->bind_param("i", $studentId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            if (!empty($row['stored_path'])) {
                $paths[] = $row['stored_path'];
            }
        }
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        if (in_array((int) $e->getCode(), [1146, 1054], true)) {
            return [];
        }
        throw $e;
    }
    return $paths;
}

function delete_file_if_exists($relativePath)
{
    if (empty($relativePath)) {
        return;
    }

    $fullPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
    if (is_file($fullPath)) {
        @unlink($fullPath);
    }
}

function set_foreign_key_checks($conn, $enabled)
{
    $conn->query("SET FOREIGN_KEY_CHECKS = " . ($enabled ? "1" : "0"));
}

try {
    set_foreign_key_checks($conn, false);
    $conn->begin_transaction();

    $documentPaths = get_student_document_paths($conn, $student_id);
    $uploadPaths = get_student_upload_paths($conn, $student_id);

    // Delete child rows explicitly before deleting the parent student row.
    $gradesBeforeDelete = count_rows_if_table_exists($conn, 'grades', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'grades', 'student_id', $student_id);
    $gradesAfterDelete = count_rows_if_table_exists($conn, 'grades', 'student_id', $student_id);

    if ($gradesAfterDelete > 0) {
        throw new Exception("Could not remove grades for this student. Remaining grade rows: {$gradesAfterDelete}");
    }

    delete_rows_if_table_exists($conn, 'attendance', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'documents', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'transcript_documents', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'student_uploads', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'messages', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'warnings', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'student_courses', 'student_id', $student_id);
    delete_rows_if_table_exists($conn, 'student_feedback', 'student_id', $student_id);
    delete_feedback_rows_if_possible($conn, $student_id, $student_full_name, $student_department_id, $student_stage);

    $stmt = $conn->prepare("DELETE FROM students WHERE student_id = ?");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $stmt->close();

    if ($user_id && $user_id > 0) {
        delete_rows_if_table_exists($conn, 'notifications', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'notification_reads', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'notification_comments', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'api_tokens', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'certificate_request', 'requested_by', (int) $user_id);
        delete_rows_if_table_exists($conn, 'transcript_documents', 'generated_by', (int) $user_id);
        delete_rows_if_table_exists($conn, 'sessions', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'password_resets', 'user_id', (int) $user_id);
        delete_rows_if_table_exists($conn, 'teachers', 'user_id', (int) $user_id);

        $stmt = $conn->prepare("DELETE FROM users WHERE user_id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();
    }

    $conn->commit();
    set_foreign_key_checks($conn, true);

    error_log("Student deletion succeeded for student_id {$student_id}. Grades before delete: {$gradesBeforeDelete}, after delete: {$gradesAfterDelete}");

    foreach ($documentPaths as $documentPath) {
        delete_file_if_exists($documentPath);
    }

    foreach ($uploadPaths as $uploadPath) {
        delete_file_if_exists($uploadPath);
    }

    $photoExtensions = ['jpg', 'jpeg', 'png', 'webp', 'JPG', 'JPEG', 'PNG', 'WEBP'];
    foreach ($photoExtensions as $ext) {
        delete_file_if_exists('uploads/students/' . $student_id . '.' . $ext);
    }

    delete_file_if_exists('qrcodes/student_' . $student_id . '.png');
    delete_file_if_exists('qrcodes/FTVI' . $student_id . '.png');

} catch (Throwable $e) {
    $conn->rollback();
    try {
        set_foreign_key_checks($conn, true);
    } catch (Throwable $innerException) {
        error_log("Could not re-enable FOREIGN_KEY_CHECKS after delete failure: " . $innerException->getMessage());
    }
    error_log("Student deletion failed for student_id {$student_id}: " . $e->getMessage());
    $_SESSION['delete_error'] = 'Failed to delete student and related data [' . DELETE_STUDENT_HANDLER_VERSION . ']: ' . $e->getMessage();
    header("Location: " . $redirect_url);
    exit();
}

// Success!
$_SESSION['delete_success'] = 'Student deleted successfully [' . DELETE_STUDENT_HANDLER_VERSION . ']';
header("Location: " . $redirect_url);
exit();
?>