<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}
header("Location: department_documents.php?tab=incoming");
exit();
?>

// Auto-create status table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `unit_document_status` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `document_id` int(11) NOT NULL,
  `department_id` varchar(50) NOT NULL,
  `status` enum('pending','done') NOT NULL DEFAULT 'pending',
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `doc_dept_unique` (`document_id`, `department_id`),
  KEY `idx_doc_id` (`document_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

// Find user's departments
$user_depts = [];
$is_dept_head = false;

// 1. Is head of department?
$stmt = $conn->prepare("SELECT department_id FROM department WHERE head_user_id = ?");
if ($stmt) {
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $user_depts[] = (string)$r['department_id'];
        $is_dept_head = true;
    }
    $stmt->close();
}

// 2. Is teacher in department?
$res_t = $conn->query("SHOW COLUMNS FROM teachers LIKE 'department_id'");
if ($res_t && $res_t->num_rows > 0) {
    $stmt = $conn->prepare("SELECT department_id FROM teachers WHERE user_id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            if (!empty($r['department_id'])) {
                $user_depts[] = (string)$r['department_id'];
            }
        }
        $stmt->close();
    }
}

// 3. Is student in department?
$res_s = $conn->query("SHOW COLUMNS FROM students LIKE 'department_id'");
if ($res_s && $res_s->num_rows > 0) {
    $stmt = $conn->prepare("SELECT department_id FROM students WHERE user_id = ?");
    if ($stmt) {
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            if (!empty($r['department_id'])) {
                $user_depts[] = (string)$r['department_id'];
            }
        }
        $stmt->close();
    }
}

$user_depts = array_unique($user_depts);

// Fetch all department names for display
$dept_map = [
    'admin' => 'بەشی کارگێڕی (Administration)'
];
$res_dept = $conn->query("SELECT department_id, department_name FROM department");
if ($res_dept) {
    while ($r = $res_dept->fetch_assoc()) {
        $dept_map[(string)$r['department_id']] = $r['department_name'];
    }
}

// Fetch documents
$docs = [];
$res = $conn->query("SELECT * FROM unit_documents ORDER BY created_at DESC");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        // Exclude documents sent by the current user from received list
        if ((int)$r['sender_id'] === $user_id) {
            continue;
        }

        $targets = json_decode($r['target_departments'], true);
        if (!is_array($targets)) $targets = [];
        
        $str_targets = array_map('strval', $targets);
        
        $intersect = array_intersect($user_depts, $str_targets);
        if (!empty($intersect) || in_array('all', $str_targets) || $role_id == 8) {
            // Determine relevant dept ID for this user for status tracking
            $matched_dept = !empty($intersect) ? reset($intersect) : (in_array('admin', $str_targets) ? 'admin' : reset($str_targets));
            if (!$matched_dept && !empty($user_depts)) {
                $matched_dept = reset($user_depts);
            }
            if (!$matched_dept) {
                $matched_dept = 'admin';
            }
            $r['matched_dept'] = (string)$matched_dept;
            $docs[] = $r;
        }
    }
}

// Preload statuses for matched documents
$doc_ids = array_column($docs, 'id');
$statuses_map = []; // [doc_id => status]
if (!empty($doc_ids)) {
    $in_clause = implode(',', array_map('intval', $doc_ids));
    $res_st = $conn->query("SELECT document_id, department_id, status FROM unit_document_status WHERE document_id IN ($in_clause)");
    if ($res_st) {
        while ($st_row = $res_st->fetch_assoc()) {
            $statuses_map[$st_row['document_id'] . '_' . $st_row['department_id']] = $st_row['status'];
        }
    }
}

// Compute metrics
$count_total = count($docs);
$count_pending = 0;
$count_done = 0;

foreach ($docs as &$d) {
    $key = $d['id'] . '_' . $d['matched_dept'];
    $current_st = $statuses_map[$key] ?? 'pending';
    $d['current_status'] = $current_st;
    if ($current_st === 'done') {
        $count_done++;
    } else {
        $count_pending++;
    }
}
unset($d);

include 'header.php';
include 'navbar.php'; 
?>

<!-- Font Awesome & Kurdish Google Fonts -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Vazirmatn:wght@300;400;500;600;700;800&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">

<style>
    :root {
        --font-kurdish: 'Vazirmatn', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Tahoma, sans-serif;
        --color-slate-50: #f8fafc;
        --color-slate-100: #f1f5f9;
        --color-slate-200: #e2e8f0;
        --color-slate-300: #cbd5e1;
        --color-slate-400: #94a3b8;
        --color-slate-500: #64748b;
        --color-slate-600: #475569;
        --color-slate-700: #334155;
        --color-slate-800: #1e293b;
        --color-slate-900: #0f172a;
        --color-primary-600: #4f46e5;
        --color-primary-700: #4338ca;
        --color-warning-50: #fffbeb;
        --color-warning-100: #fef3c7;
        --color-warning-600: #d97706;
        --color-warning-700: #b45309;
        --color-success-50: #f0fdf4;
        --color-success-100: #dcfce7;
        --color-success-600: #16a34a;
        --color-success-700: #15803d;
        --radius-sm: 8px;
        --radius-md: 12px;
        --radius-lg: 16px;
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
    }

    body {
        font-family: var(--font-kurdish);
        background-color: var(--color-slate-50);
        color: var(--color-slate-800);
        line-height: 1.7;
        direction: rtl;
        text-align: right;
    }

    .page-wrapper {
        width: 100%;
        max-width: 100%;
        margin: 0;
        padding: 24px 20px 48px;
    }

    @media (min-width: 768px) {
        .page-wrapper {
            padding: 28px 32px 64px;
        }
    }

    .page-header {
        display: flex;
        flex-direction: column;
        gap: 6px;
        margin-bottom: 24px;
    }

    .page-title {
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--color-slate-900);
        letter-spacing: -0.02em;
        margin: 0;
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .page-title i {
        color: var(--color-primary-600);
    }
    .page-subtitle {
        font-size: 0.875rem;
        color: var(--color-slate-500);
        margin: 0;
    }

    /* Metric Chips */
    .metric-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 16px;
        margin-bottom: 24px;
    }
    .metric-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-md);
        padding: 16px 18px;
        display: flex;
        align-items: center;
        gap: 14px;
        box-shadow: var(--shadow-card);
    }
    .metric-icon-wrap {
        width: 44px;
        height: 44px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }
    .metric-icon-all { background: #e0e7ff; color: #4338ca; }
    .metric-icon-pending { background: #fef3c7; color: #b45309; }
    .metric-icon-done { background: #dcfce7; color: #15803d; }
    .metric-value {
        font-size: 1.4rem;
        font-weight: 800;
        color: var(--color-slate-900);
        line-height: 1.2;
    }
    .metric-label {
        font-size: 0.8125rem;
        color: var(--color-slate-500);
        font-weight: 600;
    }

    .custom-panel {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-card);
        overflow: hidden;
    }

    .panel-body {
        padding: 22px;
    }

    .table-toolbar {
        display: flex;
        flex-direction: column;
        gap: 14px;
        margin-bottom: 20px;
    }
    @media (min-width: 992px) {
        .table-toolbar {
            flex-direction: row;
            align-items: center;
            justify-content: space-between;
        }
    }

    .search-box-wrap {
        position: relative;
        flex-grow: 1;
        max-width: 380px;
    }
    .search-box-wrap i {
        position: absolute;
        right: 12px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--color-slate-400);
        font-size: 0.875rem;
    }
    .search-input-custom {
        width: 100%;
        height: 40px;
        padding-right: 36px;
        padding-left: 14px;
        font-size: 0.8125rem;
        border: 1px solid var(--color-slate-300);
        border-radius: var(--radius-sm);
        outline: none;
        transition: all 0.15s ease;
        text-align: right;
    }
    .search-input-custom:focus {
        border-color: var(--color-primary-600);
        box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
    }

    .filter-pills {
        display: flex;
        align-items: center;
        gap: 6px;
        overflow-x: auto;
        padding-bottom: 2px;
        flex-wrap: wrap;
    }
    .filter-pill {
        padding: 6px 14px;
        font-size: 0.78rem;
        font-weight: 600;
        border-radius: 20px;
        border: 1px solid var(--color-slate-200);
        background: #ffffff;
        color: var(--color-slate-600);
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.15s ease;
    }
    .filter-pill:hover {
        border-color: var(--color-slate-300);
        background: var(--color-slate-100);
    }
    .filter-pill.active {
        background: var(--color-slate-900);
        color: #ffffff;
        border-color: var(--color-slate-900);
    }
    .filter-pill.filter-pending.active {
        background: #b45309;
        border-color: #b45309;
        color: #ffffff;
    }
    .filter-pill.filter-done.active {
        background: #15803d;
        border-color: #15803d;
        color: #ffffff;
    }

    .docs-table-responsive {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .docs-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        font-size: 0.875rem;
    }
    .docs-table th {
        background: var(--color-slate-50);
        color: var(--color-slate-600);
        font-weight: 700;
        font-size: 0.78rem;
        letter-spacing: 0.02em;
        padding: 14px 16px;
        border-bottom: 1px solid var(--color-slate-200);
        white-space: nowrap;
        text-align: right;
    }
    .docs-table td {
        padding: 14px 16px;
        border-bottom: 1px solid var(--color-slate-100);
        vertical-align: middle;
        text-align: right;
    }
    .docs-table tbody tr:hover {
        background: var(--color-slate-50);
    }
    .docs-table tbody tr:last-child td {
        border-bottom: none;
    }

    .doc-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 700;
        white-space: nowrap;
    }
    .badge-official { background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; }
    .badge-guide { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
    .badge-notice { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }

    /* Status Badges */
    .badge-status {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 12px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 700;
        white-space: nowrap;
        transition: all 0.2s ease;
    }
    .badge-pending {
        background: var(--color-warning-100);
        color: var(--color-warning-700);
        border: 1px solid #fcd34d;
    }
    .badge-done {
        background: var(--color-success-100);
        color: var(--color-success-700);
        border: 1px solid #86efac;
    }

    /* Status Action Button Group (Pending / Done) */
    .status-toggle-group {
        display: inline-flex;
        align-items: center;
        background: var(--color-slate-100);
        padding: 3px;
        border-radius: var(--radius-sm);
        border: 1px solid var(--color-slate-200);
        gap: 2px;
    }
    .btn-toggle-status {
        border: none;
        background: transparent;
        color: var(--color-slate-600);
        font-size: 0.75rem;
        font-weight: 700;
        padding: 5px 12px;
        border-radius: 6px;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        cursor: pointer;
        transition: all 0.18s ease;
        white-space: nowrap;
        user-select: none;
    }
    .btn-toggle-status:hover {
        color: var(--color-slate-900);
        background: rgba(255, 255, 255, 0.6);
    }
    .btn-toggle-status.active.pending-active {
        background: #fef3c7;
        color: #92400e;
        box-shadow: 0 1px 3px rgba(0,0,0,0.08);
        border: 1px solid #fde68a;
    }
    .btn-toggle-status.active.done-active {
        background: #15803d;
        color: #ffffff;
        box-shadow: 0 1px 3px rgba(0,0,0,0.12);
    }
    .btn-toggle-status:disabled {
        opacity: 0.6;
        cursor: not-allowed;
    }

    .btn-view-doc {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 14px;
        background: var(--color-slate-900);
        color: #ffffff;
        font-size: 0.8125rem;
        font-weight: 600;
        border-radius: var(--radius-sm);
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .btn-view-doc:hover {
        background: var(--color-primary-600);
        color: #ffffff;
        transform: translateY(-1px);
    }

    .empty-state {
        text-align: center;
        padding: 48px 20px;
        color: var(--color-slate-400);
    }
    .empty-state i {
        font-size: 3rem;
        margin-bottom: 16px;
        color: var(--color-slate-300);
    }

    /* Toast Notification */
    .status-toast-container {
        position: fixed;
        bottom: 24px;
        left: 24px;
        z-index: 9999;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .status-toast {
        background: #1e293b;
        color: #ffffff;
        padding: 12px 18px;
        border-radius: var(--radius-md);
        font-size: 0.84rem;
        font-weight: 600;
        display: flex;
        align-items: center;
        gap: 10px;
        box-shadow: 0 10px 25px -5px rgba(0,0,0,0.25);
        animation: toastSlideUp 0.3s ease;
        direction: rtl;
    }
    .status-toast.toast-success { border-right: 4px solid #22c55e; }
    .status-toast.toast-warning { border-right: 4px solid #f59e0b; }
    .status-toast.toast-error { border-right: 4px solid #ef4444; }
    @keyframes toastSlideUp {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>

<div class="page-wrapper" dir="rtl">
    <div class="page-header d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
        <div>
            <h1 class="page-title">
                <i class="fas fa-inbox"></i>
                نووسراوە وەرگیراوەکان
            </h1>
            <p class="page-subtitle">
                سەرجەم نووسراوە فەرمییەکان، ڕێنمایی و گشتاندنەکان بە دۆخی لە چاوەڕوانیدایە و تەواوکراو.
            </p>
        </div>
        <?php if ($is_dept_head || $role_id == 8): ?>
        <div>
            <a href="manage_unit_documents.php" class="btn btn-primary btn-sm px-3 py-2 fw-semibold shadow-sm">
                <i class="fas fa-paper-plane ms-1"></i> ناردنی نووسراو
            </a>
        </div>
        <?php endif; ?>
    </div>

    <!-- Summary Metrics -->
    <div class="metric-grid">
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-all">
                <i class="fas fa-file-invoice"></i>
            </div>
            <div>
                <div class="metric-value" id="metricTotal"><?= $count_total ?></div>
                <div class="metric-label">گشت نووسراوەکان</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-pending">
                <i class="fas fa-clock"></i>
            </div>
            <div>
                <div class="metric-value" id="metricPending"><?= $count_pending ?></div>
                <div class="metric-label">لە چاوەڕوانیدایە</div>
            </div>
        </div>
        <div class="metric-card">
            <div class="metric-icon-wrap metric-icon-done">
                <i class="fas fa-check-circle"></i>
            </div>
            <div>
                <div class="metric-value" id="metricDone"><?= $count_done ?></div>
                <div class="metric-label">تەواوکراوە</div>
            </div>
        </div>
    </div>

    <div class="custom-panel">
        <div class="panel-body">
            <!-- Toolbar -->
            <div class="table-toolbar">
                <div class="search-box-wrap">
                    <i class="fas fa-search"></i>
                    <input type="text" id="recvSearchInput" class="search-input-custom" placeholder="گەڕان لە نووسراوەکاندا...">
                </div>
                <div class="filter-pills">
                    <button type="button" class="filter-pill active" data-filter="all">هەمووی</button>
                    <button type="button" class="filter-pill filter-pending" data-filter="status-pending">
                        <i class="fas fa-clock ms-1"></i> لە چاوەڕوانیدایە
                    </button>
                    <button type="button" class="filter-pill filter-done" data-filter="status-done">
                        <i class="fas fa-check-circle ms-1"></i> تەواوکراوە
                    </button>
                    <span class="text-slate-300 d-none d-md-inline">|</span>
                    <button type="button" class="filter-pill" data-filter="type-نووسراوی فەرمی">نووسراوی فەرمی</button>
                    <button type="button" class="filter-pill" data-filter="type-ڕێنمایی">ڕێنمایی</button>
                    <button type="button" class="filter-pill" data-filter="type-ئاگاداری">ئاگاداری</button>
                </div>
            </div>

            <!-- Table -->
            <div class="docs-table-responsive">
                <table class="docs-table" id="recvDocsTable">
                    <thead>
                        <tr>
                            <th>جۆری نووسراو</th>
                            <th>ناونیشانی نووسراو</th>
                            <th>بەرواری ناردن</th>
                            <th>دۆخ</th>
                            <th>گۆڕینی دۆخ</th>
                            <th>پەڕگە</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($docs)): ?>
                            <tr id="emptyRecvRow">
                                <td colspan="6">
                                    <div class="empty-state">
                                        <i class="fas fa-folder-open"></i>
                                        <h4 class="fw-bold text-slate-700">هیچ نووسراوێک وەرنەگیراوە</h4>
                                        <p class="text-slate-500">تا ئێستا هیچ نووسراوێک بۆ بەشەکەت نەهاتووە.</p>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($docs as $doc): ?>
                                <?php 
                                    $type = $doc['document_type'];
                                    $badge_class = 'badge-official';
                                    $icon = 'fa-stamp';
                                    if ($type === 'ڕێنمایی') {
                                        $badge_class = 'badge-guide';
                                        $icon = 'fa-book-bookmark';
                                    } elseif ($type === 'ئاگاداری') {
                                        $badge_class = 'badge-notice';
                                        $icon = 'fa-bullhorn';
                                    }
                                    $status = $doc['current_status'];
                                    $dept_for_status = $doc['matched_dept'];
                                ?>
                                <tr class="recv-doc-row" 
                                    id="docRow-<?= $doc['id'] ?>"
                                    data-type="type-<?= htmlspecialchars($type) ?>" 
                                    data-status="status-<?= $status ?>">
                                    <td>
                                        <span class="doc-badge <?= $badge_class ?>">
                                            <i class="fas <?= $icon ?>"></i>
                                            <?= htmlspecialchars($type) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-slate-900">
                                            <?= htmlspecialchars($doc['title']) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="text-slate-600" style="font-size: 0.8125rem; font-variant-numeric: tabular-nums;">
                                            <i class="far fa-calendar-alt text-slate-400 ms-1"></i>
                                            <?= date('Y-m-d h:i A', strtotime($doc['created_at'])) ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div id="statusBadgeWrap-<?= $doc['id'] ?>">
                                            <?php if ($status === 'done'): ?>
                                                <span class="badge-status badge-done">
                                                    <i class="fas fa-check-circle"></i>
                                                    تەواوکراوە
                                                </span>
                                            <?php else: ?>
                                                <span class="badge-status badge-pending">
                                                    <i class="fas fa-clock"></i>
                                                    لە چاوەڕوانیدایە
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <!-- Pending & Done Action Buttons -->
                                        <div class="status-toggle-group" id="toggleGroup-<?= $doc['id'] ?>">
                                            <button type="button" 
                                                    class="btn-toggle-status pending-btn <?= ($status === 'pending') ? 'active pending-active' : '' ?>"
                                                    onclick="handleStatusToggle(<?= $doc['id'] ?>, '<?= htmlspecialchars($dept_for_status) ?>', 'pending', this)"
                                                    title="نیشانکردن وەک لە چاوەڕوانیدایە">
                                                <i class="fas fa-clock"></i>
                                                <span>لە چاوەڕوانیدایە</span>
                                            </button>
                                            <button type="button" 
                                                    class="btn-toggle-status done-btn <?= ($status === 'done') ? 'active done-active' : '' ?>"
                                                    onclick="handleStatusToggle(<?= $doc['id'] ?>, '<?= htmlspecialchars($dept_for_status) ?>', 'done', this)"
                                                    title="نیشانکردن وەک تەواوکراو">
                                                <i class="fas fa-check"></i>
                                                <span>تەواوکراوە</span>
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="d-flex justify-content-start">
                                            <a href="<?= htmlspecialchars($doc['file_path']) ?>" target="_blank" class="btn-view-doc">
                                                <i class="fas fa-eye ms-1"></i>
                                                <span>پیشاندان</span>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Toast Container -->
<div class="status-toast-container" id="toastContainer"></div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('recvSearchInput');
    const filterPills = document.querySelectorAll('.filter-pill');
    const rows = document.querySelectorAll('.recv-doc-row');

    let activeFilter = 'all';

    function filterTable() {
        const query = searchInput ? searchInput.value.toLowerCase().trim() : '';

        rows.forEach(row => {
            const rowType = row.getAttribute('data-type');
            const rowStatus = row.getAttribute('data-status');
            const rowText = row.textContent.toLowerCase();

            let matchesFilter = (activeFilter === 'all');
            if (activeFilter.startsWith('status-')) {
                matchesFilter = (rowStatus === activeFilter);
            } else if (activeFilter.startsWith('type-')) {
                matchesFilter = (rowType === activeFilter);
            }

            const matchesSearch = (!query || rowText.includes(query));

            row.style.display = (matchesFilter && matchesSearch) ? '' : 'none';
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', filterTable);
    }

    filterPills.forEach(pill => {
        pill.addEventListener('click', function() {
            filterPills.forEach(p => p.classList.remove('active'));
            this.classList.add('active');
            activeFilter = this.getAttribute('data-filter');
            filterTable();
        });
    });
});

// Toast notification helper
function showToast(message, type = 'success') {
    const container = document.getElementById('toastContainer');
    if (!container) return;

    const toast = document.createElement('div');
    toast.className = 'status-toast toast-' + type;
    
    let icon = '<i class="fas fa-check-circle text-success fs-5"></i>';
    if (type === 'warning') icon = '<i class="fas fa-clock text-warning fs-5"></i>';
    if (type === 'error') icon = '<i class="fas fa-exclamation-triangle text-danger fs-5"></i>';

    toast.innerHTML = icon + '<span>' + message + '</span>';
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateY(10px)';
        toast.style.transition = 'all 0.3s ease';
        setTimeout(() => toast.remove(), 300);
    }, 3500);
}

// Handle status toggle via AJAX
function handleStatusToggle(docId, deptId, targetStatus, clickedBtn) {
    const toggleGroup = document.getElementById('toggleGroup-' + docId);
    const row = document.getElementById('docRow-' + docId);
    const badgeWrap = document.getElementById('statusBadgeWrap-' + docId);
    const buttons = toggleGroup ? toggleGroup.querySelectorAll('.btn-toggle-status') : [];

    // If already active, do nothing
    if (clickedBtn && clickedBtn.classList.contains('active')) {
        return;
    }

    // Disable buttons temporarily
    buttons.forEach(b => b.disabled = true);

    fetch('update_document_status.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json'
        },
        body: JSON.stringify({
            document_id: docId,
            department_id: deptId,
            status: targetStatus
        })
    })
    .then(res => res.json())
    .then(data => {
        buttons.forEach(b => b.disabled = false);
        if (data.success) {
            // Update buttons active class
            buttons.forEach(b => {
                b.classList.remove('active', 'pending-active', 'done-active');
            });
            if (targetStatus === 'done') {
                const doneBtn = toggleGroup.querySelector('.done-btn');
                if (doneBtn) doneBtn.classList.add('active', 'done-active');
            } else {
                const pendingBtn = toggleGroup.querySelector('.pending-btn');
                if (pendingBtn) pendingBtn.classList.add('active', 'pending-active');
            }

            // Update row data-status
            if (row) {
                row.setAttribute('data-status', 'status-' + targetStatus);
            }

            // Update status badge HTML
            if (badgeWrap) {
                if (targetStatus === 'done') {
                    badgeWrap.innerHTML = '<span class="badge-status badge-done"><i class="fas fa-check-circle"></i> تەواوکراوە</span>';
                } else {
                    badgeWrap.innerHTML = '<span class="badge-status badge-pending"><i class="fas fa-clock"></i> لە چاوەڕوانیدایە</span>';
                }
            }

            // Recalculate metrics on UI
            recalculateMetrics();

            showToast(data.message, targetStatus === 'done' ? 'success' : 'warning');
        } else {
            showToast(data.message || 'هەڵەیەک ڕوویدا لە کاتی نوێکردنەوەدا.', 'error');
        }
    })
    .catch(err => {
        buttons.forEach(b => b.disabled = false);
        showToast('کێشەیەک لە پەیوەندی بە ڕاژەکار ڕوویدا.', 'error');
        console.error(err);
    });
}

function recalculateMetrics() {
    const allRows = document.querySelectorAll('.recv-doc-row');
    let done = 0;
    let pending = 0;

    allRows.forEach(r => {
        const st = r.getAttribute('data-status');
        if (st === 'status-done') done++;
        else pending++;
    });

    const mTotal = document.getElementById('metricTotal');
    const mPending = document.getElementById('metricPending');
    const mDone = document.getElementById('metricDone');

    if (mTotal) mTotal.textContent = allRows.length;
    if (mPending) mPending.textContent = pending;
    if (mDone) mDone.textContent = done;
}
</script>

<?php include 'footer.php'; ?>
