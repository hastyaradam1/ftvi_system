<?php

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) { // Adjust the role_id as necessary
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch the logged-in user's ID
$user_id = $_SESSION['user_id'];

// Fetch user data
$stmt = $conn->prepare("
    SELECT 
        t.full_name, 
        t.date_of_birth, 
        t.place_of_birth, 
        t.bachelor_cert_name, 
        t.bachelor_university_name, 
        t.master_cert_name, 
        t.master_university_name, 
        t.phd_cert_name, 
        t.phd_university_name, 
        t.bibliography, 
        t.publications, 
        t.picture
    FROM teachers t
    WHERE t.user_id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();
$stmt->close();

// Initialize variables
$error = "";
$success = "";

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Retrieve and sanitize inputs
    $full_name = trim($_POST['full_name'] ?? $user['full_name']);
    $date_of_birth = trim($_POST['date_of_birth'] ?? $user['date_of_birth']);
    $place_of_birth = trim($_POST['place_of_birth'] ?? $user['place_of_birth']);
    $bachelor_cert_name = trim($_POST['bachelor_cert_name'] ?? $user['bachelor_cert_name']);
    $bachelor_university_name = trim($_POST['bachelor_university_name'] ?? $user['bachelor_university_name']);
    $master_cert_name = trim($_POST['master_cert_name'] ?? $user['master_cert_name']);
    $master_university_name = trim($_POST['master_university_name'] ?? $user['master_university_name']);
    $phd_cert_name = trim($_POST['phd_cert_name'] ?? $user['phd_cert_name']);
    $phd_university_name = trim($_POST['phd_university_name'] ?? $user['phd_university_name']);
    $bibliography = trim($_POST['bibliography'] ?? $user['bibliography']);
    $publications = trim($_POST['publications'] ?? $user['publications']);
    $picture = $user['picture'];

    // Handle file upload
    if (isset($_FILES['picture']) && $_FILES['picture']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/teachers/';
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        $file_extension = strtolower(pathinfo($_FILES['picture']['name'], PATHINFO_EXTENSION));
        $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        
        if (in_array($file_extension, $allowed_extensions)) {
            $unique_filename = uniqid() . '_' . time() . '.' . $file_extension;
            $upload_file = $upload_dir . $unique_filename;
            
            if (move_uploaded_file($_FILES['picture']['tmp_name'], $upload_file)) {
                // Delete old picture if exists
                if (!empty($user['picture']) && file_exists($user['picture'])) {
                    unlink($user['picture']);
                }
                $picture = $upload_file;
            } else {
                $error = "Failed to upload the picture. Please try again.";
            }
        } else {
            $error = "Invalid file type. Please upload JPG, PNG, GIF, or WEBP images only.";
        }
    }

    // Update profile
    if (empty($error)) {
        $stmt = $conn->prepare("
            UPDATE teachers 
            SET full_name = ?, date_of_birth = ?, place_of_birth = ?, 
                bachelor_cert_name = ?, bachelor_university_name = ?, 
                master_cert_name = ?, master_university_name = ?, 
                phd_cert_name = ?, phd_university_name = ?, 
                bibliography = ?, publications = ?, picture = ?
            WHERE user_id = ?
        ");
        $stmt->bind_param(
            "ssssssssssssi",
            $full_name,
            $date_of_birth,
            $place_of_birth,
            $bachelor_cert_name,
            $bachelor_university_name,
            $master_cert_name,
            $master_university_name,
            $phd_cert_name,
            $phd_university_name,
            $bibliography,
            $publications,
            $picture,
            $user_id
        );

        if ($stmt->execute()) {
            $success = "Profile updated successfully.";
            // Refresh user data
            $stmt = $conn->prepare("
                SELECT 
                    t.full_name, 
                    t.date_of_birth, 
                    t.place_of_birth, 
                    t.bachelor_cert_name, 
                    t.bachelor_university_name, 
                    t.master_cert_name, 
                    t.master_university_name, 
                    t.phd_cert_name, 
                    t.phd_university_name, 
                    t.bibliography, 
                    t.publications, 
                    t.picture
                FROM teachers t
                WHERE t.user_id = ?
            ");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $user = $result->fetch_assoc();
            $stmt->close();
        } else {
            $error = "Failed to update the profile. Please try again.";
        }
        $stmt->close();
    }
}

// Include header and navbar
if (file_exists('header.php')) {
    include 'header.php';
}
if (file_exists('navbar.php')) {
    include 'navbar.php';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Profile - Academic Profile Management</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --primary: #1e40af;
            --primary-light: #3b82f6;
            --primary-dark: #1e3a8a;
            --secondary: #475569;
            --success: #059669;
            --warning: #d97706;
            --danger: #dc2626;
            --info: #0284c7;
            --accent: #7c3aed;
            --gray-50: #f8fafc;
            --gray-100: #f1f5f9;
            --gray-200: #e2e8f0;
            --gray-300: #cbd5e1;
            --gray-400: #94a3b8;
            --gray-500: #64748b;
            --gray-600: #475569;
            --gray-700: #334155;
            --gray-800: #1e293b;
            --gray-900: #0f172a;
            --white: #ffffff;
            --border: #e2e8f0;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
            --gradient-primary: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --gradient-secondary: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', 'Fira Sans', 'Droid Sans', 'Helvetica Neue', sans-serif;
            background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
            min-height: 100vh;
            color: var(--gray-900);
            line-height: 1.6;
            padding-bottom: 2rem;
        }

        .edit-profile-container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 1.5rem 1rem;
        }

        /* Page Header */
        .page-header {
            background: var(--gradient-primary);
            border-radius: 16px;
            padding: 2rem 1.5rem;
            margin-bottom: 2rem;
            color: var(--white);
            box-shadow: var(--shadow-xl);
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

        .page-header-content {
            position: relative;
            z-index: 1;
            text-align: center;
        }

        .page-header h1 {
            font-size: clamp(1.75rem, 4vw, 2.5rem);
            font-weight: 700;
            margin-bottom: 0.5rem;
            text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            letter-spacing: -0.5px;
        }

        .page-header .subtitle {
            font-size: clamp(0.9rem, 2vw, 1.1rem);
            color: rgba(255, 255, 255, 0.95);
            font-weight: 300;
        }

        /* Alert Messages */
        .alert {
            padding: 1rem 1.5rem;
            border-radius: 12px;
            margin-bottom: 2rem;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            animation: slideDown 0.3s ease-out;
            box-shadow: var(--shadow-md);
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
            background: linear-gradient(135deg, #d1fae5 0%, #a7f3d0 100%);
            color: #065f46;
            border-left: 4px solid var(--success);
        }

        .alert-danger {
            background: linear-gradient(135deg, #fee2e2 0%, #fecaca 100%);
            color: #991b1b;
            border-left: 4px solid var(--danger);
        }

        /* Form Container */
        .form-container {
            background: var(--white);
            border-radius: 16px;
            padding: 2rem;
            box-shadow: var(--shadow-xl);
            position: relative;
            overflow: hidden;
        }

        .form-container::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: var(--gradient-primary);
        }

        /* Form Sections */
        .form-section {
            margin-bottom: 2.5rem;
        }

        .form-section:last-child {
            margin-bottom: 0;
        }

        .section-title {
            font-size: 1.25rem;
            font-weight: 600;
            color: var(--gray-800);
            margin-bottom: 1.5rem;
            padding-bottom: 0.75rem;
            border-bottom: 2px solid var(--gray-200);
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .section-title i {
            color: var(--primary);
            font-size: 1.1rem;
        }

        /* Form Grid */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
            gap: 1.5rem;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-label {
            font-size: 0.875rem;
            font-weight: 600;
            color: var(--gray-700);
            margin-bottom: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .form-label i {
            color: var(--primary);
            font-size: 0.875rem;
        }

        .form-control {
            width: 100%;
            padding: 0.875rem 1rem;
            font-size: 1rem;
            border: 2px solid var(--gray-200);
            border-radius: 8px;
            background: var(--white);
            color: var(--gray-900);
            transition: all 0.3s ease;
            font-family: inherit;
        }

        .form-control:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(30, 64, 175, 0.1);
        }

        .form-control:disabled {
            background: var(--gray-100);
            cursor: not-allowed;
        }

        textarea.form-control {
            min-height: 120px;
            resize: vertical;
            font-family: inherit;
        }

        /* File Upload */
        .file-upload-wrapper {
            position: relative;
        }

        .file-upload-label {
            display: inline-block;
            padding: 0.875rem 1.5rem;
            background: var(--gray-100);
            border: 2px dashed var(--gray-300);
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.3s ease;
            text-align: center;
            width: 100%;
            color: var(--gray-700);
            font-weight: 500;
        }

        .file-upload-label:hover {
            background: var(--gray-200);
            border-color: var(--primary);
            color: var(--primary);
        }

        .file-upload-label i {
            margin-right: 0.5rem;
        }

        input[type="file"] {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
        }

        .image-preview {
            margin-top: 1rem;
            text-align: center;
        }

        .image-preview img {
            max-width: 100%;
            height: auto;
            max-height: 300px;
            border-radius: 12px;
            box-shadow: var(--shadow-lg);
            border: 3px solid var(--gray-200);
            transition: transform 0.3s ease;
        }

        .image-preview img:hover {
            transform: scale(1.02);
        }

        .current-image-label {
            font-size: 0.875rem;
            color: var(--gray-600);
            margin-bottom: 0.5rem;
            font-weight: 500;
        }

        /* Form Actions */
        .form-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            margin-top: 2.5rem;
            padding-top: 2rem;
            border-top: 2px solid var(--gray-200);
            flex-wrap: wrap;
        }

        .btn {
            padding: 0.875rem 2rem;
            border-radius: 8px;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s ease;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            text-decoration: none;
            box-shadow: var(--shadow-md);
        }

        .btn-primary {
            background: var(--gradient-primary);
            color: var(--white);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
            color: var(--white);
        }

        .btn-secondary {
            background: var(--gray-600);
            color: var(--white);
        }

        .btn-secondary:hover {
            background: var(--gray-700);
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
            color: var(--white);
        }

        /* Responsive Design */
        @media (max-width: 768px) {
            .edit-profile-container {
                padding: 1rem 0.75rem;
            }

            .form-container {
                padding: 1.5rem 1rem;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 1.25rem;
            }

            .form-actions {
                flex-direction: column-reverse;
            }

            .form-actions .btn {
                width: 100%;
                justify-content: center;
            }

            .page-header {
                padding: 1.5rem 1rem;
            }

            .section-title {
                font-size: 1.1rem;
            }
        }

        @media (max-width: 480px) {
            .edit-profile-container {
                padding: 0.75rem 0.5rem;
            }

            .form-container {
                padding: 1.25rem 0.75rem;
            }

            .form-section {
                margin-bottom: 2rem;
            }

            .btn {
                padding: 0.75rem 1.5rem;
                font-size: 0.9rem;
            }
        }

        /* Print Styles */
        @media print {
            body {
                background: white;
            }

            .form-actions,
            .page-header {
                display: none;
            }

            .form-container {
                box-shadow: none;
                border: 1px solid var(--gray-300);
            }
        }

        /* Loading State */
        .form-loading {
            opacity: 0.6;
            pointer-events: none;
        }

        /* Accessibility */
        .sr-only {
            position: absolute;
            width: 1px;
            height: 1px;
            padding: 0;
            margin: -1px;
            overflow: hidden;
            clip: rect(0, 0, 0, 0);
            white-space: nowrap;
            border-width: 0;
        }

        /* Focus Visible */
        .btn:focus-visible,
        .form-control:focus-visible,
        .file-upload-label:focus-visible {
            outline: 3px solid var(--primary);
            outline-offset: 2px;
        }
    </style>
</head>
<body>

<div class="edit-profile-container">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-content">
            <h1><i class="fas fa-user-edit"></i> Edit Profile</h1>
            <p class="subtitle">Update your academic and professional information</p>
        </div>
    </div>

    <!-- Alert Messages -->
    <?php if ($success): ?>
        <div class="alert alert-success">
            <i class="fas fa-check-circle"></i>
            <span><?php echo htmlspecialchars($success); ?></span>
        </div>
    <?php endif; ?>
    
    <?php if ($error): ?>
        <div class="alert alert-danger">
            <i class="fas fa-exclamation-circle"></i>
            <span><?php echo htmlspecialchars($error); ?></span>
        </div>
    <?php endif; ?>

    <!-- Form Container -->
    <div class="form-container">
        <form method="POST" enctype="multipart/form-data" id="profileForm">
            <!-- Personal Information Section -->
            <div class="form-section">
                <h2 class="section-title">
                    <i class="fas fa-user"></i>
                    Personal Information
                </h2>
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label for="full_name" class="form-label">
                            <i class="fas fa-id-card"></i>
                            Full Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="full_name" 
                            name="full_name" 
                            value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>"
                            required
                        >
                    </div>
                    <div class="form-group">
                        <label for="date_of_birth" class="form-label">
                            <i class="fas fa-calendar-alt"></i>
                            Date of Birth
                        </label>
                        <input 
                            type="date" 
                            class="form-control" 
                            id="date_of_birth" 
                            name="date_of_birth" 
                            value="<?php echo htmlspecialchars($user['date_of_birth'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="place_of_birth" class="form-label">
                            <i class="fas fa-map-marker-alt"></i>
                            Place of Birth
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="place_of_birth" 
                            name="place_of_birth" 
                            value="<?php echo htmlspecialchars($user['place_of_birth'] ?? ''); ?>"
                        >
                    </div>
                </div>
            </div>

            <!-- Educational Qualifications Section -->
            <div class="form-section">
                <h2 class="section-title">
                    <i class="fas fa-graduation-cap"></i>
                    Educational Qualifications
                </h2>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="bachelor_cert_name" class="form-label">
                            <i class="fas fa-certificate"></i>
                            Bachelor Certificate Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="bachelor_cert_name" 
                            name="bachelor_cert_name" 
                            value="<?php echo htmlspecialchars($user['bachelor_cert_name'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="bachelor_university_name" class="form-label">
                            <i class="fas fa-university"></i>
                            Bachelor University Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="bachelor_university_name" 
                            name="bachelor_university_name" 
                            value="<?php echo htmlspecialchars($user['bachelor_university_name'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="master_cert_name" class="form-label">
                            <i class="fas fa-certificate"></i>
                            Master Certificate Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="master_cert_name" 
                            name="master_cert_name" 
                            value="<?php echo htmlspecialchars($user['master_cert_name'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="master_university_name" class="form-label">
                            <i class="fas fa-university"></i>
                            Master University Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="master_university_name" 
                            name="master_university_name" 
                            value="<?php echo htmlspecialchars($user['master_university_name'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="phd_cert_name" class="form-label">
                            <i class="fas fa-certificate"></i>
                            PhD Certificate Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="phd_cert_name" 
                            name="phd_cert_name" 
                            value="<?php echo htmlspecialchars($user['phd_cert_name'] ?? ''); ?>"
                        >
                    </div>
                    <div class="form-group">
                        <label for="phd_university_name" class="form-label">
                            <i class="fas fa-university"></i>
                            PhD University Name
                        </label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="phd_university_name" 
                            name="phd_university_name" 
                            value="<?php echo htmlspecialchars($user['phd_university_name'] ?? ''); ?>"
                        >
                    </div>
                </div>
            </div>

            <!-- Academic Information Section -->
            <div class="form-section">
                <h2 class="section-title">
                    <i class="fas fa-book"></i>
                    Academic Information
                </h2>
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label for="bibliography" class="form-label">
                            <i class="fas fa-file-alt"></i>
                            Bibliography
                        </label>
                        <textarea 
                            class="form-control" 
                            id="bibliography" 
                            name="bibliography" 
                            rows="5"
                            placeholder="Enter your bibliography..."
                        ><?php echo htmlspecialchars($user['bibliography'] ?? ''); ?></textarea>
                    </div>
                    <div class="form-group full-width">
                        <label for="publications" class="form-label">
                            <i class="fas fa-newspaper"></i>
                            Publications
                        </label>
                        <textarea 
                            class="form-control" 
                            id="publications" 
                            name="publications" 
                            rows="5"
                            placeholder="Enter your publications..."
                        ><?php echo htmlspecialchars($user['publications'] ?? ''); ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Profile Picture Section -->
            <div class="form-section">
                <h2 class="section-title">
                    <i class="fas fa-image"></i>
                    Profile Picture
                </h2>
                <div class="form-grid">
                    <div class="form-group full-width">
                        <label for="picture" class="form-label">
                            <i class="fas fa-upload"></i>
                            Upload New Picture
                        </label>
                        <div class="file-upload-wrapper">
                            <label for="picture" class="file-upload-label">
                                <i class="fas fa-cloud-upload-alt"></i>
                                Choose File (JPG, PNG, GIF, WEBP)
                            </label>
                            <input 
                                type="file" 
                                class="form-control" 
                                id="picture" 
                                name="picture" 
                                accept="image/jpeg,image/png,image/gif,image/webp"
                                onchange="previewImage(this)"
                            >
                        </div>
                        <div class="image-preview" id="imagePreview">
                            <?php if (!empty($user['picture'])): ?>
                                <p class="current-image-label">Current Profile Picture:</p>
                                <img 
                                    src="<?php echo htmlspecialchars($user['picture']); ?>" 
                                    alt="Current Profile Picture" 
                                    id="currentImage"
                                >
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Form Actions -->
            <div class="form-actions">
                <a href="manage_profile.php" class="btn btn-secondary">
                    <i class="fas fa-arrow-left"></i>
                    Return to Manage Profile
                </a>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save"></i>
                    Save Changes
                </button>
            </div>
        </form>
    </div>
</div>

<script>
    // Image Preview Function
    function previewImage(input) {
        const preview = document.getElementById('imagePreview');
        const currentImage = document.getElementById('currentImage');
        
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            
            reader.onload = function(e) {
                // Remove current image if exists
                if (currentImage) {
                    currentImage.remove();
                }
                
                // Create new image element
                const img = document.createElement('img');
                img.src = e.target.result;
                img.alt = 'Preview';
                img.id = 'previewImage';
                img.style.maxWidth = '100%';
                img.style.height = 'auto';
                img.style.maxHeight = '300px';
                img.style.borderRadius = '12px';
                img.style.boxShadow = '0 10px 15px -3px rgba(0, 0, 0, 0.1)';
                img.style.border = '3px solid #e2e8f0';
                img.style.marginTop = '1rem';
                
                // Add preview label
                const label = document.createElement('p');
                label.className = 'current-image-label';
                label.textContent = 'Image Preview:';
                
                preview.innerHTML = '';
                preview.appendChild(label);
                preview.appendChild(img);
            };
            
            reader.readAsDataURL(input.files[0]);
        }
    }

    // Form Validation
    document.getElementById('profileForm').addEventListener('submit', function(e) {
        const fullName = document.getElementById('full_name').value.trim();
        
        if (!fullName) {
            e.preventDefault();
            alert('Please enter your full name.');
            document.getElementById('full_name').focus();
            return false;
        }
        
        // Show loading state
        this.classList.add('form-loading');
    });

    // Auto-hide alerts after 5 seconds
    setTimeout(function() {
        const alerts = document.querySelectorAll('.alert');
        alerts.forEach(function(alert) {
            alert.style.transition = 'opacity 0.5s ease-out';
            alert.style.opacity = '0';
            setTimeout(function() {
                alert.remove();
            }, 500);
        });
    }, 5000);
</script>

<?php 
if (file_exists('footer.php')) {
    include 'footer.php';
}
?>

</body>
</html>

