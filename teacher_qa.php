<?php

// Enable error reporting
ini_set('display_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'db_connection.php';

// ✅ Allow only teachers with role_id = 3
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

$user_id = $_SESSION['user_id'];

// Fetch teacher_id using user_id
$stmt = $conn->prepare("SELECT teacher_id, full_name FROM teachers WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($teacher_id, $teacher_name);
$stmt->fetch();
$stmt->close();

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

$academic_year_options = [];
$years_query = $conn->query("SELECT academic_year FROM qa_calendar ORDER BY academic_year DESC");
if ($years_query) {
    while ($row = $years_query->fetch_assoc()) {
        $academic_year_options[] = $row['academic_year'];
    }
}

$selected_academic_year = isset($_GET['academic_year']) ? trim($_GET['academic_year']) : '';
if ($selected_academic_year !== '' && !in_array($selected_academic_year, $academic_year_options, true)) {
    $selected_academic_year = '';
}

include 'header.php';
include 'navbar.php';
?>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, 'Roboto', 'Helvetica Neue', Arial, sans-serif;
        color: #2c3e50;
    }

    .qa-container {
        padding: 2rem 1rem;
        max-width: 1600px;
        margin: 0 auto;
    }

    .qa-header {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        padding: 2.5rem 2rem;
        margin-bottom: 2.5rem;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        text-align: center;
    }

    .qa-header h1 {
        font-size: 2.25rem;
        font-weight: 700;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        letter-spacing: -0.5px;
    }

    .qa-header .subtitle {
        font-size: 1.1rem;
        font-weight: 300;
        opacity: 0.95;
        margin-top: 0.5rem;
    }

    .qa-stats-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 1.5rem;
    }

    .qa-filter-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .qa-filter-form {
        display: flex;
        flex-wrap: wrap;
        gap: 1rem;
        align-items: end;
    }

    .qa-filter-group {
        flex: 1 1 260px;
    }

    .qa-filter-group label {
        display: block;
        margin-bottom: 0.5rem;
        font-size: 0.95rem;
        font-weight: 600;
        color: #495057;
    }

    .qa-filter-group select {
        width: 100%;
        border: 2px solid #e0e0e0;
        border-radius: 12px;
        padding: 0.85rem 1rem;
        font-size: 0.95rem;
        color: #495057;
        background: #fff;
        transition: border-color 0.3s ease, box-shadow 0.3s ease;
    }

    .qa-filter-group select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.18);
        outline: none;
    }

    .qa-filter-actions {
        display: flex;
        gap: 0.75rem;
        flex-wrap: wrap;
    }

    .qa-filter-btn {
        border: none;
        border-radius: 12px;
        padding: 0.85rem 1.4rem;
        font-size: 0.95rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }

    .qa-filter-btn:hover {
        transform: translateY(-1px);
    }

    .qa-filter-btn.apply {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.25);
    }

    .qa-filter-btn.clear {
        background: #f8f9fa;
        color: #495057;
        border: 1px solid #dee2e6;
    }

    .stat-item {
        text-align: center;
        padding: 1rem;
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border-radius: 12px;
        transition: transform 0.3s ease, box-shadow 0.3s ease;
    }

    .stat-item:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
    }

    .stat-label {
        font-size: 0.875rem;
        font-weight: 600;
        color: #6c757d;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-bottom: 0.5rem;
    }

    .stat-value {
        font-size: 2rem;
        font-weight: 700;
        color: #667eea;
        line-height: 1.2;
    }

    .qa-table-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        overflow: hidden;
    }

    .table-section-header {
        font-size: 1.25rem;
        font-weight: 700;
        color: #2c3e50;
        margin-bottom: 1.5rem;
        padding-bottom: 0.75rem;
        border-bottom: 3px solid #667eea;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .table-section-header::before {
        content: "📊";
        font-size: 1.5rem;
    }

    .table-responsive {
        border-radius: 12px;
        overflow: hidden;
    }

    .table {
        margin-bottom: 0;
        font-size: 0.95rem;
    }

    .table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .table thead th {
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.85rem;
        letter-spacing: 0.5px;
        padding: 1rem 0.75rem;
        border: none;
        vertical-align: middle;
    }

    .table tbody tr {
        transition: all 0.2s ease;
        border-bottom: 1px solid #e9ecef;
    }

    .table tbody tr:hover {
        background-color: #f8f9fa;
        transform: scale(1.01);
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
    }

    .table tbody td {
        padding: 1rem 0.75rem;
        vertical-align: middle;
        color: #495057;
    }

    .table tfoot {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        font-weight: 700;
    }

    .table tfoot th {
        padding: 1.25rem 0.75rem;
        font-size: 1rem;
        color: #2c3e50;
        border-top: 3px solid #667eea;
    }

    .badge-role {
        display: inline-block;
        padding: 0.4rem 0.8rem;
        border-radius: 20px;
        font-size: 0.8rem;
        font-weight: 600;
        text-transform: capitalize;
        letter-spacing: 0.3px;
    }

    .badge-role.organizer {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .badge-role.participant {
        background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        color: white;
    }

    .badge-role.speaker {
        background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        color: white;
    }

    .badge-role.coordinator {
        background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
        color: white;
    }

    .badge-points {
        display: inline-block;
        padding: 0.4rem 0.8rem;
        border-radius: 8px;
        font-size: 0.9rem;
        font-weight: 700;
        background: linear-gradient(135deg, #ffeaa7 0%, #fdcb6e 100%);
        color: #2d3436;
        min-width: 50px;
        text-align: center;
    }

    .btn-certificate {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        color: white;
        padding: 0.5rem 1.25rem;
        border-radius: 8px;
        font-weight: 600;
        font-size: 0.875rem;
        transition: all 0.3s ease;
        text-decoration: none;
        display: inline-block;
        box-shadow: 0 2px 8px rgba(102, 126, 234, 0.3);
    }

    .btn-certificate:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4);
        color: white;
    }

    .btn-certificate:active {
        transform: translateY(0);
    }

    .alert-empty {
        background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%);
        border: none;
        border-radius: 12px;
        padding: 2rem;
        text-align: center;
        color: #856404;
        font-weight: 500;
        box-shadow: 0 4px 12px rgba(255, 193, 7, 0.2);
    }

    .alert-empty::before {
        content: "⚠️ ";
        font-size: 1.5rem;
        margin-right: 0.5rem;
    }

    /* DataTables Custom Styling */
    .dataTables_wrapper {
        padding: 0;
    }

    .dataTables_filter input {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.5rem 1rem;
        margin-left: 0.5rem;
        transition: all 0.3s ease;
    }

    .dataTables_filter input:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .dataTables_length select {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.5rem 1rem;
        margin: 0 0.5rem;
        transition: all 0.3s ease;
    }

    .dataTables_length select:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }


    /* Responsive Design */
    @media (max-width: 1200px) {
        .qa-container {
            padding: 1.5rem 0.75rem;
        }

        .qa-header {
            padding: 2rem 1.5rem;
        }

        .qa-header h1 {
            font-size: 2rem;
        }
    }

    @media (max-width: 992px) {
        .qa-table-card {
            padding: 1.5rem;
        }

        .table thead th,
        .table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.875rem;
        }

        .stat-value {
            font-size: 1.75rem;
        }
    }

    @media (max-width: 768px) {
        .qa-container {
            padding: 1rem 0.5rem;
        }

        .qa-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .qa-header h1 {
            font-size: 1.75rem;
        }

        .qa-header .subtitle {
            font-size: 1rem;
        }

        .qa-stats-card {
            grid-template-columns: repeat(2, 1fr);
            gap: 1rem;
            padding: 1rem;
        }

        .qa-filter-card {
            padding: 1rem;
        }

        .qa-filter-actions {
            width: 100%;
        }

        .qa-filter-btn {
            flex: 1 1 160px;
            text-align: center;
        }

        .stat-item {
            padding: 0.75rem;
        }

        .stat-value {
            font-size: 1.5rem;
        }

        .qa-table-card {
            padding: 1rem;
            border-radius: 12px;
        }

        .table-section-header {
            font-size: 1.1rem;
            margin-bottom: 1rem;
        }

        .table {
            font-size: 0.85rem;
        }

        .table thead th {
            font-size: 0.75rem;
            padding: 0.75rem 0.5rem;
        }

        .table tbody td {
            padding: 0.75rem 0.5rem;
        }

        .btn-certificate {
            padding: 0.4rem 0.75rem;
            font-size: 0.8rem;
        }

        .badge-role,
        .badge-points {
            font-size: 0.75rem;
            padding: 0.3rem 0.6rem;
        }

        /* Stack DataTables controls on mobile */
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter {
            float: none;
            text-align: center;
            margin-bottom: 1rem;
        }

        .dataTables_wrapper .dataTables_paginate {
            text-align: center;
            margin-top: 1rem;
        }
    }

    @media (max-width: 576px) {
        .qa-header h1 {
            font-size: 1.5rem;
        }

        .qa-header .subtitle {
            font-size: 0.9rem;
        }

        .qa-stats-card {
            grid-template-columns: 1fr;
        }

        .table thead th {
            font-size: 0.7rem;
            padding: 0.5rem 0.25rem;
        }

        .table tbody td {
            font-size: 0.8rem;
            padding: 0.5rem 0.25rem;
        }

        /* Hide less important columns on very small screens */
        .table thead th:nth-child(6),
        .table tbody td:nth-child(6) {
            display: none;
        }
    }

    /* Print Styles */
    @media print {
        body {
            background: white;
        }

        .qa-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .qa-stats-card,
        .qa-table-card {
            box-shadow: none;
            border: 1px solid #ddd;
            break-inside: avoid;
        }

        .btn-certificate {
            display: none;
        }
    }

    /* Loading Animation */
    @keyframes fadeIn {
        from {
            opacity: 0;
            transform: translateY(20px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .qa-table-card {
        animation: fadeIn 0.5s ease-out;
    }
</style>

<div class="qa-container">
    <div class="qa-header">
        <h1>Quality Assurance Activities</h1>
        <div class="subtitle"><?= htmlspecialchars($teacher_name) ?></div>
    </div>

    <?php
    $query = "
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
        WHERE qat_t.teacher_id = ?
    ";

    if ($selected_academic_year !== '') {
        $year_dates = getAcademicYearDates($selected_academic_year, $conn);
        if ($year_dates) {
            $query .= " AND qap.event_date >= ? AND qap.event_date <= ?";
        }
    }

    $query .= " ORDER BY qap.event_date DESC";

    $stmt = $conn->prepare($query);
    if ($selected_academic_year !== '' && isset($year_dates)) {
        $start_date = $year_dates['start'];
        $end_date = $year_dates['end'];
        $stmt->bind_param("iss", $teacher_id, $start_date, $end_date);
    } else {
        $stmt->bind_param("i", $teacher_id);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $activities = [];
    $total_points = 0;
    $total_activities = 0;
    
    while ($row = $result->fetch_assoc()) {
        $activities[] = $row;
        $total_points += floatval($row['point']);
        $total_activities++;
    }
    ?>

    <div class="qa-filter-card">
        <form method="GET" class="qa-filter-form">
            <div class="qa-filter-group">
                <label for="academic_year">Academic Year</label>
                <select name="academic_year" id="academic_year">
                    <option value="">All academic years</option>
                    <?php foreach ($academic_year_options as $year_option): ?>
                        <option value="<?= htmlspecialchars($year_option) ?>" <?= $selected_academic_year === $year_option ? 'selected' : '' ?>>
                            <?= htmlspecialchars($year_option) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="qa-filter-actions">
                <button type="submit" class="qa-filter-btn apply">Apply Filter</button>
                <a href="teacher_qa.php" class="qa-filter-btn clear">Clear</a>
            </div>
        </form>
    </div>

    <?php if ($total_activities > 0): ?>
        <!-- Statistics Card -->
        <div class="qa-stats-card">
            <div class="stat-item">
                <div class="stat-label">Total Activities</div>
                <div class="stat-value"><?= $total_activities ?></div>
            </div>
            <div class="stat-item">
                <div class="stat-label">Total Points</div>
                <div class="stat-value"><?= number_format($total_points, 1) ?></div>
            </div>
            <div class="stat-item">
                <div class="stat-label">Average Points</div>
                <div class="stat-value"><?= $total_activities > 0 ? number_format($total_points / $total_activities, 1) : '0.0' ?></div>
            </div>
        </div>

        <!-- Activities Table -->
        <div class="qa-table-card">
            <div class="table-section-header">Activity Details</div>
            <div class="table-responsive">
                <table class="table table-striped table-bordered datatable" style="width:100%">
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
                            <th>Certificate</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $i = 1;
                        foreach ($activities as $row):
                            $points = floatval($row['point']);
                            $assignment_id = $row['id'];
                            $role_class = strtolower($row['role']);
                        ?>
                        <tr>
                            <td><?= $i++ ?></td>
                            <td><strong><?= htmlspecialchars($row['title']) ?></strong></td>
                            <td><?= htmlspecialchars($row['type_name']) ?></td>
                            <td><?= date('M d, Y', strtotime($row['event_date'])) ?></td>
                            <td><?= substr($row['start_time'], 0, 5) ?> - <?= substr($row['end_time'], 0, 5) ?></td>
                            <td><?= htmlspecialchars($row['location']) ?></td>
                            <td>
                                <span class="badge-role <?= $role_class ?>">
                                    <?= ucfirst($row['role']) ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge-points"><?= number_format($points, 1) ?></span>
                            </td>
                            <td><?= htmlspecialchars($row['academic_year']) ?></td>
                            <td>
                                <a href="print_qa_certificate.php?id=<?= $assignment_id ?>&teacher_id=<?= $teacher_id ?>" 
                                   class="btn-certificate" 
                                   target="_blank">
                                    📄 Print
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th colspan="7" class="text-end">Total Points</th>
                            <th colspan="3">
                                <span class="badge-points" style="font-size: 1.1rem;">
                                    <?= number_format($total_points, 1) ?>
                                </span>
                            </th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    <?php else: ?>
        <div class="qa-table-card">
            <div class="alert-empty">
                You have no QA activities assigned at this time.
            </div>
        </div>
    <?php endif; ?>

    <?php $stmt->close(); ?>
</div>

<!-- DataTables -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
<script>
$(document).ready(function () {
    $('.datatable').DataTable({
        responsive: true,
        ordering: true,
        searching: true,
        paging: true,
        lengthChange: true,
        pageLength: 10,
        language: {
            search: "Search:",
            lengthMenu: "Show _MENU_ entries",
            info: "Showing _START_ to _END_ of _TOTAL_ entries",
            infoEmpty: "No entries available",
            infoFiltered: "(filtered from _MAX_ total entries)",
            paginate: {
                first: "First",
                last: "Last",
                next: "Next",
                previous: "Previous"
            }
        },
        order: [[3, 'desc']], // Sort by date descending
        columnDefs: [
            { orderable: false, targets: [0, 9] } // Disable sorting on # and Certificate columns
        ],
        dom: '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>rt<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>',
        drawCallback: function() {
            // Add smooth animations
            $('tbody tr').css('opacity', '0').each(function(i) {
                $(this).delay(i * 50).animate({opacity: 1}, 200);
            });
        }
    });
});
</script>

<?php include 'footer.php'; ?>

