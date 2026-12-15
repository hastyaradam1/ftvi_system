<?php
session_start();

// Ensure user is logged in and has Admin access (role_id == 1)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Ensure certificate_request table and columns exist
$conn->query("
    CREATE TABLE IF NOT EXISTS certificate_request (
        id INT(11) NOT NULL AUTO_INCREMENT,
        requested_by INT(11) DEFAULT NULL,
        kurdish_name VARCHAR(255) NOT NULL,
        english_name VARCHAR(255) NOT NULL,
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

$success_msg = '';
$error_msg = '';

// Handle Status Updates
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    $req_id = isset($_POST['req_id']) ? (int)$_POST['req_id'] : 0;
    $new_status = $_POST['status'] ?? '';
    $status_note = trim($_POST['status_note'] ?? '');

    $allowed_statuses = ['pending', 'approved', 'completed', 'rejected'];

    if ($req_id > 0 && in_array($new_status, $allowed_statuses, true)) {
        try {
            $stmt = $conn->prepare("UPDATE certificate_request SET status = ?, status_note = ? WHERE id = ?");
            $stmt->bind_param("ssi", $new_status, $status_note, $req_id);
            $stmt->execute();
            $stmt->close();
            $success_msg = 'بارودۆخی داواکارییەکە بە سەرکەوتوویی نوێکرایەوە.';
        } catch (Exception $e) {
            $error_msg = 'هەڵەیەک ڕوویدا لە نوێکردنەوەی بارودۆخ: ' . $e->getMessage();
        }
    } else {
        $error_msg = 'داواکارییەکە یان بارودۆخەکە نادروستە.';
    }
}

// Handle Delete Request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_request') {
    $req_id = isset($_POST['req_id']) ? (int)$_POST['req_id'] : 0;
    if ($req_id > 0) {
        try {
            $stmt = $conn->prepare("DELETE FROM certificate_request WHERE id = ?");
            $stmt->bind_param("i", $req_id);
            $stmt->execute();
            $stmt->close();
            $success_msg = 'داواکارییەکە بە سەرکەوتوویی سڕدرایەوە.';
        } catch (Exception $e) {
            $error_msg = 'هەڵەیەک ڕوویدا لە سڕینەوە: ' . $e->getMessage();
        }
    }
}

// Fetch departments for filter
$departments = [];
$dept_res = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name");
while ($row = $dept_res->fetch_assoc()) {
    $departments[] = $row;
}

// Filters
$filter_dept = isset($_GET['dept']) ? (int)$_GET['dept'] : 0;
$filter_status = isset($_GET['status']) ? trim($_GET['status']) : '';
$filter_cert_type = isset($_GET['cert_type']) ? trim($_GET['cert_type']) : '';
$search_query = isset($_GET['q']) ? trim($_GET['q']) : '';

// Build Query
$where_clauses = ["1=1"];
$params = [];
$param_types = "";

if ($filter_dept > 0) {
    $where_clauses[] = "cr.department_id = ?";
    $params[] = $filter_dept;
    $param_types .= "i";
}

if (!empty($filter_status) && in_array($filter_status, ['pending', 'approved', 'completed', 'rejected'], true)) {
    $where_clauses[] = "cr.status = ?";
    $params[] = $filter_status;
    $param_types .= "s";
}

if (!empty($filter_cert_type) && in_array($filter_cert_type, ['diwariy', 'benma', 'hardook'], true)) {
    $where_clauses[] = "cr.certificate_type = ?";
    $params[] = $filter_cert_type;
    $param_types .= "s";
}

if (!empty($search_query)) {
    $where_clauses[] = "(cr.kurdish_name LIKE ? OR cr.english_name LIKE ? OR cr.phone_number LIKE ?)";
    $like_q = "%" . $search_query . "%";
    $params[] = $like_q;
    $params[] = $like_q;
    $params[] = $like_q;
    $param_types .= "sss";
}

$where_sql = implode(" AND ", $where_clauses);

$sql = "
    SELECT 
        cr.*, 
        d.department_name,
        u.username AS requested_by_user
    FROM certificate_request cr
    LEFT JOIN department d ON cr.department_id = d.department_id
    LEFT JOIN users u ON cr.requested_by = u.user_id
    WHERE {$where_sql}
    ORDER BY cr.id DESC
";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($param_types, ...$params);
}
$stmt->execute();
$requests_result = $stmt->get_result();

$requests = [];
while ($row = $requests_result->fetch_assoc()) {
    $requests[] = $row;
}
$stmt->close();

// Summary Stats
$stats = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'completed' => 0,
    'rejected' => 0
];

$stat_res = $conn->query("SELECT status, COUNT(*) as cnt FROM certificate_request GROUP BY status");
while ($row = $stat_res->fetch_assoc()) {
    $st = $row['status'];
    $cnt = (int)$row['cnt'];
    $stats['total'] += $cnt;
    if (isset($stats[$st])) {
        $stats[$st] = $cnt;
    }
}

include 'header.php';
include 'navbar.php';
?>

<!-- Fonts & Styles -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Kufi+Arabic:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<style>
    :root {
        --bg-main: #f8fafc;
        --card-bg: #ffffff;
        --text-primary: #0f172a;
        --text-secondary: #64748b;
        --border-color: #e2e8f0;
        --radius-lg: 20px;
        --radius-md: 14px;
        --radius-sm: 10px;
    }

    body {
        background-color: var(--bg-main) !important;
        font-family: 'Noto Kufi Arabic', 'Plus Jakarta Sans', sans-serif !important;
        color: var(--text-primary);
    }

    .registrant-wrapper {
        padding: 2.5rem 1rem 4rem;
        direction: rtl;
        text-align: right;
    }

    .registrant-container {
        max-width: 1280px;
        margin: 0 auto;
    }

    /* Page Header */
    .page-header-card {
        background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 60%, #0284c7 100%);
        border-radius: var(--radius-lg);
        padding: 2.2rem 2rem;
        color: #ffffff;
        margin-bottom: 2rem;
        box-shadow: 0 16px 32px -8px rgba(15, 23, 42, 0.25);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 1.5rem;
    }

    .header-info h1 {
        font-size: 1.8rem;
        font-weight: 800;
        margin: 0 0 0.4rem;
    }

    .header-info p {
        font-size: 0.95rem;
        color: #94a3b8;
        margin: 0;
    }

    /* Stats Grid Cards */
    .stats-grid {
        display: grid;
        grid-template-columns: repeat(5, 1fr);
        gap: 1.2rem;
        margin-bottom: 2rem;
    }

    .stat-card {
        background: #ffffff;
        border-radius: var(--radius-md);
        padding: 1.4rem 1.2rem;
        border: 1px solid var(--border-color);
        box-shadow: 0 4px 15px rgba(15, 23, 42, 0.03);
        display: flex;
        align-items: center;
        gap: 1rem;
        transition: all 0.25s ease;
    }

    .stat-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08);
    }

    .stat-icon {
        width: 52px;
        height: 52px;
        border-radius: 14px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        flex-shrink: 0;
    }

    .stat-icon.total { background: #e0f2fe; color: #0284c7; }
    .stat-icon.pending { background: #fef3c7; color: #d97706; }
    .stat-icon.approved { background: #dbeafe; color: #2563eb; }
    .stat-icon.completed { background: #dcfce7; color: #16a34a; }
    .stat-icon.rejected { background: #fee2e2; color: #dc2626; }

    .stat-details {
        display: flex;
        flex-direction: column;
    }

    .stat-val {
        font-size: 1.6rem;
        font-weight: 800;
        color: var(--text-primary);
        line-height: 1.1;
    }

    .stat-lbl {
        font-size: 0.85rem;
        font-weight: 600;
        color: var(--text-secondary);
        margin-top: 0.2rem;
    }

    /* Filter Section */
    .filter-card {
        background: #ffffff;
        border-radius: var(--radius-md);
        padding: 1.5rem;
        border: 1px solid var(--border-color);
        margin-bottom: 2rem;
        box-shadow: 0 4px 15px rgba(15, 23, 42, 0.03);
    }

    .filter-form-grid {
        display: grid;
        grid-template-columns: 2fr 1.5fr 1.5fr 1.5fr 1fr;
        gap: 1rem;
        align-items: flex-end;
    }

    .filter-group label {
        font-size: 0.88rem;
        font-weight: 600;
        color: #475569;
        margin-bottom: 0.4rem;
        display: block;
    }

    .filter-input, .filter-select {
        width: 100%;
        background-color: #f8fafc;
        border: 1px solid var(--border-color);
        border-radius: var(--radius-sm);
        padding: 0.65rem 0.9rem;
        font-size: 0.9rem;
        font-family: inherit;
        color: var(--text-primary);
        transition: all 0.2s ease;
    }

    .filter-input:focus, .filter-select:focus {
        outline: none;
        border-color: #0284c7;
        background-color: #ffffff;
        box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
    }

    .btn-filter-submit {
        background: #0284c7;
        color: #ffffff;
        border: none;
        border-radius: var(--radius-sm);
        padding: 0.65rem 1.2rem;
        font-size: 0.9rem;
        font-weight: 700;
        width: 100%;
        cursor: pointer;
        transition: all 0.2s ease;
    }

    .btn-filter-submit:hover {
        background: #0369a1;
    }

    /* Requests Table Card */
    .table-card {
        background: #ffffff;
        border-radius: var(--radius-lg);
        border: 1px solid var(--border-color);
        box-shadow: 0 8px 25px rgba(15, 23, 42, 0.04);
        overflow: hidden;
    }

    .table-responsive {
        margin: 0;
    }

    .custom-table {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
        text-align: right;
    }

    .custom-table th {
        background: #f8fafc;
        padding: 1rem 1.2rem;
        font-size: 0.88rem;
        font-weight: 700;
        color: #475569;
        border-bottom: 2px solid var(--border-color);
        white-space: nowrap;
    }

    .custom-table td {
        padding: 1.1rem 1.2rem;
        font-size: 0.92rem;
        border-bottom: 1px solid #f1f5f9;
        vertical-align: middle;
        color: var(--text-primary);
    }

    .custom-table tr:last-child td {
        border-bottom: none;
    }

    .custom-table tr:hover td {
        background-color: #f8fafc;
    }

    .student-name-box {
        display: flex;
        flex-direction: column;
    }

    .kurdish-name {
        font-weight: 700;
        font-size: 0.96rem;
        color: var(--text-primary);
    }

    .english-name {
        font-size: 0.82rem;
        color: var(--text-secondary);
        font-family: 'Plus Jakarta Sans', sans-serif;
    }

    /* Badges */
    .badge-custom {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        padding: 0.35rem 0.8rem;
        border-radius: 50px;
        font-size: 0.82rem;
        font-weight: 700;
        white-space: nowrap;
    }

    .badge-cert-diwariy { background: #e0f2fe; color: #0369a1; }
    .badge-cert-benma { background: #f0fdf4; color: #15803d; }
    .badge-cert-hardook { background: #fef3c7; color: #b45309; }

    .badge-status-pending { background: #fff7ed; color: #c2410c; border: 1px solid #ffedd5; }
    .badge-status-approved { background: #eff6ff; color: #1d4ed8; border: 1px solid #dbeafe; }
    .badge-status-completed { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
    .badge-status-rejected { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }

    /* Action Buttons */
    .btn-action {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        border: 1px solid var(--border-color);
        background: #ffffff;
        color: var(--text-secondary);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: all 0.2s ease;
        text-decoration: none;
    }

    .btn-action:hover {
        background: #0284c7;
        color: #ffffff;
        border-color: #0284c7;
    }

    .btn-action.btn-delete:hover {
        background: #dc2626;
        color: #ffffff;
        border-color: #dc2626;
    }

    /* Modals */
    .modal-content {
        border-radius: var(--radius-lg);
        border: none;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
        direction: rtl;
        text-align: right;
    }

    .modal-header {
        background: #f8fafc;
        border-bottom: 1px solid var(--border-color);
        border-radius: var(--radius-lg) var(--radius-lg) 0 0;
        padding: 1.2rem 1.5rem;
    }

    .modal-title {
        font-weight: 700;
        font-size: 1.15rem;
    }

    .modal-body {
        padding: 1.5rem;
    }

    @media (max-width: 1024px) {
        .stats-grid { grid-template-columns: repeat(3, 1fr); }
        .filter-form-grid { grid-template-columns: 1fr 1fr; }
    }

    @media (max-width: 640px) {
        .stats-grid { grid-template-columns: 1fr; }
        .filter-form-grid { grid-template-columns: 1fr; }
    }
</style>

<div class="registrant-wrapper">
    <div class="registrant-container">
        
        <!-- Header Card -->
        <div class="page-header-card">
            <div class="header-info">
                <h1><i class="fa-solid fa-clipboard-list me-2"></i> بەڕێوەبردنی داواکارییەکانی بڕوانامە (Registrant Dashboard)</h1>
                <p>پیشاندانی سەرجەم داواکارییە تۆمارکراوەکانی خوێندکاران بۆ وەرگرتنەوەی بڕوانامە</p>
            </div>
        </div>

        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-3 mb-4 font-weight-bold" role="alert">
                <i class="fa-solid fa-circle-check me-2"></i> <?php echo htmlspecialchars($success_msg); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-3 mb-4 font-weight-bold" role="alert">
                <i class="fa-solid fa-circle-exclamation me-2"></i> <?php echo htmlspecialchars($error_msg); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Stats Cards -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-icon total"><i class="fa-solid fa-folder-open"></i></div>
                <div class="stat-details">
                    <span class="stat-val"><?php echo $stats['total']; ?></span>
                    <span class="stat-lbl">سەرجەم داواکارییەکان</span>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon pending"><i class="fa-solid fa-hourglass-half"></i></div>
                <div class="stat-details">
                    <span class="stat-val"><?php echo $stats['pending']; ?></span>
                    <span class="stat-lbl">چاوەڕوانکراو (Pending)</span>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon approved"><i class="fa-solid fa-thumbs-up"></i></div>
                <div class="stat-details">
                    <span class="stat-val"><?php echo $stats['approved']; ?></span>
                    <span class="stat-lbl">پەسەندکراو (Approved)</span>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon completed"><i class="fa-solid fa-circle-check"></i></div>
                <div class="stat-details">
                    <span class="stat-val"><?php echo $stats['completed']; ?></span>
                    <span class="stat-lbl">تەواوکراو (Completed)</span>
                </div>
            </div>

            <div class="stat-card">
                <div class="stat-icon rejected"><i class="fa-solid fa-circle-xmark"></i></div>
                <div class="stat-details">
                    <span class="stat-val"><?php echo $stats['rejected']; ?></span>
                    <span class="stat-lbl">ڕەتکراوە (Rejected)</span>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="filter-card">
            <form method="GET" action="" class="filter-form-grid">
                <div class="filter-group">
                    <label><i class="fa-solid fa-magnifying-glass me-1"></i> گەڕان بەپێی ناو</label>
                    <input type="text" name="q" class="filter-input" placeholder="ناوی خوێندکار (کوردی یان ئینگلیزی)..." value="<?php echo htmlspecialchars($search_query); ?>">
                </div>

                <div class="filter-group">
                    <label><i class="fa-solid fa-building-columns me-1"></i> بەش</label>
                    <select name="dept" class="filter-select">
                        <option value="0">هەموو بەشەکان</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo (int)$dept['department_id']; ?>" <?php echo ($filter_dept === (int)$dept['department_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($dept['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-group">
                    <label><i class="fa-solid fa-certificate me-1"></i> جۆری بڕوانامە</label>
                    <select name="cert_type" class="filter-select">
                        <option value="">هەموو جۆرەکان</option>
                        <option value="diwariy" <?php echo ($filter_cert_type === 'diwariy') ? 'selected' : ''; ?>>دیواری (جیداری)</option>
                        <option value="benma" <?php echo ($filter_cert_type === 'benma') ? 'selected' : ''; ?>>بەنمرە (Transcript)</option>
                        <option value="hardook" <?php echo ($filter_cert_type === 'hardook') ? 'selected' : ''; ?>>هەردووکیان</option>
                    </select>
                </div>

                <div class="filter-group">
                    <label><i class="fa-solid fa-list-check me-1"></i> بارودۆخ</label>
                    <select name="status" class="filter-select">
                        <option value="">هەموو بارودۆخەکان</option>
                        <option value="pending" <?php echo ($filter_status === 'pending') ? 'selected' : ''; ?>>چاوەڕوانکراو (Pending)</option>
                        <option value="approved" <?php echo ($filter_status === 'approved') ? 'selected' : ''; ?>>پەسەندکراو (Approved)</option>
                        <option value="completed" <?php echo ($filter_status === 'completed') ? 'selected' : ''; ?>>تەواوکراو (Completed)</option>
                        <option value="rejected" <?php echo ($filter_status === 'rejected') ? 'selected' : ''; ?>>ڕەتکراوە (Rejected)</option>
                    </select>
                </div>

                <div class="filter-group">
                    <button type="submit" class="btn-filter-submit">
                        <i class="fa-solid fa-filter me-1"></i> پاڵاوتن
                    </button>
                </div>
            </form>
        </div>

        <!-- Requests Table -->
        <div class="table-card">
            <div class="table-responsive">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>ناوی خوێندکار</th>
                            <th>بەش</th>
                            <th>جۆری بڕوانامە</th>
                            <th>داواکردنەوە</th>
                            <th>مەبەست</th>
                            <th>بارودۆخ</th>
                            <th>کاتی داواکاری</th>
                            <th>کردارەکان</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($requests)): ?>
                            <tr>
                                <td colspan="9" class="text-center py-5 text-muted font-weight-bold">
                                    <i class="fa-solid fa-folder-open fa-2x mb-3 d-block opacity-50"></i>
                                    هیچ داواکارییەک نەدۆزرایەوە.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($requests as $req): ?>
                                <tr>
                                    <td><strong>#<?php echo (int)$req['id']; ?></strong></td>
                                    <td>
                                        <div class="student-name-box">
                                            <span class="kurdish-name"><?php echo htmlspecialchars($req['kurdish_name']); ?></span>
                                            <span class="english-name"><?php echo htmlspecialchars($req['english_name']); ?></span>
                                            <?php if (!empty($req['phone_number'])): ?>
                                                <span class="text-primary small font-weight-bold dir-ltr text-start mt-1"><i class="fa-solid fa-phone me-1"></i> <?php echo htmlspecialchars($req['phone_number']); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars($req['department_name'] ?? 'دیاری نەکراو'); ?></span></td>
                                    <td>
                                        <?php if ($req['certificate_type'] === 'diwariy'): ?>
                                            <span class="badge-custom badge-cert-diwariy"><i class="fa-solid fa-scroll"></i> دیواری</span>
                                        <?php elseif ($req['certificate_type'] === 'benma'): ?>
                                            <span class="badge-custom badge-cert-benma"><i class="fa-solid fa-file-lines"></i> بەنمرە</span>
                                        <?php else: ?>
                                            <span class="badge-custom badge-cert-hardook"><i class="fa-solid fa-layer-group"></i> هەردووکیان</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($req['attempt_type'] === 'first'): ?>
                                            <span class="badge bg-secondary">جاری یەکەم</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark" title="<?php echo htmlspecialchars($req['attempt_note'] ?? ''); ?>">
                                                دووەم یان زیاتر <i class="fa-solid fa-circle-info ms-1"></i>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="text-truncate d-inline-block" style="max-width: 180px;" title="<?php echo htmlspecialchars($req['purpose']); ?>">
                                            <?php echo htmlspecialchars($req['purpose']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($req['status'] === 'pending'): ?>
                                            <span class="badge-custom badge-status-pending"><i class="fa-solid fa-clock"></i> چاوەڕوانکراو</span>
                                        <?php elseif ($req['status'] === 'approved'): ?>
                                            <span class="badge-custom badge-status-approved"><i class="fa-solid fa-thumbs-up"></i> پەسەندکراو</span>
                                        <?php elseif ($req['status'] === 'completed'): ?>
                                            <span class="badge-custom badge-status-completed"><i class="fa-solid fa-circle-check"></i> تەواوکراو</span>
                                        <?php else: ?>
                                            <span class="badge-custom badge-status-rejected"><i class="fa-solid fa-circle-xmark"></i> ڕەتکراوە</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-muted small"><?php echo date('Y-m-d H:i', strtotime($req['requested_at'])); ?></td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <!-- Edit Status Button -->
                                            <button type="button" class="btn-action" data-bs-toggle="modal" data-bs-target="#statusModal<?php echo $req['id']; ?>" title="نوێکردنەوەی بارودۆخ">
                                                <i class="fa-solid fa-pen-to-square"></i>
                                            </button>
                                            
                                            <!-- View Details Button -->
                                            <button type="button" class="btn-action" data-bs-toggle="modal" data-bs-target="#viewModal<?php echo $req['id']; ?>" title="بینیی وردەکاری">
                                                <i class="fa-solid fa-eye"></i>
                                            </button>

                                            <!-- Delete Button (Triggers Modal) -->
                                            <button type="button" class="btn-action btn-delete" data-bs-toggle="modal" data-bs-target="#deleteModal<?php echo $req['id']; ?>" title="سڕینەوە">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <!-- Delete Confirmation Modal -->
                                <div class="modal fade" id="deleteModal<?php echo $req['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
                                            <div class="modal-body text-center p-4">
                                                <div class="mb-3">
                                                    <div style="width: 72px; height: 72px; border-radius: 50%; background: #fef2f2; color: #dc2626; display: inline-flex; align-items: center; justify-content: center; font-size: 2.2rem; border: 3px solid #fecaca; box-shadow: 0 8px 20px rgba(220, 38, 38, 0.15);">
                                                        <i class="fa-solid fa-triangle-exclamation"></i>
                                                    </div>
                                                </div>
                                                <h4 class="fw-bold text-dark mb-2">دڵنیایت لە سڕینەوەی ئەم داواکارییە؟</h4>
                                                <p class="text-muted mb-4 fs-6">
                                                    تۆ لەسەر سڕینەوەی سەرانسەری داواکاریی بڕوانامەی خوێندکار <br>
                                                    <strong class="text-dark"><?php echo htmlspecialchars($req['kurdish_name']); ?></strong> (داواکاری #<?php echo $req['id']; ?>) هەیت. ئەم کرداره پاشگەزبوونەوەی نییە!
                                                </p>

                                                <form method="POST" action="" class="d-flex justify-content-center gap-2">
                                                    <input type="hidden" name="action" value="delete_request">
                                                    <input type="hidden" name="req_id" value="<?php echo $req['id']; ?>">
                                                    
                                                    <button type="button" class="btn btn-light px-4 rounded-pill font-weight-bold" data-bs-dismiss="modal">
                                                        پاشگەزبوونەوە
                                                    </button>
                                                    <button type="submit" class="btn btn-danger px-4 rounded-pill font-weight-bold shadow-sm">
                                                        <i class="fa-solid fa-trash me-1"></i> بەڵێ، بسڕەوە
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Status Edit Modal -->
                                <div class="modal fade" id="statusModal<?php echo $req['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered">
                                        <div class="modal-content">
                                            <div class="modal-header">
                                                <h5 class="modal-title"><i class="fa-solid fa-pen-to-square me-1"></i> گۆڕینی بارودۆخی داواکاری #<?php echo $req['id']; ?></h5>
                                                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <form method="POST" action="">
                                                <div class="modal-body">
                                                    <input type="hidden" name="action" value="update_status">
                                                    <input type="hidden" name="req_id" value="<?php echo $req['id']; ?>">

                                                    <div class="mb-3">
                                                        <label class="form-label font-weight-bold">بارودۆخی داواکاری</label>
                                                        <select name="status" class="form-select" required>
                                                            <option value="pending" <?php echo ($req['status'] === 'pending') ? 'selected' : ''; ?>>⏳ چاوەڕوانکراو (Pending)</option>
                                                            <option value="approved" <?php echo ($req['status'] === 'approved') ? 'selected' : ''; ?>>👍 پەسەندکراو (Approved)</option>
                                                            <option value="completed" <?php echo ($req['status'] === 'completed') ? 'selected' : ''; ?>>🎓 تەواوکراو / ڕادەستکراو (Completed)</option>
                                                            <option value="rejected" <?php echo ($req['status'] === 'rejected') ? 'selected' : ''; ?>>❌ ڕەتکراوە (Rejected)</option>
                                                        </select>
                                                    </div>

                                                    <div class="mb-3">
                                                        <label class="form-label font-weight-bold">تێبینی یان هۆکار (ئارەزوومەندانە)</label>
                                                        <textarea name="status_note" class="form-content form-control" rows="3" placeholder="تێبینی بۆ خوێندکار یان لەسەر داواکارییەکە..."><?php echo htmlspecialchars($req['status_note'] ?? ''); ?></textarea>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">پاشگەزبوونەوە</button>
                                                    <button type="submit" class="btn btn-primary px-4">پاشەکەوتکردن</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- View Details Modal -->
                                <div class="modal fade" id="viewModal<?php echo $req['id']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-dialog-centered modal-lg">
                                        <div class="modal-content">
                                            <div class="modal-header">
                                                <h5 class="modal-title"><i class="fa-solid fa-graduation-cap me-1"></i> وردەکاری داواکاری بڕوانامە #<?php echo $req['id']; ?></h5>
                                                <button type="button" class="btn-close ms-0 me-auto" data-bs-dismiss="modal" aria-label="Close"></button>
                                            </div>
                                            <div class="modal-body">
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <strong>ناوی کوردی:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1"><?php echo htmlspecialchars($req['kurdish_name']); ?></p>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <strong>ناوی ئینگلیزی:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1 en-font"><?php echo htmlspecialchars($req['english_name']); ?></p>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <strong>ژمارەی تەلەفۆن / پەیوەندی:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1 en-font"><i class="fa-solid fa-phone me-1 text-primary"></i> <?php echo htmlspecialchars($req['phone_number'] ?? 'دیاری نەکراو'); ?></p>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <strong>بەش:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1"><?php echo htmlspecialchars($req['department_name'] ?? 'دیاری نەکراو'); ?></p>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <strong>جۆری بڕوانامە:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1">
                                                            <?php 
                                                                if ($req['certificate_type'] === 'diwariy') echo 'بڕوانامەی دیواری (جیداری)';
                                                                elseif ($req['certificate_type'] === 'benma') echo 'بڕوانامەی بەنمرە (Transcript)';
                                                                else echo 'هەردووکیان (دیواری و بەنمرە)';
                                                            ?>
                                                        </p>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <strong>داواکردنەوە:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1">
                                                            <?php echo ($req['attempt_type'] === 'first') ? 'جاری یەکەم' : 'دووەم یان زیاتر'; ?>
                                                        </p>
                                                    </div>
                                                    <?php if (!empty($req['attempt_note'])): ?>
                                                        <div class="col-md-12">
                                                            <strong>تێبینی داواکردنەوەی دووەم:</strong>
                                                            <p class="text-dark bg-warning bg-opacity-10 p-2 rounded border border-warning mt-1"><?php echo htmlspecialchars($req['attempt_note']); ?></p>
                                                        </div>
                                                    <?php endif; ?>
                                                    <div class="col-md-12">
                                                        <strong>مەبەست لە داواکردنی بڕوانامە:</strong>
                                                        <p class="text-dark bg-light p-2 rounded border mt-1"><?php echo htmlspecialchars($req['purpose']); ?></p>
                                                    </div>
                                                    <?php if (!empty($req['status_note'])): ?>
                                                        <div class="col-md-12">
                                                            <strong>تێبینی کۆتایی تۆمارگە / بەڕێوەبەر:</strong>
                                                            <p class="text-primary bg-primary bg-opacity-10 p-2 rounded border border-primary mt-1"><?php echo htmlspecialchars($req['status_note']); ?></p>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">داخستن</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</div>

<?php include 'footer.php'; ?>
