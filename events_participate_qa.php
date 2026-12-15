<?php

session_start();

require_once 'db_connection.php';

require_once 'phpqrcode/qrlib.php';



if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {

    header("Location: index.php");

    exit();

}



// Handle AJAX request for fetching participants

if (isset($_POST['ajax']) && $_POST['ajax'] === 'fetch_participants' && isset($_POST['profile_id'])) {
    
    $profile_id = intval($_POST['profile_id']);

    if ($profile_id <= 0) {
        echo '<div class="alert alert-warning">Invalid profile ID</div>';
        exit();
    }

    // Fetch participants for this activity profile

    $stmt = $conn->prepare("

        SELECT 

            t.teacher_id,

            t.full_name,

            qat.role,

            qat.type_id,

            qat.point,

            qat_type.type_name,

            qat_type.default_points

        FROM qa_activities_teachers qat

        JOIN teachers t ON qat.teacher_id = t.teacher_id

        LEFT JOIN qa_activity_types qat_type ON qat.type_id = qat_type.type_id

        WHERE qat.activity_profile_id = ?

        ORDER BY t.full_name ASC

    ");

    if (!$stmt) {
        echo '<div class="alert alert-danger">Database error: ' . htmlspecialchars($conn->error) . '</div>';
        exit();
    }

    $stmt->bind_param("i", $profile_id);
    
    if (!$stmt->execute()) {
        echo '<div class="alert alert-danger">Query error: ' . htmlspecialchars($stmt->error) . '</div>';
        $stmt->close();
        exit();
    }

    $result = $stmt->get_result();

    $participants = [];

    while ($row = $result->fetch_assoc()) {

        $participants[] = $row;

    }

    $stmt->close();



    // Display participants

    if (empty($participants)) {

        echo '<div class="alert alert-info text-center">';

        echo '<i class="fas fa-info-circle"></i> No participants found for this event.';

        echo '</div>';

    } else {

        // Count by role

        $active_count = 0;

        $passive_count = 0;

        foreach ($participants as $p) {

            if (strtolower($p['role']) === 'active') {

                $active_count++;

            } else {

                $passive_count++;

            }

        }

        ?>

        <style>

            .participants-summary {

                display: grid;

                grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));

                gap: 0.75rem;

                margin-bottom: 1.5rem;

            }

            .summary-card {

                background: linear-gradient(135deg, #f8fafc 0%, #e2e8f0 100%);

                border-radius: 8px;

                padding: 1rem 0.75rem;

                text-align: center;

                box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);

            }

            .summary-label {

                font-size: 0.75rem;

                font-weight: 600;

                color: #64748b;

                text-transform: uppercase;

                letter-spacing: 0.5px;

                margin-bottom: 0.4rem;

            }

            .summary-value {

                font-size: 1.5rem;

                font-weight: 700;

                color: #2563eb;

            }

            .participants-table {

                width: 100%;

                border-collapse: collapse;

            }

            .participants-table thead {

                background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%);

                color: white;

            }

            .participants-table thead th {

                padding: 1rem;

                text-align: left;

                font-weight: 600;

                text-transform: uppercase;

                font-size: 0.85rem;

                letter-spacing: 0.5px;

            }

            .participants-table tbody tr {

                border-bottom: 1px solid #e2e8f0;

                transition: background-color 0.2s ease;

            }

            .participants-table tbody tr:hover {

                background-color: #f8fafc;

            }

            .participants-table tbody td {

                padding: 1rem;

                color: #334155;

            }

            .badge-role {

                display: inline-block;

                padding: 0.4rem 0.9rem;

                border-radius: 20px;

                font-size: 0.8rem;

                font-weight: 600;

                text-transform: capitalize;

            }

            .badge-role.active {

                background: linear-gradient(135deg, #10b981 0%, #34d399 100%);

                color: white;

            }

            .badge-role.passive {

                background: linear-gradient(135deg, #64748b 0%, #475569 100%);

                color: white;

            }

            .badge-points {

                display: inline-block;

                padding: 0.4rem 0.8rem;

                border-radius: 8px;

                font-size: 0.9rem;

                font-weight: 700;

                background: linear-gradient(135deg, #fbbf24 0%, #f59e0b 100%);

                color: #1e293b;

            }

            @media (max-width: 768px) {

                .participants-summary {

                    grid-template-columns: 1fr;

                }

                .participants-table {

                    font-size: 0.85rem;

                }

                .participants-table thead th,

                .participants-table tbody td {

                    padding: 0.75rem 0.5rem;

                }

            }

        </style>



        <div class="participants-summary">

            <div class="summary-card">

                <div class="summary-label">Total Participants</div>

                <div class="summary-value"><?= count($participants) ?></div>

            </div>

            <div class="summary-card">

                <div class="summary-label">Active</div>

                <div class="summary-value" style="color: #10b981;"><?= $active_count ?></div>

            </div>

            <div class="summary-card">

                <div class="summary-label">Passive</div>

                <div class="summary-value" style="color: #64748b;"><?= $passive_count ?></div>

            </div>

        </div>



        <div class="table-responsive">

            <table class="participants-table">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>Teacher Name</th>

                        <th>Role</th>

                        <th>Activity Type</th>

                        <th>Points</th>

                    </tr>

                </thead>

                <tbody>

                    <?php $i = 1; foreach ($participants as $participant): ?>

                        <tr>

                            <td><?= $i++ ?></td>

                            <td><strong><?= htmlspecialchars($participant['full_name']) ?></strong></td>

                            <td>

                                <span class="badge-role <?= strtolower($participant['role']) ?>">

                                    <?= htmlspecialchars(ucfirst($participant['role'])) ?>

                                </span>

                            </td>

                            <td><?= htmlspecialchars($participant['type_name'] ?? 'N/A') ?></td>

                            <td>
    
                                <span class="badge-points">
    
                                    <?= number_format(floatval($participant['point'] ?? $participant['default_points'] ?? 0), 1) ?>
    
                                </span>
    
                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>

        <?php

    }

    $conn->close();

    exit();

}



if (!is_dir('qrcodes')) {

    mkdir('qrcodes', 0777, true);

}



include 'header.php';

include 'navbar.php';

?>



<!-- Font Awesome for Icons -->

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer" />



<!-- DataTables CSS -->

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">

<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">

<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">



<style>

    * {

        box-sizing: border-box;

        margin: 0;

        padding: 0;

    }



    :root {

        --qa-primary: #2563eb;

        --qa-primary-dark: #1e40af;

        --qa-primary-light: #3b82f6;

        --qa-secondary: #0ea5e9;

        --qa-accent: #06b6d4;

        --qa-success: #10b981;

        --qa-warning: #f59e0b;

        --qa-danger: #ef4444;

        --qa-gray-50: #f8fafc;

        --qa-gray-100: #f1f5f9;

        --qa-gray-200: #e2e8f0;

        --qa-gray-300: #cbd5e1;

        --qa-gray-400: #94a3b8;

        --qa-gray-500: #64748b;

        --qa-gray-600: #475569;

        --qa-gray-700: #334155;

        --qa-gray-800: #1e293b;

        --qa-gray-900: #0f172a;

        --qa-white: #ffffff;

        --qa-border: #e2e8f0;

        --qa-shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);

        --qa-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);

        --qa-shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);

        --qa-shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);

    }



    body {

        font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', 'Fira Sans', 'Droid Sans', 'Helvetica Neue', sans-serif;

        background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 50%, #f0f9ff 100%);

        min-height: 100vh;

        color: var(--qa-gray-900);

        line-height: 1.6;

    }



    .qa-events-container {

        max-width: 1400px;

        margin: 0 auto;

        padding: 2rem 1rem;

    }



    /* Scientific Header */

    .qa-events-header {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);

        border-radius: 20px;

        padding: 3rem 2rem;

        margin-bottom: 3rem;

        color: var(--qa-white);

        box-shadow: var(--qa-shadow-xl);

        position: relative;

        overflow: hidden;

    }



    .qa-events-header::before {

        content: '';

        position: absolute;

        top: -50%;

        right: -10%;

        width: 500px;

        height: 500px;

        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);

        border-radius: 50%;

    }



    .qa-events-header::after {

        content: '';

        position: absolute;

        bottom: -30%;

        left: -5%;

        width: 400px;

        height: 400px;

        background: radial-gradient(circle, rgba(255, 255, 255, 0.08) 0%, transparent 70%);

        border-radius: 50%;

    }



    .qa-events-header-content {

        position: relative;

        z-index: 1;

        text-align: center;

    }



    .qa-events-header h3 {

        font-size: 2.5rem;

        font-weight: 700;

        margin-bottom: 0.75rem;

        text-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);

        letter-spacing: -0.02em;

    }



    .qa-events-header .qa-subtitle {

        font-size: 1.125rem;

        font-weight: 400;

        opacity: 0.95;

        margin-bottom: 1rem;

    }



    .qa-events-header .qa-role-badge {

        display: inline-block;

        background: rgba(255, 255, 255, 0.2);

        backdrop-filter: blur(10px);

        padding: 0.5rem 1.25rem;

        border-radius: 50px;

        font-size: 0.875rem;

        font-weight: 600;

        text-transform: uppercase;

        letter-spacing: 0.05em;

        border: 1px solid rgba(255, 255, 255, 0.3);

    }



    /* Scientific Table Card */

    .qa-table-card {

        background: var(--qa-white);

        border-radius: 16px;

        padding: 2.5rem;

        box-shadow: var(--qa-shadow-lg);

        border: 1px solid var(--qa-border);

        overflow: hidden;

        animation: fadeIn 0.6s ease-out;

    }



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



    /* Table Styling */

    .table-responsive {

        border-radius: 12px;

        overflow: hidden;

        margin-top: 1.5rem;

    }



    .table {

        margin-bottom: 0;

        font-size: 0.95rem;

        width: 100%;

    }



    .table thead {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);

        color: var(--qa-white);

    }



    .table thead th {

        font-weight: 600;

        text-transform: uppercase;

        font-size: 0.85rem;

        letter-spacing: 0.5px;

        padding: 1.25rem 1rem;

        border: none;

        vertical-align: middle;

        white-space: nowrap;

    }



    .table tbody tr {

        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);

        border-bottom: 1px solid var(--qa-gray-200);

    }



    .table tbody tr:hover {

        background-color: var(--qa-gray-50);

        transform: scale(1.01);

        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);

    }



    .table tbody td {

        padding: 1.25rem 1rem;

        vertical-align: middle;

        color: var(--qa-gray-700);

    }



    /* QR Code Styling */

    .qr-code-wrapper {

        display: inline-block;

        padding: 0.5rem;

        background: var(--qa-white);

        border-radius: 8px;

        box-shadow: var(--qa-shadow-sm);

        transition: all 0.3s ease;

    }



    .qr-code-wrapper:hover {

        transform: scale(1.1);

        box-shadow: var(--qa-shadow);

    }



    .qr-code-wrapper img {

        display: block;

        border-radius: 4px;

    }



    /* Badge Styling */

    .badge-type {

        display: inline-block;

        padding: 0.4rem 0.9rem;

        border-radius: 20px;

        font-size: 0.8rem;

        font-weight: 600;

        text-transform: capitalize;

        letter-spacing: 0.3px;

        background: linear-gradient(135deg, var(--qa-secondary) 0%, var(--qa-accent) 100%);

        color: var(--qa-white);

    }



    /* Button Styling */

    .btn-view-participants {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-light) 100%);

        border: none;

        color: var(--qa-white);

        padding: 0.5rem 1.25rem;

        border-radius: 8px;

        font-weight: 600;

        font-size: 0.875rem;

        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);

        text-decoration: none;

        display: inline-block;

        box-shadow: var(--qa-shadow);

    }



    .btn-view-participants:hover {

        transform: translateY(-2px);

        box-shadow: var(--qa-shadow-lg);

        color: var(--qa-white);

    }



    .btn-view-participants:active {

        transform: translateY(0);

    }



    /* Count Badges */

    .count-badge {

        display: inline-block;

        padding: 0.4rem 0.9rem;

        border-radius: 8px;

        font-size: 0.9rem;

        font-weight: 700;

        min-width: 50px;

        text-align: center;

    }



    .count-badge.total {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-light) 100%);

        color: var(--qa-white);

    }



    .count-badge.active {

        background: linear-gradient(135deg, var(--qa-success) 0%, #34d399 100%);

        color: var(--qa-white);

    }



    .count-badge.passive {

        background: linear-gradient(135deg, var(--qa-gray-500) 0%, var(--qa-gray-600) 100%);

        color: var(--qa-white);

    }



    /* Modal Styling */

    .modal-content {

        border-radius: 16px;

        border: none;

        box-shadow: var(--qa-shadow-xl);

    }



    .modal-header {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);

        color: var(--qa-white);

        border-radius: 16px 16px 0 0;

        padding: 1.5rem 2rem;

        border-bottom: none;

    }



    .modal-header .modal-title {

        font-size: 1.5rem;

        font-weight: 700;

        letter-spacing: -0.02em;

    }



    .modal-header .btn-close {

        filter: brightness(0) invert(1);

        opacity: 0.9;

    }



    .modal-header .btn-close:hover {

        opacity: 1;

    }



    .modal-body {

        padding: 2rem;

        background: var(--qa-gray-50);

    }



    /* DataTables Custom Styling */

    .dataTables_wrapper {

        padding: 0;

    }



    .dataTables_filter input {

        border: 2px solid var(--qa-gray-300);

        border-radius: 8px;

        padding: 0.5rem 1rem;

        margin-left: 0.5rem;

        transition: all 0.3s ease;

        font-size: 0.9rem;

    }



    .dataTables_filter input:focus {

        border-color: var(--qa-primary);

        box-shadow: 0 0 0 0.2rem rgba(37, 99, 235, 0.25);

        outline: none;

    }



    .dataTables_length select {

        border: 2px solid var(--qa-gray-300);

        border-radius: 8px;

        padding: 0.5rem 1rem;

        margin: 0 0.5rem;

        transition: all 0.3s ease;

        font-size: 0.9rem;

    }



    .dataTables_length select:focus {

        border-color: var(--qa-primary);

        box-shadow: 0 0 0 0.2rem rgba(37, 99, 235, 0.25);

        outline: none;

    }



    .dt-buttons {

        margin-bottom: 1rem;

    }



    .dt-button {

        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-light) 100%) !important;

        border: none !important;

        color: var(--qa-white) !important;

        padding: 0.5rem 1rem !important;

        border-radius: 8px !important;

        font-weight: 600 !important;

        font-size: 0.875rem !important;

        margin-right: 0.5rem !important;

        margin-bottom: 0.5rem !important;

        transition: all 0.3s ease !important;

    }



    .dt-button:hover {

        transform: translateY(-2px);

        box-shadow: var(--qa-shadow) !important;

        color: var(--qa-white) !important;

    }



    /* Alert Styling */

    .alert {

        border-radius: 12px;

        border: none;

        padding: 1.25rem 1.5rem;

        box-shadow: var(--qa-shadow);

    }



    .alert-danger {

        background: linear-gradient(135deg, #fee2e2 0%, #fecaca 100%);

        color: #991b1b;

    }



    /* Responsive Design */

    @media (max-width: 1400px) {

        .qa-events-container {

            padding: 1.5rem 1rem;

        }

    }



    @media (max-width: 1200px) {

        .qa-events-header {

            padding: 2.5rem 1.5rem;

        }



        .qa-events-header h3 {

            font-size: 2.25rem;

        }



        .qa-table-card {

            padding: 2rem;

        }



        .table thead th,

        .table tbody td {

            padding: 1rem 0.75rem;

            font-size: 0.9rem;

        }

    }



    @media (max-width: 992px) {

        .qa-events-container {

            padding: 1.5rem 0.75rem;

        }



        .qa-events-header {

            padding: 2rem 1.5rem;

            border-radius: 16px;

        }



        .qa-events-header h3 {

            font-size: 2rem;

        }



        .qa-table-card {

            padding: 1.5rem;

        }



        .table thead th,

        .table tbody td {

            padding: 0.875rem 0.5rem;

            font-size: 0.85rem;

        }



        /* Stack DataTables controls */

        .dataTables_wrapper .dataTables_length,

        .dataTables_wrapper .dataTables_filter {

            float: none;

            text-align: center;

            margin-bottom: 1rem;

        }



        .dt-buttons {

            text-align: center;

        }

    }



    @media (max-width: 768px) {

        .qa-events-container {

            padding: 1.25rem 0.5rem;

        }



        .qa-events-header {

            padding: 2rem 1.25rem;

            margin-bottom: 2rem;

            border-radius: 14px;

        }



        .qa-events-header h3 {

            font-size: 1.75rem;

        }



        .qa-events-header .qa-subtitle {

            font-size: 1rem;

        }



        .qa-table-card {

            padding: 1.25rem;

            border-radius: 12px;

        }



        .table {

            font-size: 0.8rem;

        }



        .table thead th {

            font-size: 0.75rem;

            padding: 0.75rem 0.5rem;

        }



        .table tbody td {

            padding: 0.75rem 0.5rem;

            font-size: 0.8rem;

        }



        .qr-code-wrapper img {

            width: 50px;

            height: 50px;

        }



        .btn-view-participants {

            padding: 0.4rem 0.75rem;

            font-size: 0.8rem;

        }



        .count-badge {

            font-size: 0.8rem;

            padding: 0.3rem 0.6rem;

        }



        .badge-type {

            font-size: 0.75rem;

            padding: 0.3rem 0.6rem;

        }



        .modal-header {

            padding: 1.25rem 1.5rem;

        }



        .modal-header .modal-title {

            font-size: 1.25rem;

        }



        .modal-body {

            padding: 1.5rem;

        }

    }



    @media (max-width: 576px) {

        .qa-events-header {

            padding: 1.75rem 1rem;

            border-radius: 12px;

        }



        .qa-events-header h3 {

            font-size: 1.5rem;

        }



        .qa-events-header .qa-subtitle {

            font-size: 0.9375rem;

        }



        .qa-events-header .qa-role-badge {

            font-size: 0.75rem;

            padding: 0.4rem 1rem;

        }



        .qa-table-card {

            padding: 1rem;

        }



        .table thead th {

            font-size: 0.7rem;

            padding: 0.5rem 0.25rem;

        }



        .table tbody td {

            font-size: 0.75rem;

            padding: 0.5rem 0.25rem;

        }



        .qr-code-wrapper img {

            width: 40px;

            height: 40px;

        }



        /* Hide less important columns on very small screens */

        .table thead th:nth-child(7),

        .table tbody td:nth-child(7) {

            display: none;

        }

    }



    @media (max-width: 400px) {

        .qa-events-header h3 {

            font-size: 1.25rem;

        }



        .table thead th:nth-child(6),

        .table tbody td:nth-child(6),

        .table thead th:nth-child(7),

        .table tbody td:nth-child(7) {

            display: none;

        }

    }



    /* Print Styles */

    @media print {

        body {

            background: white;

        }



        .qa-events-header {

            background: var(--qa-primary);

            -webkit-print-color-adjust: exact;

            print-color-adjust: exact;

        }



        .qa-table-card {

            box-shadow: none;

            border: 1px solid var(--qa-border);

            break-inside: avoid;

        }



        .dt-buttons,

        .dataTables_filter,

        .dataTables_length,

        .dataTables_paginate {

            display: none !important;

        }

    }



    /* Accessibility */

    @media (prefers-reduced-motion: reduce) {

        *,

        *::before,

        *::after {

            animation-duration: 0.01ms !important;

            animation-iteration-count: 1 !important;

            transition-duration: 0.01ms !important;

        }

    }



    /* Focus States for Accessibility */

    .btn-view-participants:focus,

    .dt-button:focus {

        outline: 3px solid var(--qa-primary);

        outline-offset: 2px;

    }



    .btn-view-participants:focus:not(:focus-visible),

    .dt-button:focus:not(:focus-visible) {

        outline: none;

    }

</style>



<div class="qa-events-container">

    <!-- Scientific Header -->

    <div class="qa-events-header">

        <div class="qa-events-header-content">

            <h3><i class="fas fa-calendar-check"></i> QA Events – Participation Summary</h3>

            <p class="qa-subtitle">Comprehensive Analytics and Management Dashboard</p>

            <span class="qa-role-badge">Quality Assurance Manager</span>

        </div>

    </div>



    <?php

    $result = $conn->query("

        SELECT 

            p.activity_profile_id,

            p.title,

            p.type,

            p.event_date,

            p.start_time,

            p.end_time,

            p.location,

            p.academic_year,

            p.presenter,

            COUNT(t.teacher_id) AS total_count,

            SUM(CASE WHEN t.role = 'active' THEN 1 ELSE 0 END) AS active_count,

            SUM(CASE WHEN t.role = 'passive' THEN 1 ELSE 0 END) AS passive_count

        FROM qa_activity_profiles p

        LEFT JOIN qa_activities_teachers t ON p.activity_profile_id = t.activity_profile_id

        GROUP BY p.activity_profile_id

        ORDER BY p.event_date DESC

    ");



    if (!$result) {

        echo "<div class='alert alert-danger'>Query Error: " . $conn->error . "</div>";

    }

    ?>



    <!-- Scientific Table Card -->

    <div class="qa-table-card">

        <div class="table-responsive">

            <table class="table table-bordered table-striped w-100" id="eventSummaryTable">

                <thead>

                    <tr>

                        <th>#</th>

                        <th>QR Code</th>

                        <th>Type</th>

                        <th>Title</th>

                        <th>Date</th>

                        <th>Time</th>

                        <th>Location</th>

                        <th>Presenter</th>

                        <th>Academic Year</th>

                        <th>Total</th>

                        <th>Active</th>

                        <th>Passive</th>

                    </tr>

                </thead>

                <tbody>

                    <?php $i = 1; while ($row = $result->fetch_assoc()): ?>

                        <?php

                            $id = $row['activity_profile_id'];

                            $qr_path = "qrcodes/qa_profile_$id.png";

                            if (!file_exists($qr_path)) {

                                QRcode::png("QA-$id", $qr_path, QR_ECLEVEL_L, 4);

                            }

                        ?>

                        <tr>

                            <td><?= $i++ ?></td>

                            <td>

                                <div class="qr-code-wrapper">

                                    <img src="<?= $qr_path ?>" width="60" height="60" alt="QR Code for Event <?= $id ?>">

                                </div>

                            </td>

                            <td><span class="badge-type"><?= htmlspecialchars($row['type']) ?></span></td>

                            <td><strong><?= htmlspecialchars($row['title']) ?></strong></td>

                            <td data-order="<?= $row['event_date'] ?>"><?= date('M d, Y', strtotime($row['event_date'])) ?></td>

                            <td><?= substr($row['start_time'], 0, 5) ?> - <?= substr($row['end_time'], 0, 5) ?></td>

                            <td><?= htmlspecialchars($row['location']) ?></td>

                            <td><?= !empty($row['presenter']) ? htmlspecialchars($row['presenter']) : '<span class="text-muted">N/A</span>' ?></td>

                            <td><?= htmlspecialchars($row['academic_year']) ?></td>

                            <td>

                                <a href="#" class="btn-view-participants view-participants" data-id="<?= $id ?>" data-bs-toggle="modal" data-bs-target="#participantModal">

                                    <i class="fas fa-users"></i> <?= $row['total_count'] ?>

                                </a>

                            </td>

                            <td><span class="count-badge active"><?= $row['active_count'] ?></span></td>

                            <td><span class="count-badge passive"><?= $row['passive_count'] ?></span></td>

                        </tr>

                    <?php endwhile; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>



<!-- Modal -->

<div class="modal fade" id="participantModal" tabindex="-1" aria-labelledby="participantModalLabel" aria-hidden="true">

    <div class="modal-dialog modal-lg modal-dialog-scrollable">

        <div class="modal-content">

            <div class="modal-header">

                <h5 class="modal-title"><i class="fas fa-users"></i> Event Participants</h5>

                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>

            </div>

            <div class="modal-body" id="participantList">

                <div class="text-center text-muted">

                    <div class="spinner-border text-primary" role="status">

                        <span class="visually-hidden">Loading...</span>

                    </div>

                    <p class="mt-2">Loading participants...</p>

                </div>

            </div>

        </div>

    </div>

</div>



<!-- Scripts -->

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>

<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>

<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>

<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>



<script>

$(document).ready(function () {

    $('#eventSummaryTable').DataTable({

        responsive: true,

        dom: 'Bfrtip',

        buttons: [

            {

                extend: 'copy',

                className: 'dt-button',

                text: '<i class="fas fa-copy"></i> Copy'

            },

            {

                extend: 'csv',

                className: 'dt-button',

                text: '<i class="fas fa-file-csv"></i> CSV'

            },

            {

                extend: 'excel',

                className: 'dt-button',

                text: '<i class="fas fa-file-excel"></i> Excel'

            },

            {

                extend: 'pdf',

                className: 'dt-button',

                text: '<i class="fas fa-file-pdf"></i> PDF'

            },

            {

                extend: 'print',

                className: 'dt-button',

                text: '<i class="fas fa-print"></i> Print'

            }

        ],

        pageLength: 10,

        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],

        order: [[4, 'desc']], // Sort by date descending

        language: {

            search: "Search Events:",

            lengthMenu: "Show _MENU_ events per page",

            info: "Showing _START_ to _END_ of _TOTAL_ events",

            infoEmpty: "No events available",

            infoFiltered: "(filtered from _MAX_ total events)",

            paginate: {

                first: "First",

                last: "Last",

                next: "Next",

                previous: "Previous"

            }

        },

        columnDefs: [

            { orderable: false, targets: [0, 1] }, // Disable sorting on # and QR columns

            { responsivePriority: 1, targets: [3, 4, 8] }, // Priority columns for responsive

            { responsivePriority: 2, targets: [2, 5, 9, 10] }

        ],

        drawCallback: function() {

            // Add smooth animations

            $('tbody tr').css('opacity', '0').each(function(i) {

                $(this).delay(i * 30).animate({opacity: 1}, 200);

            });

        }

    });



    // Store the button that opened the modal for focus management
    var modalTriggerButton = null;

    // Load participants when modal is shown
    $('#participantModal').on('show.bs.modal', function (event) {
        // Get the button that triggered the modal
        var button = $(event.relatedTarget);
        // Store it for later focus return
        modalTriggerButton = button;
        // Get the profile ID from the button's data attribute
        var profileId = button.data('id');
        
        if (!profileId) {
            $('#participantList').html('<div class="alert alert-warning">No profile selected</div>');
            return;
        }

        $('#participantList').html(
            '<div class="text-center text-muted">' +
            '<div class="spinner-border text-primary" role="status">' +
            '<span class="visually-hidden">Loading...</span>' +
            '</div>' +
            '<p class="mt-2">Loading participants...</p>' +
            '</div>'
        );

        $.ajax({

            url: 'events_participate_qa.php',

            method: 'POST',

            data: { ajax: 'fetch_participants', profile_id: profileId },

            dataType: 'html',

            success: function (response) {

                $('#participantList').html(response);

            },

            error: function (xhr, status, error) {

                $('#participantList').html(
                    '<div class="alert alert-danger">' +
                    '<i class="fas fa-exclamation-triangle"></i> Error loading participants. Please try again.<br>' +
                    '<small>Status: ' + status + ' | Error: ' + error + '</small>' +
                    '</div>'
                );

            }

        });

    });

    // Fix focus management - remove focus BEFORE modal is hidden
    $('#participantModal').on('hide.bs.modal', function () {
        // Remove focus from all elements inside the modal BEFORE it's hidden
        $(this).find('button, a, input, textarea, select').blur();
        // Also blur the close button specifically
        $(this).find('.btn-close').blur();
    });

    // Return focus to trigger button AFTER modal is fully hidden
    $('#participantModal').on('hidden.bs.modal', function () {
        // Return focus to the button that opened the modal (better accessibility)
        if (modalTriggerButton && modalTriggerButton.length && modalTriggerButton.is(':visible')) {
            setTimeout(function() {
                try {
                    modalTriggerButton[0].focus();
                } catch(e) {
                    // If focus fails, just blur any remaining focus
                    $(document.activeElement).blur();
                }
            }, 150);
        }
        // Clear the stored button
        modalTriggerButton = null;
    });

});

</script>



<?php include 'footer.php'; ?>

