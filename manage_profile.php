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
        u.username, 
        u.email, 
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
    FROM users u 
    JOIN teachers t ON u.user_id = t.user_id 
    WHERE u.user_id = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();
$stmt->close();

// Fetch teacher's files
$file_stmt = $conn->prepare("
    SELECT document_name, document_path, uploaded_at 
    FROM teachers_documents 
    WHERE teacher_id = (
        SELECT teacher_id FROM teachers WHERE user_id = ?
    )
    ORDER BY uploaded_at DESC
");
$file_stmt->bind_param("i", $user_id);
$file_stmt->execute();
$files_result = $file_stmt->get_result();
$files = [];
while ($row = $files_result->fetch_assoc()) {
    $files[] = $row;
}
$file_stmt->close();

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
    <title>Manage Profile - Academic Profile Management</title>
    <!-- Font Awesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>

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
    }

    body {
        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', 'Fira Sans', 'Droid Sans', 'Helvetica Neue', sans-serif;
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        color: var(--gray-900);
        line-height: 1.6;
    }

    .profile-container {
        max-width: 1400px;
        margin: 0 auto;
        padding: 2rem 1rem;
    }

    /* Page Header */
    .page-header {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        padding: 3rem 2rem;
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
    }

    .page-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        display: flex;
        align-items: center;
        gap: 1rem;
        flex-wrap: wrap;
    }

    .page-header .subtitle {
        font-size: 1.1rem;
        color: rgba(255, 255, 255, 0.95);
        font-weight: 300;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    /* Profile Picture Section */
    .profile-picture-section {
        background: var(--white);
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: var(--shadow-lg);
        text-align: center;
        position: relative;
        overflow: hidden;
    }

    .profile-picture-section::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .profile-picture-wrapper {
        display: inline-block;
        position: relative;
        margin-bottom: 1.5rem;
    }

    .profile-picture {
        width: 200px;
        height: 200px;
        border-radius: 50%;
        object-fit: cover;
        border: 6px solid var(--white);
        box-shadow: var(--shadow-xl);
        transition: transform 0.3s ease;
    }

    .profile-picture:hover {
        transform: scale(1.05);
    }

    .profile-picture-placeholder {
        width: 200px;
        height: 200px;
        border-radius: 50%;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        margin: 0 auto;
        box-shadow: var(--shadow-xl);
        color: var(--white);
        font-size: 4rem;
    }

    /* Action Button */
    .btn-edit {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: var(--white);
        border: none;
        padding: 0.875rem 2rem;
        border-radius: 8px;
        font-weight: 600;
        font-size: 1rem;
        cursor: pointer;
        transition: all 0.3s ease;
        box-shadow: var(--shadow-md);
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .btn-edit:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-lg);
        color: var(--white);
        text-decoration: none;
    }

    /* Content Grid */
    .content-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
        gap: 2rem;
        margin-bottom: 2rem;
    }

    /* Info Card */
    .info-card {
        background: var(--white);
        border-radius: 16px;
        padding: 2rem;
        box-shadow: var(--shadow-lg);
        position: relative;
        overflow: hidden;
        transition: transform 0.3s ease, box-shadow 0.3s ease;
    }

    .info-card:hover {
        transform: translateY(-4px);
        box-shadow: var(--shadow-xl);
    }

    .info-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .card-header {
        display: flex;
        align-items: center;
        gap: 1rem;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid var(--gray-200);
    }

    .card-icon {
        width: 50px;
        height: 50px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: var(--white);
        font-size: 1.5rem;
        box-shadow: var(--shadow-md);
        flex-shrink: 0;
    }

    .card-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--gray-900);
        margin: 0;
    }

    /* Info Item */
    .info-item {
        margin-bottom: 1.25rem;
        padding: 1rem;
        background: var(--gray-50);
        border-radius: 10px;
        border-left: 4px solid #667eea;
        transition: all 0.3s ease;
    }

    .info-item:hover {
        background: #f0f2ff;
        transform: translateX(5px);
        box-shadow: var(--shadow-sm);
    }

    .info-item:last-child {
        margin-bottom: 0;
    }

    .info-label {
        font-size: 0.75rem;
        font-weight: 600;
        color: #667eea;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 0.5rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .info-label i {
        font-size: 0.875rem;
    }

    .info-value {
        font-size: 1rem;
        color: var(--gray-900);
        font-weight: 500;
        line-height: 1.6;
        word-wrap: break-word;
    }

    .info-value.empty {
        color: var(--gray-500);
        font-style: italic;
    }

    .info-value a {
        color: #667eea;
        text-decoration: none;
        transition: color 0.3s ease;
    }

    .info-value a:hover {
        color: #764ba2;
        text-decoration: underline;
    }

    /* Degree Section */
    .degree-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 2px solid var(--gray-200);
    }

    .degree-section:first-child {
        margin-top: 0;
        padding-top: 0;
        border-top: none;
    }

    .degree-header {
        font-size: 0.875rem;
        font-weight: 600;
        color: #667eea;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 1rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    /* Text Content */
    .text-content {
        white-space: pre-wrap;
        line-height: 1.8;
        color: var(--gray-900);
        font-size: 0.95rem;
    }

    /* Files Section */
    .files-card {
        background: var(--white);
        border-radius: 16px;
        padding: 2rem;
        box-shadow: var(--shadow-lg);
        position: relative;
        overflow: hidden;
    }

    .files-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .files-list {
        list-style: none;
        padding: 0;
        margin: 0;
    }

    .file-item {
        background: var(--gray-50);
        border-radius: 10px;
        padding: 1.25rem;
        margin-bottom: 1rem;
        border-left: 4px solid #667eea;
        transition: all 0.3s ease;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .file-item:hover {
        background: #f0f2ff;
        transform: translateX(5px);
        box-shadow: var(--shadow-sm);
    }

    .file-item:last-child {
        margin-bottom: 0;
    }

    .file-info {
        flex: 1;
        min-width: 200px;
    }

    .file-name {
        font-weight: 600;
        color: var(--gray-900);
        margin-bottom: 0.5rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .file-name i {
        color: #e74c3c;
    }

    .file-date {
        font-size: 0.875rem;
        color: var(--gray-600);
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .file-date i {
        color: #667eea;
    }

    .btn-view-file {
        background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        color: var(--white);
        border: none;
        padding: 0.625rem 1.25rem;
        border-radius: 8px;
        font-weight: 500;
        font-size: 0.9rem;
        cursor: pointer;
        transition: all 0.3s ease;
        box-shadow: var(--shadow-sm);
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .btn-view-file:hover {
        transform: translateY(-2px);
        box-shadow: var(--shadow-md);
        color: var(--white);
        text-decoration: none;
    }

    .empty-state {
        text-align: center;
        padding: 3rem 1rem;
        color: var(--gray-500);
    }

    .empty-state i {
        font-size: 4rem;
        color: var(--gray-300);
        margin-bottom: 1rem;
    }

    .empty-state h4 {
        color: var(--gray-600);
        margin-bottom: 0.5rem;
        font-size: 1.25rem;
    }

    .empty-state p {
        color: var(--gray-500);
        font-size: 0.95rem;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .content-grid {
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
        }
    }

    @media (max-width: 768px) {
        .profile-container {
            padding: 1rem 0.5rem;
        }

        .page-header {
            padding: 2rem 1.5rem;
            margin-bottom: 1.5rem;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .page-header .subtitle {
            font-size: 0.95rem;
        }

        .content-grid {
            grid-template-columns: 1fr;
            gap: 1.5rem;
        }

        .info-card,
        .files-card,
        .profile-picture-section {
            padding: 1.5rem;
        }

        .card-header {
            flex-direction: column;
            text-align: center;
        }

        .card-title {
            font-size: 1.25rem;
        }

        .profile-picture,
        .profile-picture-placeholder {
            width: 150px;
            height: 150px;
        }

        .file-item {
            flex-direction: column;
            align-items: flex-start;
        }

        .btn-view-file {
            width: 100%;
            justify-content: center;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .info-card,
        .files-card,
        .profile-picture-section {
            padding: 1rem;
        }

        .card-title {
            font-size: 1.125rem;
        }

        .info-value {
            font-size: 0.9rem;
        }

        .profile-picture,
        .profile-picture-placeholder {
            width: 120px;
            height: 120px;
        }
    }
</style>

<div class="profile-container">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-header-content">
            <h1>
                <i class="fas fa-user-cog"></i>
                Manage Profile
            </h1>
            <p class="subtitle">
                <i class="fas fa-graduation-cap"></i>
                Academic Profile Management System
            </p>
        </div>
    </div>

    <!-- Profile Picture Section -->
    <div class="profile-picture-section">
        <?php if (!empty($user['picture'])): ?>
            <div class="profile-picture-wrapper">
                <img src="<?php echo htmlspecialchars($user['picture']); ?>" 
                     alt="Profile Picture" 
                     class="profile-picture">
            </div>
        <?php else: ?>
            <div class="profile-picture-placeholder">
                <i class="fas fa-user"></i>
            </div>
        <?php endif; ?>
        <a href="edit_profile.php" class="btn-edit">
            <i class="fas fa-edit"></i>
            Edit Profile
        </a>
    </div>

    <!-- Main Content Grid -->
    <div class="content-grid">
        <!-- Personal Information Card -->
        <div class="info-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-user"></i>
                </div>
                <h2 class="card-title">Personal Information</h2>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-user-circle"></i>
                    Username
                </div>
                <div class="info-value"><?php echo htmlspecialchars($user['username'] ?? 'N/A'); ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-envelope"></i>
                    Email Address
                </div>
                <div class="info-value">
                    <a href="mailto:<?php echo htmlspecialchars($user['email'] ?? ''); ?>">
                        <?php echo htmlspecialchars($user['email'] ?? 'N/A'); ?>
                    </a>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-id-card"></i>
                    Full Name
                </div>
                <div class="info-value"><?php echo htmlspecialchars($user['full_name'] ?? 'N/A'); ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-birthday-cake"></i>
                    Date of Birth
                </div>
                <div class="info-value">
                    <?php 
                    $dob = $user['date_of_birth'] ?? '';
                    if ($dob && $dob != '0000-00-00') {
                        echo htmlspecialchars(date('F j, Y', strtotime($dob)));
                    } else {
                        echo '<span class="empty">Not provided</span>';
                    }
                    ?>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-map-marker-alt"></i>
                    Place of Birth
                </div>
                <div class="info-value">
                    <?php echo !empty($user['place_of_birth']) ? htmlspecialchars($user['place_of_birth']) : '<span class="empty">Not provided</span>'; ?>
                </div>
            </div>
        </div>

        <!-- Academic Qualifications Card -->
        <div class="info-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-graduation-cap"></i>
                </div>
                <h2 class="card-title">Academic Qualifications</h2>
            </div>

            <!-- Bachelor's Degree -->
            <div class="degree-section">
                <div class="degree-header">
                    <i class="fas fa-certificate"></i>
                    Bachelor's Degree
                </div>
                <?php if (!empty($user['bachelor_cert_name']) || !empty($user['bachelor_university_name'])): ?>
                    <?php if (!empty($user['bachelor_cert_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['bachelor_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($user['bachelor_university_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['bachelor_university_name']); ?></div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="info-value empty">No Bachelor's degree information available</div>
                <?php endif; ?>
            </div>

            <!-- Master's Degree -->
            <div class="degree-section">
                <div class="degree-header">
                    <i class="fas fa-certificate"></i>
                    Master's Degree
                </div>
                <?php if (!empty($user['master_cert_name']) || !empty($user['master_university_name'])): ?>
                    <?php if (!empty($user['master_cert_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['master_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($user['master_university_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['master_university_name']); ?></div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="info-value empty">No Master's degree information available</div>
                <?php endif; ?>
            </div>

            <!-- PhD Degree -->
            <div class="degree-section">
                <div class="degree-header">
                    <i class="fas fa-certificate"></i>
                    PhD Degree
                </div>
                <?php if (!empty($user['phd_cert_name']) || !empty($user['phd_university_name'])): ?>
                    <?php if (!empty($user['phd_cert_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['phd_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($user['phd_university_name'])): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($user['phd_university_name']); ?></div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="info-value empty">No PhD degree information available</div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Bibliography & Publications -->
    <div class="content-grid">
        <?php if (!empty($user['bibliography'])): ?>
        <div class="info-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-book"></i>
                </div>
                <h2 class="card-title">Bibliography</h2>
            </div>
            <div class="info-item" style="background: var(--white); border-left: none;">
                <div class="text-content"><?php echo nl2br(htmlspecialchars($user['bibliography'])); ?></div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($user['publications'])): ?>
        <div class="info-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-file-alt"></i>
                </div>
                <h2 class="card-title">Publications</h2>
            </div>
            <div class="info-item" style="background: var(--white); border-left: none;">
                <div class="text-content"><?php echo nl2br(htmlspecialchars($user['publications'])); ?></div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Uploaded Files Section -->
    <div class="files-card">
        <div class="card-header">
            <div class="card-icon">
                <i class="fas fa-folder-open"></i>
            </div>
            <h2 class="card-title">Uploaded Files</h2>
        </div>

        <?php if (!empty($files)): ?>
            <ul class="files-list">
                <?php foreach ($files as $file): ?>
                    <li class="file-item">
                        <div class="file-info">
                            <div class="file-name">
                                <i class="fas fa-file-pdf"></i>
                                <?php echo htmlspecialchars($file['document_name']); ?>
                            </div>
                            <div class="file-date">
                                <i class="fas fa-calendar-alt"></i>
                                Uploaded on: <?php echo htmlspecialchars(date('F j, Y g:i A', strtotime($file['uploaded_at']))); ?>
                            </div>
                        </div>
                        <a href="<?php echo htmlspecialchars($file['document_path']); ?>" 
                           class="btn-view-file" 
                           target="_blank">
                            <i class="fas fa-eye"></i>
                            View Document
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-folder-open"></i>
                <h4>No Files Uploaded</h4>
                <p>You haven't uploaded any documents yet.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php 
if (file_exists('footer.php')) {
    include 'footer.php';
}
?>

</body>
</html>

