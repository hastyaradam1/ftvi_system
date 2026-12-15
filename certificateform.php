<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security Response Headers
header("X-Frame-Options: SAMEORIGIN");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

include 'db_connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Generate CSRF token if not present
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Create the certificate_request table if it does not exist yet (with ip_address, phone_number & attempt_note column)
$conn->query("
    CREATE TABLE IF NOT EXISTS certificate_request (
        id INT(11) NOT NULL AUTO_INCREMENT,
        requested_by INT(11) DEFAULT NULL,
        kurdish_name VARCHAR(255) NOT NULL,
        english_name VARCHAR(255) NOT NULL,
        phone_number VARCHAR(50) DEFAULT NULL,
        department_id INT(11) DEFAULT NULL,
        certificate_type ENUM('diwariy','benma','hardook') NOT NULL,
        attempt_type ENUM('first','second_more') NOT NULL,
        attempt_note TEXT DEFAULT NULL,
        purpose TEXT DEFAULT NULL,
        status ENUM('pending','approved','completed','rejected') NOT NULL DEFAULT 'pending',
        status_note TEXT DEFAULT NULL,
        ip_address VARCHAR(45) DEFAULT NULL,
        requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

// Ensure missing columns are added automatically to existing tables
$col_check = $conn->query("SHOW COLUMNS FROM certificate_request LIKE 'phone_number'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE certificate_request ADD COLUMN phone_number VARCHAR(50) DEFAULT NULL AFTER english_name");
}

$col_check = $conn->query("SHOW COLUMNS FROM certificate_request LIKE 'ip_address'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE certificate_request ADD COLUMN ip_address VARCHAR(45) DEFAULT NULL");
}

$col_check = $conn->query("SHOW COLUMNS FROM certificate_request LIKE 'attempt_note'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE certificate_request ADD COLUMN attempt_note TEXT DEFAULT NULL");
}

$col_check = $conn->query("SHOW COLUMNS FROM certificate_request LIKE 'status'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE certificate_request ADD COLUMN status ENUM('pending','approved','completed','rejected') NOT NULL DEFAULT 'pending'");
}

$col_check = $conn->query("SHOW COLUMNS FROM certificate_request LIKE 'status_note'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE certificate_request ADD COLUMN status_note TEXT DEFAULT NULL");
}

// Fetch valid department IDs & list for dropdown
$departments = [];
$valid_dept_ids = [];
$dept_result = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name");
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
    $valid_dept_ids[] = (int)$row['department_id'];
}

$success_message = '';
$error_message = '';

// Detect Client IP
$client_ip = $_SERVER['HTTP_CLIENT_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$client_ip = filter_var($client_ip, FILTER_VALIDATE_IP) ? $client_ip : '0.0.0.0';

// Handle form submission with security checks
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. Honeypot check (anti-bot trap)
    if (!empty($_POST['website_hp'])) {
        sleep(2);
        exit("Invalid request.");
    }

    // 2. CSRF Token verification
    $submitted_token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $submitted_token)) {
        $error_message = 'تکایە لاپەڕەکە نوێ بکەرەوە و دووبارە هەوڵبدەرەوە (هەڵەی جڵەوگیریی CSRF).';
    } else {

        // 3. Rate Limiting Check (Max 5 submissions per 10 minutes per session)
        if (!isset($_SESSION['last_submit_time'])) {
            $_SESSION['last_submit_time'] = [];
        }
        $now = time();
        $_SESSION['last_submit_time'] = array_filter($_SESSION['last_submit_time'], function($t) use ($now) {
            return ($now - $t) < 600;
        });

        if (count($_SESSION['last_submit_time']) >= 5) {
            $error_message = 'تکایە کەمێک چاوەڕێ بکە پێش ئەوەی داواکاری تر بنێریت (دیاریکردنی ڕێژەی داواکاری).';
        } else {

            // 4. Input Sanitization & Validation
            $kurdish_name = trim(strip_tags($_POST['kurdish_name'] ?? ''));
            $english_name = trim(strip_tags($_POST['english_name'] ?? ''));
            $phone_number = trim(strip_tags($_POST['phone_number'] ?? ''));
            $department_id = isset($_POST['department_id']) ? (int)$_POST['department_id'] : 0;
            $certificate_type = trim($_POST['certificate_type'] ?? '');
            $attempt_type = trim($_POST['attempt_type'] ?? '');
            $purpose = trim(strip_tags($_POST['purpose'] ?? ''));

            // Strict Whitelists & Format Checks
            $allowed_cert_types = ['diwariy', 'benma', 'hardook'];
            $allowed_attempt_types = ['first', 'second_more'];

            if (mb_strlen($kurdish_name) < 3 || mb_strlen($kurdish_name) > 150) {
                $error_message = 'تکایە ناوی کوردی بە دروستی (نێوان ٣ تا ١٥٠ پیت) بنووسە.';
            } elseif (mb_strlen($english_name) < 3 || mb_strlen($english_name) > 150) {
                $error_message = 'تکایە ناوی ئینگلیزی بە دروستی (نێوان ٣ تا ١٥٠ پیت) بنووسە.';
            } elseif (mb_strlen($phone_number) < 8 || mb_strlen($phone_number) > 30) {
                $error_message = 'تکایە ژمارەی تەلەفۆن بە دروستی بنووسە.';
            } elseif (!in_array($department_id, $valid_dept_ids, true)) {
                $error_message = 'تکایە بەشێکی ئەکادیمی بە دروستی هەڵبژێرە.';
            } elseif (!in_array($certificate_type, $allowed_cert_types, true)) {
                $error_message = 'جۆری بڕوانامەی دیاریکراو نادروستە.';
            } elseif (!in_array($attempt_type, $allowed_attempt_types, true)) {
                $error_message = 'جۆری داواکردنەوەی بڕوانامە نادروستە.';
            } elseif (mb_strlen($purpose) < 3 || mb_strlen($purpose) > 1000) {
                $error_message = 'تکایە مەبەست یان هۆکاری داواکردنی بڕوانامەکە بە کورتیروون بکەرەوە.';
            } else {
                try {
                    $requested_by = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : NULL;

                    $stmt = $conn->prepare("
                        INSERT INTO certificate_request
                            (requested_by, kurdish_name, english_name, phone_number, department_id, certificate_type, attempt_type, purpose, ip_address)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->bind_param("isssissss", $requested_by, $kurdish_name, $english_name, $phone_number, $department_id, $certificate_type, $attempt_type, $purpose, $client_ip);
                    $stmt->execute();
                    $stmt->close();

                    // Track rate limit
                    $_SESSION['last_submit_time'][] = time();

                    // Regenerate CSRF token after successful submission
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    $success_message = 'داواکارییەکەت بە سەرکەوتوویی تۆمارکرا و نێردرا.';
                    $_POST = [];
                } catch (Exception $e) {
                    $error_message = 'هەڵەیەک ڕوویدا لە تۆمارکردنی داواکارییەکە: ' . $e->getMessage();
                }
            }
        }
    }
}

// Safely handle navigation header based on authentication state
if (isset($_SESSION['user_id'])) {
    include 'header.php';
    include 'navbar.php';
} else {
?>
<!DOCTYPE html>
<html lang="ckb">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>داواکردنی بڕوانامەی دەرچوون</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="icon" type="image/png" href="assets/favicon.png">
</head>
<body class="bg-light">
<?php
}
?>

<!-- Fonts & FontAwesome -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Kufi+Arabic:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    :root {
        --primary-gradient: linear-gradient(135deg, #0f172a 0%, #1e3a8a 50%, #0369a1 100%);
        --accent-color: #0284c7;
        --accent-hover: #0369a1;
        --accent-glow: rgba(2, 132, 199, 0.25);
        --bg-page: #f8fafc;
        --card-bg: #ffffff;
        --text-main: #0f172a;
        --text-muted: #64748b;
        --border-color: #e2e8f0;
        --border-focus: #38bdf8;
        --radius-lg: 24px;
        --radius-md: 16px;
        --radius-sm: 12px;
        --shadow-soft: 0 10px 30px -5px rgba(15, 23, 42, 0.05);
        --shadow-hover: 0 20px 40px -10px rgba(15, 23, 42, 0.12);
    }

    body {
        background-color: var(--bg-page) !important;
        font-family: 'Noto Kufi Arabic', 'Plus Jakarta Sans', sans-serif !important;
        color: var(--text-main);
    }

    .cert-page-wrapper {
        min-height: calc(100vh - 70px);
        padding: 2.5rem 1rem 4rem;
        direction: rtl;
        text-align: right;
    }

    .cert-container {
        max-width: 900px;
        margin: 0 auto;
    }

    /* Hero Banner */
    .cert-hero-card {
        position: relative;
        background: var(--primary-gradient);
        border-radius: var(--radius-lg);
        padding: 2.8rem 2.5rem;
        color: #ffffff;
        overflow: hidden;
        box-shadow: 0 20px 40px -10px rgba(15, 23, 42, 0.3);
        margin-bottom: 2rem;
    }

    .hero-bg-shapes .shape {
        position: absolute;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.05);
        backdrop-filter: blur(10px);
    }

    .hero-bg-shapes .shape-1 {
        width: 300px;
        height: 300px;
        top: -100px;
        left: -80px;
    }

    .hero-bg-shapes .shape-2 {
        width: 220px;
        height: 220px;
        bottom: -90px;
        right: -50px;
    }

    .hero-content {
        position: relative;
        z-index: 2;
        text-align: center;
    }

    .hero-icon-badge {
        width: 76px;
        height: 76px;
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(12px);
        border: 1px solid rgba(255, 255, 255, 0.25);
        border-radius: 22px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 2.2rem;
        color: #38bdf8;
        margin-bottom: 1.25rem;
        box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);
    }

    .hero-title {
        font-size: 2.1rem;
        font-weight: 800;
        margin-bottom: 0.6rem;
        letter-spacing: -0.5px;
    }

    .hero-subtitle {
        font-size: 1.05rem;
        color: #94a3b8;
        font-weight: 400;
        margin: 0;
        max-width: 600px;
        margin-left: auto;
        margin-right: auto;
    }

    /* Custom Alerts */
    .custom-alert {
        display: flex;
        align-items: flex-start;
        gap: 1rem;
        padding: 1.2rem 1.5rem;
        border-radius: var(--radius-md);
        margin-bottom: 2rem;
        box-shadow: var(--shadow-soft);
        animation: fadeIn 0.3s ease-in-out;
    }

    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(-8px); }
        to { opacity: 1; transform: translateY(0); }
    }

    .alert-success-custom {
        background: #f0fdf4;
        border: 1px solid #bbf7d0;
        color: #166534;
    }

    .alert-success-custom .alert-icon-box {
        color: #22c55e;
        font-size: 1.6rem;
    }

    .alert-danger-custom {
        background: #fef2f2;
        border: 1px solid #fecaca;
        color: #991b1b;
    }

    .alert-danger-custom .alert-icon-box {
        color: #ef4444;
        font-size: 1.6rem;
    }

    .alert-title {
        font-weight: 700;
        font-size: 1.05rem;
        margin-bottom: 0.2rem;
    }

    .alert-desc {
        font-size: 0.95rem;
        opacity: 0.9;
    }

    /* Form Section Cards */
    .form-section-card {
        background: var(--card-bg);
        border-radius: var(--radius-lg);
        padding: 2.2rem;
        margin-bottom: 1.8rem;
        box-shadow: var(--shadow-soft);
        border: 1px solid var(--border-color);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }

    .section-header {
        display: flex;
        align-items: center;
        gap: 1.2rem;
        margin-bottom: 2rem;
        padding-bottom: 1.2rem;
        border-bottom: 2px dashed #f1f5f9;
    }

    .step-badge {
        width: 44px;
        height: 44px;
        border-radius: 14px;
        background: var(--primary-gradient);
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: 800;
        font-size: 1.2rem;
        box-shadow: 0 4px 12px rgba(30, 58, 138, 0.25);
        flex-shrink: 0;
    }

    .step-info h3 {
        font-size: 1.25rem;
        font-weight: 700;
        color: var(--text-main);
        margin: 0 0 0.2rem;
    }

    .step-info p {
        font-size: 0.92rem;
        color: var(--text-muted);
        margin: 0;
    }

    /* Inputs Grid */
    .form-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 1.5rem;
    }

    .input-group-custom {
        display: flex;
        flex-direction: column;
    }

    .input-group-custom.full-width {
        grid-column: 1 / -1;
    }

    .field-label {
        font-size: 0.95rem;
        font-weight: 600;
        color: #334155;
        margin-bottom: 0.6rem;
        display: flex;
        align-items: center;
        gap: 0.3rem;
    }

    .required-star {
        color: #ef4444;
        font-weight: 700;
    }

    .field-wrapper {
        position: relative;
        display: flex;
        align-items: center;
    }

    .field-wrapper.align-start {
        align-items: flex-start;
    }

    .field-icon {
        position: absolute;
        right: 1.1rem;
        color: #94a3b8;
        font-size: 1.1rem;
        pointer-events: none;
        transition: color 0.2s ease;
    }

    .custom-input, .custom-select, .custom-textarea {
        width: 100%;
        background-color: #f8fafc;
        border: 2px solid var(--border-color);
        border-radius: var(--radius-sm);
        padding: 0.85rem 3rem 0.85rem 1.1rem;
        font-size: 0.98rem;
        font-family: inherit;
        color: var(--text-main);
        transition: all 0.25s ease;
    }

    .custom-input.en-font {
        font-family: 'Plus Jakarta Sans', sans-serif;
        letter-spacing: 0.5px;
    }

    .custom-select {
        appearance: none;
        cursor: pointer;
    }

    .select-arrow {
        position: absolute;
        left: 1.1rem;
        color: #94a3b8;
        font-size: 0.85rem;
        pointer-events: none;
    }

    .custom-textarea {
        padding: 0.9rem 3rem 0.9rem 1.1rem;
        resize: vertical;
        min-height: 120px;
    }

    .custom-input:focus, .custom-select:focus, .custom-textarea:focus {
        outline: none;
        background-color: #ffffff;
        border-color: var(--accent-color);
        box-shadow: 0 0 0 4px var(--accent-glow);
    }

    .custom-input:focus + .field-icon,
    .field-wrapper:focus-within .field-icon {
        color: var(--accent-color);
    }

    .field-hint {
        font-size: 0.82rem;
        color: var(--text-muted);
        margin-top: 0.4rem;
    }

    /* Card Radios */
    .card-radio-grid {
        display: grid;
        gap: 1.2rem;
    }

    .card-radio-grid.three-cols {
        grid-template-columns: repeat(3, 1fr);
    }

    .card-radio-grid.two-cols {
        grid-template-columns: repeat(2, 1fr);
    }

    .card-radio-item {
        position: relative;
        cursor: pointer;
        margin: 0;
    }

    .card-radio-item input[type="radio"] {
        position: absolute;
        opacity: 0;
        width: 0;
        height: 0;
    }

    .card-radio-inner {
        position: relative;
        background: #f8fafc;
        border: 2px solid var(--border-color);
        border-radius: var(--radius-md);
        padding: 1.4rem 1.1rem;
        display: flex;
        flex-direction: column;
        align-items: center;
        text-align: center;
        gap: 0.8rem;
        transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    }

    .card-radio-icon {
        width: 52px;
        height: 52px;
        border-radius: 14px;
        background: #ffffff;
        border: 1px solid var(--border-color);
        color: var(--text-muted);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        transition: all 0.25s ease;
    }

    .card-radio-title {
        font-size: 1rem;
        font-weight: 700;
        color: var(--text-main);
    }

    .card-radio-sub {
        font-size: 0.82rem;
        color: var(--text-muted);
        font-family: 'Plus Jakarta Sans', sans-serif;
    }

    .card-radio-check {
        position: absolute;
        top: 10px;
        left: 10px;
        width: 24px;
        height: 24px;
        border-radius: 50%;
        background: var(--accent-color);
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 0.75rem;
        opacity: 0;
        transform: scale(0.5);
        transition: all 0.25s ease;
    }

    /* Hover & Active States for Radio Cards */
    .card-radio-item:hover .card-radio-inner {
        border-color: #cbd5e1;
        background: #ffffff;
        transform: translateY(-2px);
    }

    .card-radio-item input[type="radio"]:checked + .card-radio-inner {
        background: #f0f9ff;
        border-color: var(--accent-color);
        box-shadow: 0 8px 20px -4px var(--accent-glow);
    }

    .card-radio-item input[type="radio"]:checked + .card-radio-inner .card-radio-icon {
        background: var(--accent-color);
        color: #ffffff;
        border-color: var(--accent-color);
        transform: scale(1.08);
    }

    .card-radio-item input[type="radio"]:checked + .card-radio-inner .card-radio-title {
        color: #0369a1;
    }

    .card-radio-item input[type="radio"]:checked + .card-radio-inner .card-radio-check {
        opacity: 1;
        transform: scale(1);
    }

    /* Submit Button Card */
    .form-submit-card {
        text-align: center;
        margin-top: 1rem;
    }

    .submit-btn {
        background: var(--primary-gradient);
        color: #ffffff;
        border: none;
        border-radius: 50px;
        padding: 1.1rem 3.5rem;
        font-size: 1.15rem;
        font-weight: 700;
        font-family: inherit;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 0.9rem;
        box-shadow: 0 12px 30px -5px rgba(15, 23, 42, 0.3);
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    }

    .submit-btn:hover {
        transform: translateY(-3px) scale(1.02);
        box-shadow: 0 18px 40px -8px rgba(15, 23, 42, 0.4);
        background: linear-gradient(135deg, #1e293b 0%, #1e40af 50%, #0284c7 100%);
    }

    .submit-btn:active {
        transform: translateY(-1px);
    }

    /* Responsive Design */
    @media (max-width: 868px) {
        .form-grid {
            grid-template-columns: 1fr;
        }

        .card-radio-grid.three-cols,
        .card-radio-grid.two-cols {
            grid-template-columns: 1fr;
        }

        .cert-hero-card {
            padding: 2.2rem 1.5rem;
        }

        .hero-title {
            font-size: 1.6rem;
        }

        .form-section-card {
            padding: 1.5rem;
        }

        .submit-btn {
            width: 100%;
            justify-content: center;
        }
    }
</style>

<div class="cert-page-wrapper">
    <div class="cert-container">
        
        <!-- Hero Header -->
        <div class="cert-hero-card">
            <div class="hero-bg-shapes">
                <div class="shape shape-1"></div>
                <div class="shape shape-2"></div>
            </div>
            <div class="hero-content">
                <div class="hero-icon-badge">
                    <i class="fa-solid fa-graduation-cap"></i>
                </div>
                <h1 class="hero-title">داواکردنی بڕوانامەی دەرچوون</h1>
                <p class="hero-subtitle">تکایە سەرجەم زانیارییە داواکراوەکان بە دروستی تومار بکە بۆ دەرهێنانی بڕوانامە</p>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="custom-alert alert-success-custom">
                <div class="alert-icon-box">
                    <i class="fa-solid fa-circle-check"></i>
                </div>
                <div class="alert-content">
                    <div class="alert-title">سەرکەوتوو بوو!</div>
                    <div class="alert-desc"><?php echo htmlspecialchars($success_message); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_message)): ?>
            <div class="custom-alert alert-danger-custom">
                <div class="alert-icon-box">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <div class="alert-content">
                    <div class="alert-title">ئاگاداری!</div>
                    <div class="alert-desc"><?php echo htmlspecialchars($error_message); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="" class="cert-main-form" autocomplete="off">
            <!-- Security Anti-Bot Honeypot -->
            <input type="text" name="website_hp" style="display:none;" tabindex="-1" autocomplete="off">
            <!-- CSRF Protection Token -->
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">

            <!-- Section 1: Personal Info -->
            <div class="form-section-card">
                <div class="section-header">
                    <div class="step-badge">١</div>
                    <div class="step-info">
                        <h3>زانیاری کەسی و ئەکادیمی خوێندکار</h3>
                        <p>تکایە ناوی چوارینە بە کوردی و ئینگلیزی بنووسە</p>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="input-group-custom">
                        <label class="field-label">
                            <span>ناوی چوارینەی خوێندکار (بە کوردی)</span>
                            <span class="required-star">*</span>
                        </label>
                        <div class="field-wrapper">
                            <i class="fa-regular fa-user field-icon"></i>
                            <input type="text" name="kurdish_name" class="custom-input"
                                   dir="rtl" placeholder="نموونە: محمد مولود احمد مصطفی"
                                   value="<?php echo htmlspecialchars($_POST['kurdish_name'] ?? ''); ?>" required>
                        </div>
                        <span class="field-hint">دڵنیابەوە ناوت وەک ناو ناسنامە یان کارتی نیشتمانیت بێت</span>
                    </div>

                    <div class="input-group-custom">
                        <label class="field-label">
                            <span>ناوی چوارینە بە ئینگلیزی (وەک پاسپۆرت)</span>
                            <span class="required-star">*</span>
                        </label>
                        <div class="field-wrapper">
                            <i class="fa-regular fa-id-card field-icon"></i>
                            <input type="text" name="english_name" class="custom-input en-font"
                                   dir="ltr" placeholder="e.g. MOHAMMED MAWLOOD AHMED MUSTAFA"
                                   value="<?php echo htmlspecialchars($_POST['english_name'] ?? ''); ?>" required>
                        </div>
                        <span class="field-hint">تکایە بە پیتە گەورەکان (CAPITAL LETTERS) بنووسرێت</span>
                    </div>

                    <div class="input-group-custom">
                        <label class="field-label">
                            <span>ژمارەی تەلەفۆن / پەیوەندی</span>
                            <span class="required-star">*</span>
                        </label>
                        <div class="field-wrapper">
                            <i class="fa-solid fa-phone field-icon"></i>
                            <input type="tel" name="phone_number" class="custom-input en-font"
                                   dir="ltr" placeholder="0750XXXXXXX"
                                   value="<?php echo htmlspecialchars($_POST['phone_number'] ?? ''); ?>" required>
                        </div>
                        <span class="field-hint">بۆ پەیوەندیکردن لە کاتی تەواوبوونی بڕوانامەکەت</span>
                    </div>

                    <div class="input-group-custom full-width">
                        <label class="field-label">
                            <span>بەش / بەشی ئەکادیمی</span>
                            <span class="required-star">*</span>
                        </label>
                        <div class="field-wrapper">
                            <i class="fa-solid fa-building-columns field-icon"></i>
                            <select name="department_id" class="custom-select" required>
                                <option value="">-- هەڵبژاردنی بەشی خوێندن --</option>
                                <?php foreach ($departments as $department): ?>
                                    <option value="<?php echo (int)$department['department_id']; ?>"
                                        <?php echo (isset($_POST['department_id']) && (int)$_POST['department_id'] === (int)$department['department_id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($department['department_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <i class="fa-solid fa-chevron-down select-arrow"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 2: Certificate Options -->
            <div class="form-section-card">
                <div class="section-header">
                    <div class="step-badge">٢</div>
                    <div class="step-info">
                        <h3>دیاریکردنی جۆری بڕوانامە</h3>
                        <p>جۆری بڕوانامە و هۆکاری داواکردنەکە دیاری بکە</p>
                    </div>
                </div>

                <!-- Certificate Type Cards -->
                <div class="option-section mb-4">
                    <label class="field-label mb-3">
                        <span>جۆری بڕوانامەی داواکراو</span>
                        <span class="required-star">*</span>
                    </label>
                    <div class="card-radio-grid three-cols">
                        <label class="card-radio-item">
                            <input type="radio" name="certificate_type" value="diwariy"
                                <?php echo (isset($_POST['certificate_type']) && $_POST['certificate_type'] === 'diwariy') ? 'checked' : ''; ?> required>
                            <div class="card-radio-inner">
                                <div class="card-radio-icon">
                                    <i class="fa-solid fa-scroll"></i>
                                </div>
                                <div class="card-radio-text">
                                    <div class="card-radio-title">بڕوانامەی دیواری (جیداری)</div>
                                    <div class="card-radio-sub">Wall Certificate</div>
                                </div>
                                <div class="card-radio-check"><i class="fa-solid fa-check"></i></div>
                            </div>
                        </label>

                        <label class="card-radio-item">
                            <input type="radio" name="certificate_type" value="benma"
                                <?php echo (isset($_POST['certificate_type']) && $_POST['certificate_type'] === 'benma') ? 'checked' : ''; ?>>
                            <div class="card-radio-inner">
                                <div class="card-radio-icon">
                                    <i class="fa-solid fa-file-lines"></i>
                                </div>
                                <div class="card-radio-text">
                                    <div class="card-radio-title">بڕوانامەی بەنمرە</div>
                                    <div class="card-radio-sub">Grade Transcript</div>
                                </div>
                                <div class="card-radio-check"><i class="fa-solid fa-check"></i></div>
                            </div>
                        </label>

                        <label class="card-radio-item">
                            <input type="radio" name="certificate_type" value="hardook"
                                <?php echo (isset($_POST['certificate_type']) && $_POST['certificate_type'] === 'hardook') ? 'checked' : ''; ?>>
                            <div class="card-radio-inner">
                                <div class="card-radio-icon">
                                    <i class="fa-solid fa-layer-group"></i>
                                </div>
                                <div class="card-radio-text">
                                    <div class="card-radio-title">هەردووکیان</div>
                                    <div class="card-radio-sub">Both Certificates</div>
                                </div>
                                <div class="card-radio-check"><i class="fa-solid fa-check"></i></div>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Attempt Frequency Cards -->
                <div class="option-section mb-4">
                    <label class="field-label mb-3">
                        <span>بۆ چەندەم جارە بڕوانامە وەردەگریتەوە؟</span>
                        <span class="required-star">*</span>
                    </label>
                    <div class="card-radio-grid two-cols">
                        <label class="card-radio-item">
                            <input type="radio" name="attempt_type" value="first"
                                <?php echo (isset($_POST['attempt_type']) && $_POST['attempt_type'] === 'first') ? 'checked' : ''; ?> required>
                            <div class="card-radio-inner">
                                <div class="card-radio-icon">
                                    <i class="fa-solid fa-1"></i>
                                </div>
                                <div class="card-radio-text">
                                    <div class="card-radio-title">جاری یەکەم</div>
                                    <div class="card-radio-sub">First Time Request</div>
                                </div>
                                <div class="card-radio-check"><i class="fa-solid fa-check"></i></div>
                            </div>
                        </label>

                        <label class="card-radio-item">
                            <input type="radio" name="attempt_type" value="second_more"
                                <?php echo (isset($_POST['attempt_type']) && $_POST['attempt_type'] === 'second_more') ? 'checked' : ''; ?>>
                            <div class="card-radio-inner">
                                <div class="card-radio-icon">
                                    <i class="fa-solid fa-rotate-right"></i>
                                </div>
                                <div class="card-radio-text">
                                    <div class="card-radio-title">دووەم یان زیاتر</div>
                                    <div class="card-radio-sub">Second Request or More</div>
                                </div>
                                <div class="card-radio-check"><i class="fa-solid fa-check"></i></div>
                            </div>
                        </label>
                    </div>
                </div>

                <!-- Unified Purpose / Note Textarea -->
                <div class="input-group-custom full-width">
                    <label class="field-label">
                        <span id="purpose_label_text">مەبەست لە وەرگرتنەوەی بڕوانامە</span>
                        <span class="required-star">*</span>
                    </label>
                    <div class="field-wrapper align-start">
                        <i class="fa-regular fa-comment-dots field-icon mt-3"></i>
                        <textarea name="purpose" id="purpose_input" class="custom-textarea" rows="4" dir="rtl"
                                  placeholder="تکایە مەبەستی سەرەکی ڕوون بکەرەوە (بۆ نموونە: بۆ دامەزراندن، پێشکەشکردن بۆ زانکۆ، پاسپۆرت، کۆمپانیا...)"
                                  required><?php echo htmlspecialchars($_POST['purpose'] ?? ''); ?></textarea>
                    </div>
                    <span id="purpose_hint_text" class="field-hint text-primary"></span>
                </div>
            </div>

            <!-- Submit Button Card -->
            <div class="form-submit-card">
                <button type="submit" class="submit-btn">
                    <span>ناردنی داواکاری</span>
                    <i class="fa-solid fa-paper-plane"></i>
                </button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const attemptRadios = document.querySelectorAll('input[name="attempt_type"]');
    const purposeLabel = document.getElementById('purpose_label_text');
    const purposeInput = document.getElementById('purpose_input');
    const purposeHint = document.getElementById('purpose_hint_text');

    function updatePurposeField() {
        const selected = document.querySelector('input[name="attempt_type"]:checked');
        if (selected && selected.value === 'second_more') {
            purposeLabel.textContent = 'مەبەست و هۆکاری داواکردنەوەی دووەم';
            purposeInput.placeholder = 'تکایە مەبەست و هۆکاری داواکردنەوەی دووەم ڕوون بکەرەوە (وەک: بۆ کار، تێکچوون، لەدەستدانی بڕوانامەی پێشوو...)';
            if (purposeHint) purposeHint.textContent = 'تکایە هۆکاری داواکردنەوەی دووەم بە روونی لەگەڵ مەبەستەکەت تۆمار بکە.';
        } else {
            purposeLabel.textContent = 'مەبەست لە وەرگرتنەوەی بڕوانامە';
            purposeInput.placeholder = 'تکایە مەبەستی سەرەکی ڕوون بکەرەوە (بۆ نموونە: بۆ دامەزراندن، پێشکەشکردن بۆ زانکۆ، پاسپۆرت، کۆمپانیا...)';
            if (purposeHint) purposeHint.textContent = '';
        }
    }

    attemptRadios.forEach(radio => {
        radio.addEventListener('change', updatePurposeField);
    });

    updatePurposeField();
});
</script>

<?php include 'footer.php'; ?>