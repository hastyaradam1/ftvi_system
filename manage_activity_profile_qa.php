<?php

session_start();

// Set timezone to Asia/Baghdad
date_default_timezone_set('Asia/Baghdad');

require_once 'db_connection.php';

require_once 'phpqrcode/qrlib.php';



// Handle QR code validation (public access, no login required)

if (isset($_GET['validate_qr']) || isset($_GET['id'])) {

    $profile_id = null;

    if (isset($_GET['id'])) {

        $profile_id = intval($_GET['id']);

    } elseif (isset($_GET['qr'])) {

        $qr_text = trim($_GET['qr']);

        if (preg_match('/^QA-(\d+)$/', $qr_text, $matches)) {

            $profile_id = intval($matches[1]);

        }

    }



    if (!$profile_id || $profile_id <= 0) {

        $error_message = 'Invalid QR code format';

        $is_valid = false;

        // Output validation HTML inline

        ?>

        <!DOCTYPE html>

        <html lang="en">

        <head>

            <meta charset="UTF-8">

            <meta name="viewport" content="width=device-width, initial-scale=1.0">

            <title>QR Code Validation</title>

            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

            <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">

            <style>

                :root {

                    --danger-gradient: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);

                }

                body {

                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

                    min-height: 100vh;

                    display: flex;

                    align-items: center;

                    justify-content: center;

                    padding: 20px;

                    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;

                }

                .validation-card {

                    background: white;

                    border-radius: 20px;

                    box-shadow: 0 20px 60px rgba(0,0,0,0.3);

                    max-width: 500px;

                    width: 100%;

                    overflow: hidden;

                }

                .validation-header {

                    padding: 2rem;

                    text-align: center;

                    color: white;

                    background: var(--danger-gradient);

                }

                .validation-icon {

                    font-size: 4rem;

                    margin-bottom: 1rem;

                }

                .validation-body {

                    padding: 2rem;

                }

                .status-message {

                    font-size: 1.25rem;

                    font-weight: 600;

                    text-align: center;

                }

            </style>

        </head>

        <body>

            <div class="validation-card">

                <div class="validation-header">

                    <div class="validation-icon">

                        <i class="bi bi-x-circle-fill"></i>

                    </div>

                    <h2 class="mb-0">QR Code Invalid</h2>

                </div>

                <div class="validation-body">

                    <div class="status-message text-danger">

                        <i class="bi bi-x-circle me-2"></i><?= htmlspecialchars($error_message) ?>

                    </div>

                </div>

            </div>

        </body>

        </html>

        <?php

        exit();

    }



    // Fetch activity profile from database

    $stmt = $conn->prepare("SELECT activity_profile_id, title, event_date, start_time, end_time, location, type, description FROM qa_activity_profiles WHERE activity_profile_id = ?");

    $stmt->bind_param("i", $profile_id);

    $stmt->execute();

    $result = $stmt->get_result();



    if ($result->num_rows === 0) {

        $stmt->close();

        $error_message = 'Activity profile not found';

        $is_valid = false;

        // Output validation HTML inline

        ?>

        <!DOCTYPE html>

        <html lang="en">

        <head>

            <meta charset="UTF-8">

            <meta name="viewport" content="width=device-width, initial-scale=1.0">

            <title>QR Code Validation</title>

            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

            <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">

            <style>

                :root {

                    --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);

                    --danger-gradient: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);

                    --warning-gradient: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);

                }

                body {

                    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

                    min-height: 100vh;

                    display: flex;

                    align-items: center;

                    justify-content: center;

                    padding: 20px;

                    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;

                }

                .validation-card {

                    background: white;

                    border-radius: 20px;

                    box-shadow: 0 20px 60px rgba(0,0,0,0.3);

                    max-width: 500px;

                    width: 100%;

                    overflow: hidden;

                }

                .validation-header {

                    padding: 2rem;

                    text-align: center;

                    color: white;

                    background: var(--danger-gradient);

                }

                .validation-icon {

                    font-size: 4rem;

                    margin-bottom: 1rem;

                    animation: scaleIn 0.5s ease;

                }

                @keyframes scaleIn {

                    from { transform: scale(0); opacity: 0; }

                    to { transform: scale(1); opacity: 1; }

                }

                .validation-body {

                    padding: 2rem;

                }

                .status-message {

                    font-size: 1.25rem;

                    font-weight: 600;

                    margin-bottom: 1.5rem;

                    text-align: center;

                }

            </style>

        </head>

        <body>

            <div class="validation-card">

                <div class="validation-header">

                    <div class="validation-icon">

                        <i class="bi bi-x-circle-fill"></i>

                    </div>

                    <h2 class="mb-0">QR Code Invalid</h2>

                </div>

                <div class="validation-body">

                    <div class="status-message text-danger">

                        <i class="bi bi-x-circle me-2"></i><?= htmlspecialchars($error_message) ?>

                    </div>

                </div>

            </div>

        </body>

        </html>

        <?php

        exit();

    }



    $activity = $result->fetch_assoc();

    $stmt->close();



    // Get current date and time

    $current_date = date('Y-m-d');

    $current_time = date('H:i:s');

    $current_datetime = date('Y-m-d H:i:s');



    // Check if current date matches event date

    if ($current_date !== $activity['event_date']) {

        $error_message = 'QR code is not valid for today. Activity date: ' . date('F j, Y', strtotime($activity['event_date']));

        $is_valid = false;

    } else {

        // Check if current time is within the activity time window

        $event_date = $activity['event_date'];

        $start_datetime = $event_date . ' ' . $activity['start_time'];

        $end_datetime = $event_date . ' ' . $activity['end_time'];

        $current_timestamp = strtotime($current_datetime);

        $start_timestamp = strtotime($start_datetime);

        $end_timestamp = strtotime($end_datetime);



        // Check if current time is before start time

        if ($current_timestamp < $start_timestamp) {

            $error_message = 'QR code is not active yet. Activity starts at ' . substr($activity['start_time'], 0, 5);

            $is_valid = false;

        } elseif ($current_timestamp > $end_timestamp) {

            $error_message = 'QR code has expired. Activity ended at ' . substr($activity['end_time'], 0, 5);

            $is_valid = false;

        } else {

            $is_valid = true;

        }

    }



    // Output validation HTML inline

    ?>

    <!DOCTYPE html>

    <html lang="en">

    <head>

        <meta charset="UTF-8">

        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>QR Code Validation</title>

        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">

        <style>

            :root {

                --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);

                --danger-gradient: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);

                --warning-gradient: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);

            }

            body {

                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

                min-height: 100vh;

                display: flex;

                align-items: center;

                justify-content: center;

                padding: 20px;

                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;

            }

            .validation-card {

                background: white;

                border-radius: 20px;

                box-shadow: 0 20px 60px rgba(0,0,0,0.3);

                max-width: 500px;

                width: 100%;

                overflow: hidden;

            }

            .validation-header {

                padding: 2rem;

                text-align: center;

                color: white;

            }

            .validation-header.success {

                background: var(--success-gradient);

            }

            .validation-header.error {

                background: var(--danger-gradient);

            }

            .validation-icon {

                font-size: 4rem;

                margin-bottom: 1rem;

                animation: scaleIn 0.5s ease;

            }

            @keyframes scaleIn {

                from { transform: scale(0); opacity: 0; }

                to { transform: scale(1); opacity: 1; }

            }

            .validation-body {

                padding: 2rem;

            }

            .status-message {

                font-size: 1.25rem;

                font-weight: 600;

                margin-bottom: 1.5rem;

                text-align: center;

            }

            .activity-info {

                background: #f8f9fa;

                border-radius: 12px;

                padding: 1.5rem;

                margin-top: 1.5rem;

            }

            .info-item {

                display: flex;

                justify-content: space-between;

                padding: 0.75rem 0;

                border-bottom: 1px solid #e9ecef;

            }

            .info-item:last-child {

                border-bottom: none;

            }

            .info-label {

                font-weight: 600;

                color: #6c757d;

            }

            .info-value {

                color: #2c3e50;

                font-weight: 500;

            }

            .time-badge {

                display: inline-block;

                padding: 0.5rem 1rem;

                border-radius: 8px;

                font-weight: 600;

                font-size: 0.9rem;

            }

            .time-badge.current {

                background: var(--success-gradient);

                color: white;

            }

            .time-badge.expired {

                background: var(--danger-gradient);

                color: white;

            }

        </style>

    </head>

    <body>

        <div class="validation-card">

            <div class="validation-header <?= $is_valid ? 'success' : 'error' ?>">

                <div class="validation-icon">

                    <?php if ($is_valid): ?>

                        <i class="bi bi-check-circle-fill"></i>

                    <?php else: ?>

                        <i class="bi bi-x-circle-fill"></i>

                    <?php endif; ?>

                </div>

                <h2 class="mb-0">

                    <?php if ($is_valid): ?>

                        QR Code Valid

                    <?php else: ?>

                        QR Code Invalid

                    <?php endif; ?>

                </h2>

            </div>

            <div class="validation-body">

                <div class="status-message <?= $is_valid ? 'text-success' : 'text-danger' ?>">

                    <?php if ($is_valid): ?>

                        <i class="bi bi-check-circle me-2"></i>This QR code is active and valid

                    <?php else: ?>

                        <i class="bi bi-x-circle me-2"></i><?= isset($error_message) ? htmlspecialchars($error_message) : 'QR code is not valid' ?>

                    <?php endif; ?>

                </div>

                <?php if (isset($activity)): ?>

                    <div class="activity-info">

                        <h5 class="mb-3" style="color: #2c3e50; font-weight: 700;">

                            <i class="bi bi-info-circle me-2"></i>Activity Details

                        </h5>

                        <div class="info-item">

                            <span class="info-label">Title:</span>

                            <span class="info-value"><?= htmlspecialchars($activity['title']) ?></span>

                        </div>

                        <div class="info-item">

                            <span class="info-label">Type:</span>

                            <span class="info-value"><?= htmlspecialchars($activity['type']) ?></span>

                        </div>

                        <div class="info-item">

                            <span class="info-label">Date:</span>

                            <span class="info-value"><?= date('F j, Y', strtotime($activity['event_date'])) ?></span>

                        </div>

                        <div class="info-item">

                            <span class="info-label">Time:</span>

                            <span class="info-value">

                                <?= substr($activity['start_time'], 0, 5) ?> - <?= substr($activity['end_time'], 0, 5) ?>

                            </span>

                        </div>

                        <div class="info-item">

                            <span class="info-label">Current Time:</span>

                            <span class="info-value">

                                <span class="time-badge <?= $is_valid ? 'current' : 'expired' ?>">

                                    <?= substr($current_time, 0, 5) ?>

                                </span>

                            </span>

                        </div>

                        <?php if ($activity['location']): ?>

                            <div class="info-item">

                                <span class="info-label">Location:</span>

                                <span class="info-value"><?= htmlspecialchars($activity['location']) ?></span>

                            </div>

                        <?php endif; ?>

                        <?php if ($is_valid): ?>

                            <div class="info-item">

                                <span class="info-label">Valid Until:</span>

                                <span class="info-value">

                                    <span class="time-badge current">

                                        <?= substr($activity['end_time'], 0, 5) ?>

                                    </span>

                                </span>

                            </div>

                        <?php endif; ?>

                    </div>

                <?php endif; ?>

            </div>

        </div>

    </body>

    </html>

    <?php

    exit();

}



// Continue with normal page access (requires login)

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {

    header("Location: index.php");

    exit();

}



// Ensure qrcodes directory exists (using absolute path)

$qrcodes_dir = __DIR__ . '/qrcodes';

if (!is_dir($qrcodes_dir)) {

    mkdir($qrcodes_dir, 0777, true);

}



// Academic year selection (expects format YYYY-YYYY)

$selected_year = isset($_GET['year']) ? trim($_GET['year']) : '';

if (!preg_match('/^(\d{4})-(\d{4})$/', $selected_year)) {

    $selected_year = '';

}



// Function to generate QR code with proper error handling

function generateQRCode($profile_id, $qrcodes_dir) {

    $qr_filename = "qa_profile_$profile_id.png";

    $qr_file_absolute = $qrcodes_dir . '/' . $qr_filename;

    $qr_file_web = "qrcodes/$qr_filename";

    

    // Check if QR code already exists

    if (file_exists($qr_file_absolute)) {

        return $qr_file_web;

    }

    

    // Generate QR code with full URL for mobile camera scanning
    // Format: https://re.ftvi.edu.iq/qa_guest_registration.php?code=QA-{profile_id}
    // This page will detect if user is logged-in teacher and redirect to teacher scan
    // Or show guest registration form if accessed from mobile camera
    
    // Use the correct base URL
    $base_url = "https://re.ftvi.edu.iq";
    
    // Generate URL for QR code pointing directly to guest registration
    // It will auto-redirect teachers to qa_participation_scan.php
    $qr_text = $base_url . "/qa_guest_registration.php?code=QA-" . $profile_id;

    

    try {

        // Suppress deprecation warnings from phpqrcode library (PHP 8.0+ compatibility issue)

        $old_error_reporting = error_reporting(E_ALL & ~E_DEPRECATED);

        QRcode::png($qr_text, $qr_file_absolute, QR_ECLEVEL_L, 4);

        error_reporting($old_error_reporting);

        
        // Verify the file was created

        if (file_exists($qr_file_absolute)) {

            return $qr_file_web;    

        } else {

            error_log("Failed to generate QR code for profile ID: $profile_id");

            return false;

        }

    } catch (Exception $e) {

        error_log("Error generating QR code for profile ID $profile_id: " . $e->getMessage());

        error_reporting($old_error_reporting);

        return false;

    }

}



// Add new QA profile

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_profile'])) {

    $type = trim($_POST['type']);

    $title = trim($_POST['title']);

    $description = trim($_POST['description']);

    $location = trim($_POST['location']);

    $event_date = $_POST['event_date'];

    $start_time = $_POST['start_time'];

    $end_time = $_POST['end_time'];

    $academic_year = $_POST['academic_year'];

    $presenter = trim($_POST['presenter']);



    $stmt = $conn->prepare("INSERT INTO qa_activity_profiles (type, title, description, location, event_date, start_time, end_time, academic_year, presenter) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $stmt->bind_param("sssssssss", $type, $title, $description, $location, $event_date, $start_time, $end_time, $academic_year, $presenter);

    $stmt->execute();

    $last_id = $stmt->insert_id;

    $stmt->close();



    // Generate QR code with validation URL

    $qr_result = generateQRCode($last_id, $qrcodes_dir);

    if (!$qr_result) {

        // Log error but don't stop the process

        error_log("Warning: QR code generation failed for new profile ID: $last_id");

    }



    $redirect_url = "manage_activity_profile_qa.php";

    if ($selected_year) {

        $redirect_url .= "?year=" . urlencode($selected_year);

    }

    header("Location: " . $redirect_url);

    exit();

}



// Delete profile

if (isset($_GET['delete_id'])) {

    $delete_id = intval($_GET['delete_id']);

    $conn->query("DELETE FROM qa_activity_profiles WHERE activity_profile_id = $delete_id");

    $qr_path = $qrcodes_dir . "/qa_profile_$delete_id.png";

    if (file_exists($qr_path)) {

        unlink($qr_path);

    }

    

    $redirect_url = "manage_activity_profile_qa.php";

    if ($selected_year) {

        $redirect_url .= "?year=" . urlencode($selected_year);

    }

    header("Location: " . $redirect_url);

    exit();

}



// Get available academic years from database

$years_query = "SELECT DISTINCT academic_year FROM qa_activity_profiles WHERE academic_year IS NOT NULL AND academic_year != '' ORDER BY academic_year DESC";

$years_result = $conn->query($years_query);

$available_years = [];

if ($years_result) {

    while ($yr = $years_result->fetch_assoc()) {

        $available_years[] = $yr['academic_year'];

    }

}



// Get available activity types from database

$types_query = "SELECT type_id, type_name, default_points FROM qa_activity_types ORDER BY type_name ASC";

$types_result = $conn->query($types_query);

$available_types = [];

if ($types_result) {

    while ($type = $types_result->fetch_assoc()) {

        $available_types[] = $type;

    }

}



include 'header.php';

include 'navbar.php';

?>



<!-- DataTables CSS -->

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">

<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">

<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">

<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">



<style>

    :root {

        --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);

        --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);

        --warning-gradient: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);

        --info-gradient: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);

        --dark-gradient: linear-gradient(135deg, #2c3e50 0%, #34495e 100%);

        --science-blue: linear-gradient(135deg, #1e3c72 0%, #2a5298 100%);

        --science-teal: linear-gradient(135deg, #134e5e 0%, #71b280 100%);

    }



    body {

        background: linear-gradient(to bottom, #f8f9fa 0%, #e9ecef 50%, #f0f4f8 100%);

        min-height: 100vh;

        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;

    }



    .page-header {

        background: var(--science-blue);

        border-radius: 15px;

        padding: 1.5rem 2rem;

        margin-bottom: 2rem;

        box-shadow: 0 10px 30px rgba(30, 60, 114, 0.3);

        color: white;

        position: relative;

        overflow: hidden;

    }



    .page-header::before {

        content: '';

        position: absolute;

        top: -50%;

        right: -10%;

        width: 300px;

        height: 300px;

        background: rgba(255, 255, 255, 0.1);

        border-radius: 50%;

        animation: pulse 4s ease-in-out infinite;

    }



    .page-header::after {

        content: '';

        position: absolute;

        bottom: -30%;

        left: -5%;

        width: 200px;

        height: 200px;

        background: rgba(255, 255, 255, 0.05);

        border-radius: 50%;

    }



    @keyframes pulse {

        0%, 100% { transform: scale(1); opacity: 0.5; }

        50% { transform: scale(1.1); opacity: 0.3; }

    }



    .page-header h3 {

        color: white;

        font-weight: 700;

        margin: 0;

        text-shadow: 0 2px 10px rgba(0,0,0,0.3);

        position: relative;

        z-index: 1;

        font-size: 1.75rem;

    }



    .filter-box {

        background: rgba(255, 255, 255, 0.15);

        backdrop-filter: blur(10px);

        border-radius: 10px;

        padding: 1rem;

        border: 1px solid rgba(255, 255, 255, 0.2);

        position: relative;

        z-index: 1;

    }



    .form-card {

        background: white;

        border-radius: 15px;

        box-shadow: 0 5px 20px rgba(0,0,0,0.08);

        border: none;

        overflow: hidden;

        margin-bottom: 2rem;

        transition: all 0.3s ease;

    }



    .form-card:hover {

        box-shadow: 0 10px 30px rgba(0,0,0,0.12);

        transform: translateY(-2px);

    }



    .form-card .card-header {

        background: var(--primary-gradient);

        color: white;

        border: none;

        padding: 1.25rem 1.5rem;

        font-weight: 700;

        font-size: 1.1rem;

        text-transform: uppercase;

        letter-spacing: 0.5px;

    }



    .form-card .card-body {

        padding: 1.5rem;

    }



    .form-label {

        font-weight: 600;

        color: #2c3e50;

        margin-bottom: 0.5rem;

        font-size: 0.9rem;

    }



    .form-control, .form-select {

        border-radius: 10px;

        border: 2px solid #e0e0e0;

        transition: all 0.3s ease;

        font-weight: 500;

        padding: 0.75rem 1rem;

    }



    .form-control:focus, .form-select:focus {

        border-color: #667eea;

        box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);

        outline: none;

    }



    .btn-success {

        background: var(--success-gradient);

        border: none;

        color: white;

        font-weight: 600;

        padding: 0.75rem 2rem;

        border-radius: 10px;

        transition: all 0.3s ease;

        box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);

    }



    .btn-success:hover {

        transform: translateY(-2px);

        box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);

        color: white;

    }



    .table-container {

        background: white;

        border-radius: 15px;

        padding: 1.5rem;

        box-shadow: 0 5px 20px rgba(0,0,0,0.08);

        overflow: hidden;

        border: 1px solid rgba(0,0,0,0.05);

    }



    #profilesTable {

        border-radius: 15px;

        overflow: hidden;

    }



    #profilesTable thead {

        background: var(--dark-gradient);

        color: white;

    }



    #profilesTable thead th {

        border: none;

        padding: 1rem;

        font-weight: 600;

        text-transform: uppercase;

        font-size: 0.85rem;

        letter-spacing: 0.5px;

    }



    #profilesTable tbody tr {

        transition: all 0.2s ease;

        border-bottom: 1px solid #f0f0f0;

    }



    #profilesTable tbody tr:hover {

        background: linear-gradient(to right, #f8f9ff 0%, #ffffff 100%);

        transform: scale(1.01);

        box-shadow: 0 4px 12px rgba(0,0,0,0.08);

    }



    #profilesTable tbody td {

        padding: 1rem;

        vertical-align: middle;

    }



    .btn-sm {

        border-radius: 8px;

        font-weight: 600;

        padding: 0.5rem 1rem;

        transition: all 0.3s ease;

        border: none;

        box-shadow: 0 3px 8px rgba(0,0,0,0.1);

    }



    .btn-warning {

        background: var(--warning-gradient);

        color: white;

    }



    .btn-danger {

        background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);

        color: white;

    }



    .btn-warning:hover, .btn-danger:hover {

        transform: translateY(-2px);

        box-shadow: 0 5px 15px rgba(0,0,0,0.2);

        color: white;

    }



    .badge {

        padding: 0.5rem 0.75rem;

        font-weight: 600;

        border-radius: 8px;

        font-size: 0.85rem;

        box-shadow: 0 2px 8px rgba(0,0,0,0.15);

    }



    .qr-code-img {

        border-radius: 8px;

        box-shadow: 0 3px 10px rgba(0,0,0,0.15);

        transition: all 0.3s ease;

    }



    .qr-code-img:hover {

        transform: scale(1.1);

        box-shadow: 0 5px 20px rgba(0,0,0,0.25);

    }



    .dt-buttons .btn {

        border-radius: 8px;

        margin-right: 0.5rem;

        margin-bottom: 0.5rem;

        font-weight: 500;

        transition: all 0.3s ease;

    }



    .dt-buttons .btn:hover {

        transform: translateY(-2px);

        box-shadow: 0 5px 15px rgba(0,0,0,0.2);

    }



    .dataTables_wrapper .dataTables_filter input {

        border-radius: 10px;

        border: 2px solid #e0e0e0;

        padding: 0.5rem 1rem;

        transition: all 0.3s ease;

    }



    .dataTables_wrapper .dataTables_filter input:focus {

        border-color: #667eea;

        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);

        outline: none;

    }



    .alert-info {

        background: var(--info-gradient);

        border: none;

        border-radius: 12px;

        color: white;

        box-shadow: 0 5px 15px rgba(79, 172, 254, 0.3);

    }



    @keyframes fadeInUp {

        from {

            opacity: 0;

            transform: translateY(20px);

        }

        to {

            opacity: 1;

            transform: translateY(0);

        }

    }



    .form-card {

        animation: fadeInUp 0.6s ease forwards;

    }



    .table-container {

        animation: fadeInUp 0.8s ease forwards;

        animation-delay: 0.2s;

        animation-fill-mode: forwards;

        opacity: 0;

    }



    .page-header {

        animation: fadeInDown 0.6s ease forwards;

    }



    @keyframes fadeInDown {

        from {

            opacity: 0;

            transform: translateY(-20px);

        }

        to {

            opacity: 1;

            transform: translateY(0);

        }

    }



    .form-select {

        background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23343a40' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M2 5l6 6 6-6'/%3e%3c/svg%3e");

        background-repeat: no-repeat;

        background-position: right 0.75rem center;

        background-size: 16px 12px;

    }



    @media (max-width: 768px) {

        .page-header h3 {

            font-size: 1.5rem;

        }

        

        .filter-box {

            flex-direction: column;

            gap: 1rem;

        }

    }

</style>



<div class="container-fluid px-4 py-5">

    <div class="page-header">

        <div class="d-flex flex-wrap justify-content-between align-items-center">

            <h3 class="mb-0"><i class="bi bi-clipboard-data me-2"></i>Manage QA Activity Profiles</h3>

            <form method="get" class="filter-box d-flex gap-2 align-items-center flex-wrap">

                <label for="year" class="form-label mb-0 text-white"><i class="bi bi-calendar3 me-1"></i>Academic Year</label>

                <select id="year" name="year" class="form-select" style="min-width: 190px;" onchange="this.form.submit()">

                    <option value="">All Years</option>

                    <?php foreach ($available_years as $year): ?>

                        <option value="<?= htmlspecialchars($year) ?>" <?= $selected_year === $year ? 'selected' : '' ?>>

                            <?= htmlspecialchars($year) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

                <?php if ($selected_year): ?>

                    <a href="manage_activity_profile_qa.php" class="btn btn-light btn-sm" title="Clear filter">

                        <i class="bi bi-x-circle me-1"></i>Reset

                    </a>

                <?php endif; ?>

                <noscript>

                    <button type="submit" class="btn btn-light btn-sm">Apply</button>

                </noscript>

            </form>

        </div>

    </div>



    <!-- Add New Profile -->

    <div class="form-card card mb-4">

        <div class="card-header">

            <i class="bi bi-plus-circle me-2"></i>Add New QA Activity Profile

        </div>

        <div class="card-body">

            <form method="POST">

                <input type="hidden" name="add_profile" value="1">

                <div class="row g-3">

                    <div class="col-md-6">

                        <label class="form-label">

                            <i class="bi bi-tag me-1"></i>Activity Type

                        </label>

                        <select name="type" class="form-select" required>

                            <option value="">-- Select Activity Type --</option>

                            <?php foreach ($available_types as $type): ?>

                                <option value="<?= htmlspecialchars($type['type_name']) ?>">

                                    <?= htmlspecialchars($type['type_name']) ?>

                                    <?php if ($type['default_points']): ?>

                                        (<?= htmlspecialchars($type['default_points']) ?> points)

                                    <?php endif; ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="col-md-6">

                        <label class="form-label">

                            <i class="bi bi-calendar3 me-1"></i>Academic Year

                        </label>

                        <select name="academic_year" class="form-select" required>

                            <option value="">-- Select Academic Year --</option>

                            <option value="2024-2025">2024-2025</option>

                            <option value="2025-2026">2025-2026</option>

                            <option value="2026-2027">2026-2027</option>

                            <option value="2027-2028">2027-2028</option>

                            <option value="2028-2029">2028-2029</option>

                        </select>

                    </div>

                    <div class="col-md-12">

                        <label class="form-label">

                            <i class="bi bi-file-text me-1"></i>Title

                        </label>

                        <input type="text" name="title" class="form-control" required placeholder="Enter activity title">

                    </div>

                    <div class="col-md-12">

                        <label class="form-label">

                            <i class="bi bi-card-text me-1"></i>Description

                        </label>

                        <textarea name="description" class="form-control" rows="3" placeholder="Enter activity description"></textarea>

                    </div>

                    <div class="col-md-6">

                        <label class="form-label">

                            <i class="bi bi-person me-1"></i>Presenter Name

                        </label>

                        <input type="text" name="presenter" class="form-control" placeholder="Enter presenter name">

                    </div>

                    <div class="col-md-6">

                        <label class="form-label">

                            <i class="bi bi-geo-alt me-1"></i>Location

                        </label>

                        <input type="text" name="location" class="form-control" required placeholder="Enter location">

                    </div>

                    <div class="col-md-3">

                        <label class="form-label">

                            <i class="bi bi-calendar-event me-1"></i>Date

                        </label>

                        <input type="date" name="event_date" class="form-control" required>

                    </div>

                    <div class="col-md-3">

                        <label class="form-label">

                            <i class="bi bi-clock me-1"></i>Time

                        </label>

                        <div class="input-group">

                            <input type="time" name="start_time" class="form-control" required>

                            <span class="input-group-text">to</span>

                            <input type="time" name="end_time" class="form-control" required>

                        </div>

                    </div>

                </div>

                <div class="text-end mt-4">

                    <button type="submit" class="btn btn-success">

                        <i class="bi bi-check-circle me-2"></i>Add Activity Profile

                    </button>

                </div>

            </form>

        </div>

    </div>



    <!-- Table of Profiles -->

    <?php 

    $sql = "SELECT * FROM qa_activity_profiles";

    if ($selected_year !== '') {

        $sql .= " WHERE academic_year = ?";

        $sql .= " ORDER BY activity_profile_id DESC";

        $stmt = $conn->prepare($sql);

        $stmt->bind_param("s", $selected_year);

        $stmt->execute();

        $result = $stmt->get_result();

    } else {

        $sql .= " ORDER BY activity_profile_id DESC";

        $result = $conn->query($sql);

    }

    ?>

    <div class="table-container">

        <h4 class="mb-3" style="font-weight: 700; color: #2c3e50; font-size: 1.25rem;">

            <i class="bi bi-table me-2"></i>Activity Profiles

            <?php if ($selected_year): ?>

                <span class="badge bg-info ms-2"><?= htmlspecialchars($selected_year) ?></span>

            <?php endif; ?>

        </h4>

        

        <div class="table-responsive">

            <table class="table table-bordered table-striped w-100" id="profilesTable">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>QR Code</th>

                        <th>Type</th>

                        <th>Title</th>

                        <th>Date</th>

                        <th>Time</th>

                        <th>Location</th>

                        <th>Presenter</th>

                        <th>Academic Year</th>

                        <th>Actions</th>

                    </tr>

                </thead>

                <tbody>

                    <?php 

                    $i = 1; 

                    if ($result && $result->num_rows > 0):

                        while ($row = $result->fetch_assoc()): 

                            $profile_id = $row['activity_profile_id'];

                            // Generate QR code if it doesn't exist

                            $qr_path = generateQRCode($profile_id, $qrcodes_dir);

                            if (!$qr_path) {

                                // If generation failed, use a placeholder or default path

                                $qr_path = "qrcodes/qa_profile_$profile_id.png";

                            }

                    ?>

                        <tr>

                            <td class="fw-bold text-muted"><?= $i++ ?></td>

                            <td>

                                <?php if (file_exists(__DIR__ . '/' . $qr_path)): ?>

                                    <img src="<?= $qr_path ?>" alt="QR" class="qr-code-img" width="60" height="60">

                                <?php else: ?>

                                    <span class="text-danger" title="QR code not generated">

                                        <i class="bi bi-exclamation-triangle"></i>

                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <span class="badge bg-primary"><?= htmlspecialchars($row['type']) ?></span>

                            </td>

                            <td class="fw-semibold"><?= htmlspecialchars($row['title']) ?></td>

                            <td><?= $row['event_date'] ?></td>

                            <td>

                                <i class="bi bi-clock me-1"></i>

                                <?= substr($row['start_time'], 0, 5) ?> - <?= substr($row['end_time'], 0, 5) ?>

                            </td>

                            <td>

                                <i class="bi bi-geo-alt me-1"></i>

                                <?= htmlspecialchars($row['location']) ?>

                            </td>

                            <td>

                                <i class="bi bi-person me-1"></i>

                                <?= !empty($row['presenter']) ? htmlspecialchars($row['presenter']) : '<span class="text-muted">N/A</span>' ?>

                            </td>

                            <td>

                                <span class="badge bg-info"><?= htmlspecialchars($row['academic_year']) ?></span>

                            </td>

                            <td class="text-nowrap">

                                <a href="edit_activity_profile.php?id=<?= $profile_id ?><?= $selected_year ? ('&year=' . urlencode($selected_year)) : '' ?>" 

                                   class="btn btn-warning btn-sm" title="Edit">

                                    <i class="bi bi-pencil me-1"></i>Edit

                                </a>

                                <a href="?delete_id=<?= $profile_id ?><?= $selected_year ? ('&year=' . urlencode($selected_year)) : '' ?>" 

                                   class="btn btn-danger btn-sm" 

                                   onclick="return confirm('Are you sure you want to delete this activity profile?');" 

                                   title="Delete">

                                    <i class="bi bi-trash me-1"></i>Delete

                                </a>

                            </td>

                        </tr>

                    <?php 

                        endwhile;

                    else: 

                    ?>

                        <tr>

                            <td colspan="10" class="text-center py-4 text-muted">

                                <i class="bi bi-inbox me-2"></i>No activity profiles found.

                                <?php if ($selected_year): ?>

                                    <br><small>Try selecting a different academic year or clear the filter.</small>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php 

                    endif;

                    if (isset($stmt)) {

                        $stmt->close();

                    }

                    ?>

                </tbody>

            </table>

        </div>

    </div>



    <?php if ($selected_year): ?>

        <div class="alert alert-info mt-4 py-3 d-flex align-items-center">

            <i class="bi bi-funnel-fill me-2 fs-5"></i>

            <span>Filtered by academic year: <strong class="ms-1"><?= htmlspecialchars($selected_year) ?></strong></span>

        </div>

    <?php endif; ?>

</div>



<!-- Scripts -->

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>



<!-- DataTables Buttons Scripts -->

<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>

<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>



<!-- Initialize DataTable -->

<script>

$(document).ready(function () {

    const selectedYear = <?= json_encode($selected_year) ?>;

    const exportTitle = 'QA Activity Profiles' + (selectedYear ? (' - ' + selectedYear) : '');

    

    $('#profilesTable').DataTable({

        responsive: true,

        ordering: true,

        searching: true,

        paging: true,

        lengthChange: true,

        pageLength: 10,

        dom: 'Bfrtip',

        buttons: [

            { extend: 'copy', className: 'btn btn-light', title: exportTitle },

            { extend: 'csv', className: 'btn btn-light', title: exportTitle },

            { extend: 'excel', className: 'btn btn-light', title: exportTitle },

            { extend: 'pdf', className: 'btn btn-light', title: exportTitle, orientation: 'landscape', pageSize: 'A4' },

            { extend: 'print', className: 'btn btn-light', title: exportTitle }

        ],

        language: {

            search: "Quick search:",

            lengthMenu: "Show _MENU_ rows",

            info: "Showing _START_ to _END_ of _TOTAL_ profiles",

            infoEmpty: "No profiles to show",

            infoFiltered: "(filtered from _MAX_ total profiles)"

        },

        order: [] // Use SQL ordering (most recent first by ID)

    });

});

</script>



<?php include 'footer.php'; ?>

