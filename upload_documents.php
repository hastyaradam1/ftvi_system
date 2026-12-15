<?php
// Start session
session_start();

// Check if the user is logged in and is a student
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Enable detailed error reporting
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Initialize variables
$error = "";
$success = "";

// Define allowed file extensions and mime types
$allowed_extensions = ['jpg', 'jpeg', 'png', 'pdf'];
$allowed_types = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'pdf'  => 'application/pdf'
];
$upload_dir = 'documents/'; // Directory for storing files

// Get the student's ID from the session
$user_id = $_SESSION['user_id'];

// Fetch the corresponding `student_id` from the `students` table
$stmt = $conn->prepare("SELECT student_id FROM students WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($student_id);
$stmt->fetch();
$stmt->close();

// Handle file uploads
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($_FILES as $key => $file) {
        if ($file['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $file_type = mime_content_type($file['tmp_name']);

            if (in_array($ext, $allowed_extensions, true) && isset($allowed_types[$ext]) && $file_type === $allowed_types[$ext]) {
                $file_name = uniqid('doc_', true) . '.' . $ext;
                $file_path = $upload_dir . $file_name;

                if (move_uploaded_file($file['tmp_name'], $file_path)) {
                    // Save file details to the database
                    $stmt = $conn->prepare("INSERT INTO documents (student_id, document_name, document_path) VALUES (?, ?, ?)");
                    if (!$stmt) {
                        die("SQL Error: " . $conn->error);
                    }

                    $stmt->bind_param("iss", $student_id, $key, $file_path);
                    if ($stmt->execute()) {
                        $success .= ucfirst($key) . " uploaded successfully.<br>";
                    } else {
                        $error .= "Failed to save " . ucfirst($key) . " to the database.<br>";
                    }
                    $stmt->close();
                } else {
                    $error .= "Failed to upload " . ucfirst($key) . ".<br>";
                }
            } else {
                $error .= ucfirst($key) . " has an invalid file format or content. Only genuine JPEG, PNG, and PDF files are allowed.<br>";
            }
        } elseif ($file['error'] != UPLOAD_ERR_NO_FILE) {
            $error .= "Error uploading " . ucfirst($key) . ".<br>";
        }
    }
}

// Fetch uploaded documents for the current student
$documents = [];
$stmt = $conn->prepare("SELECT document_name, document_path FROM documents WHERE student_id = ?");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$stmt->bind_result($document_name, $document_path);

while ($stmt->fetch()) {
    $documents[] = ['document_name' => $document_name, 'document_path' => $document_path];
}
$stmt->close();

include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Upload Documents</h1>

        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <?php echo $success; ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label for="brwanama" class="form-label">بڕوانامەی ئامادەیی</label>
                <input type="file" class="form-control" id="brwanama" name="brwanama">
            </div>
            <div class="mb-3">
                <label for="wena" class="form-label">وێنە</label>
                <input type="file" class="form-control" id="wena" name="wena">
            </div>
            <div class="mb-3">
                <label for="passport" class="form-label">پاسپۆرت</label>
                <input type="file" class="form-control" id="passport" name="passport">
            </div>
            <div class="mb-3">
                <label for="id_card_front" class="form-label">کارتی زانیاری (front)</label>
                <input type="file" class="form-control" id="id_card_front" name="id_card_front">
            </div>
            <div class="mb-3">
                <label for="id_card_back" class="form-label">کارتی زانیاری (back)</label>
                <input type="file" class="form-control" id="id_card_back" name="id_card_back">
            </div>
            <div class="mb-3">
                <label for="nasname_front" class="form-label">ناسنامەی باری شارستانی، یان کارتی نیشتیمانی (front)</label>
                <input type="file" class="form-control" id="nasname_front" name="nasname_front">
            </div>
            <div class="mb-3">
                <label for="nasname_back" class="form-label">ناسنامەی باری شارستانی، یان کارتی نیشتیمانی (back)</label>
                <input type="file" class="form-control" id="nasname_back" name="nasname_back">
            </div>
            <div class="mb-3">
                <label for="ragezname_front" class="form-label">ڕەگەزنامە (جنسیە) (front)</label>
                <input type="file" class="form-control" id="ragezname_front" name="ragezname_front">
            </div>
            <div class="mb-3">
                <label for="ragezname_back" class="form-label">ڕەگەزنامە (جنسیە) (back)</label>
                <input type="file" class="form-control" id="ragezname_back" name="ragezname_back">
            </div>
            <div class="mb-3">
                <label for="food_form" class="form-label">فۆرمی خۆراک</label>
                <input type="file" class="form-control" id="food_form" name="food_form">
            </div>
            <div class="mb-3">
                <label for="blood_group" class="form-label">گروپی خوێن</label>
                <input type="file" class="form-control" id="blood_group" name="blood_group">
            </div>
            <div class="mb-3">
                <label for="eye_test" class="form-label">پشکنینی چاو</label>
                <input type="file" class="form-control" id="eye_test" name="eye_test">
            </div>
            <div class="mb-3">
                <label for="payment_receipt" class="form-label">وێنەی پسوڵەی پارەدان</label>
                <input type="file" class="form-control" id="payment_receipt" name="payment_receipt">
            </div>
            <div class="mb-3">
                <label for="study_permission" class="form-label">مۆڵەتی خوێندن (بۆ ئەو خوێندکارانەی کە فەرمانبەری میرین)</label>
                <input type="file" class="form-control" id="study_permission" name="study_permission">
            </div>
            <button type="submit" class="btn btn-primary">Upload</button>
        </form>

        <h2 class="mt-5">Uploaded Documents</h2>
        <div class="list-group">
            <?php if (empty($documents)): ?>
                <p>No documents uploaded yet.</p>
            <?php else: ?>
                <?php foreach ($documents as $doc): ?>
                    <a href="<?php echo htmlspecialchars($doc['document_path']); ?>" target="_blank" class="list-group-item list-group-item-action">
                        <?php echo htmlspecialchars($doc['document_name']); ?>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

<?php include 'footer.php'; ?>
