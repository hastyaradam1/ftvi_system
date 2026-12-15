<?php

// Show all errors
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Database connection
require_once 'db_connection.php';

// Extract numeric student ID from something like "FTVI499"
$raw_id = $_GET['id'] ?? '';
$student_id = intval(preg_replace('/\D/', '', $raw_id));

if ($student_id === 0) {
    die("<div style='padding:2rem; font-family:sans-serif; color:red;'>Invalid student ID</div>");
}

// JOIN students with department to get department name
$sql = "
    SELECT s.*, d.department_name 
    FROM students s
    LEFT JOIN department d ON s.department_id = d.department_id
    WHERE s.student_id = ?
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
$student = $result->fetch_assoc();

if (!$student) {
    die("<div style='padding:2rem; font-family:sans-serif; color:red;'>Student not found.</div>");
}

// Define base directory for uploads (relative to this script)
$upload_dir = __DIR__ . '/uploads/students/';

// Check for image with multiple extensions
$photo_extensions = ['jpg', 'jpeg', 'png', 'gif', 'JPG', 'JPEG', 'PNG', 'GIF'];
$photo_path = null;
$photo_url = null;

foreach ($photo_extensions as $ext) {
    $file_path = $upload_dir . $student_id . '.' . $ext;
    if (file_exists($file_path)) {
        $photo_path = $file_path;
        // Use relative URL path for web access
        $photo_url = '/uploads/students/' . $student_id . '.' . $ext . '?v=' . filemtime($file_path);
        break;
    }
}

// Debug: Uncomment the lines below to see what's happening
// Remove or comment them out after debugging
$debug_mode = false; // Set to true to enable debug output

if ($debug_mode) {
    echo "<!-- Debug: Student ID: $student_id -->";
    echo "<!-- Debug: Upload dir: $upload_dir -->";
    echo "<!-- Debug: Upload dir exists: " . (is_dir($upload_dir) ? 'Yes' : 'No') . " -->";
    echo "<!-- Debug: Photo path: " . ($photo_path ?? 'Not found') . " -->";
    echo "<!-- Debug: Photo URL: " . ($photo_url ?? 'Not found') . " -->";
    echo "<!-- Debug: Files in directory: " . (is_dir($upload_dir) ? implode(', ', scandir($upload_dir)) : 'Directory not found') . " -->";
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($student['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?> - Student Profile</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: #f5f7fa;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Helvetica Neue', Arial, sans-serif;
            color: #2c3e50;
            line-height: 1.6;
            min-height: 100vh;
        }

        .container-main {
            max-width: 1200px;
            margin: 0 auto;
            padding: 2rem 1rem;
        }

        .profile-header {
            background: #ffffff;
            border: 1px solid #e1e8ed;
            border-radius: 8px;
            padding: 2rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .header-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 1.5rem;
            padding-bottom: 1.5rem;
            border-bottom: 2px solid #3498db;
        }

        .header-title {
            font-size: 1.75rem;
            font-weight: 600;
            color: #2c3e50;
            margin: 0;
        }

        .header-title i {
            color: #3498db;
            margin-right: 0.5rem;
        }

        .student-id {
            background: #ecf0f1;
            padding: 0.5rem 1rem;
            border-radius: 4px;
            font-family: 'Courier New', monospace;
            font-weight: 600;
            color: #7f8c8d;
            font-size: 0.9rem;
        }

        .profile-content {
            display: flex;
            gap: 2rem;
            align-items: flex-start;
        }

        .profile-photo-section {
            flex-shrink: 0;
        }

        .profile-photo {
            width: 180px;
            height: 220px;
            border: 2px solid #bdc3c7;
            border-radius: 4px;
            object-fit: cover;
            background: #ffffff;
            display: block;
        }

        .profile-photo-placeholder {
            width: 180px;
            height: 220px;
            border: 2px solid #bdc3c7;
            border-radius: 4px;
            background: #ecf0f1;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #95a5a6;
            font-size: 3rem;
        }

        .profile-info {
            flex: 1;
        }

        .student-name {
            font-size: 2rem;
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 0.5rem;
        }

        .student-department {
            font-size: 1.1rem;
            color: #7f8c8d;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 1rem;
            margin-top: 1rem;
        }

        .info-item {
            display: flex;
            flex-direction: column;
        }

        .info-label {
            font-size: 0.85rem;
            color: #7f8c8d;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 0.25rem;
            font-weight: 600;
        }

        .info-value {
            font-size: 1rem;
            color: #2c3e50;
            font-weight: 500;
        }

        .section {
            background: #ffffff;
            border: 1px solid #e1e8ed;
            border-radius: 8px;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .section-title {
            font-size: 1.25rem;
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 1.5rem;
            padding-bottom: 0.75rem;
            border-bottom: 2px solid #3498db;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .section-title i {
            color: #3498db;
        }

        .data-table {
            width: 100%;
        }

        .data-row {
            display: grid;
            grid-template-columns: 200px 1fr;
            padding: 1rem 0;
            border-bottom: 1px solid #ecf0f1;
        }

        .data-row:last-child {
            border-bottom: none;
        }

        .data-label {
            font-weight: 600;
            color: #34495e;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .data-label i {
            color: #3498db;
            width: 20px;
        }

        .data-value {
            color: #2c3e50;
        }

        .status-badge {
            display: inline-block;
            padding: 0.4rem 0.8rem;
            border-radius: 4px;
            font-size: 0.85rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .badge-danger {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .badge-info {
            background: #d1ecf1;
            color: #0c5460;
            border: 1px solid #bee5eb;
        }

        .badge-primary {
            background: #d6eaf8;
            color: #1b4f72;
            border: 1px solid #aed6f1;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 1rem;
        }

        .stat-card {
            background: #f8f9fa;
            border: 1px solid #e1e8ed;
            border-radius: 6px;
            padding: 1.25rem;
            text-align: center;
        }

        .stat-label {
            font-size: 0.8rem;
            color: #7f8c8d;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 0.5rem;
            font-weight: 600;
        }

        .stat-value {
            font-size: 1.5rem;
            font-weight: 700;
            color: #2c3e50;
            font-family: 'Courier New', monospace;
        }

        footer {
            background: #2c3e50;
            color: #ecf0f1;
            text-align: center;
            padding: 1.5rem;
            margin-top: 3rem;
            font-size: 0.9rem;
        }

        @media (max-width: 768px) {
            .profile-content {
                flex-direction: column;
            }

            .profile-photo-section {
                align-self: center;
            }

            .data-row {
                grid-template-columns: 1fr;
                gap: 0.5rem;
            }

            .info-grid {
                grid-template-columns: 1fr;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .header-top {
                flex-direction: column;
                align-items: flex-start;
                gap: 1rem;
            }
        }
    </style>
</head>
<body>

<div class="container-main">
    <!-- Header Section -->
    <div class="profile-header">
        <div class="header-top">
            <h1 class="header-title">
                <i class="bi bi-person-badge"></i> Student Profile
            </h1>
            <div class="student-id">ID: <?php echo htmlspecialchars($student_id ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        
        <div class="profile-content">
            <div class="profile-photo-section">
                <?php if ($photo_path && $photo_url): ?>
                    <img src="<?php echo htmlspecialchars($photo_url ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                         alt="Profile Photo" 
                         class="profile-photo" 
                         onerror="this.onerror=null; this.style.display='none'; this.nextElementSibling.style.display='flex';">
                    <div class="profile-photo-placeholder" style="display: none;">
                        <i class="bi bi-person"></i>
                    </div>
                <?php else: ?>
                    <div class="profile-photo-placeholder">
                        <i class="bi bi-person"></i>
                    </div>
                <?php endif; ?>
            </div>
            
            <div class="profile-info">
                <h2 class="student-name"><?php echo htmlspecialchars($student['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></h2>
                <div class="student-department">
                    <i class="bi bi-building"></i>
                    <?php echo htmlspecialchars($student['department_name'] ?? 'Department Not Specified', ENT_QUOTES, 'UTF-8'); ?>
                </div>
                
                <div class="info-grid">
                    <div class="info-item">
                        <span class="info-label">Student ID</span>
                        <span class="info-value"><?php echo htmlspecialchars($student_id ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">Academic Year</span>
                        <span class="info-value"><?php echo htmlspecialchars($student['year'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">Grade</span>
                        <span class="info-value">
                            <span class="status-badge badge-info"><?php echo htmlspecialchars($student['grade'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                        </span>
                    </div>
                    <div class="info-item">
                        <span class="info-label">Status</span>
                        <span class="info-value">
                            <?php if ($student['profile_accepted']): ?>
                                <span class="status-badge badge-success">Accepted</span>
                            <?php else: ?>
                                <span class="status-badge badge-danger">Pending</span>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Personal Information Section -->
    <div class="section">
        <h3 class="section-title">
            <i class="bi bi-person"></i> Personal Information
        </h3>
        <div class="data-table">
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-person-fill"></i> Full Name
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['full_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-calendar-event"></i> Date of Birth
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['date_of_birth'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-gender-ambiguous"></i> Gender
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['gender'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-telephone"></i> Phone Number
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['phone_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-geo-alt"></i> Address
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-heart"></i> Blood Type
                </div>
                <div class="data-value">
                    <span class="status-badge badge-danger"><?php echo htmlspecialchars($student['blood_type'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Academic Information Section -->
    <div class="section">
        <h3 class="section-title">
            <i class="bi bi-mortarboard"></i> Academic Information
        </h3>
        <div class="data-table">
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-building"></i> Department
                </div>
                <div class="data-value">
                    <span class="status-badge badge-primary"><?php echo htmlspecialchars($student['department_name'] ?? 'Not Specified', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-school"></i> Last Graduated From
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['last_graduated_place'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-calendar-check"></i> Graduation Year
                </div>
                <div class="data-value"><?php echo htmlspecialchars($student['last_graduated_years'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-award"></i> Grade
                </div>
                <div class="data-value">
                    <span class="status-badge badge-info"><?php echo htmlspecialchars($student['grade'] ?? '', ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-cash-coin"></i> Finance Status
                </div>
                <div class="data-value">
                    <?php if ($student['finance_check']): ?>
                        <span class="status-badge badge-success">Paid</span>
                    <?php else: ?>
                        <span class="status-badge badge-danger">Not Paid</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="data-row">
                <div class="data-label">
                    <i class="bi bi-check2-square"></i> Profile Status
                </div>
                <div class="data-value">
                    <?php if ($student['profile_accepted']): ?>
                        <span class="status-badge badge-success">Accepted</span>
                    <?php else: ?>
                        <span class="status-badge badge-danger">Pending Approval</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Academic Details Section -->
    <div class="section">
        <h3 class="section-title">
            <i class="bi bi-clipboard-data"></i> Academic Details
        </h3>
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-label">
                    <i class="bi bi-calendar-year"></i> Academic Year
                </div>
                <div class="stat-value"><?php echo htmlspecialchars($student['year'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <i class="bi bi-file-earmark-check"></i> Certificate
                </div>
                <div class="stat-value"><?php echo $student['show_certificate'] ? 'Shown' : 'Hidden'; ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <i class="bi bi-book"></i> Theory Group
                </div>
                <div class="stat-value"><?php echo htmlspecialchars($student['theory_group'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">
                    <i class="bi bi-laptop"></i> Practice Group
                </div>
                <div class="stat-value"><?php echo htmlspecialchars($student['practice_group'] ?? '', ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
        </div>
    </div>
</div>

<footer>
    <small>Copyright © 2025, designed & developed by Hakar</small>
</footer>

</body>
</html>

