<?php

session_start();

require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;
if ($teacher_id <= 0) {
    die("<div class='alert alert-danger m-4'>Invalid teacher ID</div>");
}

// Get selected year from URL parameter, default to current year or "All"
$selected_year = isset($_GET['year']) ? $_GET['year'] : 'All';

// Function to get academic year date range from qa_calendar
function getAcademicYearDates($academic_year, $conn) {
    $stmt = $conn->prepare("SELECT start_from, end_to FROM qa_calendar WHERE academic_year = ?");
    if (!$stmt) return null;
    $stmt->bind_param("s", $academic_year);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result->fetch_assoc();
    $stmt->close();
    if ($row) {
        return [
            'start' => $row['start_from'],
            'end' => $row['end_to']
        ];
    }
    return null;
}

// Function to determine academic year from a date
// Academic year format: XXXX-YYYY (e.g., 2024-2025)
// Range: September 1, XXXX to July 1, YYYY (inclusive)
function getAcademicYearFromDate($date) {
    $date_obj = new DateTime($date);
    $year = intval($date_obj->format('Y'));
    $month = intval($date_obj->format('m'));
    $day = intval($date_obj->format('d'));
    
    // If month is September or later (Sep-Dec), it's the start of academic year X-(X+1)
    if ($month >= 9) {
        return $year . '-' . ($year + 1);
    }
    // If month is January to June, it's the end of academic year (X-1)-X
    else if ($month <= 6) {
        return ($year - 1) . '-' . $year;
    }
    // If month is July
    else if ($month == 7) {
        // July 1 is included in the previous academic year, July 2 onwards is next year
        if ($day <= 1) {
            return ($year - 1) . '-' . $year;
        } else {
            return $year . '-' . ($year + 1);
        }
    }
    // If month is August, it's the start of the new academic year
    else if ($month == 8) {
        return $year . '-' . ($year + 1);
    }
    
    return null;
}

// Fetch teacher name
$stmt = $conn->prepare("SELECT full_name FROM teachers WHERE teacher_id = ?");
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$stmt->bind_result($teacher_name);
$stmt->fetch();
$stmt->close();

// Handle delete
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM qa_activities_teachers WHERE id = $delete_id");
    header("Location: view_teacher_qa.php?teacher_id=" . $teacher_id . ($selected_year != 'All' ? "&year=" . urlencode($selected_year) : ""));
    exit();
}

// Handle assign
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['assign_activity'])) {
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

    header("Location: view_teacher_qa.php?teacher_id=" . $teacher_id . ($selected_year != 'All' ? "&year=" . urlencode($selected_year) : ""));
    exit();
}

// Fetch academic years from qa_calendar table
$available_years = [];
$years_query = $conn->query("SELECT academic_year FROM qa_calendar ORDER BY academic_year DESC");
if ($years_query) {
    while ($row = $years_query->fetch_assoc()) {
        $available_years[] = $row['academic_year'];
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
        --science-purple: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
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
        padding: 1.25rem 1.5rem;
        margin-bottom: 1.25rem;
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
        font-size: 1.5rem;
    }

    .teacher-badge {
        background: rgba(255, 255, 255, 0.2);
        backdrop-filter: blur(10px);
        border-radius: 8px;
        padding: 0.5rem 1rem;
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        margin-top: 0.75rem;
        border: 1px solid rgba(255, 255, 255, 0.3);
        position: relative;
        z-index: 1;
        font-size: 0.95rem;
    }

    .filter-section {
        background: rgba(255, 255, 255, 0.15);
        backdrop-filter: blur(10px);
        border-radius: 10px;
        padding: 1rem;
        margin-top: 1rem;
        border: 1px solid rgba(255, 255, 255, 0.3);
        position: relative;
        z-index: 1;
    }

    .filter-section label {
        color: white;
        font-weight: 600;
        margin-bottom: 0.5rem;
        display: block;
    }

    .filter-section .form-select {
        background: white;
        border: 2px solid rgba(255, 255, 255, 0.3);
        color: #2c3e50;
        font-weight: 500;
        border-radius: 8px;
        padding: 0.6rem 1rem;
    }

    .filter-section .form-select:focus {
        border-color: white;
        box-shadow: 0 0 0 0.25rem rgba(255, 255, 255, 0.25);
        outline: none;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 1rem;
        margin-bottom: 1.25rem;
    }

    .stat-card {
        background: white;
        border-radius: 12px;
        padding: 1.25rem;
        box-shadow: 0 5px 15px rgba(0,0,0,0.08);
        transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
        position: relative;
        overflow: hidden;
        border: 1px solid rgba(0,0,0,0.05);
    }

    .stat-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 5px;
        background: var(--primary-gradient);
        transform: scaleX(0);
        transition: transform 0.4s ease;
    }

    .stat-card-1::before { background: var(--primary-gradient); }
    .stat-card-2::before { background: var(--success-gradient); }
    .stat-card-3::before { background: var(--warning-gradient); }
    .stat-card-4::before { background: var(--info-gradient); }

    .stat-card:hover {
        transform: translateY(-10px) scale(1.02);
        box-shadow: 0 20px 50px rgba(0,0,0,0.15);
    }

    .stat-card:hover::before {
        transform: scaleX(1);
    }

    .stat-icon {
        width: 50px;
        height: 50px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.5rem;
        margin-bottom: 0.75rem;
        transition: all 0.4s ease;
        position: relative;
    }

    .stat-card:hover .stat-icon {
        transform: scale(1.15) rotate(5deg);
    }

    .stat-value {
        font-size: 1.75rem;
        font-weight: 800;
        background: var(--primary-gradient);
        -webkit-background-clip: text;
        -webkit-text-fill-color: transparent;
        background-clip: text;
        line-height: 1.2;
        margin-bottom: 0.25rem;
    }

    .stat-card-1 .stat-value { background: var(--primary-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .stat-card-2 .stat-value { background: var(--success-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .stat-card-3 .stat-value { background: var(--warning-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .stat-card-4 .stat-value { background: var(--info-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }

    .stat-label {
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 1px;
        font-weight: 600;
        color: #6c757d;
    }





    .datatable-container {
        background: white;
        border-radius: 12px;
        padding: 1.25rem;
        box-shadow: 0 5px 15px rgba(0,0,0,0.08);
        overflow: hidden;
        border: 1px solid rgba(0,0,0,0.05);
    }

    #qaActivitiesTable {
        border-radius: 15px;
        overflow: hidden;
    }

    #qaActivitiesTable thead {
        background: var(--dark-gradient);
        color: white;
    }

    #qaActivitiesTable thead th {
        border: none;
        padding: 0.75rem 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.75rem;
        letter-spacing: 0.5px;
        position: relative;
    }

    #qaActivitiesTable tbody tr {
        transition: all 0.3s ease;
        border-bottom: 1px solid #f0f0f0;
    }

    #qaActivitiesTable tbody tr:hover {
        background: linear-gradient(to right, #f8f9ff 0%, #ffffff 100%);
        transform: scale(1.005);
        box-shadow: 0 4px 15px rgba(0,0,0,0.1);
    }

    #qaActivitiesTable tbody td {
        padding: 0.75rem 0.75rem;
        vertical-align: middle;
        font-size: 0.9rem;
    }

    .badge {
        padding: 0.4rem 0.75rem;
        font-weight: 600;
        border-radius: 6px;
        font-size: 0.8rem;
        box-shadow: 0 2px 6px rgba(0,0,0,0.12);
        transition: all 0.3s ease;
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
    }

    .badge:hover {
        transform: scale(1.08);
        box-shadow: 0 5px 15px rgba(0,0,0,0.25);
    }

    .btn {
        border-radius: 8px;
        font-weight: 600;
        padding: 0.5rem 1rem;
        transition: all 0.3s ease;
        border: none;
        box-shadow: 0 3px 8px rgba(0,0,0,0.1);
        font-size: 0.9rem;
    }

    .btn:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(0,0,0,0.2);
    }

    .btn-success {
        background: var(--success-gradient);
        color: white;
    }

    .btn-warning {
        background: var(--warning-gradient);
        color: white;
    }

    .btn-danger {
        background: linear-gradient(135deg, #eb3349 0%, #f45c43 100%);
        color: white;
    }

    .btn-info {
        background: var(--info-gradient);
        color: white;
    }

    .btn-primary {
        background: var(--primary-gradient);
        color: white;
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

    .form-select, .form-control {
        border-radius: 12px;
        border: 2px solid #e0e0e0;
        transition: all 0.3s ease;
        font-weight: 500;
        padding: 0.75rem 1rem;
    }

    .form-select:focus, .form-control:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .dt-buttons .btn {
        border-radius: 10px;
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
        border-radius: 12px;
        border: 2px solid #e0e0e0;
        padding: 0.6rem 1rem;
        transition: all 0.3s ease;
    }

    .dataTables_wrapper .dataTables_filter input:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .alert {
        border-radius: 10px;
        border: none;
        box-shadow: 0 3px 10px rgba(0,0,0,0.1);
        padding: 1rem 1.25rem;
    }

    @keyframes fadeInUp {
        from {
            opacity: 0;
            transform: translateY(30px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .stat-card {
        animation: fadeInUp 0.6s ease forwards;
    }

    .stat-card:nth-child(1) { animation-delay: 0.1s; }
    .stat-card:nth-child(2) { animation-delay: 0.2s; }
    .stat-card:nth-child(3) { animation-delay: 0.3s; }
    .stat-card:nth-child(4) { animation-delay: 0.4s; }

    .datatable-container {
        animation: fadeInUp 1s ease forwards;
        animation-delay: 0.5s;
        animation-fill-mode: forwards;
        opacity: 0;
    }

    .page-header {
        animation: fadeInDown 0.6s ease forwards;
    }

    @keyframes fadeInDown {
        from {
            opacity: 0;
            transform: translateY(-30px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .role-badge-active {
        background: var(--success-gradient);
        color: white;
    }

    .role-badge-passive {
        background: linear-gradient(135deg, #868f96 0%, #596164 100%);
        color: white;
    }

    .points-display {
        font-size: 0.95rem;
        font-weight: 700;
        color: #28a745;
        display: flex;
        align-items: center;
        gap: 0.25rem;
    }





    .action-buttons {
        display: flex;
        gap: 0.5rem;
        flex-wrap: wrap;
    }

    @media (max-width: 768px) {
        .stats-grid {
            grid-template-columns: 1fr;
        }
        
        .page-header h3 {
            font-size: 1.5rem;
        }
        
        .stat-value {
            font-size: 2rem;
        }
    }
</style>

<div class="container-fluid px-3 py-3">
    <div class="page-header">
        <h3><i class="bi bi-clipboard-data me-2"></i>QA Activity Analysis Dashboard</h3>
        <div class="teacher-badge">
            <i class="bi bi-person-circle fs-4"></i>
            <span style="font-size: 0.95rem; font-weight: 600;"><?= htmlspecialchars($teacher_name) ?></span>
        </div>
        <div class="filter-section">
            <label for="yearFilter"><i class="bi bi-calendar3 me-2"></i>Filter by Academic Year</label>
            <select id="yearFilter" class="form-select" onchange="filterByYear()">
                <option value="All" <?= $selected_year == 'All' ? 'selected' : '' ?>>All Years</option>
                <?php foreach ($available_years as $year): ?>
                    <option value="<?= htmlspecialchars($year) ?>" <?= $selected_year == $year ? 'selected' : '' ?>>
                        <?= htmlspecialchars($year) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="mt-2" style="position: relative; z-index: 1;">
            <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#assignModal">
                <i class="bi bi-plus-circle me-2"></i>Assign New Activity
            </button>
        </div>
    </div>

    <?php
    // Build the query with year filter based on event_date
    $year_filter_sql = "";
    $year_filter_params = [];
    $param_types = "i"; // Always start with teacher_id
    
    if ($selected_year != 'All') {
        $year_dates = getAcademicYearDates($selected_year, $conn);
        if ($year_dates) {
            $year_filter_sql = " AND qap.event_date >= ? AND qap.event_date <= ?";
            $year_filter_params[] = $year_dates['start'];
            $year_filter_params[] = $year_dates['end'];
            $param_types .= "ss";
        }
    }

    // Fetch all activities for statistics
    $stmt = $conn->prepare("
        SELECT 
            qat_t.id,
            qap.title,
            qap.event_date,
            qap.start_time,
            qap.end_time,
            qap.location,
            qat.type_name,
            qat_t.point,
            qat_t.role,
            qap.academic_year
        FROM qa_activities_teachers qat_t
        JOIN qa_activity_profiles qap ON qat_t.activity_profile_id = qap.activity_profile_id
        JOIN qa_activity_types qat ON qat_t.type_id = qat.type_id
        WHERE qat_t.teacher_id = ?" . $year_filter_sql . "
        ORDER BY qap.event_date DESC
    ");
    
    // Bind parameters
    if ($selected_year != 'All' && !empty($year_filter_params)) {
        $start_date = $year_filter_params[0];
        $end_date = $year_filter_params[1];
        $stmt->bind_param($param_types, $teacher_id, $start_date, $end_date);
    } else {
        $stmt->bind_param($param_types, $teacher_id);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    // Calculate statistics
    $total_activities = $result->num_rows;
    $total_points = 0;
    $active_count = 0;
    $passive_count = 0;
    $seminar_count = 0;
    $seminar_active_count = 0;
    $seminar_passive_count = 0;
    $symposium_count = 0;
    $symposium_active_count = 0;
    $symposium_passive_count = 0;

    while ($row = $result->fetch_assoc()) {
        $points = floatval($row['point']);
        $total_points += $points;

        if ($row['role'] === 'active') {
            $active_count++;
        } else {
            $passive_count++;
        }

        // Count seminars and symposiums by substring match (case-insensitive)
        if (isset($row['type_name'])) {
            $type_name_lc = strtolower($row['type_name']);
            if (stripos($type_name_lc, 'seminar') !== false) {
                $seminar_count++;
                if (isset($row['role']) && strtolower($row['role']) === 'active') {
                    $seminar_active_count++;
                } elseif (isset($row['role']) && strtolower($row['role']) === 'passive') {
                    $seminar_passive_count++;
                }
            }
            if (stripos($type_name_lc, 'symposium') !== false) {
                $symposium_count++;
                if (isset($row['role']) && strtolower($row['role']) === 'active') {
                    $symposium_active_count++;
                } elseif (isset($row['role']) && strtolower($row['role']) === 'passive') {
                    $symposium_passive_count++;
                }
            }
        }
    }

    // Reset result pointer for table display
    $result->data_seek(0);
    ?>

    <!-- Statistics Cards -->
    <div class="stats-grid">
        
        <div class="stat-card stat-card-2">
            <div class="stat-icon bg-success bg-opacity-10 text-success">
                <i class="bi bi-star-fill"></i>
            </div>
            <div class="stat-value"><?= number_format($total_points, 1) ?></div>
            <div class="stat-label">Total Points<?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year) . ')' : '' ?></div>
        </div>
        
        <div class="stat-card stat-card-3">
            <div class="stat-icon bg-warning bg-opacity-10 text-warning">
                <i class="bi bi-easel"></i>
            </div>
            <div class="stat-value"><?= $seminar_count ?></div>
            <div class="stat-label">
                Total Seminars<?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year) . ')' : '' ?><br>
                <span style="font-size:0.95em;font-weight:400;">
                    <span class="badge bg-success" style="cursor:pointer;" onclick="filterByRole('active','seminar')">Active: <?= $seminar_active_count ?></span>
                    <span class="badge bg-secondary ms-1" style="cursor:pointer;" onclick="filterByRole('passive','seminar')">Passive: <?= $seminar_passive_count ?></span>
                </span>
            </div>
        </div>
        
        <div class="stat-card stat-card-4">
            <div class="stat-icon bg-info bg-opacity-10 text-info">
                <i class="bi bi-people"></i>
            </div>
            <div class="stat-value"><?= $symposium_count ?></div>
            <div class="stat-label">
                Total Symposium<?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year) . ')' : '' ?><br>
                <span style="font-size:0.95em;font-weight:400;">
                    <span class="badge bg-success" style="cursor:pointer;" onclick="filterByRole('active','symposium')">Active: <?= $symposium_active_count ?></span>
                    <span class="badge bg-secondary ms-1" style="cursor:pointer;" onclick="filterByRole('passive','symposium')">Passive: <?= $symposium_passive_count ?></span>
                </span>
            </div>
        </div>
    </div>





    <!-- Data Table -->
    <div class="datatable-container">
        <h4 class="mb-3" style="font-weight: 700; color: #2c3e50; font-size: 1.25rem;">
            <i class="bi bi-table me-2"></i>Detailed Activity Records<?= $selected_year != 'All' ? ' - ' . htmlspecialchars($selected_year) : '' ?>
        </h4>
        
        <?php if ($total_activities > 0): ?>
            <div class="table-responsive">
                <table class="table table-striped table-bordered" id="qaActivitiesTable" style="width:100%">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Event Title</th>
                            <th>Type</th>
                            <th>Date</th>
                            <th>Time</th>
                            <th>Location</th>
                            <th>Role</th>
                            <th>Points</th>
                            <th>Academic Year</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $i = 1;
                        while ($row = $result->fetch_assoc()):
                            $points = floatval($row['point']);
                            $assignment_id = $row['id'];
                            $role_class = $row['role'] === 'active' ? 'role-badge-active' : 'role-badge-passive';
                        ?>
                        <tr>
                            <td class="fw-bold text-muted"><?= $i++ ?></td>
                            <td class="fw-semibold"><?= htmlspecialchars($row['title']) ?></td>
                            <td>
                                <span class="badge bg-primary"><?= htmlspecialchars($row['type_name']) ?></span>
                            </td>
                            <td><?= htmlspecialchars($row['event_date']) ?></td>
                            <td>
                                <i class="bi bi-clock me-1"></i>
                                <?= substr($row['start_time'], 0, 5) ?> - <?= substr($row['end_time'], 0, 5) ?>
                            </td>
                            <td>
                                <i class="bi bi-geo-alt me-1"></i>
                                <?= htmlspecialchars($row['location']) ?>
                            </td>
                            <td>
                                <span class="badge <?= $role_class ?>">
                                    <i class="bi bi-<?= $row['role'] === 'active' ? 'check-circle' : 'dash-circle' ?> me-1"></i>
                                    <?= ucfirst($row['role']) ?>
                                </span>
                            </td>
                            <td>
                                <span class="points-display">
                                    <i class="bi bi-star-fill"></i>
                                    <?= number_format($points, 1) ?>
                                </span>
                            </td>
                            <td>
                                <?php 
                                // Calculate academic year from event_date
                                $calculated_academic_year = getAcademicYearFromDate($row['event_date']);
                                $display_year = $calculated_academic_year ? $calculated_academic_year : ($row['academic_year'] ? $row['academic_year'] : 'N/A');
                                ?>
                                <span class="badge bg-info"><?= htmlspecialchars($display_year) ?></span>
                            </td>
                            <td class="text-nowrap">
                                <div class="action-buttons">
                                    <a href="edit_teacher_activity.php?id=<?= $assignment_id ?>&teacher_id=<?= $teacher_id ?><?= $selected_year != 'All' ? '&year=' . urlencode($selected_year) : '' ?>" 
                                       class="btn btn-sm btn-warning" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <a href="?teacher_id=<?= $teacher_id ?>&delete_id=<?= $assignment_id ?><?= $selected_year != 'All' ? '&year=' . urlencode($selected_year) : '' ?>" 
                                       class="btn btn-sm btn-danger" 
                                       onclick="return confirm('Are you sure you want to delete this activity assignment?');" 
                                       title="Delete">
                                        <i class="bi bi-trash"></i>
                                    </a>
                                    <a href="print_qa_certificate.php?id=<?= $assignment_id ?>&teacher_id=<?= $teacher_id ?><?= $selected_year != 'All' ? '&year=' . urlencode($selected_year) : '' ?>" 
                                       class="btn btn-sm btn-info" 
                                       target="_blank" 
                                       title="Print Certificate">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                </div>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="alert alert-warning d-flex align-items-center" role="alert">
                <i class="bi bi-exclamation-triangle me-2 fs-4"></i>
                <div>
                    <strong>No QA activities<?= $selected_year != 'All' ? ' for ' . htmlspecialchars($selected_year) : '' ?> assigned to this teacher.</strong>
                    <p class="mb-0 mt-1">Click "Assign New Activity" to add activities.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php $stmt->close(); ?>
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
              <i class="bi bi-calendar-event me-2"></i>Activity Profile
          </label>
          <select name="activity_profile_id" class="form-select" required>
            <option value="">-- Select Event --</option>
            <?php
            $profiles = $conn->query("SELECT activity_profile_id, title, event_date FROM qa_activity_profiles ORDER BY event_date DESC");
            while ($row = $profiles->fetch_assoc()):
            ?>
              <option value="<?= $row['activity_profile_id'] ?>">
                <?= htmlspecialchars($row['title']) ?> (<?= $row['event_date'] ?>)
              </option>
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

<!-- JS Libraries -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<!-- Initialize DataTable & Charts -->
<script>
function filterByYear() {
    const selectedYear = document.getElementById('yearFilter').value;
    const url = new URL(window.location.href);
    
    if (selectedYear === 'All') {
        url.searchParams.delete('year');
    } else {
        url.searchParams.set('year', selectedYear);
    }
    
    window.location.href = url.toString();
}

let table;
$(document).ready(function () {
    // Initialize DataTable
    table = $('#qaActivitiesTable').DataTable({
        responsive: true,
        ordering: true,
        searching: true,
        paging: true,
        lengthChange: true,
        pageLength: 10,
        dom: 'Bfrtip',
        buttons: [
            { 
                extend: 'copy', 
                className: 'btn btn-light',
                title: 'QA Activities - <?= htmlspecialchars($teacher_name, ENT_QUOTES) ?><?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year, ENT_QUOTES) . ')' : '' ?>'
            },
            { 
                extend: 'csv', 
                className: 'btn btn-light',
                title: 'QA Activities - <?= htmlspecialchars($teacher_name, ENT_QUOTES) ?><?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year, ENT_QUOTES) . ')' : '' ?>'
            },
            { 
                extend: 'excel', 
                className: 'btn btn-light',
                title: 'QA Activities - <?= htmlspecialchars($teacher_name, ENT_QUOTES) ?><?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year, ENT_QUOTES) . ')' : '' ?>'
            },
            { 
                extend: 'pdf', 
                className: 'btn btn-light',
                title: 'QA Activities - <?= htmlspecialchars($teacher_name, ENT_QUOTES) ?><?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year, ENT_QUOTES) . ')' : '' ?>',
                orientation: 'landscape',
                pageSize: 'A4'
            },
            { 
                extend: 'print', 
                className: 'btn btn-light',
                title: 'QA Activities - <?= htmlspecialchars($teacher_name, ENT_QUOTES) ?><?= $selected_year != 'All' ? ' (' . htmlspecialchars($selected_year, ENT_QUOTES) . ')' : '' ?>'
            }
        ],
        language: {
            search: "Quick Search:",
            lengthMenu: "Show _MENU_ entries",
            info: "Showing _START_ to _END_ of _TOTAL_ activities",
            infoEmpty: "No activities to show",
            infoFiltered: "(filtered from _MAX_ total activities)"
        },
        order: [[3, 'desc']] // Sort by date descending
    });
});

function filterByRole(role, type) {
    if (table) {
        // Remove previous custom filter
        $.fn.dataTable.ext.search = $.fn.dataTable.ext.search.filter(function(f) { return !f._customTypeRoleFilter; });

        // Add custom filter for both type and role
        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
            // Type column is index 2, Role column is index 6
            var typeText = $(table.cell(dataIndex, 2).node()).text().toLowerCase();
            var roleText = $(table.cell(dataIndex, 6).node()).text().toLowerCase();
            var typeMatch = type ? typeText.includes(type) : true;
            var roleMatch = role ? roleText.includes(role) : true;
            return typeMatch && roleMatch;
        });
        // Mark this filter so we can remove it later
        $.fn.dataTable.ext.search[$.fn.dataTable.ext.search.length-1]._customTypeRoleFilter = true;

        table.draw();
    }
}
</script>

<?php include 'footer.php'; ?>

