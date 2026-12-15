<?php

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Handle document deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_document' && isset($_POST['document_id'])) {
    header('Content-Type: application/json');
    $document_id = intval($_POST['document_id']);
    $document_path = $_POST['document_path'] ?? '';

    if ($document_path && file_exists($document_path)) {
        @unlink($document_path);
    }

    $stmt = $conn->prepare("DELETE FROM teachers_documents WHERE document_id = ?");
    $stmt->bind_param("i", $document_id);
    $success = $stmt->execute();
    $stmt->close();

    echo json_encode(['success' => $success]);
    exit();
}

// Check if teacher_id is provided
if (!isset($_GET['teacher_id'])) {
    header("Location: manage_teachers.php");
    exit();
}

$teacher_id = intval($_GET['teacher_id']);

// Fetch teacher details
$stmt = $conn->prepare("
    SELECT 
        t.*, 
        u.username, 
        u.email 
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
    header("Location: manage_teachers.php");
    exit();
}

// Fetch teacher documents
$doc_stmt = $conn->prepare("SELECT * FROM teachers_documents WHERE teacher_id = ? ORDER BY uploaded_at DESC");
$doc_stmt->bind_param("i", $teacher_id);
$doc_stmt->execute();
$documents = $doc_stmt->get_result();
$doc_stmt->close();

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
        max-width: 1400px;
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

    .content-grid {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 2rem;
        margin-bottom: 2rem;
    }

    .info-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
        position: relative;
        overflow: hidden;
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

    .info-card-header {
        display: flex;
        align-items: center;
        gap: 1rem;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid #f0f0f0;
    }

    .info-card-icon {
        font-size: 2rem;
        width: 60px;
        height: 60px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 12px;
        color: white;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }

    .info-card-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
    }

    .info-item {
        margin-bottom: 1.25rem;
        padding: 1rem;
        background: #f8f9ff;
        border-radius: 10px;
        border-left: 4px solid #667eea;
        transition: all 0.3s ease;
    }

    .info-item:hover {
        background: #f0f2ff;
        transform: translateX(5px);
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.1);
    }

    .info-label {
        font-size: 0.85rem;
        font-weight: 600;
        color: #667eea;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 0.5rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .info-value {
        font-size: 1rem;
        color: #2c3e50;
        font-weight: 500;
        line-height: 1.6;
        word-wrap: break-word;
    }

    .info-value.empty {
        color: #999;
        font-style: italic;
    }

    .teacher-photo {
        text-align: center;
        margin-top: 1rem;
    }

    .teacher-photo img {
        max-width: 250px;
        width: 100%;
        height: auto;
        border-radius: 16px;
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
        border: 4px solid #ffffff;
        transition: all 0.3s ease;
    }

    .teacher-photo img:hover {
        transform: scale(1.05);
        box-shadow: 0 12px 35px rgba(0, 0, 0, 0.2);
    }

    .full-width-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
        position: relative;
        overflow: hidden;
        margin-bottom: 2rem;
    }

    .full-width-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .documents-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
    }

    .documents-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .documents-table thead th {
        padding: 1rem 1.25rem;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.85rem;
        letter-spacing: 0.5px;
        text-align: left;
        border: none;
    }

    .documents-table thead th:first-child {
        border-top-left-radius: 12px;
    }

    .documents-table thead th:last-child {
        border-top-right-radius: 12px;
    }

    .documents-table tbody tr {
        transition: all 0.3s ease;
        border-bottom: 1px solid #f0f0f0;
    }

    .documents-table tbody tr:hover {
        background-color: #f8f9ff;
    }

    .documents-table tbody tr:last-child {
        border-bottom: none;
    }

    .documents-table tbody td {
        padding: 1rem;
        color: #2c3e50;
        vertical-align: middle;
    }

    .documents-table tbody td:last-child {
        white-space: nowrap;
    }

    .btn-action {
        padding: 0.5rem 0.9rem;
        border-radius: 8px;
        font-weight: 500;
        font-size: 0.8rem;
        transition: all 0.3s ease;
        border: none;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        margin: 0.15rem;
        white-space: nowrap;
    }

    .btn-view {
        background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        color: white;
        box-shadow: 0 2px 8px rgba(79, 172, 254, 0.3);
    }

    .btn-view:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(79, 172, 254, 0.4);
        color: white;
        text-decoration: none;
    }

    .btn-download {
        background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        color: white;
        box-shadow: 0 2px 8px rgba(17, 153, 142, 0.3);
    }

    .btn-download:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(17, 153, 142, 0.4);
        color: white;
        text-decoration: none;
    }

    .btn-delete {
        background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
        color: white;
        box-shadow: 0 2px 8px rgba(231, 76, 60, 0.3);
    }

    .btn-delete:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(231, 76, 60, 0.4);
        color: white;
        text-decoration: none;
    }

    .empty-state {
        text-align: center;
        padding: 3rem 1rem;
        color: #999;
    }

    .empty-state i {
        font-size: 4rem;
        color: #ddd;
        margin-bottom: 1rem;
    }

    .empty-state h4 {
        color: #999;
        margin-bottom: 0.5rem;
    }

    .degree-section {
        margin-top: 1.5rem;
        padding-top: 1.5rem;
        border-top: 2px solid #f0f0f0;
    }

    .degree-badge {
        display: inline-block;
        padding: 0.5rem 1rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        border-radius: 8px;
        font-size: 0.9rem;
        font-weight: 600;
        margin: 0.5rem 0.5rem 0.5rem 0;
        box-shadow: 0 2px 8px rgba(102, 126, 234, 0.3);
    }

    .text-content {
        white-space: pre-wrap;
        line-height: 1.8;
        color: #2c3e50;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .content-grid {
            grid-template-columns: 1fr;
        }
    }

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

        .info-card {
            padding: 1.5rem;
        }

        .info-card-header {
            flex-direction: column;
            text-align: center;
        }

        .info-card-title {
            font-size: 1.25rem;
        }

        .full-width-card {
            padding: 1.5rem;
        }

        .documents-table {
            font-size: 0.85rem;
        }

        .documents-table thead th,
        .documents-table tbody td {
            padding: 0.75rem 0.5rem;
        }

        .btn-action {
            padding: 0.5rem 0.75rem;
            font-size: 0.8rem;
            margin: 0.25rem 0.15rem;
        }

        .teacher-photo img {
            max-width: 200px;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .info-card {
            padding: 1rem;
        }

        .full-width-card {
            padding: 1rem;
        }

        .documents-table {
            display: block;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .documents-table thead th,
        .documents-table tbody td {
            white-space: nowrap;
            padding: 0.6rem 0.4rem;
        }

        .btn-action {
            padding: 0.4rem 0.6rem;
            font-size: 0.75rem;
        }
    }

    .modal-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(0, 0, 0, 0.5);
        backdrop-filter: blur(4px);
        z-index: 9999;
        justify-content: center;
        align-items: center;
        animation: fadeIn 0.2s ease;
    }

    .modal-overlay.active {
        display: flex;
    }

    .modal-box {
        background: #ffffff;
        border-radius: 16px;
        padding: 2.5rem;
        max-width: 420px;
        width: 90%;
        text-align: center;
        box-shadow: 0 20px 60px rgba(0, 0, 0, 0.3);
        animation: slideUp 0.3s ease;
        position: relative;
    }

    .modal-icon {
        width: 70px;
        height: 70px;
        border-radius: 50%;
        background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        margin: 0 auto 1.5rem;
        box-shadow: 0 8px 25px rgba(231, 76, 60, 0.3);
    }

    .modal-icon i {
        font-size: 2rem;
        color: white;
    }

    .modal-title {
        font-size: 1.4rem;
        font-weight: 700;
        color: #2c3e50;
        margin-bottom: 0.75rem;
    }

    .modal-message {
        font-size: 0.95rem;
        color: #666;
        margin-bottom: 2rem;
        line-height: 1.6;
    }

    .modal-buttons {
        display: flex;
        gap: 1rem;
        justify-content: center;
    }

    .modal-btn {
        padding: 0.75rem 2rem;
        border-radius: 10px;
        font-weight: 600;
        font-size: 0.95rem;
        cursor: pointer;
        transition: all 0.3s ease;
        border: none;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .modal-btn-cancel {
        background: #f0f0f0;
        color: #666;
    }

    .modal-btn-cancel:hover {
        background: #e0e0e0;
        transform: translateY(-2px);
    }

    .modal-btn-confirm {
        background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
        color: white;
        box-shadow: 0 4px 15px rgba(231, 76, 60, 0.3);
    }

    .modal-btn-confirm:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(231, 76, 60, 0.4);
    }

    @keyframes fadeIn {
        from { opacity: 0; }
        to { opacity: 1; }
    }

    @keyframes slideUp {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>🔬 Teacher Profile</h1>
        <p class="subtitle">Comprehensive Academic Information & Documentation</p>
    </div>

    <div class="action-bar">
        <h3 class="mb-0" style="font-size: 1.25rem; font-weight: 600; color: #333;">
            <i class="fas fa-user-graduate"></i> <?php echo htmlspecialchars($teacher['full_name']); ?>
        </h3>
        <a href="manage_teachers.php" class="btn-back">
            <i class="fas fa-arrow-left"></i> Back to Teachers List
        </a>
    </div>

    <div class="content-grid">
        <!-- Personal Information Card -->
        <div class="info-card">
            <div class="info-card-header">
                <div class="info-card-icon">
                    <i class="fas fa-user"></i>
                </div>
                <h3 class="info-card-title">Personal Information</h3>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-user-circle"></i> Username
                </div>
                <div class="info-value"><?php echo htmlspecialchars($teacher['username']); ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-envelope"></i> Email Address
                </div>
                <div class="info-value">
                    <a href="mailto:<?php echo htmlspecialchars($teacher['email']); ?>" style="color: #667eea; text-decoration: none;">
                        <?php echo htmlspecialchars($teacher['email']); ?>
                    </a>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-id-card"></i> Full Name
                </div>
                <div class="info-value"><?php echo htmlspecialchars($teacher['full_name']); ?></div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-birthday-cake"></i> Date of Birth
                </div>
                <div class="info-value">
                    <?php echo $teacher['date_of_birth'] ? htmlspecialchars($teacher['date_of_birth']) : '<span class="empty">Not provided</span>'; ?>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-map-marker-alt"></i> Place of Birth
                </div>
                <div class="info-value">
                    <?php echo $teacher['place_of_birth'] ? htmlspecialchars($teacher['place_of_birth']) : '<span class="empty">Not provided</span>'; ?>
                </div>
            </div>

            <div class="info-item">
                <div class="info-label">
                    <i class="fas fa-user-tie"></i> Scientific Title
                </div>
                <div class="info-value">
                    <?php echo !empty($teacher['academic_title']) ? htmlspecialchars($teacher['academic_title']) : '<span class="empty">Not specified</span>'; ?>
                </div>
            </div>

            <?php if ($teacher['picture']): ?>
            <div class="teacher-photo">
                <img src="<?php echo htmlspecialchars($teacher['picture']); ?>" alt="Teacher Picture">
            </div>
            <?php endif; ?>
        </div>

        <!-- Academic Qualifications Card -->
        <div class="info-card">
            <div class="info-card-header">
                <div class="info-card-icon">
                    <i class="fas fa-graduation-cap"></i>
                </div>
                <h3 class="info-card-title">Academic Qualifications</h3>
            </div>

            <!-- Bachelor's Degree -->
            <div class="degree-section">
                <div class="info-label" style="margin-bottom: 1rem;">
                    <i class="fas fa-certificate"></i> Bachelor's Degree
                </div>
                <?php if ($teacher['bachelor_cert_name'] || $teacher['bachelor_university_name']): ?>
                    <?php if ($teacher['bachelor_cert_name']): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['bachelor_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($teacher['bachelor_university_name']): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['bachelor_university_name']); ?></div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="info-value empty">No Bachelor's degree information available</div>
                <?php endif; ?>
            </div>

            <!-- Master's Degree -->
            <div class="degree-section">
                <div class="info-label" style="margin-bottom: 1rem;">
                    <i class="fas fa-certificate"></i> Master's Degree
                </div>
                <?php if ($teacher['master_cert_name'] || $teacher['master_university_name']): ?>
                    <?php if ($teacher['master_cert_name']): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['master_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($teacher['master_university_name']): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['master_university_name']); ?></div>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="info-value empty">No Master's degree information available</div>
                <?php endif; ?>
            </div>

            <!-- PhD Degree -->
            <div class="degree-section">
                <div class="info-label" style="margin-bottom: 1rem;">
                    <i class="fas fa-certificate"></i> PhD Degree
                </div>
                <?php if ($teacher['phd_cert_name'] || $teacher['phd_university_name']): ?>
                    <?php if ($teacher['phd_cert_name']): ?>
                        <div class="info-item">
                            <div class="info-label">Certificate Name</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['phd_cert_name']); ?></div>
                        </div>
                    <?php endif; ?>
                    <?php if ($teacher['phd_university_name']): ?>
                        <div class="info-item">
                            <div class="info-label">University</div>
                            <div class="info-value"><?php echo htmlspecialchars($teacher['phd_university_name']); ?></div>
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
        <?php if ($teacher['bibliography']): ?>
        <div class="info-card">
            <div class="info-card-header">
                <div class="info-card-icon">
                    <i class="fas fa-book"></i>
                </div>
                <h3 class="info-card-title">Bibliography</h3>
            </div>
            <div class="info-item" style="background: #ffffff; border-left: none;">
                <div class="text-content"><?php echo nl2br(htmlspecialchars($teacher['bibliography'])); ?></div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($teacher['publications']): ?>
        <div class="info-card">
            <div class="info-card-header">
                <div class="info-card-icon">
                    <i class="fas fa-file-alt"></i>
                </div>
                <h3 class="info-card-title">Publications</h3>
            </div>
            <div class="info-item" style="background: #ffffff; border-left: none;">
                <div class="text-content"><?php echo nl2br(htmlspecialchars($teacher['publications'])); ?></div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Documents Section -->
    <div class="full-width-card">
        <div class="info-card-header">
            <div class="info-card-icon">
                <i class="fas fa-folder-open"></i>
            </div>
            <h3 class="info-card-title">Documents & Files</h3>
        </div>

        <?php if ($documents->num_rows > 0): ?>
            <div style="overflow-x: auto;">
                <table class="documents-table">
                    <thead>
                        <tr>
                            <th>Document ID</th>
                            <th>Document Name</th>
                            <th>Uploaded At</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($doc = $documents->fetch_assoc()): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($doc['document_id']); ?></strong></td>
                                <td>
                                    <i class="fas fa-file-pdf" style="color: #e74c3c; margin-right: 0.5rem;"></i>
                                    <?php echo htmlspecialchars($doc['document_name']); ?>
                                </td>
                                <td>
                                    <i class="fas fa-calendar-alt" style="color: #667eea; margin-right: 0.5rem;"></i>
                                    <?php echo date('F j, Y g:i A', strtotime($doc['uploaded_at'])); ?>
                                </td>
                                <td>
                                    <a href="<?php echo htmlspecialchars($doc['document_path']); ?>" 
                                       class="btn-action btn-view" 
                                       target="_blank"
                                       title="View Document">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    <a href="<?php echo htmlspecialchars($doc['document_path']); ?>" 
                                       class="btn-action btn-download" 
                                       download
                                       title="Download Document">
                                        <i class="fas fa-download"></i> Download
                                    </a>
                                     <button type="button" class="btn-action btn-delete" title="Delete Document"
                                                onclick="openDeleteModal('<?php echo $doc['document_id']; ?>', '<?php echo htmlspecialchars($doc['document_path'], ENT_QUOTES); ?>', this.closest('tr'))">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-folder-open"></i>
                <h4>No Documents Available</h4>
                <p>This teacher has not uploaded any documents yet.</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal-overlay" id="deleteModal">
    <div class="modal-box">
        <div class="modal-icon">
            <i class="fas fa-trash-alt"></i>
        </div>
        <h3 class="modal-title">Delete Document?</h3>
        <p class="modal-message">This will permanently remove the document and its file. This action cannot be undone.</p>
        <div class="modal-buttons">
            <button class="modal-btn modal-btn-cancel" onclick="closeModal()">
                <i class="fas fa-times"></i> Cancel
            </button>
            <button class="modal-btn modal-btn-confirm" onclick="confirmDelete()">
                <i class="fas fa-trash"></i> Delete
            </button>
        </div>
    </div>
</div>

<form id="deleteForm" method="POST" style="display:none;">
    <input type="hidden" name="action" value="delete_document">
    <input type="hidden" name="document_id" id="deleteDocId">
    <input type="hidden" name="document_path" id="deleteDocPath">
    <input type="hidden" name="teacher_id" value="<?php echo $teacher_id; ?>">
</form>

<!-- Font Awesome for icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<script>
let currentDocRow = null;

function openDeleteModal(docId, docPath, row) {
    document.getElementById('deleteDocId').value = docId;
    document.getElementById('deleteDocPath').value = docPath;
    currentDocRow = row;
    document.getElementById('deleteModal').classList.add('active');
}

function closeModal() {
    document.getElementById('deleteModal').classList.remove('active');
    currentDocRow = null;
}

function confirmDelete() {
    const form = document.getElementById('deleteForm');
    const formData = new FormData(form);

    fetch('view_teacher.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(data => {
            if (data.success && currentDocRow) {
                const tbody = currentDocRow.closest('tbody');
                currentDocRow.remove();
                if (tbody && tbody.querySelectorAll('tr').length === 0) {
                    const table = tbody.closest('.documents-table');
                    if (table) table.remove();
                    const card = document.querySelector('.full-width-card .info-card-header');
                    if (card) {
                        const emptyDiv = document.createElement('div');
                        emptyDiv.className = 'empty-state';
                        emptyDiv.innerHTML = '<i class="fas fa-folder-open"></i><h4>No Documents Available</h4><p>This teacher has not uploaded any documents yet.</p>';
                        card.parentNode.appendChild(emptyDiv);
                    }
                }
            }
            closeModal();
        });
}

document.getElementById('deleteModal').addEventListener('mousedown', function(e) {
    if (e.target === this) this.dataset.clickStart = 'overlay';
    else this.dataset.clickStart = 'modal';
});
document.getElementById('deleteModal').addEventListener('mouseup', function(e) {
    if (e.target === this && this.dataset.clickStart === 'overlay') closeModal();
});
</script>

<?php include 'footer.php'; ?>

