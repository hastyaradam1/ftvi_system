<?php

session_start();

require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

// Handle assign
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_activity'])) {
    $teacher_id = intval($_POST['teacher_id']);
    $profile_id = intval($_POST['activity_profile_id']);
    $type_id = intval($_POST['type_id']);
    $role = $_POST['role'];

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
    }

    $stmt = $conn->prepare("
        INSERT INTO qa_activities_teachers (activity_profile_id, teacher_id, type_id, role, point)
        VALUES (?, ?, ?, ?, ?)
    ");
    $stmt->bind_param("iiisd", $profile_id, $teacher_id, $type_id, $role, $points);
    $stmt->execute();
    $stmt->close();

    header("Location: manage_teacher_qa.php" . (isset($_GET['year']) ? "?year=" . urlencode($_GET['year']) : ""));
    exit();
}

include 'header.php';
include 'navbar.php';

// Academic year selection (expects format YYYY-YYYY)
$selected_year = isset($_GET['year']) ? trim($_GET['year']) : '';
if (!preg_match('/^(\\d{4})-(\\d{4})$/', $selected_year)) {
    $selected_year = '';
}
?>

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
<!-- Select2 CSS -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />

<style>
    :root {
        --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        --success-gradient: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
        --warning-gradient: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        --info-gradient: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        --dark-gradient: linear-gradient(135deg, #2c3e50 0%, #34495e 100%);
    }

    body {
        background: linear-gradient(to bottom, #f8f9fa 0%, #e9ecef 100%);
        min-height: 100vh;
    }

    .page-header {
        background: var(--primary-gradient);
        border-radius: 15px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        color: white;
    }

    .page-header h3 {
        color: white;
        font-weight: 700;
        margin: 0;
        text-shadow: 0 2px 10px rgba(0,0,0,0.2);
    }

    .filter-box {
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(10px);
        border-radius: 10px;
        padding: 1rem;
        border: 1px solid rgba(255, 255, 255, 0.2);
    }

    .kpi-card {
        border: none;
        border-radius: 15px;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        overflow: hidden;
        position: relative;
        cursor: pointer;
    }

    .kpi-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 4px;
        background: var(--primary-gradient);
        transform: scaleX(0);
        transition: transform 0.3s ease;
    }

    .kpi-card-1::before { background: var(--primary-gradient); }
    .kpi-card-2::before { background: var(--success-gradient); }
    .kpi-card-3::before { background: var(--warning-gradient); }

    .kpi-card:hover {
        transform: translateY(-8px);
        box-shadow: 0 15px 40px rgba(0,0,0,0.15);
    }

    .kpi-card:hover::before {
        transform: scaleX(1);
    }

    .kpi-icon {
        width: 60px;
        height: 60px;
        border-radius: 15px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        transition: all 0.3s ease;
    }

    .kpi-card:hover .kpi-icon {
        transform: scale(1.1) rotate(5deg);
    }

    .kpi-value {
        font-size: 2rem;
        font-weight: 700;
        background: var(--primary-gradient);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
        background-clip: text;
    }

    .kpi-card-1 .kpi-value { background: var(--primary-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .kpi-card-2 .kpi-value { background: var(--success-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .kpi-card-3 .kpi-value { background: var(--warning-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }

    .kpi-label {
        font-size: 0.85rem;
        text-transform: uppercase;
        letter-spacing: 1px;
        font-weight: 600;
    }

    #qaSummaryTable {
        border-radius: 15px;
        overflow: hidden;
        box-shadow: 0 5px 20px rgba(0,0,0,0.08);
    }

    #qaSummaryTable thead {
        background: var(--dark-gradient);
        color: white;
    }

    #qaSummaryTable thead th {
        border: none;
        padding: 1rem;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.85rem;
        letter-spacing: 0.5px;
    }

    #qaSummaryTable tbody tr {
        transition: all 0.2s ease;
        border-bottom: 1px solid #f0f0f0;
    }

    #qaSummaryTable tbody tr:hover {
        background: linear-gradient(to right, #f8f9ff 0%, #ffffff 100%);
        transform: scale(1.01);
        box-shadow: 0 4px 12px rgba(0,0,0,0.08);
    }

    #qaSummaryTable tbody td {
        padding: 1rem;
        vertical-align: middle;
    }

    .badge {
        padding: 0.5rem 0.75rem;
        font-weight: 600;
        border-radius: 8px;
        font-size: 0.85rem;
        box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        transition: all 0.3s ease;
    }

    .badge:hover {
        transform: scale(1.05);
        box-shadow: 0 4px 12px rgba(0,0,0,0.2);
    }

    .btn-outline-primary {
        border-width: 2px;
        font-weight: 600;
        border-radius: 8px;
        transition: all 0.3s ease;
    }

    .btn-outline-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(0,123,255,0.3);
    }

    .form-select {
        border-radius: 10px;
        border: 2px solid #e0e0e0;
        transition: all 0.3s ease;
        font-weight: 500;
    }

    .form-select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
    }

    .alert-info {
        background: var(--info-gradient);
        border: none;
        border-radius: 12px;
        color: white;
        box-shadow: 0 5px 15px rgba(79, 172, 254, 0.3);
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

    .kpi-card {
        animation: fadeInUp 0.6s ease forwards;
    }

    .kpi-card:nth-child(1) { animation-delay: 0.1s; }
    .kpi-card:nth-child(2) { animation-delay: 0.2s; }
    .kpi-card:nth-child(3) { animation-delay: 0.3s; }

    .table-responsive {
        border-radius: 15px;
        overflow: hidden;
    }

    @media (min-width: 1400px) {
        .container-fluid {
            max-width: 1400px;
            margin: 0 auto;
        }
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

    #qaSummaryTable_wrapper {
        animation: fadeInUp 0.8s ease forwards;
        animation-delay: 0.3s;
        animation-fill-mode: forwards;
        opacity: 0;
    }

    .modal-content {
        border-radius: 12px;
        border: none;
        box-shadow: 0 10px 30px rgba(0,0,0,0.2);
    }

    .modal-header {
        background: var(--primary-gradient);
        color: white;
        border-radius: 12px 12px 0 0;
        padding: 1rem 1.25rem;
    }

    .modal-header .btn-close {
        filter: brightness(0) invert(1);
    }

    .modal-body .form-select, .modal-body .form-control {
        border-radius: 12px;
        border: 2px solid #e0e0e0;
        transition: all 0.3s ease;
        font-weight: 500;
        padding: 0.75rem 1rem;
    }

    .modal-body .form-select:focus, .modal-body .form-control:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
        outline: none;
    }
</style>

<div class="container-fluid px-4 py-5">
    <div class="page-header">
        <div class="d-flex flex-wrap justify-content-between align-items-center">
            <h3 class="mb-0"><i class="bi bi-grid-3x3-gap me-2"></i>Teacher QA Activity Summary</h3>
            <form method="get" class="filter-box d-flex gap-2 align-items-center flex-wrap">
                <label for="year" class="form-label mb-0 text-white"><i class="bi bi-calendar3 me-1"></i>Academic Year</label>
                <select id="year" name="year" class="form-select" style="min-width: 190px;" onchange="this.form.submit()">
                    <option value="">All Years</option>
                    <option value="2024-2025" <?= $selected_year === '2024-2025' ? 'selected' : '' ?>>2024-2025</option>
                    <option value="2025-2026" <?= $selected_year === '2025-2026' ? 'selected' : '' ?>>2025-2026</option>
                    <option value="2026-2027" <?= $selected_year === '2026-2027' ? 'selected' : '' ?>>2026-2027</option>
                </select>
                <?php if ($selected_year): ?>
                    <a href="manage_teacher_qa.php" class="btn btn-light btn-sm" title="Clear filter"><i class="bi bi-x-circle me-1"></i>Reset</a>
                <?php endif; ?>
                <noscript>
                    <button type="submit" class="btn btn-light btn-sm">Apply</button>
                </noscript>
            </form>
        </div>
        <div class="mt-3">
            <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#assignModal">
                <i class="bi bi-plus-circle me-2"></i>Assign New Activity
            </button>
        </div>
    </div>

    <?php
    // KPI cards (totals for current filter)
    $total_activities = 0;
    $total_points = 0.0;
    $active_teachers = 0;

    $sqlTotals = "
        SELECT COUNT(*) AS total_activities, COALESCE(SUM(qat.point),0) AS total_points
        FROM qa_activities_teachers qat
        JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE 1=1
    ";
    if ($selected_year !== '') {
        $sqlTotals .= " AND qap.academic_year = ?";
    }
    $stmtTotals = $conn->prepare($sqlTotals);
    if ($selected_year !== '') {
        $stmtTotals->bind_param("s", $selected_year);
    }
    $stmtTotals->execute();
    $stmtTotals->bind_result($total_activities, $total_points);
    $stmtTotals->fetch();
    $stmtTotals->close();

    $sqlTeachers = "
        SELECT COUNT(DISTINCT qat.teacher_id) AS active_teachers
        FROM qa_activities_teachers qat
        JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE 1=1
    ";
    if ($selected_year !== '') {
        $sqlTeachers .= " AND qap.academic_year = ?";
    }
    $stmtTeachers = $conn->prepare($sqlTeachers);
    if ($selected_year !== '') {
        $stmtTeachers->bind_param("s", $selected_year);
    }
    $stmtTeachers->execute();
    $stmtTeachers->bind_result($active_teachers);
    $stmtTeachers->fetch();
    $stmtTeachers->close();
    ?>

    <div class="row g-4 mb-4">
        <div class="col-12 col-md-4">
            <div class="card kpi-card kpi-card-1 border-0 shadow-lg h-100">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <div class="kpi-label text-muted mb-2">Active Teachers<?= $selected_year ? ' ('.$selected_year.')' : '' ?></div>
                            <div class="kpi-value"><?= number_format((int)$active_teachers) ?></div>
                        </div>
                        <div class="kpi-icon bg-primary bg-opacity-10 text-primary">
                            <i class="bi bi-people"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card kpi-card kpi-card-2 border-0 shadow-lg h-100">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <div class="kpi-label text-muted mb-2">Total Activities</div>
                            <div class="kpi-value"><?= number_format((int)$total_activities) ?></div>
                        </div>
                        <div class="kpi-icon bg-success bg-opacity-10 text-success">
                            <i class="bi bi-clipboard-check"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card kpi-card kpi-card-3 border-0 shadow-lg h-100">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <div class="kpi-label text-muted mb-2">Total Points</div>
                            <div class="kpi-value"><?= number_format((float)$total_points, 1) ?></div>
                        </div>
                        <div class="kpi-icon bg-warning bg-opacity-10 text-warning">
                            <i class="bi bi-star-fill"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php
    // Diagnostic queries to check if any data exists
    // Check total activities without any JOINs
    $basic_count = $conn->query("SELECT COUNT(*) as cnt FROM qa_activities_teachers")->fetch_assoc()['cnt'] ?? 0;
    
    // Check with JOINs
    $debug_query = "
        SELECT COUNT(*) as total_records 
        FROM qa_activities_teachers qat
        INNER JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
    ";
    if ($selected_year !== '') {
        $debug_query .= " WHERE qap.academic_year = '" . $conn->real_escape_string($selected_year) . "'";
    }
    $debug_result = $conn->query($debug_query);
    $debug_row = $debug_result ? $debug_result->fetch_assoc() : null;
    $total_records = $debug_row ? $debug_row['total_records'] : 0;
    
    // Detailed diagnostics for mismatch
    $mismatch_details = null;
    if ($basic_count > 0 && $total_records == 0) {
        // Count NULL activity_profile_id
        $null_count = $conn->query("SELECT COUNT(*) as cnt FROM qa_activities_teachers WHERE activity_profile_id IS NULL")->fetch_assoc()['cnt'] ?? 0;
        
        // Get distinct activity_profile_id values that don't exist in qa_activity_profiles
        $missing_ids_query = "
            SELECT DISTINCT qat.activity_profile_id, COUNT(*) as activity_count
            FROM qa_activities_teachers qat
            LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
            WHERE qap.activity_profile_id IS NULL AND qat.activity_profile_id IS NOT NULL
            GROUP BY qat.activity_profile_id
            ORDER BY activity_count DESC
            LIMIT 10
        ";
        $missing_ids_result = $conn->query($missing_ids_query);
        $missing_ids = [];
        if ($missing_ids_result) {
            while ($row = $missing_ids_result->fetch_assoc()) {
                $missing_ids[] = [
                    'id' => $row['activity_profile_id'],
                    'count' => $row['activity_count']
                ];
            }
        }
        
        // Get sample records with missing activity_profile_id
        $sample_query = "
            SELECT qat.activity_id, qat.teacher_id, qat.activity_profile_id, qat.type_id, t.full_name as teacher_name
            FROM qa_activities_teachers qat
            LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
            LEFT JOIN teachers t ON qat.teacher_id = t.teacher_id
            WHERE qap.activity_profile_id IS NULL
            LIMIT 5
        ";
        $sample_result = $conn->query($sample_query);
        $sample_records = [];
        if ($sample_result) {
            while ($row = $sample_result->fetch_assoc()) {
                $sample_records[] = $row;
            }
        }
        
        // Check if qa_activity_profiles table has any records
        $profile_count = $conn->query("SELECT COUNT(*) as cnt FROM qa_activity_profiles")->fetch_assoc()['cnt'] ?? 0;
        
        $mismatch_details = [
            'null_count' => $null_count,
            'non_null_count' => $basic_count - $null_count,
            'missing_ids' => $missing_ids,
            'sample_records' => $sample_records,
            'profile_count' => $profile_count
        ];
    }
    
    // Check available academic years
    $years_query = "SELECT DISTINCT academic_year FROM qa_activity_profiles WHERE academic_year IS NOT NULL AND academic_year != '' ORDER BY academic_year DESC LIMIT 10";
    $years_result = $conn->query($years_query);
    $available_years = [];
    if ($years_result) {
        while ($yr = $years_result->fetch_assoc()) {
            $available_years[] = $yr['academic_year'];
        }
    }
    ?>

    <?php if ($basic_count > 0 && $total_records == 0): ?>
        <div class="alert alert-danger mb-3">
            <i class="bi bi-exclamation-triangle me-2"></i>
            <strong>Data Mismatch Detected!</strong><br>
            Found <strong><?= $basic_count ?></strong> activities in qa_activities_teachers, but <strong>0</strong> after joining with qa_activity_profiles.<br><br>
            
            <strong>Diagnostic Details:</strong>
            <div class="mt-2 mb-2">
                <?php if ($mismatch_details): ?>
                    <ul class="mb-2">
                        <li><strong>Total activities:</strong> <?= number_format($basic_count) ?></li>
                        <li><strong>Activities with NULL activity_profile_id:</strong> <?= number_format($mismatch_details['null_count']) ?></li>
                        <li><strong>Activities with non-NULL activity_profile_id:</strong> <?= number_format($mismatch_details['non_null_count']) ?></li>
                        <li><strong>Records in qa_activity_profiles table:</strong> <?= number_format($mismatch_details['profile_count']) ?></li>
                    </ul>
                    
                    <?php if (!empty($mismatch_details['missing_ids'])): ?>
                        <div class="mb-2">
                            <strong>Top Missing activity_profile_id values (not found in qa_activity_profiles):</strong>
                            <ul class="mb-0">
                                <?php foreach ($mismatch_details['missing_ids'] as $missing): ?>
                                    <li><code>activity_profile_id = <?= htmlspecialchars($missing['id']) ?></code> (used in <?= $missing['count'] ?> activity<?= $missing['count'] > 1 ? 'ies' : 'y' ?>)</li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($mismatch_details['sample_records'])): ?>
                        <div class="mb-2">
                            <strong>Sample Problematic Records:</strong>
                            <div class="table-responsive mt-2">
                                <table class="table table-sm table-bordered">
                                    <thead>
                                        <tr>
                                            <th>Activity ID</th>
                                            <th>Teacher</th>
                                            <th>Activity Profile ID</th>
                                            <th>Type ID</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($mismatch_details['sample_records'] as $sample): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($sample['activity_id'] ?? 'N/A') ?></td>
                                                <td><?= htmlspecialchars($sample['teacher_name'] ?? 'N/A') ?></td>
                                                <td><code><?= htmlspecialchars($sample['activity_profile_id'] ?? 'NULL') ?></code></td>
                                                <td><?= htmlspecialchars($sample['type_id'] ?? 'N/A') ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                    
                    <div class="alert alert-info mt-2 mb-0">
                        <strong>Possible Solutions:</strong>
                        <ul class="mb-0">
                            <li>If activity_profile_id values are NULL, you may need to assign them to valid profiles.</li>
                            <li>If activity_profile_id values don't exist, you may need to create the missing profiles in qa_activity_profiles.</li>
                            <li>If the qa_activity_profiles table is empty, you need to populate it first.</li>
                            <li>Check if there's a data migration script that needs to be run.</li>
                        </ul>
                    </div>
                <?php else: ?>
                    <p>Unable to retrieve detailed diagnostic information. Please check the database manually.</p>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($total_records == 0): ?>
        <div class="alert alert-warning mb-3">
            <i class="bi bi-exclamation-triangle me-2"></i>
            <strong>No activities found.</strong><br>
            <?php if (!empty($available_years)): ?>
                Available academic years in database: <strong><?= implode(', ', $available_years) ?></strong><br>
                <?php if ($selected_year): ?>
                    Selected year "<?= htmlspecialchars($selected_year) ?>" doesn't match any records.
                <?php endif; ?>
            <?php else: ?>
                No academic years found in the database. Please check if activities are assigned.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="table-responsive">
        <table class="table table-bordered table-striped table-hover nowrap" id="qaSummaryTable" style="width:100%">
            <thead class="table-dark">
                <tr>
                    <th>#</th>
                    <th>Teacher Name</th>
                    <th>Total Activities</th>
                    <th>Total Points</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php
                // Get only teachers who have activities (with proper filtering)
                $teachers_result = false;
                $stmt = null;
                
                if ($selected_year !== '') {
                    // With year filter - only show teachers with activities in that year
                    $sql = "
                        SELECT 
                            t.teacher_id,
                            t.full_name,
                            COUNT(*) AS total_activities,
                            COALESCE(SUM(qat.point), 0) AS total_points
                        FROM teachers t
                        INNER JOIN qa_activities_teachers qat ON t.teacher_id = qat.teacher_id
                        INNER JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
                        WHERE qap.academic_year = ?
                        GROUP BY t.teacher_id, t.full_name
                        ORDER BY t.full_name ASC
                    ";
                    $stmt = $conn->prepare($sql);
                    if ($stmt) {
                        $stmt->bind_param("s", $selected_year);
                        if ($stmt->execute()) {
                            $teachers_result = $stmt->get_result();
                        }
                    }
                } else {
                    // Without year filter - show all teachers with activities
                    $sql = "
                        SELECT 
                            t.teacher_id,
                            t.full_name,
                            COUNT(*) AS total_activities,
                            COALESCE(SUM(qat.point), 0) AS total_points
                        FROM teachers t
                        INNER JOIN qa_activities_teachers qat ON t.teacher_id = qat.teacher_id
                        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
                        GROUP BY t.teacher_id, t.full_name
                        ORDER BY t.full_name ASC
                    ";
                    $teachers_result = $conn->query($sql);
                }
                
                $i = 1;
                if ($teachers_result && $teachers_result->num_rows > 0) {
                    while ($teacher = $teachers_result->fetch_assoc()) {
                        $teacher_id = (int)$teacher['teacher_id'];
                        $teacher_name = htmlspecialchars($teacher['full_name'] ?? '');
                        $total_activities = (int)($teacher['total_activities'] ?? 0);
                        $total_points = (float)($teacher['total_points'] ?? 0);
                ?>
                <tr>
                    <td class="fw-bold text-muted"><?= $i++ ?></td>
                    <td class="fw-semibold">
                        <i class="bi bi-person-circle me-2 text-primary"></i><?= $teacher_name ?>
                    </td>
                    <td>
                        <span class="badge bg-primary bg-gradient"><?= $total_activities ?></span>
                    </td>
                    <td>
                        <span class="badge bg-success bg-gradient"><?= number_format($total_points, 1) ?> pts</span>
                    </td>
                    <td>
                        <a href="view_teacher_qa.php?teacher_id=<?= $teacher_id ?><?= $selected_year ? ('&year=' . urlencode($selected_year)) : '' ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-box-arrow-up-right me-1"></i>View Details
                        </a>
                    </td>
                </tr>
                <?php 
                    }
                    if ($teachers_result) {
                        $teachers_result->close();
                    }
                } else { ?>
                <tr>
                    <td colspan="5" class="text-center py-4 text-muted">
                        <i class="bi bi-inbox me-2"></i>No teachers with activities found.
                    </td>
                </tr>
                <?php 
                }
                if ($stmt) {
                    $stmt->close();
                }
                ?>
            </tbody>
        </table>
    </div>

    <?php if ($selected_year): ?>
        <div class="alert alert-info mt-4 py-3 d-flex align-items-center">
            <i class="bi bi-funnel-fill me-2 fs-5"></i>
            <span>Filtered by academic year: <strong class="ms-1"><?= htmlspecialchars($selected_year) ?></strong></span>
        </div>
    <?php endif; ?>

</div>

<!-- Assign Modal -->
<div class="modal fade" id="assignModal" tabindex="-1" aria-labelledby="assignModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <form method="POST" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="assignModalLabel">
            <i class="bi bi-plus-circle me-2"></i>Assign Activity
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-3">
        <input type="hidden" name="assign_activity" value="1">

        <div class="mb-3">
          <label class="form-label fw-semibold">
              <i class="bi bi-person-circle me-2"></i>Teacher
          </label>
          <select name="teacher_id" id="teacherSelect" class="form-select" required>
            <option value="">-- Select Teacher --</option>
            <?php
            $teachers = $conn->query("SELECT teacher_id, full_name FROM teachers ORDER BY full_name");
            while ($row = $teachers->fetch_assoc()):
            ?>
              <option value="<?= $row['teacher_id'] ?>"><?= htmlspecialchars($row['full_name']) ?></option>
            <?php endwhile; ?>
          </select>
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold">
              <i class="bi bi-calendar-event me-2"></i>Activity Profile
          </label>
          <select name="activity_profile_id" class="form-select" required>
            <option value="">-- Select Event --</option>
            <?php
            $profiles = $conn->query("SELECT activity_profile_id, title, event_date FROM qa_activity_profiles ORDER BY event_date DESC");
            while ($row = $profiles->fetch_assoc()):
            ?>
              <option value="<?= $row['activity_profile_id'] ?>"><?= htmlspecialchars($row['title']) ?> (<?= htmlspecialchars($row['event_date']) ?>)</option>
            <?php endwhile; ?>
          </select>
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold">
              <i class="bi bi-tags me-2"></i>Activity Type
          </label>
          <select name="type_id" class="form-select" required>
            <option value="">-- Select Type --</option>
            <?php
            $types = $conn->query("SELECT type_id, type_name FROM qa_activity_types ORDER BY type_name");
            while ($row = $types->fetch_assoc()):
            ?>
              <option value="<?= $row['type_id'] ?>"><?= htmlspecialchars($row['type_name']) ?></option>
            <?php endwhile; ?>
          </select>
        </div>

        <div class="mb-3">
          <label class="form-label fw-semibold">
              <i class="bi bi-person-badge me-2"></i>Role
          </label>
          <select name="role" class="form-select" required>
            <option value="active">Active</option>
            <option value="passive">Passive</option>
          </select>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="btn btn-primary">
            <i class="bi bi-check-circle me-2"></i>Assign Activity
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Required JS -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<!-- Select2 JS -->
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<!-- Extensions -->
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.colVis.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/vfs_fonts.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>

<!-- Initialize DataTable -->
<script>
$(document).ready(function () {
    // Initialize Select2 for teacher dropdown
    $('#teacherSelect').select2({
        theme: 'bootstrap-5',
        placeholder: '-- Search and Select Teacher --',
        allowClear: true,
        width: '100%',
        dropdownParent: $('#assignModal')
    });

    const selectedYear = <?= json_encode($selected_year) ?>;
    const exportTitle = 'Teacher QA Summary' + (selectedYear ? (' - ' + selectedYear) : '');
    
    // Verify table structure before initializing DataTables
    const $table = $('#qaSummaryTable');
    const headerCols = $table.find('thead th').length;
    const $tbodyRows = $table.find('tbody tr');
    
    // Check each row for column consistency
    let hasMismatch = false;
    $tbodyRows.each(function() {
        const $row = $(this);
        const $tds = $row.find('td');
        const rowCols = $tds.length;
        const colspan = $tds.first().attr('colspan');
        
        // If it's a colspan row (like "no data" message), skip the check
        // Otherwise, ensure it matches header column count
        if (!colspan && rowCols !== headerCols) {
            console.error('Column mismatch: Header has ' + headerCols + ' columns, but row has ' + rowCols + ' columns');
            hasMismatch = true;
            return false; // break loop
        }
    });
    
    if (hasMismatch) {
        console.error('DataTables initialization aborted due to column mismatch');
        return;
    }

    // Destroy existing DataTable instance if it exists
    if ($.fn.DataTable.isDataTable('#qaSummaryTable')) {
        $('#qaSummaryTable').DataTable().destroy();
    }

    $table.DataTable({
        responsive: true,
        paging: true,
        ordering: true,
        searching: true,
        fixedHeader: true,
        stateSave: true,
        dom: 'Bfrtip',
        buttons: [
            { extend: 'copy', className: 'btn btn-light', title: exportTitle },
            { extend: 'csv', className: 'btn btn-light', title: exportTitle },
            { extend: 'excel', className: 'btn btn-light', title: exportTitle },
            { extend: 'pdf', className: 'btn btn-light', title: exportTitle, orientation: 'landscape', pageSize: 'A4' },
            { extend: 'print', className: 'btn btn-light', title: exportTitle },
            { extend: 'colvis', className: 'btn btn-light' }
        ],
        lengthMenu: [[5, 10, 25, -1], [5, 10, 25, "All"]],
        pageLength: 10,
        language: {
            search: "Quick search:",
            lengthMenu: "Show _MENU_ rows"
        },
        columnDefs: [
            { targets: '_all', defaultContent: '' }
        ]
    });
});
</script>

<?php include 'footer.php'; ?>


