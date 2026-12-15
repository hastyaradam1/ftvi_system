<?php
// Error reporting settings
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    header("Location: index.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Include database connection
include 'db_connection.php';

// Fetch all teachers
$sql_teachers = "
    SELECT 
        t.teacher_id, 
        t.full_name, 
        t.date_of_birth, 
        t.place_of_birth, 
        t.bachelor_cert_name, 
        t.bachelor_university_name, 
        t.master_cert_name, 
        t.master_university_name, 
        t.phd_cert_name, 
        t.phd_university_name, 
        t.bibliography, 
        t.publications, 
        t.naznawi_zansti, t.academic_title, 
        u.username, 
        u.email 
    FROM teachers t
    JOIN users u ON t.user_id = u.user_id
    ORDER BY t.full_name ASC
";
$result_teachers = $conn->query($sql_teachers);

include 'header.php';
include 'navbar.php';
?>

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        padding-bottom: 2rem;
    }

    .page-container {
        padding: 2rem 1rem;
        max-width: 1600px;
        margin: 0 auto;
    }

    .page-header {
        text-align: center;
        margin-bottom: 2.5rem;
        padding: 2.5rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        position: relative;
        overflow: hidden;
    }

    .page-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);
        animation: pulse 15s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 0.3; }
    }

    .page-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        position: relative;
        z-index: 1;
    }

    .page-header .subtitle {
        font-size: 1.1rem;
        color: rgba(255, 255, 255, 0.95);
        font-weight: 300;
        position: relative;
        z-index: 1;
    }

    .action-bar {
        background: #ffffff;
        border-radius: 12px;
        padding: 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 15px rgba(0, 0, 0, 0.08);
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .btn-primary {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        padding: 0.75rem 1.5rem;
        border-radius: 8px;
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
    }

    .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
    }

    .btn-primary:active {
        transform: translateY(0);
    }

    .table-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 8px 30px rgba(0, 0, 0, 0.1);
        position: relative;
        max-width: 100%;
    }

    .table-responsive {
        border-radius: 12px;
        overflow-x: auto;
        overflow-y: visible;
        -webkit-overflow-scrolling: touch;
        width: 100%;
        max-width: 100%;
    }
    
    .table-responsive::-webkit-scrollbar {
        height: 8px;
    }
    
    .table-responsive::-webkit-scrollbar-track {
        background: #f1f1f1;
        border-radius: 10px;
    }
    
    .table-responsive::-webkit-scrollbar-thumb {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 10px;
    }
    
    .table-responsive::-webkit-scrollbar-thumb:hover {
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%);
    }

    #teachersTable {
        width: 100% !important;
        margin: 0;
        table-layout: auto;
        box-sizing: border-box;
    }

    #teachersTable thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    #teachersTable thead th {
        border: none;
        padding: 1rem 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        font-size: 0.85rem;
        letter-spacing: 0.5px;
        vertical-align: middle;
        box-sizing: border-box;
    }

    #teachersTable tbody td {
        padding: 1rem 0.75rem;
        vertical-align: middle;
        border-bottom: 1px solid #f0f0f0;
        font-size: 0.95rem;
        word-wrap: break-word;
        overflow-wrap: break-word;
        box-sizing: border-box;
    }

    #teachersTable tbody tr {
        transition: background-color 0.3s ease;
        position: relative;
        box-sizing: border-box;
        width: 100%;
    }

    #teachersTable tbody tr:hover {
        background-color: #f8f9ff;
        /* Ensure hover doesn't cause expansion */
        transform: none;
        width: 100%;
    }

    #teachersTable tbody tr:last-child td {
        border-bottom: none;
    }

    .btn-sm {
        padding: 0.5rem 1rem;
        font-size: 0.85rem;
        border-radius: 6px;
        font-weight: 500;
        transition: all 0.3s ease;
        margin: 0 0.25rem;
        border: none;
    }

    .btn-warning {
        background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
        color: white;
        box-shadow: 0 2px 8px rgba(245, 87, 108, 0.3);
    }

    .btn-warning:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(245, 87, 108, 0.4);
        color: white;
    }

    .btn-danger {
        background: linear-gradient(135deg, #fa709a 0%, #fee140 100%);
        color: #333;
        box-shadow: 0 2px 8px rgba(250, 112, 154, 0.3);
    }

    .btn-danger:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(250, 112, 154, 0.4);
        color: #333;
    }

    .btn-info {
        background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);
        color: white;
        box-shadow: 0 2px 8px rgba(79, 172, 254, 0.3);
    }

    .btn-info:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(79, 172, 254, 0.4);
        color: white;
    }

    .badge {
        padding: 0.4rem 0.8rem;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 600;
    }

    /* DataTables Buttons Styling */
    .dt-buttons {
        margin-bottom: 1.5rem;
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem;
    }

    .dt-button {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important;
        color: white !important;
        border: none !important;
        padding: 0.6rem 1.2rem !important;
        border-radius: 8px !important;
        font-weight: 500 !important;
        transition: all 0.3s ease !important;
        box-shadow: 0 2px 8px rgba(102, 126, 234, 0.3) !important;
    }

    .dt-button:hover {
        transform: translateY(-2px) !important;
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.4) !important;
        background: linear-gradient(135deg, #764ba2 0%, #667eea 100%) !important;
    }

    .dataTables_filter {
        margin-bottom: 1.5rem;
    }

    .dataTables_filter label {
        font-weight: 600;
        color: #333;
    }

    .dataTables_filter input {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.5rem 1rem;
        margin-left: 0.5rem;
        transition: all 0.3s ease;
    }

    .dataTables_filter input:focus {
        outline: none;
        border-color: #667eea;
        box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
    }

    .dataTables_length {
        margin-bottom: 1.5rem;
    }

    .dataTables_length label {
        font-weight: 600;
        color: #333;
    }

    .dataTables_length select {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.5rem 1rem;
        margin: 0 0.5rem;
        transition: all 0.3s ease;
    }

    .dataTables_length select:focus {
        outline: none;
        border-color: #667eea;
        box-shadow: 0 0 0 3px rgba(102, 126, 234, 0.1);
    }

    .dataTables_info {
        padding-top: 1.5rem;
        color: #555;
        font-weight: 500;
        font-size: 0.95rem;
    }

    /* Modern Pagination Design */
    .dataTables_paginate {
        padding-top: 1.5rem;
        display: flex;
        justify-content: center;
        align-items: center;
        flex-wrap: wrap;
        gap: 0.5rem;
    }

    .dataTables_paginate .paginate_button {
        min-width: 40px;
        height: 40px;
        padding: 0.5rem 0.75rem !important;
        margin: 0 !important;
        border-radius: 8px !important;
        border: 1px solid #e0e0e0 !important;
        background: #ffffff !important;
        color: #667eea !important;
        font-weight: 500 !important;
        font-size: 0.9rem !important;
        transition: all 0.2s ease !important;
        cursor: pointer !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05) !important;
        box-sizing: border-box !important;
    }

    .dataTables_paginate .paginate_button:hover:not(.disabled):not(.current) {
        background: #f8f9ff !important;
        color: #667eea !important;
        border-color: #667eea !important;
        box-shadow: 0 4px 8px rgba(102, 126, 234, 0.15) !important;
        transform: none !important;
    }

    .dataTables_paginate .paginate_button.current {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important;
        color: white !important;
        border-color: transparent !important;
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3) !important;
        font-weight: 600 !important;
        cursor: default !important;
    }

    .dataTables_paginate .paginate_button.disabled {
        opacity: 0.4 !important;
        cursor: not-allowed !important;
        background: #f5f5f5 !important;
        color: #999 !important;
        border-color: #e0e0e0 !important;
        box-shadow: none !important;
    }

    .dataTables_paginate .paginate_button.disabled:hover {
        background: #f5f5f5 !important;
        color: #999 !important;
        border-color: #e0e0e0 !important;
        box-shadow: none !important;
    }

    /* Pagination ellipsis */
    .dataTables_paginate .ellipsis {
        padding: 0.5rem 0.25rem !important;
        color: #999 !important;
        cursor: default !important;
        border: none !important;
        background: transparent !important;
        box-shadow: none !important;
        min-width: auto !important;
    }

    /* First, Previous, Next, Last buttons */
    .dataTables_paginate .paginate_button.first,
    .dataTables_paginate .paginate_button.previous,
    .dataTables_paginate .paginate_button.next,
    .dataTables_paginate .paginate_button.last {
        font-weight: 600 !important;
        padding: 0.5rem 1rem !important;
        gap: 0.5rem;
    }
    
    /* Icon spacing in pagination buttons */
    .dataTables_paginate .paginate_button i {
        font-size: 0.85rem;
        vertical-align: middle;
    }
    
    .dataTables_paginate .paginate_button span {
        vertical-align: middle;
    }

    /* Better spacing for pagination wrapper */
    .dataTables_wrapper .dataTables_paginate {
        margin-top: 1rem;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .page-container {
            padding: 1.5rem 1rem;
        }

        .page-header {
            padding: 2rem 1.5rem;
        }

        .page-header h1 {
            font-size: 2rem;
        }

        .table-card {
            padding: 1.5rem;
        }
    }

    @media (max-width: 768px) {
        .page-header {
            padding: 1.5rem 1rem;
            margin-bottom: 1.5rem;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .page-header .subtitle {
            font-size: 0.95rem;
        }

        .action-bar {
            flex-direction: column;
            align-items: stretch;
            padding: 1rem;
        }

        .btn-primary {
            width: 100%;
            padding: 0.875rem 1.5rem;
        }

        .table-card {
            padding: 1rem;
            border-radius: 12px;
        }

        /* Ensure table is scrollable horizontally on mobile */
        .table-responsive {
            display: block;
            width: 100%;
            overflow-x: auto;
        }

        #teachersTable {
            min-width: 900px; /* Minimum width to show all columns */
        }

        #teachersTable thead th {
            padding: 0.75rem 0.5rem;
            font-size: 0.75rem;
            white-space: nowrap;
        }

        #teachersTable tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.85rem;
            white-space: nowrap;
        }

        .btn-sm {
            padding: 0.4rem 0.75rem;
            font-size: 0.75rem;
            margin: 0.25rem 0.15rem;
            display: inline-block;
        }

        .dt-buttons {
            flex-direction: column;
        }

        .dt-button {
            width: 100%;
            margin-bottom: 0.5rem;
        }

        .dataTables_filter,
        .dataTables_length {
            width: 100%;
            margin-bottom: 1rem;
        }

        .dataTables_filter input,
        .dataTables_length select {
            width: 100%;
            margin: 0.5rem 0;
        }

        .dataTables_wrapper .dataTables_info {
            text-align: center;
            padding: 1rem 0;
        }

        .dataTables_wrapper .dataTables_paginate {
            text-align: center;
            padding: 1rem 0;
            justify-content: center;
        }
        
        .dataTables_paginate .paginate_button {
            min-width: 36px;
            height: 36px;
            padding: 0.4rem 0.6rem !important;
            font-size: 0.85rem !important;
        }
    }

    @media (max-width: 768px) {
        .dataTables_paginate .paginate_button {
            min-width: 34px;
            height: 34px;
            padding: 0.35rem 0.5rem !important;
            font-size: 0.8rem !important;
        }
        
        .dataTables_paginate .paginate_button.first,
        .dataTables_paginate .paginate_button.previous,
        .dataTables_paginate .paginate_button.next,
        .dataTables_paginate .paginate_button.last {
            padding: 0.35rem 0.75rem !important;
            font-size: 0.8rem !important;
        }
        
        .dataTables_info {
            font-size: 0.85rem;
            text-align: center;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .page-header .subtitle {
            font-size: 0.85rem;
        }

        .table-card {
            padding: 0.75rem;
        }

        /* Table scrolls horizontally on very small screens */
        #teachersTable {
            min-width: 1000px; /* Minimum width to show all columns */
        }

        #teachersTable thead th {
            padding: 0.6rem 0.4rem;
            font-size: 0.7rem;
            white-space: nowrap;
        }

        #teachersTable tbody td {
            padding: 0.6rem 0.4rem;
            font-size: 0.8rem;
            white-space: nowrap;
        }

        /* Degree badges adjust on small screens */
        .degree-badge {
            font-size: 0.7rem;
            padding: 0.2rem 0.4rem;
        }
        
        /* Pagination adjustments for very small screens */
        .dataTables_paginate {
            gap: 0.35rem;
        }
        
        .dataTables_paginate .paginate_button {
            min-width: 32px;
            height: 32px;
            padding: 0.3rem 0.45rem !important;
            font-size: 0.75rem !important;
        }
        
        .dataTables_paginate .paginate_button.first,
        .dataTables_paginate .paginate_button.previous,
        .dataTables_paginate .paginate_button.next,
        .dataTables_paginate .paginate_button.last {
            padding: 0.3rem 0.5rem !important;
            font-size: 0.75rem !important;
        }
        
        /* Hide text on very small screens, show only icons */
        .dataTables_paginate .paginate_button.first span,
        .dataTables_paginate .paginate_button.previous span,
        .dataTables_paginate .paginate_button.next span,
        .dataTables_paginate .paginate_button.last span {
            display: none;
        }
        
        .dataTables_paginate .paginate_button.first,
        .dataTables_paginate .paginate_button.previous,
        .dataTables_paginate .paginate_button.next,
        .dataTables_paginate .paginate_button.last {
            min-width: 32px;
            padding: 0.3rem !important;
        }
        
        .dataTables_paginate .paginate_button i {
            font-size: 0.9rem;
            margin: 0;
        }
        
        .dataTables_info {
            font-size: 0.8rem;
            padding-top: 1rem;
        }
    }

    /* Print styles */
    @media print {
        body {
            background: white;
        }

        .page-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .action-bar,
        .dt-buttons,
        .dataTables_filter,
        .dataTables_length,
        .dataTables_paginate {
            display: none;
        }

        .table-card {
            box-shadow: none;
            border: 1px solid #ddd;
        }

        #teachersTable tbody tr {
            break-inside: avoid;
        }
    }

    /* Loading state */
    .loading-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(255, 255, 255, 0.9);
        z-index: 9999;
        justify-content: center;
        align-items: center;
    }

    .loading-overlay.active {
        display: flex;
    }

    .spinner {
        border: 4px solid #f3f3f3;
        border-top: 4px solid #667eea;
        border-radius: 50%;
        width: 50px;
        height: 50px;
        animation: spin 1s linear infinite;
    }

    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }

    /* Empty state */
    .empty-state {
        text-align: center;
        padding: 3rem 1rem;
        color: #666;
    }

    .empty-state i {
        font-size: 4rem;
        color: #ccc;
        margin-bottom: 1rem;
    }

    .empty-state h3 {
        color: #999;
        margin-bottom: 0.5rem;
    }

    /* Degree badge styling */
    .degree-badge {
        display: inline-block;
        padding: 0.25rem 0.5rem;
        background: #f0f0f0;
        border-radius: 4px;
        font-size: 0.8rem;
        margin: 0.2rem 0;
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>🔬 Teacher Management System</h1>
        <p class="subtitle">Comprehensive Academic Staff Administration Portal</p>
    </div>

    <div class="action-bar">
        <h3 class="mb-0" style="font-size: 1.25rem; font-weight: 600; color: #333;">Faculty Directory</h3>
        <a href="add_teacher.php" class="btn btn-primary">
            <i class="fas fa-plus-circle"></i> Add New Teacher
        </a>
    </div>

    <div class="table-card">
        <div class="table-responsive">
            <table id="teachersTable" class="table table-bordered table-striped w-100">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Full Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Bachelor Degree</th>
                        <th>Master Degree</th>
                        <th>PhD</th>
                        <th>Scientific Title</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($result_teachers && $result_teachers->num_rows > 0): ?>
                        <?php while ($row = $result_teachers->fetch_assoc()): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($row['teacher_id']) ?></strong></td>
                                <td>
                                    <strong style="color: #667eea;"><?= htmlspecialchars($row['full_name']) ?></strong>
                                </td>
                                <td><?= htmlspecialchars($row['username']) ?></td>
                                <td>
                                    <a href="mailto:<?= htmlspecialchars($row['email']) ?>" style="color: #667eea; text-decoration: none;">
                                        <?= htmlspecialchars($row['email']) ?>
                                    </a>
                                </td>
                                <td>
                                    <?php 
                                        // Calculate age and estimated graduation year once
                                        $estimated_grad_year = null;
                                        $show_graduation_info = false;
                                        $show_location_border = false;
                                        
                                        if ($row['date_of_birth']) {
                                            try {
                                                $birth_date = new DateTime($row['date_of_birth']);
                                                $current_date = new DateTime();
                                                $age = $birth_date->diff($current_date)->y;
                                                $birth_year = (int)$birth_date->format('Y');
                                                $estimated_grad_year = $birth_year + 22; // Assuming bachelor's degree around age 22
                                                $current_year = (int)$current_date->format('Y');
                                                
                                                // Only show estimated year if person is likely to have graduated
                                                $show_graduation_info = ($age >= 22 && $estimated_grad_year <= $current_year);
                                                $show_location_border = $show_graduation_info;
                                            } catch (Exception $e) {
                                                // Invalid date, skip
                                            }
                                        }
                                    ?>
                                    <?php if ($row['bachelor_cert_name'] || $row['bachelor_university_name']): ?>
                                        <div class="degree-details">
                                            <?php if ($row['bachelor_cert_name']): ?>
                                                <div class="degree-name">
                                                    <strong style="color: #667eea; font-size: 0.95rem; display: block; font-weight: 600; margin-bottom: 0.4rem;">
                                                        <i class="fas fa-graduation-cap" style="margin-right: 0.4rem; color: #667eea;"></i>
                                                        <?= htmlspecialchars($row['bachelor_cert_name']) ?>
                                                    </strong>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($row['bachelor_university_name']): ?>
                                                <div class="university-name" style="margin-bottom: 0.4rem;">
                                                    <div style="color: #555; font-size: 0.9rem; display: block; font-weight: 500;">
                                                        <i class="fas fa-university" style="margin-right: 0.4rem; color: #667eea;"></i>
                                                        <?= htmlspecialchars($row['bachelor_university_name']) ?>
                                                    </div>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($show_graduation_info && $estimated_grad_year): ?>
                                                <div class="degree-year" style="margin-top: 0.4rem; padding-top: 0.4rem; border-top: 1px solid #e0e0e0;">
                                                    <small style="color: #666; font-size: 0.85rem; display: block;">
                                                        <i class="fas fa-calendar-alt" style="margin-right: 0.4rem; color: #28a745;"></i>
                                                        Estimated Graduation: ~<?= $estimated_grad_year ?>
                                                    </small>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($row['place_of_birth']): ?>
                                                <div class="degree-location" style="margin-top: 0.3rem; padding-top: 0.3rem; <?= $show_location_border ? 'border-top: 1px solid #e0e0e0;' : '' ?>">
                                                    <small style="color: #666; font-size: 0.85rem; display: block;">
                                                        <i class="fas fa-map-marker-alt" style="margin-right: 0.4rem; color: #17a2b8;"></i>
                                                        Born: <?= htmlspecialchars($row['place_of_birth']) ?>
                                                    </small>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span class="text-muted" style="font-style: italic;">No Bachelor Degree Information</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['master_cert_name']): ?>
                                        <span class="degree-badge">
                                            <?= htmlspecialchars($row['master_cert_name']) ?>
                                        </span>
                                        <br><small class="text-muted"><?= htmlspecialchars($row['master_university_name']) ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['phd_cert_name']): ?>
                                        <span class="degree-badge" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white;">
                                            <?= htmlspecialchars($row['phd_cert_name']) ?>
                                        </span>
                                        <br><small class="text-muted"><?= htmlspecialchars($row['phd_university_name']) ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($row['academic_title'])): ?>
                                        <span class="badge" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; font-size: 0.85rem;">
                                            <?= htmlspecialchars($row['academic_title']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge" style="background: #f0f0f0; color: #666;">
                                            <i class="fas fa-times-circle"></i> None
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-nowrap">
                                    <a href="view_teacher.php?teacher_id=<?= $row['teacher_id'] ?>" class="btn btn-info btn-sm" title="View Details">
                                        <i class="fas fa-eye"></i> View
                                    </a>
                                    <a href="edit_teacher.php?teacher_id=<?= $row['teacher_id'] ?>" class="btn btn-warning btn-sm" title="Edit Teacher">
                                        <i class="fas fa-edit"></i> Edit
                                    </a>
                                    <a href="delete_teacher.php?teacher_id=<?= (int)$row['teacher_id'] ?>&token=<?= urlencode($_SESSION['csrf_token']) ?>" class="btn btn-danger btn-sm" 
                                       onclick="return confirm('Are you sure you want to delete this teacher? This action cannot be undone.');" title="Delete Teacher">
                                       <i class="fas fa-trash"></i> Delete
                                    </a>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Loading Overlay -->
<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
</div>

<!-- JS Libraries -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<!-- DataTables Buttons -->
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<!-- Font Awesome for icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<!-- Initialize DataTable with Buttons -->
<script>
    $(document).ready(function () {
        // Show loading overlay
        $('#loadingOverlay').addClass('active');

        // Initialize DataTable
        var table = $('#teachersTable').DataTable({
            responsive: false, // Disable responsive column hiding - we want all columns visible
            scrollX: false, // Use CSS-based scrolling instead
            ordering: true,
            searching: true,
            paging: true,
            lengthChange: true,
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
            dom: 'Bfrtip',
            autoWidth: true, // Let columns size automatically
            buttons: [
                {
                    extend: 'copy',
                    text: '<i class="fas fa-copy"></i> Copy',
                    className: 'btn btn-sm',
                    exportOptions: {
                        columns: ':visible'
                    }
                },
                {
                    extend: 'csv',
                    text: '<i class="fas fa-file-csv"></i> CSV',
                    className: 'btn btn-sm',
                    exportOptions: {
                        columns: ':visible'
                    }
                },
                {
                    extend: 'excel',
                    text: '<i class="fas fa-file-excel"></i> Excel',
                    className: 'btn btn-sm',
                    exportOptions: {
                        columns: ':visible'
                    }
                },
                {
                    extend: 'pdf',
                    text: '<i class="fas fa-file-pdf"></i> PDF',
                    className: 'btn btn-sm',
                    exportOptions: {
                        columns: ':visible'
                    },
                    orientation: 'landscape',
                    pageSize: 'A4',
                    customize: function (doc) {
                        doc.defaultStyle.fontSize = 9;
                        doc.styles.tableHeader.fontSize = 10;
                        doc.styles.tableHeader.fillColor = '#667eea';
                        doc.content[1].table.widths = Array(doc.content[1].table.body[0].length + 1).join('*').split('');
                    }
                },
                {
                    extend: 'print',
                    text: '<i class="fas fa-print"></i> Print',
                    className: 'btn btn-sm',
                    exportOptions: {
                        columns: ':visible'
                    }
                }
            ],
            language: {
                search: "Search Teachers:",
                lengthMenu: "Show _MENU_ teachers per page",
                info: "Showing _START_ to _END_ of _TOTAL_ teachers",
                infoEmpty: "No teachers to show",
                infoFiltered: "(filtered from _MAX_ total teachers)",
                paginate: {
                    first: "First",
                    last: "Last",
                    next: "Next",
                    previous: "Previous"
                },
                emptyTable: `<div class="empty-state" style="padding: 2rem 1rem;">
                                <i class="fas fa-user-graduate" style="font-size: 3rem; color: #ccc; margin-bottom: 0.75rem; display: block;"></i>
                                <h4 style="color: #667eea; margin-bottom: 0.5rem; font-weight: 600;">No Teachers Found</h4>
                                <p style="color: #666; margin-bottom: 1rem;">Start by adding a new teacher to the system.</p>
                                <a href="add_teacher.php" class="btn btn-primary btn-sm"><i class="fas fa-plus-circle"></i> Add First Teacher</a>
                             </div>`,
                zeroRecords: "No matching teachers found"
            },
            order: [[1, 'asc']], // Sort by full name by default
            columnDefs: [
                {
                    targets: -1, // Actions column
                    orderable: false,
                    searchable: false
                }
            ],
            initComplete: function() {
                // Hide loading overlay when table is initialized
                $('#loadingOverlay').removeClass('active');
                
                // Improve pagination accessibility and styling
                improvePagination();
            },
            drawCallback: function() {
                // Re-apply pagination improvements after each draw
                improvePagination();
            }
        });
        
        // Function to improve pagination styling and accessibility
        function improvePagination() {
            $('.dataTables_paginate .paginate_button').each(function() {
                var $btn = $(this);
                var text = $btn.text().trim();
                var html = $btn.html();
                
                // Skip ellipsis
                if ($btn.hasClass('ellipsis')) {
                    return;
                }
                
                // Add icons to navigation buttons if not already present
                if ($btn.hasClass('first') && !html.includes('fa-angle-double-left')) {
                    $btn.html('<i class="fas fa-angle-double-left"></i> <span>First</span>');
                } else if ($btn.hasClass('previous') && !html.includes('fa-angle-left')) {
                    $btn.html('<i class="fas fa-angle-left"></i> <span>Previous</span>');
                } else if ($btn.hasClass('next') && !html.includes('fa-angle-right')) {
                    $btn.html('<span>Next</span> <i class="fas fa-angle-right"></i>');
                } else if ($btn.hasClass('last') && !html.includes('fa-angle-double-right')) {
                    $btn.html('<span>Last</span> <i class="fas fa-angle-double-right"></i>');
                }
                
                // Add aria-label for better accessibility
                if ($btn.hasClass('first')) {
                    $btn.attr('aria-label', 'Go to first page');
                } else if ($btn.hasClass('previous')) {
                    $btn.attr('aria-label', 'Go to previous page');
                } else if ($btn.hasClass('next')) {
                    $btn.attr('aria-label', 'Go to next page');
                } else if ($btn.hasClass('last')) {
                    $btn.attr('aria-label', 'Go to last page');
                } else if (!isNaN(text) && text !== '') {
                    $btn.attr('aria-label', 'Go to page ' + text);
                }
            });
        }

        // Handle window resize for better mobile experience
        $(window).on('resize', function() {
            table.columns.adjust();
        });

        // Add smooth scroll behavior
        $('a[href^="#"]').on('click', function(event) {
            var target = $(this.getAttribute('href'));
            if( target.length ) {
                event.preventDefault();
                $('html, body').stop().animate({
                    scrollTop: target.offset().top - 100
                }, 1000);
            }
        });
    });

    // Confirm delete with enhanced message
    document.querySelectorAll('a[href*="delete_teacher"]').forEach(function(link) {
        link.addEventListener('click', function(e) {
            if (!confirm('⚠️ Warning: This will permanently delete the teacher and all associated data. Are you sure you want to continue?')) {
                e.preventDefault();
            }
        });
    });
</script>

<?php include 'footer.php'; ?>

