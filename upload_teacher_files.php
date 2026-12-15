<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in as a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) { // Role ID 3 for teacher
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch logged-in teacher's user ID
$user_id = $_SESSION['user_id'];

// Get teacher ID
$stmt = $conn->prepare("SELECT teacher_id FROM teachers WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($teacher_id);
$stmt->fetch();
$stmt->close();

if (!$teacher_id) {
    die("Teacher record not found.");
}

// Initialize variables
$error = "";
$success = "";

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_FILES['document']) && $_FILES['document']['error'] === UPLOAD_ERR_OK) {
        $document_name = trim($_POST['document_name'] ?? '');
        $upload_dir = 'uploads/teacher_files/';

        $allowed_mime_types = [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation'
        ];
        $allowed_extensions = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

        $original_ext = strtolower(pathinfo($_FILES['document']['name'], PATHINFO_EXTENSION));
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detected_mime = finfo_file($finfo, $_FILES['document']['tmp_name']);
        finfo_close($finfo);

        if (!in_array($original_ext, $allowed_extensions, true) || !in_array($detected_mime, $allowed_mime_types, true)) {
            $error = "Invalid file type. Only PDF, Office documents, and images (JPG/PNG) are permitted.";
        } else {
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $safe_filename = uniqid('teacher_', true) . '.' . $original_ext;
            $upload_file = $upload_dir . $safe_filename;
            $uploaded_at = date('Y-m-d H:i:s');

            if (move_uploaded_file($_FILES['document']['tmp_name'], $upload_file)) {
                $stmt = $conn->prepare("
                    INSERT INTO teachers_documents (teacher_id, document_name, document_path, uploaded_at)
                    VALUES (?, ?, ?, ?)
                ");
                $stmt->bind_param("isss", $teacher_id, $document_name, $upload_file, $uploaded_at);

                if ($stmt->execute()) {
                    $success = "File uploaded successfully.";
                } else {
                    $error = "Failed to save the file details to the database.";
                }

                $stmt->close();
            } else {
                $error = "Failed to upload the file.";
            }
        }
        $error = "No file selected or an error occurred during upload.";
    }
}
include 'header.php';
include 'navbar.php'; 
?>



    <div class="container mt-5">
        <h1 class="text-center mb-4">Upload Files</h1>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>
        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label for="document_name" class="form-label">Document Name</label>
                <input type="text" class="form-control" id="document_name" name="document_name" required>
            </div>
            <div class="mb-3">
                <label for="document" class="form-label">Select File</label>
                <input type="file" class="form-control" id="document" name="document" required>
            </div>
            <button type="submit" class="btn btn-primary">Upload</button>
            <a href="teacher_dashboard.php" class="btn btn-secondary">Back to Dashboard</a>
        </form>
    </div>

<?php include 'footer.php'; ?>
