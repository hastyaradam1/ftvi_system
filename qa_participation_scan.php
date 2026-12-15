<?php

// Set timezone to Iraq (Baghdad) - UTC+3
date_default_timezone_set('Asia/Baghdad');

session_start();

require_once 'db_connection.php';



if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {

    die("Unauthorized access.");

}



$user_id = $_SESSION['user_id'];



// Fetch teacher_id

$stmt = $conn->prepare("SELECT teacher_id FROM teachers WHERE user_id = ?");

$stmt->bind_param("i", $user_id);

$stmt->execute();

$stmt->bind_result($teacher_id);

$stmt->fetch();

$stmt->close();



if (!$teacher_id) {

    die("Teacher ID not found.");

}



// Step 1: Show QR Scanner

if (!isset($_GET['code'])) {

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <title>Scan Seminar QR</title>

    <script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>

    <style>

        body { font-family: Arial, sans-serif; background: #f4f4f4; text-align: center; padding: 30px; }

        #reader { width: 320px; margin: auto; }

        .box {

            background: white;

            padding: 20px;

            border-radius: 12px;

            box-shadow: 0 0 20px rgba(0,0,0,0.1);

            display: inline-block;

            margin-top: 20px;

        }

        .loading { color: #555; margin-top: 10px; }

        button.back {

            background: #6c757d;

            color: white;

            padding: 8px 16px;

            font-size: 14px;

            border: none;

            border-radius: 5px;

            margin-top: 20px;

            cursor: pointer;

        }

    </style>

</head>

<body>

    <div class="box">

        <h2>Scan Seminar QR Code</h2>

        <p>Point your back camera at the seminar QR (e.g., <strong>QA-22</strong>)</p>

        <div id="reader"></div>

        <div class="loading" id="loading">Initializing camera...</div>

        <button class="back" onclick="window.location.href='/teacher_dashboard.php'">← Back to Dashboard</button>

    </div>



    <script>

        let isScanning = false;
        let scanProcessed = false;

        function onScanSuccess(decodedText) {

            // Prevent multiple scans
            if (scanProcessed) {
                return;
            }

            let qrCode = null;
            
            // Check if it's a simple QA-XX format
            if (/^QA-\d+$/.test(decodedText)) {
                qrCode = decodedText;
            } 
            // Check if it's a URL containing code parameter with QA-XX format
            else if (decodedText.includes('code=QA-') || decodedText.includes('qa_guest_registration')) {
                // Extract the QA-XX code from the URL
                // Try multiple patterns to catch different URL formats
                const match = decodedText.match(/code=(QA-\d+)/i);
                if (match && match[1]) {
                    qrCode = match[1].toUpperCase(); // Ensure uppercase
                }
            }
            // Try to extract any QA-XX pattern from the text as fallback
            else {
                const match = decodedText.match(/QA-\d+/i);
                if (match) {
                    qrCode = match[0].toUpperCase();
                }
            }

            if (qrCode) {

                scanProcessed = true;

                // Stop the scanner immediately to prevent multiple requests
                if (isScanning) {
                    html5QrCode.stop().then(() => {
                        html5QrCode.clear();
                        window.location.href = "?code=" + encodeURIComponent(qrCode);
                    }).catch(err => {
                        console.error("Error stopping scanner:", err);
                        window.location.href = "?code=" + encodeURIComponent(qrCode);
                    });
                } else {
                    window.location.href = "?code=" + encodeURIComponent(qrCode);
                }

            } else {

                alert("Invalid QR code format. Expected format: QA-XX or URL with code=QA-XX. Scanned: " + decodedText);

            }

        }



        const html5QrCode = new Html5Qrcode("reader");



        Html5Qrcode.getCameras().then(devices => {

            let backCam = devices.find(d => d.label.toLowerCase().includes("back")) || devices[0];



            if (backCam) {

                html5QrCode.start(

                    backCam.id,

                    { fps: 10, qrbox: { width: 250, height: 250 } },

                    onScanSuccess,

                    (errorMessage) => {
                        // Optional: handle scan errors silently
                    }

                ).then(() => {
                    isScanning = true;
                    document.getElementById("loading").style.display = "none";
                }).catch(err => {
                    document.getElementById("loading").innerText = "Camera error: " + err;
                });

            } else {

                document.getElementById("loading").innerText = "No camera found.";

            }

        }).catch(err => {

            document.getElementById("loading").innerText = "Camera error: " + err;

        });

    </script>

</body>

</html>

<?php

exit();

}



// Step 2: Handle scanned QR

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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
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
                <div class="alert-message">The scanned QR code format is not valid. Please scan a valid seminar QR code (e.g., QA-22).</div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

$activity_profile_id = intval($matches[1]);



// Get activity profile details to check time validity

$activity_stmt = $conn->prepare("SELECT event_date, start_time, end_time, title FROM qa_activity_profiles WHERE activity_profile_id = ?");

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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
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
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}



// Check if activity time has passed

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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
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
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}



// Check if current time is within the activity time window

$event_date = $activity_data['event_date'];

// Get times from database
$start_time_raw = trim($activity_data['start_time']);
$end_time_raw = trim($activity_data['end_time']);

// Ensure time format includes seconds for proper comparison
$start_time = $start_time_raw;
$end_time = $end_time_raw;
if (strlen($start_time) == 5) {
    $start_time .= ':00';
}
if (strlen($end_time) == 5) {
    $end_time .= ':00';
}

// Also ensure current_time is in correct format
$current_time = trim($current_time);
if (strlen($current_time) == 5) {
    $current_time .= ':00';
}

// Build datetime strings for comparison
$start_datetime = $event_date . ' ' . $start_time;
$end_datetime = $event_date . ' ' . $end_time;

// Convert to timestamps for comparison
$current_timestamp = strtotime($current_datetime);
$start_timestamp = strtotime($start_datetime);
$end_timestamp = strtotime($end_datetime);

// If date matches, use time-only comparison (more reliable for same-day checks)
if ($current_date === $event_date) {
    // Parse times and ensure they're in 24-hour format
    $current_time_parts = explode(':', $current_time);
    $start_time_parts = explode(':', $start_time);
    $end_time_parts = explode(':', $end_time);
    
    // Ensure we have all parts (hours, minutes, seconds)
    if (count($current_time_parts) >= 2 && count($start_time_parts) >= 2 && count($end_time_parts) >= 2) {
        // Parse hours, minutes, seconds - ensure hours are in 24-hour format (0-23)
        $current_hour = intval(trim($current_time_parts[0]));
        $current_min = intval(trim($current_time_parts[1]));
        $current_sec = isset($current_time_parts[2]) ? intval(trim($current_time_parts[2])) : 0;
        
        $start_hour = intval(trim($start_time_parts[0]));
        $start_min = intval(trim($start_time_parts[1]));
        $start_sec = isset($start_time_parts[2]) ? intval(trim($start_time_parts[2])) : 0;
        
        $end_hour = intval(trim($end_time_parts[0]));
        $end_min = intval(trim($end_time_parts[1]));
        $end_sec = isset($end_time_parts[2]) ? intval(trim($end_time_parts[2])) : 0;
        
        // Validate hours are in valid range (0-23 for 24-hour format)
        // Note: Hours 13-19 (1 PM - 7 PM) are valid
        if ($current_hour >= 0 && $current_hour <= 23 && 
            $start_hour >= 0 && $start_hour <= 23 && 
            $end_hour >= 0 && $end_hour <= 23) {
            
            // Convert to total seconds since midnight for accurate comparison
            $current_total_seconds = $current_hour * 3600 + $current_min * 60 + $current_sec;
            $start_total_seconds = $start_hour * 3600 + $start_min * 60 + $start_sec;
            $end_total_seconds = $end_hour * 3600 + $end_min * 60 + $end_sec;
            
            // Check if current time is before start time
            if ($current_total_seconds < $start_total_seconds) {
                // Current time is before start time - show "Too Early" alert
                $start_time_formatted = sprintf('%02d:%02d', $start_hour, $start_min);
                $end_time_formatted = sprintf('%02d:%02d', $end_hour, $end_min);
                $activity_title = htmlspecialchars($activity_data['title']);
                
                // Show alert immediately and exit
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
                        .time-badge {
                            display: inline-block;
                            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                            color: white;
                            padding: 8px 16px;
                            border-radius: 20px;
                            font-weight: 600;
                            margin: 0 5px;
                        }
                        .debug-info {
                            font-size: 0.85rem;
                            color: #888;
                            margin-top: 0.5rem;
                            font-style: italic;
                        }
                        .btn-back {
                            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                            color: white;
                            padding: 12px 30px;
                            border: none;
                            border-radius: 25px;
                            font-size: 1rem;
                            cursor: pointer;
                            transition: transform 0.2s;
                            text-decoration: none;
                            display: inline-block;
                        }
                        .btn-back:hover {
                            transform: scale(1.05);
                        }
                    </style>
                </head>
                <body>
                    <div class="alert-container">
                        <div class="alert-header">
                            <div class="alert-icon"><i class="bi bi-clock-history"></i></div>
                            <h2 style="margin: 0;">Activity Not Started</h2>
                        </div>
                        <div class="alert-body">
                            <div class="alert-title">Too Early</div>
                            <div class="alert-message">This activity has not started yet. Registration will be available during the scheduled time window.</div>
                            <div class="activity-info">
                                <strong>Activity:</strong> <?= $activity_title ?><br>
                                <strong>Registration Time:</strong> <span class="time-badge"><?= $start_time_formatted ?></span> - <span class="time-badge"><?= $end_time_formatted ?></span><br>
                                <strong>Current Server Time:</strong> <span class="time-badge"><?= date('H:i') ?></span>
                                <div class="debug-info">Start: <?= $start_hour ?>:<?= sprintf('%02d', $start_min) ?> (<?= $start_total_seconds ?>s) | Current: <?= $current_hour ?>:<?= sprintf('%02d', $current_min) ?> (<?= $current_total_seconds ?>s) | End: <?= $end_hour ?>:<?= sprintf('%02d', $end_min) ?> (<?= $end_total_seconds ?>s)</div>
                            </div>
                            <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
                        </div>
                    </div>
                </body>
                </html>
                <?php
                exit();
            } elseif ($current_total_seconds > $end_total_seconds) {
                // Current time is after end time - show "Registration Closed" alert
                $start_time_formatted = sprintf('%02d:%02d', $start_hour, $start_min);
                $end_time_formatted = sprintf('%02d:%02d', $end_hour, $end_min);
                $activity_title = htmlspecialchars($activity_data['title']);
                
                // Show alert - will continue to alert section below
            } else {
                // Time is within window (>= start_time and <= end_time) - allow registration
                // Skip the time checks below and continue to registration
                goto skip_time_checks;
            }
        }
    }
}

// Check if current time is before start time (using datetime comparison as fallback)
if ($current_timestamp < $start_timestamp) {

    $start_time_formatted = substr($activity_data['start_time'], 0, 5);

    $end_time_formatted = substr($activity_data['end_time'], 0, 5);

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
            .time-badge {
                display: inline-block;
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 8px 16px;
                border-radius: 20px;
                font-weight: 600;
                margin: 0 5px;
            }
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-clock-history"></i></div>
                <h2 style="margin: 0;">Activity Not Started</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Too Early</div>
                <div class="alert-message">This activity has not started yet. Registration will be available during the scheduled time window.</div>
                <div class="activity-info">
                    <strong>Activity:</strong> <?= $activity_title ?><br>
                    <strong>Registration Time:</strong> <span class="time-badge"><?= $start_time_formatted ?></span> - <span class="time-badge"><?= $end_time_formatted ?></span>
                </div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();

} elseif ($current_timestamp > $end_timestamp) {

    // Activity time has passed - prevent registration (registration closed after end_time)

    $end_time_formatted = substr($activity_data['end_time'], 0, 5);

    $start_time_formatted = substr($activity_data['start_time'], 0, 5);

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
                animation: pulse 2s infinite;
            }
            @keyframes pulse {
                0%, 100% { transform: scale(1); }
                50% { transform: scale(1.1); }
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
                color: #eb3349;
            }
            .time-badge {
                display: inline-block;
                background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
                color: white;
                padding: 8px 16px;
                border-radius: 20px;
                font-weight: 600;
                margin: 0 5px;
            }
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-x-octagon-fill"></i></div>
                <h2 style="margin: 0;">Registration Closed</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Registration Closed</div>
                <div class="alert-message">Registration for this activity is no longer available. The registration window has ended.</div>
                <div class="activity-info">
                    <strong>Activity:</strong> <?= $activity_title ?><br>
                    <strong>Registration Window:</strong> <span class="time-badge"><?= $start_time_formatted ?></span> - <span class="time-badge"><?= $end_time_formatted ?></span><br>
                    <strong>Registration Closed At:</strong> <span class="time-badge"><?= $end_time_formatted ?></span>
                </div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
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
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Seminar Type Not Found</title>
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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <h2 style="margin: 0;">System Error</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Seminar Type Not Found</div>
                <div class="alert-message">The seminar type configuration is missing from the system. Please contact the administrator.</div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

$type_id = intval($type_data['type_id']);



// Check for duplicates

$check_stmt = $conn->prepare("SELECT id FROM qa_activities_teachers WHERE teacher_id = ? AND activity_profile_id = ? AND type_id = ?");

$check_stmt->bind_param("iii", $teacher_id, $activity_profile_id, $type_id);

$check_stmt->execute();

$check_stmt->store_result();



if ($check_stmt->num_rows > 0) {

    $check_stmt->close();

    $activity_title = htmlspecialchars($activity_data['title']);

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Already Registered</title>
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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-info-circle-fill"></i></div>
                <h2 style="margin: 0;">Already Registered</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Duplicate Registration</div>
                <div class="alert-message">You have already registered for this seminar. Duplicate registrations are not allowed.</div>
                <div class="activity-info">
                    <strong>Activity:</strong> <?= $activity_title ?><br>
                    <strong>QR Code:</strong> QA-<?= $activity_profile_id ?>
                </div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit();

}

$check_stmt->close();



// Fetch teacher's naznawi_zansti status to determine points
$status_stmt = $conn->prepare("SELECT naznawi_zansti FROM teachers WHERE teacher_id = ?");
$status_stmt->bind_param("i", $teacher_id);
$status_stmt->execute();
$status_result = $status_stmt->get_result();
$status_data = $status_result->fetch_assoc();
$status_stmt->close();

// Get default points from activity type
$points_stmt = $conn->prepare("SELECT default_points FROM qa_activity_types WHERE type_id = ?");
$points_stmt->bind_param("i", $type_id);
$points_stmt->execute();
$points_result = $points_stmt->get_result();
$points_data = $points_result->fetch_assoc();
$points_stmt->close();

// Calculate points: use default_points if naznawi_zansti = 1, otherwise points = 0
$naznawi_zansti = isset($status_data['naznawi_zansti']) ? intval($status_data['naznawi_zansti']) : 0;

$points = 0;
if ($naznawi_zansti == 1) {
    // Teacher has naznawi_zansti status = 1, use default points
    $points = floatval($points_data['default_points'] ?? 0);
} else {
    // naznawi_zansti status is not 1, points = 0
    $points = 0;
}

// Insert as passive
$role = 'passive';

$insert_stmt = $conn->prepare("INSERT INTO qa_activities_teachers (teacher_id, activity_profile_id, type_id, role, point) VALUES (?, ?, ?, ?, ?)");

$insert_stmt->bind_param("iiisd", $teacher_id, $activity_profile_id, $type_id, $role, $points);



if ($insert_stmt->execute()) {

    $activity_title = htmlspecialchars($activity_data['title']);

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Registration Successful</title>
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
                background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
                color: white;
                padding: 2rem;
                text-align: center;
            }
            .alert-icon {
                font-size: 4rem;
                margin-bottom: 1rem;
                animation: bounce 1s infinite;
            }
            @keyframes bounce {
                0%, 100% { transform: translateY(0); }
                50% { transform: translateY(-10px); }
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
                color: #11998e;
            }
            .role-badge {
                display: inline-block;
                background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
                color: white;
                padding: 8px 16px;
                border-radius: 20px;
                font-weight: 600;
                margin: 0 5px;
            }
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-check-circle-fill"></i></div>
                <h2 style="margin: 0;">Registration Successful</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Participation Recorded</div>
                <div class="alert-message">Your participation has been successfully recorded!</div>
                <div class="activity-info">
                    <strong>Activity:</strong> <?= $activity_title ?><br>
                    <strong>QR Code:</strong> QA-<?= $activity_profile_id ?><br>
                    <strong>Role:</strong> <span class="role-badge">Passive</span>
                </div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php

} else {

    $activity_title = htmlspecialchars($activity_data['title']);

    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Registration Failed</title>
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
            .btn-back {
                background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                color: white;
                padding: 12px 30px;
                border: none;
                border-radius: 25px;
                font-size: 1rem;
                cursor: pointer;
                transition: transform 0.2s;
                text-decoration: none;
                display: inline-block;
            }
            .btn-back:hover {
                transform: scale(1.05);
            }
        </style>
    </head>
    <body>
        <div class="alert-container">
            <div class="alert-header">
                <div class="alert-icon"><i class="bi bi-x-circle-fill"></i></div>
                <h2 style="margin: 0;">Registration Failed</h2>
            </div>
            <div class="alert-body">
                <div class="alert-title">Error Occurred</div>
                <div class="alert-message">Failed to record your participation. Please try again or contact support if the problem persists.</div>
                <a href="qa_participation_scan.php" class="btn-back">← Back to Scanner</a>
            </div>
        </div>
    </body>
    </html>
    <?php

}

$insert_stmt->close();

?>

