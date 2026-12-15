<?php

// Enable error reporting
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

// Initialize variables
$error = "";
$success = "";

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    if ($_POST['action'] === 'upload' && isset($_POST['teacher_id'])) {
        $teacher_id = intval($_POST['teacher_id']);
        if (isset($_FILES['document']) && $_FILES['document']['error'] === UPLOAD_ERR_OK) {
            $file_name = $_FILES['document']['name'];
            $file_tmp = $_FILES['document']['tmp_name'];
            $file_ext = pathinfo($file_name, PATHINFO_EXTENSION);
            $allowed_extensions = ['pdf', 'doc', 'docx', 'png', 'jpg', 'jpeg'];

            if (in_array(strtolower($file_ext), $allowed_extensions)) {
                $upload_dir = 'uploads/teachers/';
                if (!is_dir($upload_dir)) {
                    mkdir($upload_dir, 0777, true);
                }

                $new_file_name = uniqid('doc_', true) . '.' . $file_ext;
                $file_path = $upload_dir . $new_file_name;

                if (move_uploaded_file($file_tmp, $file_path)) {
                    // Insert file info into the database
                    $stmt = $conn->prepare("INSERT INTO teachers_documents (teacher_id, document_name, document_path, uploaded_at) VALUES (?, ?, ?, NOW())");
                    $stmt->bind_param("iss", $teacher_id, $file_name, $file_path);

                    if ($stmt->execute()) {
                        $success = "File uploaded successfully.";
                    } else {
                        $error = "Failed to save file information to the database.";
                    }
                    $stmt->close();
                } else {
                    $error = "Failed to upload the file.";
                }
            } else {
                $error = "Invalid file format. Allowed formats: " . implode(', ', $allowed_extensions);
            }
        } else {
            $error = "No file uploaded or there was an error.";
        }
    } elseif ($_POST['action'] === 'delete' && isset($_POST['document_id'])) {
        header('Content-Type: application/json');
        $document_id = intval($_POST['document_id']);

        $stmt = $conn->prepare("SELECT document_path FROM teachers_documents WHERE document_id = ?");
        $stmt->bind_param("i", $document_id);
        $stmt->execute();
        $stmt->bind_result($document_path);
        $stmt->fetch();
        $stmt->close();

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
}

// Fetch all teachers and their files
$teachers = [];
$teachers_result = $conn->query("
    SELECT t.teacher_id, t.full_name, u.username 
    FROM teachers t 
    JOIN users u ON t.user_id = u.user_id
    ORDER BY t.full_name ASC
");
if ($teachers_result && $teachers_result->num_rows > 0) {
    while ($row = $teachers_result->fetch_assoc()) {
        $teachers[$row['teacher_id']] = [
            'full_name' => $row['full_name'],
            'username' => $row['username'],
            'documents' => []
        ];
    }
}

// Fetch documents for each teacher
$documents_result = $conn->query("SELECT * FROM teachers_documents ORDER BY uploaded_at DESC");
if ($documents_result && $documents_result->num_rows > 0) {
    while ($doc = $documents_result->fetch_assoc()) {
        if (isset($teachers[$doc['teacher_id']])) {
            $teachers[$doc['teacher_id']]['documents'][] = $doc;
        }
    }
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

    .alert {
        border-radius: 12px;
        padding: 1rem 1.5rem;
        margin-bottom: 2rem;
        border: none;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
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
        background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
        color: #333;
    }

    .teacher-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
        position: relative;
        overflow: hidden;
        transition: all 0.3s ease;
    }

    .teacher-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, #667eea 0%, #764ba2 100%);
    }

    .teacher-card:hover {
        transform: translateY(-5px);
        box-shadow: 0 12px 40px rgba(0, 0, 0, 0.15);
    }

    .teacher-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 1.5rem;
        padding-bottom: 1.5rem;
        border-bottom: 2px solid #f0f0f0;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .teacher-info {
        display: flex;
        align-items: center;
        gap: 1rem;
    }

    .teacher-avatar {
        width: 60px;
        height: 60px;
        border-radius: 12px;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        font-size: 1.5rem;
        font-weight: 700;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }

    .teacher-details h3 {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0 0 0.25rem 0;
    }

    .teacher-details p {
        font-size: 0.95rem;
        color: #666;
        margin: 0;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .documents-section {
        margin-top: 2rem;
    }

    .section-title {
        font-size: 1.25rem;
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 1.5rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
        padding-bottom: 0.75rem;
        border-bottom: 2px solid #f0f0f0;
    }

    .section-title i {
        color: #667eea;
    }

    .documents-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
        gap: 1rem;
        margin-bottom: 2rem;
    }

    .document-item {
        background: #f8f9ff;
        border-radius: 12px;
        padding: 1.25rem;
        border: 2px solid #e8eaff;
        transition: all 0.3s ease;
        display: flex;
        flex-direction: column;
        gap: 0.75rem;
    }

    .document-item:hover {
        background: #f0f2ff;
        border-color: #667eea;
        transform: translateY(-3px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.15);
    }

    .document-header {
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .document-icon {
        width: 45px;
        height: 45px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }

    .document-icon.pdf {
        background: linear-gradient(135deg, #e74c3c 0%, #c0392b 100%);
        color: white;
    }

    .document-icon.doc, .document-icon.docx {
        background: linear-gradient(135deg, #3498db 0%, #2980b9 100%);
        color: white;
    }

    .document-icon.img {
        background: linear-gradient(135deg, #9b59b6 0%, #8e44ad 100%);
        color: white;
    }

    .document-info {
        flex: 1;
        min-width: 0;
    }

    .document-name {
        font-weight: 600;
        color: #2c3e50;
        font-size: 0.95rem;
        margin-bottom: 0.25rem;
        word-break: break-word;
    }

    .document-date {
        font-size: 0.8rem;
        color: #666;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .document-actions {
        display: flex;
        gap: 0.5rem;
        margin-top: 0.5rem;
    }

    .btn {
        padding: 0.5rem 1rem;
        border-radius: 8px;
        font-weight: 500;
        font-size: 0.85rem;
        transition: all 0.3s ease;
        border: none;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        text-decoration: none;
        flex: 1;
        justify-content: center;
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

    .btn-delete {
        background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
        color: #333;
        box-shadow: 0 2px 8px rgba(250, 112, 154, 0.3);
    }

    .btn-delete:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(250, 112, 154, 0.4);
        color: #333;
    }

    .empty-state {
        text-align: center;
        padding: 3rem 1.5rem;
        background: #f8f9ff;
        border-radius: 12px;
        border: 2px dashed #e0e0e0;
    }

    .empty-state i {
        font-size: 4rem;
        color: #ccc;
        margin-bottom: 1rem;
    }

    .empty-state h4 {
        color: #999;
        margin-bottom: 0.5rem;
        font-size: 1.1rem;
    }

    .empty-state p {
        color: #bbb;
        font-size: 0.9rem;
    }

    .upload-section {
        background: linear-gradient(135deg, #f8f9ff 0%, #e8eaff 100%);
        border-radius: 12px;
        padding: 1.5rem;
        border: 2px dashed #667eea;
        margin-top: 1.5rem;
    }

    .upload-form {
        display: flex;
        flex-direction: column;
        gap: 1rem;
    }

    .file-input-wrapper {
        position: relative;
        display: inline-block;
        width: 100%;
    }

    .file-input-label {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.75rem;
        padding: 1rem 1.5rem;
        background: white;
        border: 2px solid #667eea;
        border-radius: 10px;
        color: #667eea;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s ease;
        width: 100%;
    }

    .file-input-label:hover {
        background: #667eea;
        color: white;
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
    }

    .file-input-label i {
        font-size: 1.25rem;
    }

    input[type="file"] {
        position: absolute;
        opacity: 0;
        width: 0;
        height: 0;
    }

    .file-name-display {
        margin-top: 0.5rem;
        padding: 0.75rem;
        background: white;
        border-radius: 8px;
        font-size: 0.9rem;
        color: #2c3e50;
        display: none;
    }

    .file-name-display.show {
        display: block;
    }

    .btn-upload {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        padding: 0.75rem 1.5rem;
        border-radius: 10px;
        font-weight: 600;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        width: 100%;
    }

    .btn-upload:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
        color: white;
    }

    .stats-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        padding: 0.5rem 1rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        border-radius: 20px;
        font-size: 0.85rem;
        font-weight: 600;
        box-shadow: 0 2px 8px rgba(102, 126, 234, 0.3);
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .page-container {
            padding: 1.5rem 1rem;
        }
    }

    @media (max-width: 768px) {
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

        .teacher-card {
            padding: 1.5rem;
        }

        .teacher-header {
            flex-direction: column;
            align-items: flex-start;
        }

        .teacher-info {
            width: 100%;
        }

        .documents-grid {
            grid-template-columns: 1fr;
        }

        .document-actions {
            flex-direction: column;
        }

        .btn {
            width: 100%;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .teacher-card {
            padding: 1rem;
        }

        .teacher-details h3 {
            font-size: 1.25rem;
        }

        .section-title {
            font-size: 1.1rem;
        }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>📁 Teachers Files Management</h1>
        <p class="subtitle">Scientific Document Repository & File Administration System</p>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success" role="alert">
            <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success); ?>
        </div>
    <?php elseif ($error): ?>
        <div class="alert alert-danger" role="alert">
            <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error); ?>
        </div>
    <?php endif; ?>

    <?php if (empty($teachers)): ?>
        <div class="teacher-card">
            <div class="empty-state">
                <i class="fas fa-users"></i>
                <h4>No Teachers Found</h4>
                <p>There are no teachers in the system yet.</p>
            </div>
        </div>
    <?php else: ?>
        <?php foreach ($teachers as $teacher_id => $teacher): ?>
            <div class="teacher-card">
                <div class="teacher-header">
                    <div class="teacher-info">
                        <div class="teacher-avatar">
                            <?php echo strtoupper(substr($teacher['full_name'], 0, 1)); ?>
                        </div>
                        <div class="teacher-details">
                            <h3><?php echo htmlspecialchars($teacher['full_name']); ?></h3>
                            <p>
                                <i class="fas fa-user"></i>
                                <?php echo htmlspecialchars($teacher['username']); ?>
                            </p>
                        </div>
                    </div>
                    <div class="stats-badge">
                        <i class="fas fa-file-alt"></i>
                        <?php echo count($teacher['documents']); ?> Document<?php echo count($teacher['documents']) != 1 ? 's' : ''; ?>
                    </div>
                </div>

                <div class="documents-section">
                    <div class="section-title">
                        <i class="fas fa-folder-open"></i>
                        Uploaded Documents
                    </div>

                    <?php if (!empty($teacher['documents'])): ?>
                        <div class="documents-grid">
                            <?php foreach ($teacher['documents'] as $doc): 
                                $file_ext = strtolower(pathinfo($doc['document_name'], PATHINFO_EXTENSION));
                                $icon_class = 'pdf';
                                if (in_array($file_ext, ['doc', 'docx'])) {
                                    $icon_class = 'doc';
                                } elseif (in_array($file_ext, ['png', 'jpg', 'jpeg'])) {
                                    $icon_class = 'img';
                                }
                            ?>
                                <div class="document-item">
                                    <div class="document-header">
                                        <div class="document-icon <?php echo $icon_class; ?>">
                                            <?php if ($icon_class === 'pdf'): ?>
                                                <i class="fas fa-file-pdf"></i>
                                            <?php elseif ($icon_class === 'doc'): ?>
                                                <i class="fas fa-file-word"></i>
                                            <?php else: ?>
                                                <i class="fas fa-file-image"></i>
                                            <?php endif; ?>
                                        </div>
                                        <div class="document-info">
                                            <div class="document-name">
                                                <?php echo htmlspecialchars($doc['document_name']); ?>
                                            </div>
                                            <div class="document-date">
                                                <i class="fas fa-calendar-alt"></i>
                                                <?php echo date('M j, Y g:i A', strtotime($doc['uploaded_at'])); ?>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="document-actions">
                                        <a href="<?php echo htmlspecialchars($doc['document_path']); ?>" 
                                           target="_blank" 
                                           class="btn btn-view">
                                            <i class="fas fa-eye"></i> View
                                        </a>
                                        <button type="button" class="btn btn-delete" style="width: 100%;"
                                                onclick="deleteDoc(<?php echo $doc['document_id']; ?>, this.closest('.document-item'))">
                                            <i class="fas fa-trash"></i> Delete
                                        </button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-folder-open"></i>
                            <h4>No Documents Uploaded</h4>
                            <p>This teacher has not uploaded any documents yet.</p>
                        </div>
                    <?php endif; ?>

                    <div class="upload-section">
                        <div class="section-title" style="margin-bottom: 1rem; border-bottom: none; padding-bottom: 0;">
                            <i class="fas fa-cloud-upload-alt"></i>
                            Upload New Document
                        </div>
                        <form method="POST" enctype="multipart/form-data" class="upload-form">
                            <input type="hidden" name="action" value="upload">
                            <input type="hidden" name="teacher_id" value="<?php echo $teacher_id; ?>">
                            
                            <div class="file-input-wrapper">
                                <label for="document_<?php echo $teacher_id; ?>" class="file-input-label">
                                    <i class="fas fa-file-upload"></i>
                                    <span>Choose File to Upload</span>
                                </label>
                                <input type="file" 
                                       class="form-control" 
                                       id="document_<?php echo $teacher_id; ?>" 
                                       name="document" 
                                       required
                                       accept=".pdf,.doc,.docx,.png,.jpg,.jpeg"
                                       onchange="displayFileName(this, '<?php echo $teacher_id; ?>')">
                                <div class="file-name-display" id="file-name-<?php echo $teacher_id; ?>"></div>
                            </div>
                            
                            <button type="submit" class="btn btn-upload">
                                <i class="fas fa-upload"></i> Upload Document
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- Font Awesome for icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<script>
    function displayFileName(input, teacherId) {
        const fileNameDisplay = document.getElementById('file-name-' + teacherId);
        if (input.files && input.files[0]) {
            fileNameDisplay.textContent = 'Selected: ' + input.files[0].name;
            fileNameDisplay.classList.add('show');
        } else {
            fileNameDisplay.classList.remove('show');
        }
    }

    // Auto-hide alerts after 5 seconds
    document.addEventListener('DOMContentLoaded', function() {
        const alerts = document.querySelectorAll('.alert');
        alerts.forEach(function(alert) {
            setTimeout(function() {
                alert.style.transition = 'opacity 0.5s ease';
                alert.style.opacity = '0';
                setTimeout(function() {
                    alert.style.display = 'none';
                }, 500);
            }, 5000);
        });
    });

function deleteDoc(docId, card) {
    if (!confirm('Are you sure you want to delete this document? This action cannot be undone.')) return;

    const formData = new FormData();
    formData.append('action', 'delete');
    formData.append('document_id', docId);

    fetch('teachers_files.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(data => {
            if (data.success && card) {
                card.style.transition = 'all 0.3s ease';
                card.style.opacity = '0';
                card.style.transform = 'scale(0.9)';
                setTimeout(() => card.remove(), 300);
            }
        });
}
</script>

<?php include 'footer.php'; ?>

