<?php
// Set timezone to Iraq (Baghdad) - UTC+3
date_default_timezone_set('Asia/Baghdad');

session_start();
require_once 'db_connection.php';

// Check if user is logged in as a teacher (role_id = 3)
// If yes, redirect to teacher scan page
if (isset($_SESSION['user_id']) && isset($_SESSION['role_id']) && $_SESSION['role_id'] == 3) {
    // Teacher is logged in - redirect to teacher scan page
    if (isset($_GET['code'])) {
        header("Location: qa_participation_scan.php?code=" . urlencode($_GET['code']));
    } else {
        header("Location: qa_participation_scan.php");
    }
    exit();
}

// Continue with guest registration for non-logged-in users or non-teachers

// Check if code parameter exists
if (!isset($_GET['code'])) {
    header("Location: index.php");
    exit();
}

$code = $_GET['code'];
if (!preg_match('/^QA\-(\d+)$/', $code, $matches)) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Invalid QR Code</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }
            .alert-container {
                background: white;
                border-radius: 20px;
                box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                max-width: 500px;
                width: 100%;
                overflow: hidden;
                animation: slideIn 0.5s ease;
            }
            @keyframes slideIn {
                from { transform: translateY(-30px); opacity: 0; }
                to { transform: translateY(0); opacity: 1; }
            }
            .alert-header {
                background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
                color: white;
                padding: 2rem;
                text-align: center;
            }
            .alert-icon {
                font-size: 4rem;
                margin-bottom: 1rem;
            }
            .alert-body {
                padding: 2rem;
                text-align: center;
            }
            .alert-title {
                font-size: 1.5rem;
                font-weight: 700;
                color: #2c3e50;
                margin-bottom: 1rem;
            }
            .alert-message {
                font-size: 1.1rem;
                color: #555;
                margin-bottom: 2rem;
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-x-circle-fill"></i></div>
                <h2 style="margin: 0;">Invalid QR Code</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Invalid Format</div>
                <div class="alert-message">The scanned QR code format is not valid. Please scan a valid QR code (e.g., QA-22).</div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

$activity_profile_id = intval($matches[1]);

// Get activity profile details
$activity_stmt = $conn->prepare("SELECT event_date, start_time, end_time, title, location, description FROM qa_activity_profiles WHERE activity_profile_id = ?");
$activity_stmt->bind_param("i", $activity_profile_id);
$activity_stmt->execute();
$activity_result = $activity_stmt->get_result();
$activity_data = $activity_result->fetch_assoc();
$activity_stmt->close();

if (!$activity_data) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Activity Not Found</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }
            .alert-container {
                background: white;
                border-radius: 20px;
                box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                max-width: 500px;
                width: 100%;
                overflow: hidden;
                animation: slideIn 0.5s ease;
            }
            @keyframes slideIn {
                from { transform: translateY(-30px); opacity: 0; }
                to { transform: translateY(0); opacity: 1; }
            }
            .alert-header {
                background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
                color: white;
                padding: 2rem;
                text-align: center;
            }
            .alert-icon {
                font-size: 4rem;
                margin-bottom: 1rem;
            }
            .alert-body {
                padding: 2rem;
                text-align: center;
            }
            .alert-title {
                font-size: 1.5rem;
                font-weight: 700;
                color: #2c3e50;
                margin-bottom: 1rem;
            }
            .alert-message {
                font-size: 1.1rem;
                color: #555;
                margin-bottom: 2rem;
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <h2 style="margin: 0;">Activity Not Found</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Activity Not Available</div>
                <div class="alert-message">The activity you scanned does not exist in the system. Please verify the QR code and try again.</div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

// Check if activity time has passed (same validation as teacher scan)
$current_date = date('Y-m-d');
$current_time = date('H:i:s');
$current_datetime = date('Y-m-d H:i:s');

// Check if current date matches event date
if ($current_date !== $activity_data['event_date']) {
    $event_date_formatted = date('F j, Y', strtotime($activity_data['event_date']));
    $activity_title = htmlspecialchars($activity_data['title']);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Activity Not Scheduled</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }
            .alert-container {
                background: white;
                border-radius: 20px;
                box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                max-width: 500px;
                width: 100%;
                overflow: hidden;
                animation: slideIn 0.5s ease;
            }
            @keyframes slideIn {
                from { transform: translateY(-30px); opacity: 0; }
                to { transform: translateY(0); opacity: 1; }
            }
            .alert-header {
                background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
                color: white;
                padding: 2rem;
                text-align: center;
            }
            .alert-icon {
                font-size: 4rem;
                margin-bottom: 1rem;
            }
            .alert-body {
                padding: 2rem;
                text-align: center;
            }
            .alert-title {
                font-size: 1.5rem;
                font-weight: 700;
                color: #2c3e50;
                margin-bottom: 1rem;
            }
            .alert-message {
                font-size: 1.1rem;
                color: #555;
                margin-bottom: 1.5rem;
                line-height: 1.6;
            }
            .activity-info {
                background: #f8f9fa;
                border-radius: 10px;
                padding: 1rem;
                margin-bottom: 1.5rem;
            }
            .activity-info strong {
                color: #667eea;
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-calendar-x-fill"></i></div>
                <h2 style="margin: 0;">Activity Not Scheduled</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Wrong Date</div>
                <div class="alert-message">This activity is not scheduled for today.</div>
                <div class="activity-info">
                    <strong>Activity:</strong> <?= $activity_title ?><br>
                    <strong>Scheduled Date:</strong> <?= $event_date_formatted ?>
                </div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

// Time validation logic (same as teacher scan)
$event_date = $activity_data['event_date'];
$start_time_raw = trim($activity_data['start_time']);
$end_time_raw = trim($activity_data['end_time']);

$start_time = $start_time_raw;
$end_time = $end_time_raw;
if (strlen($start_time) == 5) {
    $start_time .= ':00';
}
if (strlen($end_time) == 5) {
    $end_time .= ':00';
}

$current_time = trim($current_time);
if (strlen($current_time) == 5) {
    $current_time .= ':00';
}

$start_datetime = $event_date . ' ' . $start_time;
$end_datetime = $event_date . ' ' . $end_time;

$current_timestamp = strtotime($current_datetime);
$start_timestamp = strtotime($start_datetime);
$end_timestamp = strtotime($end_datetime);

if ($current_date === $event_date) {
    $current_time_parts = explode(':', $current_time);
    $start_time_parts = explode(':', $start_time);
    $end_time_parts = explode(':', $end_time);
    
    if (count($current_time_parts) >= 2 && count($start_time_parts) >= 2 && count($end_time_parts) >= 2) {
        $current_hour = intval(trim($current_time_parts[0]));
        $current_min = intval(trim($current_time_parts[1]));
        $current_sec = isset($current_time_parts[2]) ? intval(trim($current_time_parts[2])) : 0;
        
        $start_hour = intval(trim($start_time_parts[0]));
        $start_min = intval(trim($start_time_parts[1]));
        $start_sec = isset($start_time_parts[2]) ? intval(trim($start_time_parts[2])) : 0;
        
        $end_hour = intval(trim($end_time_parts[0]));
        $end_min = intval(trim($end_time_parts[1]));
        $end_sec = isset($end_time_parts[2]) ? intval(trim($end_time_parts[2])) : 0;
        
        if ($current_hour >= 0 && $current_hour <= 23 && 
            $start_hour >= 0 && $start_hour <= 23 && 
            $end_hour >= 0 && $end_hour <= 23) {
            
            $current_total_seconds = $current_hour * 3600 + $current_min * 60 + $current_sec;
            $start_total_seconds = $start_hour * 3600 + $start_min * 60 + $start_sec;
            $end_total_seconds = $end_hour * 3600 + $end_min * 60 + $end_sec;
            
            if ($current_total_seconds < $start_total_seconds) {
                $start_time_formatted = sprintf('%02d:%02d', $start_hour, $start_min);
                $activity_title = htmlspecialchars($activity_data['title']);
                ?>
                <!DOCTYPE html>
                <html lang="en">
                <head>
                    <meta charset="UTF-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1.0">
                    <title>Activity Not Started</title>
                    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
                    <style>
                        * { margin: 0; padding: 0; box-sizing: border-box; }
                        body {
                            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                            min-height: 100vh;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            padding: 20px;
                        }
                        .alert-container {
                            background: white;
                            border-radius: 20px;
                            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                            max-width: 500px;
                            width: 100%;
                            overflow: hidden;
                        }
                        .alert-header {
                            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
                            color: white;
                            padding: 2rem;
                            text-align: center;
                        }
                        .alert-icon { font-size: 4rem; margin-bottom: 1rem; }
                        .alert-body { padding: 2rem; text-align: center; }
                        .alert-title { font-size: 1.5rem; font-weight: 700; color: #2c3e50; margin-bottom: 1rem; }
                        .alert-message { font-size: 1.1rem; color: #555; margin-bottom: 1.5rem; }
                    </style>
                </head>
                <body>
                    <div class="alert-container">
                        <div class="alert-header">
                            <div class="alert-icon"><i class="bi bi-clock-history"></i></div>
                            <h2 style="margin: 0;">Too Early</h2>
                        </div>
                        <div class="alert-body">
                            <div class="alert-title">Activity Hasn't Started Yet</div>
                            <div class="alert-message">Registration will open at <strong><?= $start_time_formatted ?></strong></div>
                        </div>
                    </div>
                </body>
                </html>
                <?php
                exit();
            } elseif ($current_total_seconds > $end_total_seconds) {
                $end_time_formatted = sprintf('%02d:%02d', $end_hour, $end_min);
                $activity_title = htmlspecialchars($activity_data['title']);
                ?>
                <!DOCTYPE html>
                <html lang="en">
                <head>
                    <meta charset="UTF-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1.0">
                    <title>Registration Closed</title>
                    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
                    <style>
                        * { margin: 0; padding: 0; box-sizing: border-box; }
                        body {
                            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                            min-height: 100vh;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            padding: 20px;
                        }
                        .alert-container {
                            background: white;
                            border-radius: 20px;
                            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
                            max-width: 500px;
                            width: 100%;
                            overflow: hidden;
                        }
                        .alert-header {
                            background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
                            color: white;
                            padding: 2rem;
                            text-align: center;
                        }
                        .alert-icon { font-size: 4rem; margin-bottom: 1rem; }
                        .alert-body { padding: 2rem; text-align: center; }
                        .alert-title { font-size: 1.5rem; font-weight: 700; color: #2c3e50; margin-bottom: 1rem; }
                        .alert-message { font-size: 1.1rem; color: #555; margin-bottom: 1.5rem; }
                    </style>
                </head>
                <body>
                    <div class="alert-container">
                        <div class="alert-header">
                            <div class="alert-icon"><i class="bi bi-lock-fill"></i></div>
                            <h2 style="margin: 0;">Registration Closed</h2>
                        </div>
                        <div class="alert-body">
                            <div class="alert-title">Activity Has Ended</div>
                            <div class="alert-message">Registration closed at <strong><?= $end_time_formatted ?></strong></div>
                        </div>
                    </div>
                </body>
                </html>
                <?php
                exit();
            } else {
                goto skip_time_checks;
            }
        }
    }
}

if ($current_timestamp < $start_timestamp) {
    $start_time_formatted = substr($activity_data['start_time'], 0, 5);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Activity Not Started</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }
            .alert-container { background: white; border-radius: 20px; box-shadow: 0 20px 60px rgba(0,0,0,0.3); max-width: 500px; width: 100%; overflow: hidden; }
            .alert-header { background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); color: white; padding: 2rem; text-align: center; }
            .alert-icon { font-size: 4rem; margin-bottom: 1rem; }
            .alert-body { padding: 2rem; text-align: center; }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-clock-history"></i></div>
                <h2 style="margin: 0;">Too Early</h2>
            </div>
            <div class="alert-body">
                <div style="font-size: 1.1rem; color: #555;">Registration opens at <strong><?= $start_time_formatted ?></strong></div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
} elseif ($current_timestamp > $end_timestamp) {
    $end_time_formatted = substr($activity_data['end_time'], 0, 5);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Registration Closed</title>
        <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
        <style>
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body {
                font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 20px;
            }
            .alert-container { background: white; border-radius: 20px; box-shadow: 0 20px 60px rgba(0,0,0,0.3); max-width: 500px; width: 100%; overflow: hidden; }
            .alert-header { background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%); color: white; padding: 2rem; text-align: center; }
            .alert-icon { font-size: 4rem; margin-bottom: 1rem; }
            .alert-body { padding: 2rem; text-align: center; }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-lock-fill"></i></div>
                <h2 style="margin: 0;">Registration Closed</h2>
            </div>
            <div class="alert-body">
                <div style="font-size: 1.1rem; color: #555;">Registration closed at <strong><?= $end_time_formatted ?></strong></div>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

skip_time_checks:

// Get seminar type_id
$type_stmt = $conn->prepare("SELECT type_id FROM qa_activity_types WHERE LOWER(type_name) = 'seminar attendance(s)' LIMIT 1");
$type_stmt->execute();
$type_result = $type_stmt->get_result();
$type_data = $type_result->fetch_assoc();
$type_stmt->close();

if (!$type_data) {
    die("Error: Seminar type not found in system.");
}
$type_id = intval($type_data['type_id']);

// Handle form submission
$success_message = '';
$error_message = '';

// Check for success message from session (after redirect)
if (isset($_SESSION['guest_success'])) {
    $success_message = $_SESSION['guest_success'];
    unset($_SESSION['guest_success']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_guest'])) {
    $full_name = trim($_POST['full_name']);
    $place_of_working = trim($_POST['place_of_working']);
    $email = trim($_POST['email']);
    $has_scientific_title = isset($_POST['has_scientific_title']) ? 1 : 0;
    $academic_rank = $has_scientific_title ? trim($_POST['academic_rank']) : '';
    
    // Validation
    if (empty($full_name) || empty($place_of_working) || empty($email)) {
        $error_message = 'Please fill in all required fields.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error_message = 'Please enter a valid email address.';
    } elseif ($has_scientific_title && empty($academic_rank)) {
        $error_message = 'Please select an academic rank.';
    } else {
        // Check for duplicate registration by name for this activity
        $check_stmt = $conn->prepare("SELECT id FROM guest_qa WHERE activity_profile_id = ? AND LOWER(guest_name) = LOWER(?)");
        $check_stmt->bind_param("is", $activity_profile_id, $full_name);
        $check_stmt->execute();
        $check_stmt->store_result();
        
        if ($check_stmt->num_rows > 0) {
            $error_message = 'This name has already been registered for this activity.';
        } else {
            // Handle file upload
            $scientific_title_file_path = '';
            if ($has_scientific_title) {
                if (isset($_FILES['scientific_title_file']) && $_FILES['scientific_title_file']['error'] == 0) {
                    $file = $_FILES['scientific_title_file'];
                    $allowed_types = ['pdf', 'png', 'jpeg', 'jpg'];
                    $file_ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                    if (!in_array($file_ext, $allowed_types)) {
                        $error_message = 'Invalid file type. Only PDF, PNG, JPEG, JPG allowed.';
                    } elseif ($file['size'] > 5 * 1024 * 1024) {
                        $error_message = 'File too large. Maximum size is 5MB.';
                    } else {
                        $unique_name = uniqid('guest_', true) . '.' . $file_ext;
                        $upload_dir = 'uploads/guest_files/';
                        if (!is_dir($upload_dir)) {
                            mkdir($upload_dir, 0755, true);
                        }
                        $upload_path = $upload_dir . $unique_name;
                        if (move_uploaded_file($file['tmp_name'], $upload_path)) {
                            $scientific_title_file_path = $upload_path;
                        } else {
                            $error_message = 'Failed to upload file. Please try again.';
                        }
                    }
                } else {
                    $error_message = 'Please attach a copy of your scientific title.';
                }
            }
            
            if (empty($error_message)) {
                // Insert guest registration into guest_qa table
                // Get default points from the activity type
                $points_stmt = $conn->prepare("SELECT default_points FROM qa_activity_types WHERE type_id = ?");
                $points_stmt->bind_param("i", $type_id);
                $points_stmt->execute();
                $points_result = $points_stmt->get_result();
                $points_data = $points_result->fetch_assoc();
                $points_stmt->close();
                
                // Calculate points: use default_points if guest has scientific title, otherwise 0
                $default_points = floatval($points_data['default_points'] ?? 0);
                $point = $has_scientific_title ? $default_points : 0;
                
                // role = 'passive' for guests
                $role = 'passive';
                
                $insert_stmt = $conn->prepare("INSERT INTO guest_qa (activity_profile_id, guest_name, type_id, role, point, place_working, email, scientifi_title, academic_rank, scientific_title_file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $insert_stmt->bind_param("isisdsssss", $activity_profile_id, $full_name, $type_id, $role, $point, $place_of_working, $email, $has_scientific_title, $academic_rank, $scientific_title_file_path);
                
                if ($insert_stmt->execute()) {
                    // Store success message in session and redirect to prevent form resubmission
                    $_SESSION['guest_success'] = 'Registration successful! Thank you for participating.';
                    header("Location: " . $_SERVER['PHP_SELF'] . "?code=" . urlencode($code));
                    exit();
                } else {
                    $error_message = 'Registration failed. Please try again.';
                }
                $insert_stmt->close();
            }
        }
        $check_stmt->close();
    }
}

$activity_title = htmlspecialchars($activity_data['title']);
$activity_location = htmlspecialchars($activity_data['location']);
$event_date_formatted = date('F j, Y', strtotime($activity_data['event_date']));
$start_time_formatted = substr($activity_data['start_time'], 0, 5);
$end_time_formatted = substr($activity_data['end_time'], 0, 5);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Guest Registration - <?= $activity_title ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .registration-container {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
            max-width: 600px;
            width: 100%;
            overflow: hidden;
            animation: slideIn 0.5s ease;
        }
        @keyframes slideIn {
            from { transform: translateY(-30px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }
        .registration-header {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            padding: 2rem;
            text-align: center;
        }
        .registration-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            animation: bounce 1s ease infinite;
        }
        @keyframes bounce {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-10px); }
        }
        .registration-header h2 {
            margin: 0 0 0.5rem 0;
            font-size: 1.75rem;
        }
        .activity-info {
            background: #f8f9fa;
            padding: 1.5rem;
            border-bottom: 2px solid #e9ecef;
        }
        .info-item {
            display: flex;
            align-items: center;
            margin-bottom: 0.75rem;
            color: #2c3e50;
        }
        .info-item:last-child {
            margin-bottom: 0;
        }
        .info-item i {
            font-size: 1.2rem;
            margin-right: 0.75rem;
            color: #667eea;
            width: 25px;
        }
        .registration-body {
            padding: 2rem;
        }
        .form-group {
            margin-bottom: 1.5rem;
        }
        .form-label {
            display: block;
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 0.5rem;
            font-size: 0.95rem;
        }
        .form-label .required {
            color: #e74c3c;
            margin-left: 3px;
        }
        .form-control, .form-select {
            width: 100%;
            padding: 0.75rem 1rem;
            border: 2px solid #e0e0e0;
            border-radius: 10px;
            font-size: 1rem;
            transition: all 0.3s ease;
            font-family: inherit;
        }
        .form-control:focus, .form-select:focus {
            outline: none;
            border-color: #667eea;
            box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
        }
        .checkbox-group {
            display: flex;
            align-items: center;
            margin-bottom: 1rem;
        }
        .checkbox-group input[type="checkbox"] {
            width: 20px;
            height: 20px;
            margin-right: 0.75rem;
            cursor: pointer;
            accent-color: #667eea;
        }
        .checkbox-group label {
            font-weight: 600;
            color: #2c3e50;
            cursor: pointer;
            margin: 0;
        }
        .btn-submit {
            width: 100%;
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
            border: none;
            padding: 1rem;
            font-size: 1.1rem;
            font-weight: 700;
            border-radius: 10px;
            cursor: pointer;
            transition: all 0.3s ease;
            box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .btn-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(17, 153, 142, 0.4);
        }
        .btn-submit:active {
            transform: translateY(0);
        }
        .alert {
            padding: 1rem;
            border-radius: 10px;
            margin-bottom: 1.5rem;
            font-weight: 500;
            display: flex;
            align-items: center;
        }
        .alert i {
            font-size: 1.5rem;
            margin-right: 0.75rem;
        }
        .alert-success {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            color: white;
        }
        .alert-error {
            background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
            color: white;
        }
        #academic_rank_group {
            display: none;
            animation: slideDown 0.3s ease;
        }
        #scientific_title_file_group {
            display: none;
            margin-top: 1rem;
            animation: slideDown 0.3s ease;
        }
        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .success-container {
            text-align: center;
            padding: 3rem 2rem;
        }
        .success-icon {
            font-size: 5rem;
            color: #11998e;
            margin-bottom: 1.5rem;
            animation: scaleIn 0.5s ease;
        }
        @keyframes scaleIn {
            from { transform: scale(0); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }
        .success-title {
            font-size: 1.75rem;
            font-weight: 700;
            color: #2c3e50;
            margin-bottom: 1rem;
        }
        .success-message {
            font-size: 1.1rem;
            color: #555;
            margin-bottom: 2rem;
        }
    </style>
</head>
<body>
    <?php if ($success_message): ?>
        <div class="registration-container">
            <div class="registration-header">
                <div class="registration-icon"><i class="bi bi-check-circle-fill"></i></div>
                <h2>Registration Complete!</h2>
            </div>
            <div class="success-container">
                <div class="success-icon"><i class="bi bi-patch-check-fill"></i></div>
                <div class="success-title">Thank You for Registering!</div>
                <div class="success-message">Your registration for <strong><?= $activity_title ?></strong> has been successfully recorded.</div>
                <div class="activity-info" style="text-align: left; border-radius: 10px;">
                    <div class="info-item">
                        <i class="bi bi-calendar-event"></i>
                        <span><?= $event_date_formatted ?></span>
                    </div>
                    <div class="info-item">
                        <i class="bi bi-clock"></i>
                        <span><?= $start_time_formatted ?> - <?= $end_time_formatted ?></span>
                    </div>
                    <div class="info-item">
                        <i class="bi bi-geo-alt-fill"></i>
                        <span><?= $activity_location ?></span>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="registration-container">
            <div class="registration-header">
                <div class="registration-icon"><i class="bi bi-person-plus-fill"></i></div>
                <h2>Guest Registration</h2>
                <p style="margin: 0; opacity: 0.9;">Please fill in your details to register</p>
            </div>
            
            <div class="activity-info">
                <div class="info-item">
                    <i class="bi bi-clipboard-check"></i>
                    <strong><?= $activity_title ?></strong>
                </div>
                <div class="info-item">
                    <i class="bi bi-calendar-event"></i>
                    <span><?= $event_date_formatted ?></span>
                </div>
                <div class="info-item">
                    <i class="bi bi-clock"></i>
                    <span><?= $start_time_formatted ?> - <?= $end_time_formatted ?></span>
                </div>
                <div class="info-item">
                    <i class="bi bi-geo-alt-fill"></i>
                    <span><?= $activity_location ?></span>
                </div>
            </div>
            
            <div class="registration-body">
                <?php if ($error_message): ?>
                    <div class="alert alert-error">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <span><?= htmlspecialchars($error_message) ?></span>
                    </div>
                <?php endif; ?>
                
                <form method="POST" id="registrationForm" enctype="multipart/form-data">
                    <input type="hidden" name="register_guest" value="1">
                    
                    <div class="form-group">
                        <label class="form-label">Full Name <span class="required">*</span></label>
                        <input type="text" name="full_name" class="form-control" placeholder="Enter your full name" required value="">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Place of Working <span class="required">*</span></label>
                        <input type="text" name="place_of_working" class="form-control" placeholder="Enter your workplace" required value="">
                    </div>
                    
                    <div class="form-group">
                        <label class="form-label">Email <span class="required">*</span></label>
                        <input type="email" name="email" class="form-control" placeholder="Enter your email address" required value="">
                    </div>
                    
                    <div class="form-group">
                        <div class="checkbox-group">
                            <input type="checkbox" name="has_scientific_title" id="has_scientific_title" value="1">
                            <label for="has_scientific_title">I have a scientific title</label>
                        </div>
                        
                        <div id="academic_rank_group">
                            <label class="form-label">Academic Rank <span class="required">*</span></label>
                            <select name="academic_rank" id="academic_rank" class="form-select">
                                <option value="">-- Select Rank --</option>
                                <option value="Assist Lecturer">Assist Lecturer</option>
                                <option value="Lecturer">Lecturer</option>
                                <option value="Assist Prof">Assist Prof</option>
                                <option value="Prof">Prof</option>
                            </select>
                        </div>
                        
                        <div id="scientific_title_file_group">
                            <label class="form-label">Attach copy of scientific title <span class="required">*</span></label>
                            <input type="file" name="scientific_title_file" id="scientific_title_file" class="form-control" accept=".pdf,.png,.jpeg,.jpg">
                        </div>
                    </div>
                    
                    <button type="submit" class="btn-submit">
                        <i class="bi bi-check-circle me-2"></i>Register Now
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>
    
    <script>
        document.getElementById('has_scientific_title').addEventListener('change', function() {
            const academicRankGroup = document.getElementById('academic_rank_group');
            const academicRankSelect = document.getElementById('academic_rank');
            const fileGroup = document.getElementById('scientific_title_file_group');
            const fileInput = document.getElementById('scientific_title_file');
            
            if (this.checked) {
                academicRankGroup.style.display = 'block';
                fileGroup.style.display = 'block';
                academicRankSelect.required = true;
                fileInput.required = true;
            } else {
                academicRankGroup.style.display = 'none';
                fileGroup.style.display = 'none';
                academicRankSelect.required = false;
                fileInput.required = false;
                academicRankSelect.value = '';
                fileInput.value = '';
            }
        });
    </script>
</body>
</html>
