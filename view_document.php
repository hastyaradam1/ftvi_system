<?php
// Start session to inspect authentication
session_start();

// Ensure only logged-in users can view documents
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>403 // ACCESS DENIED</title>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Orbitron:wght@700;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
        <style>
            * {
                box-sizing: border-box;
                margin: 0;
                padding: 0;
            }
            body {
                background: #08080c;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                font-family: 'JetBrains Mono', monospace;
                color: #ff3344;
                overflow: hidden;
                position: relative;
            }
            /* Subtle Cyber Grid & Vignette Background */
            body::before {
                content: '';
                position: absolute;
                inset: 0;
                background-image: 
                    linear-gradient(rgba(255, 30, 60, 0.05) 1px, transparent 1px),
                    linear-gradient(90deg, rgba(255, 30, 60, 0.05) 1px, transparent 1px);
                background-size: 32px 32px;
                mask-image: radial-gradient(circle at center, black 40%, transparent 85%);
                pointer-events: none;
            }
            .scanline {
                position: absolute;
                inset: 0;
                background: linear-gradient(to bottom, rgba(255,255,255,0), rgba(255,255,255,0) 50%, rgba(0, 0, 0, 0.3) 50%, rgba(0, 0, 0, 0.3));
                background-size: 100% 4px;
                pointer-events: none;
                z-index: 10;
            }
            .card {
                position: relative;
                z-index: 2;
                background: rgba(18, 14, 20, 0.88);
                border: 1px solid rgba(255, 45, 75, 0.45);
                box-shadow: 
                    0 0 50px rgba(255, 20, 50, 0.2),
                    inset 0 0 25px rgba(255, 20, 50, 0.08);
                border-radius: 12px;
                padding: 48px 42px;
                text-align: center;
                max-width: 480px;
                width: 90%;
                backdrop-filter: blur(12px);
                animation: pulseGlow 3s ease-in-out infinite;
            }
            @keyframes pulseGlow {
                0%, 100% {
                    box-shadow: 0 0 45px rgba(255, 20, 50, 0.22), inset 0 0 20px rgba(255, 20, 50, 0.08);
                    border-color: rgba(255, 45, 75, 0.4);
                }
                50% {
                    box-shadow: 0 0 70px rgba(255, 20, 50, 0.4), inset 0 0 35px rgba(255, 20, 50, 0.18);
                    border-color: rgba(255, 45, 75, 0.8);
                }
            }
            .icon-wrapper {
                width: 72px;
                height: 72px;
                margin: 0 auto 24px;
                display: flex;
                align-items: center;
                justify-content: center;
                border-radius: 50%;
                background: rgba(255, 30, 60, 0.12);
                border: 2px solid rgba(255, 40, 70, 0.6);
                box-shadow: 0 0 20px rgba(255, 30, 60, 0.4);
            }
            .icon-wrapper svg {
                width: 36px;
                height: 36px;
                stroke: #ff2a4b;
                fill: none;
                stroke-width: 2.2;
                stroke-linecap: round;
                stroke-linejoin: round;
                filter: drop-shadow(0 0 8px rgba(255, 30, 60, 0.8));
            }
            .badge {
                display: inline-block;
                font-size: 11px;
                letter-spacing: 3px;
                font-weight: 700;
                text-transform: uppercase;
                padding: 5px 14px;
                background: rgba(255, 30, 60, 0.15);
                border: 1px solid rgba(255, 50, 80, 0.4);
                border-radius: 4px;
                color: #ff526c;
                margin-bottom: 18px;
            }
            h1 {
                font-family: 'Orbitron', sans-serif;
                font-size: 28px;
                font-weight: 900;
                letter-spacing: 2px;
                text-transform: uppercase;
                color: #ffffff;
                text-shadow: 
                    0 0 10px rgba(255, 50, 80, 0.9),
                    0 0 25px rgba(255, 20, 50, 0.6);
                margin-bottom: 12px;
            }
            .code-text {
                font-size: 12px;
                letter-spacing: 1.5px;
                color: #ff7589;
                text-transform: uppercase;
                opacity: 0.85;
            }
            .border-corner {
                position: absolute;
                width: 12px;
                height: 12px;
                border-color: #ff3355;
            }
            .tl { top: -1px; left: -1px; border-top: 3px solid; border-left: 3px solid; }
            .tr { top: -1px; right: -1px; border-top: 3px solid; border-right: 3px solid; }
            .bl { bottom: -1px; left: -1px; border-bottom: 3px solid; border-left: 3px solid; }
            .br { bottom: -1px; right: -1px; border-bottom: 3px solid; border-right: 3px solid; }
        </style>
    </head>
    <body>
        <div class="scanline"></div>
        <div class="card">
            <div class="border-corner tl"></div>
            <div class="border-corner tr"></div>
            <div class="border-corner bl"></div>
            <div class="border-corner br"></div>

            <div class="icon-wrapper">
                <svg viewBox="0 0 24 24">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    <line x1="12" y1="15" x2="12" y2="18"></line>
                </svg>
            </div>

            <div class="badge">SEC // 403 RESTRICTED</div>
            <h1>ACCESS DENIED</h1>
            <div class="code-text">[ UNAUTHORIZED ACCESS BLOCKED ]</div>
        </div>
    </body>
    </html>
    <?php
    exit();
}

$file = $_GET['file'] ?? '';

// Prevent directory traversal attacks
$filename = basename($file);

if (empty($filename)) {
    http_response_code(400);
    die("Error: No file specified.");
}

$filePath = __DIR__ . DIRECTORY_SEPARATOR . 'documents' . DIRECTORY_SEPARATOR . $filename;

if (!file_exists($filePath) || !is_file($filePath)) {
    http_response_code(404);
    die("Error: Document not found.");
}

// Authorization check: If logged in as student (role_id 2), ensure they only access their own files
if ((int)($_SESSION['role_id'] ?? 0) === 2) {
    require_once __DIR__ . '/db_connection.php';
    $chk_stmt = $conn->prepare("
        SELECT d.document_id 
        FROM documents d 
        JOIN students s ON d.student_id = s.student_id 
        WHERE s.user_id = ? AND (d.document_path LIKE ? OR d.document_path LIKE ?)
        LIMIT 1
    ");
    if ($chk_stmt) {
        $search1 = '%' . $filename;
        $search2 = 'documents/' . $filename;
        $chk_stmt->bind_param("iss", $_SESSION['user_id'], $search1, $search2);
        $chk_stmt->execute();
        $chk_stmt->store_result();
        if ($chk_stmt->num_rows === 0) {
            $chk_stmt->close();
            http_response_code(403);
            die("Error: Access denied. You can only view your own documents.");
        }
        $chk_stmt->close();
    }
}

// Detect MIME type safely
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $filePath);
finfo_close($finfo);

if (!$mimeType) {
    $mimeType = 'application/octet-stream';
}

// Clean any previous output buffer
if (ob_get_level()) {
    ob_end_clean();
}

$disposition = isset($_GET['download']) ? 'attachment' : 'inline';

header("Content-Type: " . $mimeType);
header("Content-Length: " . filesize($filePath));
header('Content-Disposition: ' . $disposition . '; filename="' . rawurlencode($filename) . '"');
header("Cache-Control: private, max-age=3600, must-revalidate");
header("Pragma: private");

readfile($filePath);
exit();

