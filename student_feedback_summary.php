<?php
// --- DEBUGGING ON (Remove these 3 lines when the site is working) ---
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
// --------------------------------------------------------------------

session_start();
// Check if user is logged in and has appropriate permissions
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: ../index.php");
    exit();
}

$page_title = "Student Feedback Summary";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body, html {
            height: 100%;
            width: 100%;
            overflow: hidden;
        }
        .iframe-container {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
        }
        .iframe-container iframe {
            width: 100%;
            height: 100%;
            border: none;
        }
        .loading-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(255, 255, 255, 0.95);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            z-index: 9999;
        }
        .spinner {
            width: 50px;
            height: 50px;
            border: 5px solid #f3f3f3;
            border-top: 5px solid #3498db;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
        .loading-text {
            margin-top: 20px;
            color: #333;
            font-family: Arial, sans-serif;
            font-size: 16px;
        }
        #autoLoginForm {
            display: none;
        }
    </style>
</head>
<body>
    <div class="loading-overlay" id="loadingOverlay">
        <div class="spinner"></div>
        <p class="loading-text">Loading feedback system...</p>
    </div>
    
    <div class="iframe-container">
        <iframe 
            id="feedbackIframe" 
            name="feedbackIframe"
            src="about:blank"
            onload="handleIframeLoad()"
            allow="fullscreen"
        ></iframe>
    </div>

    <form id="autoLoginForm" target="feedbackIframe" method="POST" action="https://fd.ftvi.edu.iq/admin/login.php" style="display:none;">
        <input type="text" name="username" value="admin">
        <input type="password" name="password" value="112233@Ftvi">
    </form>

    <script>
        let loginAttempted = false;

        function hideLoading() {
            const overlay = document.getElementById('loadingOverlay');
            if (overlay) {
                overlay.style.display = 'none';
            }
        }

        function handleIframeLoad() {
            // Only hide loading if we aren't in the middle of the login process
            // (The login process loads the iframe twice: once for login page, once for result)
            if (loginAttempted) {
                setTimeout(() => {
                    hideLoading();
                }, 1000);
            }
        }

        function autoLogin() {
            if (loginAttempted) return;
            
            loginAttempted = true;
            const iframe = document.getElementById('feedbackIframe');
            
            // Set iframe name to match form target
            iframe.name = 'feedbackIframe';
            
            // Load login page first to establish cookie context
            iframe.src = 'https://fd.ftvi.edu.iq/admin/login.php';
            
            // Submit form shortly after
            setTimeout(() => {
                const form = document.getElementById('autoLoginForm');
                form.submit();
            }, 2500);
        }

        window.addEventListener('load', function() {
            autoLogin();
        });
    </script>
</body>
</html>