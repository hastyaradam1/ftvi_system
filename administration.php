<?php
// Start session
session_start();

// Check if the user is logged in and authorized (Super Admin, Teacher, Supervisor, Administration, Dean)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 3, 4, 8, 10])) {
    header("Location: index.php");
    exit();
}

$user_role = (int)$_SESSION['role_id'];
$is_dean = ($user_role === 10);

include 'db_connection.php';
$user_id = $_SESSION['user_id'];

// Fetch stats for administration dashboard
$total_docs = 0;
$res_stat = $conn->query("SELECT COUNT(*) AS total FROM unit_documents");
if ($res_stat && $r = $res_stat->fetch_assoc()) {
    $total_docs = $r['total'];
}

// Staff count (all roles except Teacher & Student)
$total_staff = 0;
$res_staff = $conn->query("SELECT COUNT(*) AS total FROM users WHERE role_id NOT IN (2,3)");
if ($res_staff && $rs = $res_staff->fetch_assoc()) {
    $total_staff = (int)$rs['total'];
}

$total_leaves = 0;
$res_leaves = $conn->query("SHOW TABLES LIKE 'employee_leaves'");
if ($res_leaves && $res_leaves->num_rows > 0) {
    if (isset($_SESSION['role_id']) && $_SESSION['role_id'] == 3) {
        $q_leaves = $conn->prepare("SELECT COUNT(*) AS total FROM employee_leaves WHERE created_by = ?");
        if ($q_leaves) {
            $q_leaves->bind_param("i", $user_id);
            $q_leaves->execute();
            $rl = $q_leaves->get_result()->fetch_assoc();
            $total_leaves = (int)($rl['total'] ?? 0);
            $q_leaves->close();
        }
    } else {
        $q_leaves = $conn->query("SELECT COUNT(*) AS total FROM employee_leaves");
        if ($q_leaves && $rl = $q_leaves->fetch_assoc()) {
            $total_leaves = (int)($rl['total'] ?? 0);
        }
    }
}

$total_ministry_guidelines = 0;
$total_institute_guidelines = 0;
$chk_guide = $conn->query("SHOW TABLES LIKE 'guidelines'");
if ($chk_guide && $chk_guide->num_rows > 0) {
    $res_g = $conn->query("SELECT type, COUNT(*) AS cnt FROM guidelines GROUP BY type");
    if ($res_g) {
        while ($rg = $res_g->fetch_assoc()) {
            if ($rg['type'] === 'ministry') $total_ministry_guidelines = (int)$rg['cnt'];
            if ($rg['type'] === 'institute') $total_institute_guidelines = (int)$rg['cnt'];
        }
    }
}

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
        --radius-md: 12px;
        --radius-lg: 16px;
        --shadow-card: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -2px rgba(0, 0, 0, 0.05);
        --shadow-hover: 0 10px 15px -3px rgba(0, 0, 0, 0.07), 0 4px 6px -4px rgba(0, 0, 0, 0.05);
    }

    body {
        font-family: var(--font-kurdish);
        background-color: var(--color-slate-50);
        color: var(--color-slate-800);
        line-height: 1.7;
        direction: rtl;
        text-align: right;
    }

    .dashboard-wrapper {
        max-width: 1440px;
        margin: 0 auto;
        padding: 32px 20px 64px;
    }

    .welcome-banner {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        padding: 26px 30px;
        margin-bottom: 32px;
        box-shadow: var(--shadow-card);
    }
    .welcome-banner h1 {
        font-size: 1.625rem;
        font-weight: 800;
        color: var(--color-slate-900);
        letter-spacing: -0.02em;
        margin-bottom: 6px;
    }
    .welcome-banner p {
        color: var(--color-slate-500);
        font-size: 0.9375rem;
        margin: 0;
    }

    .btn-back-link {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 7px 16px;
        border-radius: 9999px;
        font-size: 0.875rem;
        font-weight: 600;
        color: var(--color-slate-700);
        background: var(--color-slate-100);
        border: 1px solid var(--color-slate-300);
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .btn-back-link:hover {
        background: #ffffff;
        color: var(--color-primary-600);
        border-color: var(--color-primary-600);
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
        text-decoration: none;
    }

    .dashboard-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
        gap: 24px;
    }

    .dashboard-card {
        background: #ffffff;
        border: 1px solid var(--color-slate-200);
        border-radius: var(--radius-lg);
        padding: 24px;
        transition: all 0.2s ease;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        box-shadow: var(--shadow-card);
        cursor: pointer;
        position: relative;
        overflow: hidden;
    }
    .dashboard-card:hover {
        border-color: var(--color-slate-300);
        box-shadow: var(--shadow-hover);
        transform: translateY(-2px);
    }

    .card-top {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        margin-bottom: 16px;
    }
    .card-icon {
        width: 48px;
        height: 48px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
        border-radius: var(--radius-md);
        background: #eef2ff;
        color: var(--color-primary-600);
    }
    .card-badge {
        font-size: 0.75rem;
        font-weight: 700;
        padding: 5px 12px;
        border-radius: 20px;
        background: var(--color-slate-100);
        color: var(--color-slate-700);
        border: 1px solid var(--color-slate-200);
        font-variant-numeric: tabular-nums;
    }

    .card-title {
        font-size: 1.15rem;
        font-weight: 700;
        color: var(--color-slate-900);
        margin-bottom: 8px;
    }
    .card-text {
        font-size: 0.875rem;
        color: var(--color-slate-500);
        line-height: 1.6;
        margin-bottom: 24px;
    }

    .card-action-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        width: 100%;
        height: 44px;
        background: var(--color-slate-900);
        color: #ffffff;
        text-decoration: none;
        border-radius: 8px;
        font-weight: 600;
        font-size: 0.9rem;
        transition: all 0.15s ease;
    }
    .dashboard-card:hover .card-action-btn {
        background: var(--color-primary-600);
        color: #ffffff;
    }
    .card-action-btn i {
        font-size: 0.85rem;
        transition: transform 0.2s ease;
    }
    .dashboard-card:hover .card-action-btn i {
        transform: translateX(-4px);
    }
    .card-icon.icon-leave { background: #fef3c7; color: #d97706; }
    .card-icon.icon-activities { background: #e0f2fe; color: #0284c7; }
    .card-icon.icon-academic { background: #ede9fe; color: #7c3aed; }
    .card-icon.icon-staff { background: #fce7f3; color: #db2777; }
    .card-icon.icon-ministry { background: #ecfdf5; color: #059669; }
    .card-icon.icon-institute { background: #ffedd5; color: #ea580c; }
</style>

<div class="dashboard-wrapper" dir="rtl">
    <div class="welcome-banner">
        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h1 style="margin-bottom: 0;">بەخێربێیت بۆ بەشی کارگێڕی</h1>
                <?php if ($is_dean): ?>
                    <span style="display: inline-flex; align-items: center; gap: 6px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; padding: 4px 12px; border-radius: 9999px; font-weight: 700; font-size: 0.8rem;">
                        <i class="fas fa-user-shield"></i>
                        <span>ڕاگری پەیمانگە (تەنها دەسەڵاتی بینین)</span>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (isset($_SESSION['role_id']) && $_SESSION['role_id'] == 3): ?>
                <a href="teacher_dashboard.php" class="btn-back-link">
                    <span>گەڕانەوە بۆ داشبۆردی مامۆستا</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            <?php else: ?>
                <a href="admin_dashboard.php" class="btn-back-link">
                    <span>گەڕانەوە بۆ سەرەکی</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            <?php endif; ?>
        </div>
        <p>بەڕێوەبردن، دەرکردن و ناردنی نووسراوە فەرمییەکان، ڕێنماییەکان و ئاگادارییەکان بۆ سەرجەم بەشەکان.</p>
    </div>

    <div class="dashboard-grid">
        <!-- Document Management Card -->
        <div class="dashboard-card" onclick="location.href='manage_unit_documents.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon">
                        <i class="fas fa-file-signature"></i>
                    </div>
                    <span class="card-badge"><?= $total_docs ?> نووسراوی نێردراو</span>
                </div>
                <h3 class="card-title">بەڕێوەبردنی نووسراوەکان</h3>
                <p class="card-text">
                    ناردنی نووسراوی فەرمی، ڕێنمایی و ئاگاداری بۆ سەرۆک بەشەکان یان گشت یەکە و بەشەکانی پەیمانگا.
                </p>
            </div>
            <div>
                <a href="manage_unit_documents.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>بەڕێوەبردنی نووسراوەکان</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>

        <!-- 1. Leave Management Card -->
        <div class="dashboard-card" onclick="location.href='manage_leaves.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-leave">
                        <i class="fas fa-calendar-alt"></i>
                    </div>
                    <span class="card-badge"><?= $total_leaves ?> مۆڵەت</span>
                </div>
                <h3 class="card-title">بەڕێوەبردنی مۆڵەتەکان</h3>
                <p class="card-text">
                    تۆمارکردن، پێداچوونەوە و بەدواداچوونی مۆڵەتی ئاسایی، نەخۆشی و مۆڵەتە فەرمییەکانی ستاف.
                </p>
            </div>
            <div>
                <a href="manage_leaves.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>بەڕێوەبردنی مۆڵەتەکان</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>

        <!-- 2. Activity Management Card -->
        <div class="dashboard-card" onclick="location.href='manage_activities.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-activities">
                        <i class="fas fa-tasks"></i>
                    </div>
                    <span class="card-badge">چالاکییەکان</span>
                </div>
                <h3 class="card-title">بەڕێوەبردنی چالاکییەکان</h3>
                <p class="card-text">
                    ڕێکخستن، تۆمارکردن و بەدواداچوونی وۆرکشۆپ، سمینار و گشت چالاکییە جۆراوجۆرەکان.
                </p>
            </div>
            <div>
                <a href="manage_activities.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>بەڕێوەبردنی چالاکییەکان</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>

        <?php if (in_array($user_role, [8, 10])): ?>
        <!-- 3. Scientific Staff Card -->
        <div class="dashboard-card" onclick="location.href='scientific_staff.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-academic">
                        <i class="fas fa-chalkboard-teacher"></i>
                    </div>
                    <span class="card-badge">ستافی ئەکادیمی</span>
                </div>
                <h3 class="card-title">ستافی زانستی</h3>
                <p class="card-text">
                    تۆماری تایبەت بە مامۆستایان، پلەی زانستی، پسپۆڕییەکان و زانیاری ستافی ئەکادیمی.
                </p>
            </div>
            <div>
                <a href="scientific_staff.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>بینینی ستافی زانستی</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>

        <!-- 4. Administrative Staff Card -->
        <div class="dashboard-card" onclick="location.href='administrative_staff.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-staff">
                        <i class="fas fa-user-tie"></i>
                    </div>
                    <span class="card-badge"><?= $total_staff ?> ستاف</span>
                </div>
                <h3 class="card-title">ستافی کارگێڕی</h3>
                <p class="card-text">
                    لیستی ستافی کارگێڕی (هەموو ڕۆلەکان بەبێ مامۆستا و خوێنکەر) لەگەڵ ڕیزبەندی و ئەپلۆدکردنی نووسراو.
                </p>
            </div>
            <div>
                <a href="administrative_staff.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>بینینی ستافی کارگێڕی</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>
        <?php endif; ?>

        <!-- 5. Ministry Guidelines Card -->
        <div class="dashboard-card" onclick="location.href='ministry_guidelines.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-ministry">
                        <i class="fas fa-landmark"></i>
                    </div>
                    <span class="card-badge"><?= $total_ministry_guidelines ?> وەزارەت</span>
                </div>
                <h3 class="card-title">ڕێنماییەکانی وەزارەت</h3>
                <p class="card-text">
                    یاسا، بڕیارەکان، نوسراوە فەرمییەکان و ڕێنماییە گشتێنراوەکانی وەزارەتی خوێندنی باڵا.
                </p>
            </div>
            <div>
                <a href="ministry_guidelines.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>پیشاندانی ڕێنماییەکان</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>

        <!-- 6. Institute Guidelines Card -->
        <div class="dashboard-card" onclick="location.href='institute_guidelines.php'">
            <div>
                <div class="card-top">
                    <div class="card-icon icon-institute">
                        <i class="fas fa-university"></i>
                    </div>
                    <span class="card-badge"><?= $total_institute_guidelines ?> پەیمانگە</span>
                </div>
                <h3 class="card-title">ڕێنماییەکانی پەیمانگە</h3>
                <p class="card-text">
                    ڕێنمایی، پەیڕەوی ناوخۆ و بڕیارە فەرمییەکانی سەرۆکایەتی پەیمانگە بۆ بەشەکان.
                </p>
            </div>
            <div>
                <a href="institute_guidelines.php" class="card-action-btn" onclick="event.stopPropagation();">
                    <span>پیشاندانی ڕێنماییەکان</span>
                    <i class="fas fa-arrow-left"></i>
                </a>
            </div>
        </div>
    </div>
</div>

<?php include 'footer.php'; ?>
