<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1,4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $email = trim($_POST['email']);
    $full_name = trim($_POST['full_name']);
    $date_of_birth = trim($_POST['date_of_birth']);
    $place_of_birth = trim($_POST['place_of_birth']);
    $bachelor_cert_name = trim($_POST['bachelor_cert_name']);
    $bachelor_university_name = trim($_POST['bachelor_university_name']);
    $master_cert_name = trim($_POST['master_cert_name']);
    $master_university_name = trim($_POST['master_university_name']);
    $phd_cert_name = trim($_POST['phd_cert_name']);
    $phd_university_name = trim($_POST['phd_university_name']);
    $bibliography = trim($_POST['bibliography']);
    $publications = trim($_POST['publications']);
    $picture = isset($_FILES['picture']) ? $_FILES['picture'] : null;
    $academic_title = trim($_POST['academic_title'] ?? '');

    // Validate required fields
    if (!empty($username) && !empty($password) && !empty($email)) {
        // Check if username or email already exists
        $check_stmt = $conn->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
        $check_stmt->bind_param("ss", $username, $email);
        $check_stmt->execute();
        $check_stmt->store_result();

        if ($check_stmt->num_rows > 0) {
            $error = "Username or email already exists.";
        } else {
            // Hash the password
            $password_hash = password_hash($password, PASSWORD_DEFAULT);

            // Insert user into the users table
            $role_id = 3; // Assuming '3' represents the Teacher role
            $insert_user_stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, role_id) VALUES (?, ?, ?, ?)");
            $insert_user_stmt->bind_param("sssi", $username, $email, $password_hash, $role_id);

            if ($insert_user_stmt->execute()) {
                $user_id = $insert_user_stmt->insert_id;

                // Handle picture upload
                $picture_path = null;
                if ($picture && $picture['error'] === UPLOAD_ERR_OK) {
                    $upload_dir = 'uploads/teachers/';
                    if (!is_dir($upload_dir)) {
                        mkdir($upload_dir, 0777, true);
                    }
                    $picture_path = $upload_dir . time() . '_' . basename($picture['name']);
                    move_uploaded_file($picture['tmp_name'], $picture_path);
                }

                // Prepare teacher attributes
                $dob = !empty($date_of_birth) ? $date_of_birth : null;
                $naznawi_zansti = !empty($academic_title) ? 1 : 0;
                $insert_teacher_stmt = $conn->prepare("
                    INSERT INTO teachers 
                    (user_id, full_name, date_of_birth, place_of_birth, bachelor_cert_name, bachelor_university_name, 
                    master_cert_name, master_university_name, phd_cert_name, phd_university_name, bibliography, publications, picture, naznawi_zansti, academic_title) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $insert_teacher_stmt->bind_param(
                    "issssssssssssis",
                    $user_id,
                    $full_name,
                    $dob,
                    $place_of_birth,
                    $bachelor_cert_name,
                    $bachelor_university_name,
                    $master_cert_name,
                    $master_university_name,
                    $phd_cert_name,
                    $phd_university_name,
                    $bibliography,
                    $publications,
                    $picture_path,
                    $naznawi_zansti,
                    $academic_title
                );

                if ($insert_teacher_stmt->execute()) {
                    $success = "Teacher added successfully.";
                } else {
                    $error = "Failed to add teacher: " . $insert_teacher_stmt->error;
                }

                $insert_teacher_stmt->close();
            } else {
                $error = "Failed to add user: " . $insert_user_stmt->error;
            }

            $insert_user_stmt->close();
        }

        $check_stmt->close();
    } else {
        $error = "Username, password, and email are required.";
    }
}


include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Add Teacher</h2>
        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <?php echo $success; ?>
            </div>
        <?php elseif ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>
        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label for="username" class="form-label">Username</label>
                <input type="text" class="form-control" id="username" name="username" required>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <input type="password" class="form-control" id="password" name="password" required>
            </div>
            <div class="mb-3">
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control" id="email" name="email" required>
            </div>
            <div class="mb-3">
                <label for="full_name" class="form-label">Full Name</label>
                <input type="text" class="form-control" id="full_name" name="full_name">
            </div>
            <div class="mb-3">
                <label for="date_of_birth" class="form-label">Date of Birth</label>
                <input type="date" class="form-control" id="date_of_birth" name="date_of_birth">
            </div>
            <div class="mb-3">
                <label for="place_of_birth" class="form-label">Place of Birth</label>
                <input type="text" class="form-control" id="place_of_birth" name="place_of_birth">
            </div>
            <div class="mb-3">
                <label for="bachelor_cert_name" class="form-label">Bachelor Certificate Name</label>
                <input type="text" class="form-control" id="bachelor_cert_name" name="bachelor_cert_name">
            </div>
            <div class="mb-3">
                <label for="bachelor_university_name" class="form-label">Bachelor University Name</label>
                <input type="text" class="form-control" id="bachelor_university_name" name="bachelor_university_name">
            </div>
            <div class="mb-3">
                <label for="master_cert_name" class="form-label">Master Certificate Name</label>
                <input type="text" class="form-control" id="master_cert_name" name="master_cert_name">
            </div>
            <div class="mb-3">
                <label for="master_university_name" class="form-label">Master University Name</label>
                <input type="text" class="form-control" id="master_university_name" name="master_university_name">
            </div>
            <div class="mb-3">
                <label for="phd_cert_name" class="form-label">PhD Certificate Name</label>
                <input type="text" class="form-control" id="phd_cert_name" name="phd_cert_name">
            </div>
            <div class="mb-3">
                <label for="phd_university_name" class="form-label">PhD University Name</label>
                <input type="text" class="form-control" id="phd_university_name" name="phd_university_name">
            </div>
            <div class="mb-3">
                <label for="bibliography" class="form-label">Bibliography</label>
                <textarea class="form-control" id="bibliography" name="bibliography" rows="3"></textarea>
            </div>
            <div class="mb-3">
                <label for="publications" class="form-label">Publications</label>
                <textarea class="form-control" id="publications" name="publications" rows="3"></textarea>
            </div>
            <div class="mb-3">
                <label for="academic_title" class="form-label">Scientific Title</label>
                <select class="form-control" id="academic_title" name="academic_title" style="cursor: pointer;">
                    <option value="">-- No Scientific Title --</option>
                    <option value="Assistant Lecturer">Assistant Lecturer</option>
                    <option value="Lecturer">Lecturer</option>
                    <option value="Assistant Professor">Assistant Professor</option>
                    <option value="Professor">Professor</option>
                </select>
            </div>
            <div class="mb-3">
                <label for="picture" class="form-label">Picture</label>
                <input type="file" class="form-control" id="picture" name="picture" accept="image/*">
            </div>
            <button type="submit" class="btn btn-primary">Add Teacher</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
