<?php

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Check if teacher_id is provided
if (!isset($_GET['teacher_id'])) {
    header("Location: manage_teachers.php");
    exit();
}

$teacher_id = intval($_GET['teacher_id']);

// Fetch teacher details
$stmt = $conn->prepare("
    SELECT t.*, u.username, u.email 
    FROM teachers t 
    JOIN users u ON t.user_id = u.user_id 
    WHERE t.teacher_id = ?
");
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$result = $stmt->get_result();
$teacher = $result->fetch_assoc();
$stmt->close();

if (!$teacher) {
    header("Location: manage_teachers.php?error=Teacher not found.");
    exit();
}

// Initialize variables for error/success messages
$error = "";
$success = "";
$validation_errors = [];

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Sanitize and validate input
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $full_name = trim($_POST['full_name'] ?? '');
    $dob = trim($_POST['date_of_birth'] ?? '');
    $pob = trim($_POST['place_of_birth'] ?? '');
    $bachelor_name = trim($_POST['bachelor_cert_name'] ?? '');
    $bachelor_university = trim($_POST['bachelor_university_name'] ?? '');
    $master_name = trim($_POST['master_cert_name'] ?? '');
    $master_university = trim($_POST['master_university_name'] ?? '');
    $phd_name = trim($_POST['phd_cert_name'] ?? '');
    $phd_university = trim($_POST['phd_university_name'] ?? '');
    $bibliography = trim($_POST['bibliography'] ?? '');
    $academic_title = trim($_POST['academic_title'] ?? '');
    $naznawi_zansti = !empty($academic_title) ? 1 : 0;

    // Validation
    if (empty($username)) {
        $validation_errors[] = "Username is required.";
    } elseif (strlen($username) < 3) {
        $validation_errors[] = "Username must be at least 3 characters long.";
    }

    if (empty($email)) {
        $validation_errors[] = "Email is required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $validation_errors[] = "Please enter a valid email address.";
    }

    // Check if username or email already exists for another user
    if (empty($validation_errors)) {
        $check_stmt = $conn->prepare("
            SELECT user_id FROM users 
            WHERE (username = ? OR email = ?) AND user_id != ?
        ");
        $check_stmt->bind_param("ssi", $username, $email, $teacher['user_id']);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        if ($check_result->num_rows > 0) {
            $validation_errors[] = "Username or email already exists for another user.";
        }
        $check_stmt->close();
    }

    // Validate date of birth if provided
    if (!empty($dob)) {
        $date_parts = explode('-', $dob);
        if (count($date_parts) === 3 && !checkdate($date_parts[1], $date_parts[2], $date_parts[0])) {
            $validation_errors[] = "Please enter a valid date of birth.";
        }
    }

    if (empty($validation_errors)) {
        // Start transaction
        $conn->begin_transaction();

        try {
            // Update user details
            $update_user_stmt = $conn->prepare("UPDATE users SET username = ?, email = ? WHERE user_id = ?");
            $update_user_stmt->bind_param("ssi", $username, $email, $teacher['user_id']);

            if (!$update_user_stmt->execute()) {
                throw new Exception("Failed to update user details: " . $update_user_stmt->error);
            }
            $update_user_stmt->close();

            // Update teacher details - using correct column names
            $update_teacher_stmt = $conn->prepare("
                UPDATE teachers 
                SET full_name = ?, date_of_birth = ?, place_of_birth = ?, 
                    bachelor_cert_name = ?, bachelor_university_name = ?, 
                    master_cert_name = ?, master_university_name = ?, 
                    phd_cert_name = ?, phd_university_name = ?, 
                    bibliography = ?, naznawi_zansti = ?, academic_title = ? 
                WHERE teacher_id = ?
            ");
            
            // Convert empty strings to NULL for optional fields
            $dob = empty($dob) ? null : $dob;
            $full_name = empty($full_name) ? null : $full_name;
            $pob = empty($pob) ? null : $pob;
            $bachelor_name = empty($bachelor_name) ? null : $bachelor_name;
            $bachelor_university = empty($bachelor_university) ? null : $bachelor_university;
            $master_name = empty($master_name) ? null : $master_name;
            $master_university = empty($master_university) ? null : $master_university;
            $phd_name = empty($phd_name) ? null : $phd_name;
            $phd_university = empty($phd_university) ? null : $phd_university;
            $bibliography = empty($bibliography) ? null : $bibliography;
            $academic_title = empty($academic_title) ? null : $academic_title;

            $update_teacher_stmt->bind_param(
                "ssssssssssisi",
                $full_name,
                $dob,
                $pob,
                $bachelor_name,
                $bachelor_university,
                $master_name,
                $master_university,
                $phd_name,
                $phd_university,
                $bibliography,
                $naznawi_zansti,
                $academic_title,
                $teacher_id
            );

            if (!$update_teacher_stmt->execute()) {
                throw new Exception("Failed to update teacher details: " . $update_teacher_stmt->error);
            }
            $update_teacher_stmt->close();

            // Commit transaction
            $conn->commit();
            $success = "Teacher details updated successfully.";

            // Refresh teacher data
            $stmt = $conn->prepare("
                SELECT t.*, u.username, u.email 
                FROM teachers t 
                JOIN users u ON t.user_id = u.user_id 
                WHERE t.teacher_id = ?
            ");
            $stmt->bind_param("i", $teacher_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $teacher = $result->fetch_assoc();
            $stmt->close();

        } catch (Exception $e) {
            // Rollback transaction on error
            $conn->rollback();
            $error = "Failed to update teacher details: " . $e->getMessage();
            error_log("Error updating teacher: " . $e->getMessage());
        }
    } else {
        $error = implode("<br>", $validation_errors);
    }
}

// Function to safely fetch data or return an empty string
function safe_output($array, $key) {
    return htmlspecialchars($array[$key] ?? '', ENT_QUOTES, 'UTF-8');
}

include 'header.php';
include 'navbar.php'; 
?>

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        padding-bottom: 2rem;
    }

    .page-container {
        padding: 2rem 1rem;
        max-width: 1200px;
        margin: 0 auto;
    }

    .page-header {
        text-align: center;
        margin-bottom: 2.5rem;
        padding: 2.5rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        position: relative;
        overflow: hidden;
    }

    .page-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);
        animation: pulse 15s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 0.3; }
    }

    .page-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        position: relative;
        z-index: 1;
    }

    .page-header .subtitle {
        font-size: 1.1rem;
        color: rgba(255, 255, 255, 0.95);
        font-weight: 300;
        position: relative;
        z-index: 1;
    }

    .action-bar {
        background: #ffffff;
        border-radius: 12px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.08);
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .btn-back {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        padding: 0.75rem 1.5rem;
        border-radius: 8px;
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        color: white;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .btn-back:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
        color: white;
        text-decoration: none;
    }

    .form-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2.5rem;
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
        position: relative;
        overflow: hidden;
        margin-bottom: 2rem;
    }

    .form-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .form-section {
        margin-bottom: 2.5rem;
        padding-bottom: 2rem;
        border-bottom: 2px solid #f0f0f0;
    }

    .form-section:last-child {
        border-bottom: none;
        margin-bottom: 0;
        padding-bottom: 0;
    }

    .section-header {
        display: flex;
        align-items: center;
        gap: 1rem;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid #f0f0f0;
    }

    .section-icon {
        font-size: 1.75rem;
        width: 50px;
        height: 50px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 12px;
        color: white;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }

    .section-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
    }

    .form-group {
        margin-bottom: 1.5rem;
    }

    .form-label {
        font-size: 0.95rem;
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.5rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .form-label .required {
        color: #e74c3c;
        margin-left: 0.25rem;
    }

    .form-control {
        width: 100%;
        padding: 0.875rem 1rem;
        font-size: 1rem;
        border: 2px solid #e0e0e0;
        border-radius: 10px;
        transition: all 0.3s ease;
        background: #ffffff;
        color: #2c3e50;
    }

    .form-control:focus {
        outline: none;
        border-color: #667eea;
        box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.1);
        background: #f8f9ff;
    }

    .form-control:invalid {
        border-color: #e74c3c;
    }

    textarea.form-control {
        resize: vertical;
        min-height: 120px;
        font-family: inherit;
    }

    .form-text {
        font-size: 0.85rem;
        color: #666;
        margin-top: 0.5rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .alert {
        padding: 1.25rem 1.5rem;
        border-radius: 12px;
        margin-bottom: 2rem;
        border: none;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
        display: flex;
        align-items: center;
        gap: 1rem;
        animation: slideDown 0.3s ease;
    }

    @keyframes slideDown {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .alert-success {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
    }

    .alert-danger {
        background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        color: white;
    }

    .alert i {
        font-size: 1.5rem;
    }

    .btn-submit {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        padding: 1rem 2.5rem;
        border-radius: 10px;
        font-weight: 600;
        font-size: 1.1rem;
        color: white;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 0.75rem;
        width: 100%;
        justify-content: center;
    }

    .btn-submit:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
    }

    .btn-submit:active {
        transform: translateY(0);
    }

    .btn-submit:disabled {
        opacity: 0.6;
        cursor: not-allowed;
        transform: none;
    }

    .form-row {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 1.5rem;
    }

    .degree-group {
        background: #f8f9ff;
        padding: 1.5rem;
        border-radius: 12px;
        border-left: 4px solid #667eea;
        margin-bottom: 1.5rem;
    }

    .degree-group:last-child {
        margin-bottom: 0;
    }

    /* Responsive Design */
    @media (max-width: 768px) {
        .page-container {
            padding: 1rem 0.5rem;
        }

        .page-header {
            padding: 1.5rem 1rem;
            margin-bottom: 1.5rem;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .page-header .subtitle {
            font-size: 0.95rem;
        }

        .action-bar {
            flex-direction: column;
            align-items: stretch;
        }

        .btn-back {
            width: 100%;
            justify-content: center;
        }

        .form-card {
            padding: 1.5rem;
        }

        .form-row {
            grid-template-columns: 1fr;
            gap: 1rem;
        }

        .section-header {
            flex-direction: column;
            text-align: center;
        }

        .section-title {
            font-size: 1.25rem;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .form-card {
            padding: 1rem;
        }

        .form-section {
            margin-bottom: 1.5rem;
            padding-bottom: 1.5rem;
        }
    }

    .loading-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(255, 255, 255, 0.9);
        z-index: 9999;
        justify-content: center;
        align-items: center;
    }

    .loading-overlay.active {
        display: flex;
    }

    .spinner {
        border: 4px solid #f3f3f3;
        border-top: 4px solid #667eea;
        border-radius: 50%;
        width: 50px;
        height: 50px;
        animation: spin 1s linear infinite;
    }

    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>🔬 Edit Teacher Profile</h1>
        <p class="subtitle">Update Academic Staff Information & Qualifications</p>
    </div>

    <div class="action-bar">
        <h3 class="mb-0" style="font-size: 1.25rem; font-weight: 600; color: #333;">
            <i class="fas fa-user-edit"></i> Editing: <?php echo safe_output($teacher, 'full_name') ?: safe_output($teacher, 'username'); ?>
        </h3>
        <a href="manage_teachers.php" class="btn-back">
            <i class="fas fa-arrow-left"></i> Back to Teachers List
        </a>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success" role="alert">
            <i class="fas fa-check-circle"></i>
            <div><?php echo $success; ?></div>
        </div>
    <?php elseif ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle"></i>
            <div><?php echo $error; ?></div>
        </div>
    <?php endif; ?>

    <form method="POST" action="" id="editTeacherForm" novalidate>
        <div class="form-card">
            <!-- Personal Information Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-user"></i>
                    </div>
                    <h3 class="section-title">Personal Information</h3>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="username" class="form-label">
                            <i class="fas fa-user-circle"></i> Username
                            <span class="required">*</span>
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="username" 
                            name="username" 
                            value="<?php echo safe_output($teacher, 'username'); ?>" 
                            required
                            minlength="3"
                            pattern="[a-zA-Z0-9_.]+"
                            title="Username must be at least 3 characters and contain only letters, numbers, underscores, and dots">
                        <small class="form-text">
                            <i class="fas fa-info-circle"></i> Minimum 3 characters, letters, numbers, underscores, and dots only
                        </small>
                    </div>

                    <div class="form-group">
                        <label for="email" class="form-label">
                            <i class="fas fa-envelope"></i> Email Address
                            <span class="required">*</span>
                        </label>
                        <input 
                            type="email" 
                            class="form-control" 
                            id="email" 
                            name="email" 
                            value="<?php echo safe_output($teacher, 'email'); ?>" 
                            required>
                        <small class="form-text">
                            <i class="fas fa-info-circle"></i> Valid email address required
                        </small>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label for="full_name" class="form-label">
                            <i class="fas fa-id-card"></i> Full Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="full_name" 
                            name="full_name" 
                            value="<?php echo safe_output($teacher, 'full_name'); ?>"
                            placeholder="Enter full name">
                    </div>

                    <div class="form-group">
                        <label for="date_of_birth" class="form-label">
                            <i class="fas fa-birthday-cake"></i> Date of Birth
                        </label>
                        <input 
                            type="date" 
                            class="form-control" 
                            id="date_of_birth" 
                            name="date_of_birth" 
                            value="<?php echo safe_output($teacher, 'date_of_birth'); ?>"
                            max="<?php echo date('Y-m-d'); ?>">
                        <small class="form-text">
                            <i class="fas fa-info-circle"></i> Select date of birth
                        </small>
                    </div>
                </div>

                <div class="form-group">
                    <label for="place_of_birth" class="form-label">
                        <i class="fas fa-map-marker-alt"></i> Place of Birth
                    </label>
                    <input 
                        type="text" 
                        class="form-control" 
                        id="place_of_birth" 
                        name="place_of_birth" 
                        value="<?php echo safe_output($teacher, 'place_of_birth'); ?>"
                        placeholder="Enter place of birth">
                </div>
            </div>

            <!-- Academic Qualifications Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                    <h3 class="section-title">Academic Qualifications</h3>
                </div>

                <!-- Bachelor's Degree -->
                <div class="degree-group">
                    <h4 style="color: #667eea; margin-bottom: 1rem; font-weight: 600;">
                        <i class="fas fa-certificate"></i> Bachelor's Degree
                    </h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="bachelor_cert_name" class="form-label">Certificate Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="bachelor_cert_name" 
                                name="bachelor_cert_name" 
                                value="<?php echo safe_output($teacher, 'bachelor_cert_name'); ?>"
                                placeholder="e.g., Bachelor of Science in Computer Science">
                        </div>
                        <div class="form-group">
                            <label for="bachelor_university_name" class="form-label">University Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="bachelor_university_name" 
                                name="bachelor_university_name" 
                                value="<?php echo safe_output($teacher, 'bachelor_university_name'); ?>"
                                placeholder="Enter university name">
                        </div>
                    </div>
                </div>

                <!-- Master's Degree -->
                <div class="degree-group">
                    <h4 style="color: #667eea; margin-bottom: 1rem; font-weight: 600;">
                        <i class="fas fa-certificate"></i> Master's Degree
                    </h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="master_cert_name" class="form-label">Certificate Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="master_cert_name" 
                                name="master_cert_name" 
                                value="<?php echo safe_output($teacher, 'master_cert_name'); ?>"
                                placeholder="e.g., Master of Science in Data Science">
                        </div>
                        <div class="form-group">
                            <label for="master_university_name" class="form-label">University Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="master_university_name" 
                                name="master_university_name" 
                                value="<?php echo safe_output($teacher, 'master_university_name'); ?>"
                                placeholder="Enter university name">
                        </div>
                    </div>
                </div>

                <!-- PhD Degree -->
                <div class="degree-group">
                    <h4 style="color: #667eea; margin-bottom: 1rem; font-weight: 600;">
                        <i class="fas fa-certificate"></i> PhD Degree
                    </h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label for="phd_cert_name" class="form-label">Certificate Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="phd_cert_name" 
                                name="phd_cert_name" 
                                value="<?php echo safe_output($teacher, 'phd_cert_name'); ?>"
                                placeholder="e.g., Doctor of Philosophy in Computer Science">
                        </div>
                        <div class="form-group">
                            <label for="phd_university_name" class="form-label">University Name</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="phd_university_name" 
                                name="phd_university_name" 
                                value="<?php echo safe_output($teacher, 'phd_university_name'); ?>"
                                placeholder="Enter university name">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bibliography Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-book"></i>
                    </div>
                    <h3 class="section-title">Bibliography</h3>
                </div>

                <div class="form-group">
                    <label for="bibliography" class="form-label">
                        <i class="fas fa-file-alt"></i> Biography & Research
                    </label>
                    <textarea 
                        class="form-control" 
                        id="bibliography" 
                        name="bibliography" 
                        rows="6"
                        placeholder="Enter teacher's biography, research interests, publications, and other relevant information..."><?php echo safe_output($teacher, 'bibliography'); ?></textarea>
                    <small class="form-text">
                        <i class="fas fa-info-circle"></i> Provide detailed information about the teacher's academic background and achievements
                    </small>
                </div>
            </div>

            <!-- Academic Title Section -->
            <div class="form-section">
                <div class="section-header">
                    <div class="section-icon">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h3 class="section-title">Scientific Title</h3>
                </div>

                <div class="form-group">
                    <label for="academic_title" class="form-label">
                        <i class="fas fa-user-tie"></i> Academic / Scientific Title
                    </label>
                    <select 
                        class="form-control" 
                        id="academic_title" 
                        name="academic_title"
                        style="cursor: pointer;">
                        <option value="">-- No Scientific Title --</option>
                        <option value="Assistant Lecturer" <?php echo ($teacher['academic_title'] ?? '') === 'Assistant Lecturer' ? 'selected' : ''; ?>>Assistant Lecturer</option>
                        <option value="Lecturer" <?php echo ($teacher['academic_title'] ?? '') === 'Lecturer' ? 'selected' : ''; ?>>Lecturer</option>
                        <option value="Assistant Professor" <?php echo ($teacher['academic_title'] ?? '') === 'Assistant Professor' ? 'selected' : ''; ?>>Assistant Professor</option>
                        <option value="Professor" <?php echo ($teacher['academic_title'] ?? '') === 'Professor' ? 'selected' : ''; ?>>Professor</option>
                    </select>
                    <small class="form-text">
                        <i class="fas fa-info-circle"></i> Select the teacher's current scientific/academic title
                    </small>
                </div>
            </div>

            <!-- Submit Button -->
            <div style="margin-top: 2rem; padding-top: 2rem; border-top: 2px solid #f0f0f0;">
                <button type="submit" class="btn-submit" id="submitBtn">
                    <i class="fas fa-save"></i> Update Teacher Information
                </button>
            </div>
        </div>
    </form>
</div>

<!-- Loading Overlay -->
<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
</div>

<!-- Font Awesome for icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<script>
document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('editTeacherForm');
    const submitBtn = document.getElementById('submitBtn');
    const loadingOverlay = document.getElementById('loadingOverlay');

    // Form validation
    form.addEventListener('submit', function(e) {
        if (!form.checkValidity()) {
            e.preventDefault();
            e.stopPropagation();
            
            // Show validation errors
            const firstInvalid = form.querySelector(':invalid');
            if (firstInvalid) {
                firstInvalid.focus();
                firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        } else {
            // Show loading overlay
            loadingOverlay.classList.add('active');
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
        }
        form.classList.add('was-validated');
    });

    // Real-time validation feedback
    const inputs = form.querySelectorAll('input, textarea');
    inputs.forEach(input => {
        input.addEventListener('blur', function() {
            if (this.checkValidity()) {
                this.classList.remove('is-invalid');
                this.classList.add('is-valid');
            } else {
                this.classList.remove('is-valid');
                this.classList.add('is-invalid');
            }
        });

        input.addEventListener('input', function() {
            if (this.classList.contains('is-invalid') && this.checkValidity()) {
                this.classList.remove('is-invalid');
                this.classList.add('is-valid');
            }
        });
    });

    // Auto-hide success/error messages after 5 seconds
    const alerts = document.querySelectorAll('.alert');
    alerts.forEach(alert => {
        setTimeout(() => {
            alert.style.transition = 'opacity 0.5s ease';
            alert.style.opacity = '0';
            setTimeout(() => {
                alert.remove();
            }, 500);
        }, 5000);
    });

    // Prevent accidental navigation away with unsaved changes
    let formChanged = false;
    const initialFormData = new FormData(form);
    
    inputs.forEach(input => {
        input.addEventListener('change', function() {
            formChanged = true;
        });
    });

    window.addEventListener('beforeunload', function(e) {
        if (formChanged) {
            e.preventDefault();
            e.returnValue = 'You have unsaved changes. Are you sure you want to leave?';
            return e.returnValue;
        }
    });

    // Reset formChanged flag on successful submit
    form.addEventListener('submit', function() {
        formChanged = false;
    });
});
</script>

<?php include 'footer.php'; ?>

