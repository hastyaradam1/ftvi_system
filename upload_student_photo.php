<?php
session_start();

// Only allow access to admins
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Validate student ID
if (!isset($_GET['student_id']) || !is_numeric($_GET['student_id'])) {
    die("Invalid student ID.");
}

$student_id = intval($_GET['student_id']);
$upload_dir = 'uploads/students/';
$upload_path = $upload_dir . $student_id . '.jpg';
$success = '';
$error = '';

// Process form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!file_exists($upload_dir)) {
        mkdir($upload_dir, 0777, true);
    }

    if (isset($_FILES['photo']) && $_FILES['photo']['error'] === 0) {
        $tmp_file = $_FILES['photo']['tmp_name'];
        $mime = mime_content_type($tmp_file);

        if (in_array($mime, ['image/jpeg', 'image/png'])) {
            if ($mime === 'image/png') {
                $image = imagecreatefrompng($tmp_file);
                imagejpeg($image, $upload_path, 85); // compress with quality 85
                imagedestroy($image);
            } else {
                move_uploaded_file($tmp_file, $upload_path);
            }

            // Ensure correct file permission
            chmod($upload_path, 0644);

            $success = "Photo uploaded successfully!";
        } else {
            $error = "Only JPG and PNG files are allowed.";
        }
    } else {
        $error = "No file uploaded or an error occurred.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Upload Photo - Student #<?php echo $student_id; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container mt-5">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white">
            <h4 class="mb-0">Upload Profile Photo - Student #<?php echo $student_id; ?></h4>
        </div>
        <div class="card-body">
            <?php if ($success): ?>
                <div class="alert alert-success"><?php echo $success; ?></div>
            <?php elseif ($error): ?>
                <div class="alert alert-danger"><?php echo $error; ?></div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data">
                <div class="mb-3">
                    <label for="photo" class="form-label">Choose JPG or PNG image</label>
                    <input type="file" name="photo" id="photo" class="form-control" accept="image/jpeg, image/png" required>
                </div>
                <button type="submit" class="btn btn-success">Upload</button>
                <a href="manage_students.php" class="btn btn-secondary">Back</a>
            </form>

            <hr>
            <p class="text-muted">
                Uploaded image will be stored as <code><?php echo $student_id; ?>.jpg</code> in <code>/uploads/students/</code><br>
                File permissions are set to <code>0644</code> for safe public viewing.
            </p>
        </div>
    </div>
</div>
</body>
</html>
