<?php

ob_start();

session_start();

// QA Manager access check (assume role_id = 7)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

// Handle Add
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_type'])) {
    $type_name = trim($_POST['type_name']);
    $default_points = intval($_POST['default_points']);

    if ($type_name && $default_points >= 0) {
        $stmt = $conn->prepare("INSERT INTO qa_activity_types (type_name, default_points) VALUES (?, ?)");
        $stmt->bind_param("si", $type_name, $default_points);
        $stmt->execute();
        $stmt->close();
    }

    header("Location: manage_qa_activity_types.php");
    exit();
}

// Handle Edit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_type'])) {
    $type_id = intval($_POST['type_id']);
    $type_name = trim($_POST['type_name']);
    $default_points = intval($_POST['default_points']);

    if ($type_id && $type_name && $default_points >= 0) {
        $stmt = $conn->prepare("UPDATE qa_activity_types SET type_name = ?, default_points = ? WHERE type_id = ?");
        $stmt->bind_param("sii", $type_name, $default_points, $type_id);
        $stmt->execute();
        $stmt->close();
    }

    header("Location: manage_qa_activity_types.php");
    exit();
}

// Handle Delete
if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    $conn->query("DELETE FROM qa_activity_types WHERE type_id = $delete_id");
    header("Location: manage_qa_activity_types.php");
    exit();
}

// Fetch activity types
$types = $conn->query("SELECT * FROM qa_activity_types ORDER BY type_name ASC");

include 'header.php';
include 'navbar.php';
?>

<!-- Font Awesome for Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer" />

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

    .qa-page-container {
        max-width: 1600px;
        margin: 0 auto;
        padding: 2rem 1rem;
    }

    /* Scientific Header */
    .qa-page-header {
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);
        border-radius: 20px;
        padding: 3rem 2rem;
        margin-bottom: 3rem;
        color: var(--qa-white);
        box-shadow: var(--qa-shadow-xl);
        position: relative;
        overflow: hidden;
    }

    .qa-page-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -10%;
        width: 500px;
        height: 500px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);
        border-radius: 50%;
    }

    .qa-page-header::after {
        content: '';
        position: absolute;
        bottom: -30%;
        left: -5%;
        width: 400px;
        height: 400px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.08) 0%, transparent 70%);
        border-radius: 50%;
    }

    .qa-page-header-content {
        position: relative;
        z-index: 1;
        text-align: center;
    }

    .qa-page-header h1 {
        font-size: 2.75rem;
        font-weight: 700;
        margin-bottom: 0.75rem;
        text-shadow: 0 2px 8px rgba(0, 0, 0, 0.2);
        letter-spacing: -0.02em;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 1rem;
        flex-wrap: wrap;
    }

    .qa-page-header .qa-subtitle {
        font-size: 1.125rem;
        font-weight: 400;
        opacity: 0.95;
        margin-bottom: 1rem;
    }

    .qa-page-header-icon {
        font-size: 2.5rem;
        opacity: 0.9;
    }

    /* Form Card */
    .qa-form-card {
        background: var(--qa-white);
        border-radius: 16px;
        padding: 2.5rem;
        margin-bottom: 2.5rem;
        box-shadow: var(--qa-shadow-lg);
        border: 1px solid var(--qa-border);
        position: relative;
        overflow: hidden;
    }

    .qa-form-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 5px;
        background: linear-gradient(90deg, var(--qa-primary) 0%, var(--qa-accent) 100%);
    }

    .qa-form-card-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--qa-gray-900);
        margin-bottom: 1.5rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .qa-form-card-title i {
        color: var(--qa-primary);
        font-size: 1.75rem;
    }

    .qa-form-row {
        display: grid;
        grid-template-columns: 1fr 1fr auto;
        gap: 1rem;
        align-items: end;
    }

    .qa-form-group {
        display: flex;
        flex-direction: column;
    }

    .qa-form-label {
        font-weight: 600;
        color: var(--qa-gray-700);
        margin-bottom: 0.5rem;
        font-size: 0.9375rem;
        display: flex;
        align-items: center;
        gap: 0.5rem;
    }

    .qa-form-label i {
        color: var(--qa-primary);
        font-size: 0.875rem;
    }

    .qa-form-control {
        width: 100%;
        padding: 0.875rem 1.25rem;
        border: 2px solid var(--qa-gray-200);
        border-radius: 10px;
        font-size: 1rem;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        background: var(--qa-white);
        color: var(--qa-gray-900);
    }

    .qa-form-control:focus {
        outline: none;
        border-color: var(--qa-primary);
        box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1);
        transform: translateY(-1px);
    }

    .qa-form-control::placeholder {
        color: var(--qa-gray-400);
    }

    .qa-btn {
        padding: 0.875rem 2rem;
        border: none;
        border-radius: 10px;
        font-weight: 600;
        font-size: 1rem;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        white-space: nowrap;
        box-shadow: var(--qa-shadow);
    }

    .qa-btn-primary {
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);
        color: var(--qa-white);
    }

    .qa-btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: var(--qa-shadow-lg);
        color: var(--qa-white);
    }

    .qa-btn-primary:active {
        transform: translateY(0);
    }

    /* Table Container */
    .qa-table-container {
        background: var(--qa-white);
        border-radius: 16px;
        padding: 2rem;
        box-shadow: var(--qa-shadow-lg);
        border: 1px solid var(--qa-border);
        overflow: hidden;
        position: relative;
    }

    .qa-table-container::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 5px;
        background: linear-gradient(90deg, var(--qa-primary) 0%, var(--qa-accent) 100%);
    }

    .qa-table-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--qa-gray-900);
        margin-bottom: 1.5rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .qa-table-title i {
        color: var(--qa-primary);
        font-size: 1.75rem;
    }

    .qa-table-wrapper {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }

    .qa-table-wrapper::-webkit-scrollbar {
        height: 8px;
    }

    .qa-table-wrapper::-webkit-scrollbar-track {
        background: var(--qa-gray-100);
        border-radius: 4px;
    }

    .qa-table-wrapper::-webkit-scrollbar-thumb {
        background: var(--qa-gray-300);
        border-radius: 4px;
    }

    .qa-table-wrapper::-webkit-scrollbar-thumb:hover {
        background: var(--qa-gray-400);
    }

    .qa-table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        margin: 0;
    }

    .qa-table thead {
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);
        color: var(--qa-white);
    }

    .qa-table thead th {
        padding: 1.25rem 1rem;
        font-weight: 600;
        text-align: left;
        border: none;
        font-size: 0.9375rem;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        white-space: nowrap;
    }

    .qa-table thead th:first-child {
        border-top-left-radius: 12px;
        padding-left: 1.5rem;
    }

    .qa-table thead th:last-child {
        border-top-right-radius: 12px;
        padding-right: 1.5rem;
        text-align: center;
    }

    .qa-table tbody tr {
        transition: all 0.2s ease;
        border-bottom: 1px solid var(--qa-gray-200);
    }

    .qa-table tbody tr:hover {
        background-color: var(--qa-gray-50);
        transform: scale(1.01);
    }

    .qa-table tbody tr:last-child {
        border-bottom: none;
    }

    .qa-table tbody td {
        padding: 1.25rem 1rem;
        text-align: left;
        vertical-align: middle;
        border: none;
        font-size: 0.9375rem;
        color: var(--qa-gray-700);
    }

    .qa-table tbody td:first-child {
        padding-left: 1.5rem;
        font-weight: 600;
        color: var(--qa-gray-500);
    }

    .qa-table tbody td:nth-child(2) {
        font-weight: 600;
        color: var(--qa-gray-900);
    }

    .qa-table tbody td:nth-child(3) {
        font-weight: 700;
        color: var(--qa-primary);
        font-size: 1.0625rem;
    }

    .qa-table tbody td:last-child {
        text-align: center;
        padding-right: 1.5rem;
    }

    .qa-btn-sm {
        padding: 0.5rem 1rem;
        font-size: 0.875rem;
        border-radius: 8px;
        margin: 0 0.25rem;
        border: none;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        white-space: nowrap;
    }

    .qa-btn-warning {
        background: linear-gradient(135deg, var(--qa-warning) 0%, #f97316 100%);
        color: var(--qa-white);
        box-shadow: var(--qa-shadow-sm);
    }

    .qa-btn-warning:hover {
        transform: translateY(-2px);
        box-shadow: var(--qa-shadow);
        color: var(--qa-white);
    }

    .qa-btn-danger {
        background: linear-gradient(135deg, var(--qa-danger) 0%, #dc2626 100%);
        color: var(--qa-white);
        box-shadow: var(--qa-shadow-sm);
    }

    .qa-btn-danger:hover {
        transform: translateY(-2px);
        box-shadow: var(--qa-shadow);
        color: var(--qa-white);
    }

    /* Modal Styles */
    .modal-content {
        border: none;
        border-radius: 16px;
        box-shadow: var(--qa-shadow-xl);
        overflow: hidden;
    }

    .modal-header {
        background: linear-gradient(135deg, var(--qa-primary) 0%, var(--qa-primary-dark) 100%);
        color: var(--qa-white);
        border-bottom: none;
        padding: 1.5rem 2rem;
    }

    .modal-title {
        font-weight: 700;
        font-size: 1.5rem;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .modal-title i {
        font-size: 1.75rem;
    }

    .btn-close {
        filter: brightness(0) invert(1);
        opacity: 0.9;
    }

    .btn-close:hover {
        opacity: 1;
    }

    .modal-body {
        padding: 2rem;
    }

    .modal-footer {
        border-top: 1px solid var(--qa-gray-200);
        padding: 1.5rem 2rem;
        background: var(--qa-gray-50);
    }

    .modal-body .qa-form-group {
        margin-bottom: 1.5rem;
    }

    .modal-body .qa-form-label {
        margin-bottom: 0.75rem;
    }

    .modal-body .qa-form-control {
        width: 100%;
    }

    .qa-btn-success {
        background: linear-gradient(135deg, var(--qa-success) 0%, #059669 100%);
        color: var(--qa-white);
        padding: 0.75rem 1.5rem;
        border: none;
        border-radius: 10px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .qa-btn-success:hover {
        transform: translateY(-2px);
        box-shadow: var(--qa-shadow);
        color: var(--qa-white);
    }

    .qa-btn-secondary {
        background: var(--qa-gray-200);
        color: var(--qa-gray-700);
        padding: 0.75rem 1.5rem;
        border: none;
        border-radius: 10px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
    }

    .qa-btn-secondary:hover {
        background: var(--qa-gray-300);
        transform: translateY(-2px);
        box-shadow: var(--qa-shadow-sm);
    }

    /* Empty State */
    .qa-empty-state {
        text-align: center;
        padding: 4rem 2rem;
        color: var(--qa-gray-500);
    }

    .qa-empty-state i {
        font-size: 4rem;
        margin-bottom: 1rem;
        opacity: 0.5;
    }

    .qa-empty-state p {
        font-size: 1.125rem;
        margin: 0;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .qa-page-container {
            padding: 1.5rem 1rem;
        }

        .qa-page-header {
            padding: 2.5rem 1.5rem;
        }

        .qa-page-header h1 {
            font-size: 2.25rem;
        }
    }

    @media (max-width: 992px) {
        .qa-form-card {
            padding: 2rem;
        }

        .qa-form-row {
            grid-template-columns: 1fr;
            gap: 1.5rem;
        }

        .qa-table-container {
            padding: 1.5rem;
        }

        .qa-table thead th,
        .qa-table tbody td {
            padding: 1rem 0.75rem;
            font-size: 0.875rem;
        }

        .qa-table thead th:first-child,
        .qa-table tbody td:first-child {
            padding-left: 1rem;
        }

        .qa-table thead th:last-child,
        .qa-table tbody td:last-child {
            padding-right: 1rem;
        }
    }

    @media (max-width: 768px) {
        .qa-page-container {
            padding: 1.25rem 0.75rem;
        }

        .qa-page-header {
            padding: 2rem 1.25rem;
            margin-bottom: 2rem;
            border-radius: 16px;
        }

        .qa-page-header h1 {
            font-size: 2rem;
            flex-direction: column;
            gap: 0.5rem;
        }

        .qa-page-header-icon {
            font-size: 2rem;
        }

        .qa-page-header .qa-subtitle {
            font-size: 1rem;
        }

        .qa-form-card {
            padding: 1.5rem;
            border-radius: 12px;
        }

        .qa-form-card-title {
            font-size: 1.25rem;
        }

        .qa-table-container {
            padding: 1rem;
            border-radius: 12px;
        }

        .qa-table-title {
            font-size: 1.25rem;
        }

        .qa-table-wrapper {
            overflow-x: auto;
        }

        .qa-table {
            min-width: 600px;
        }

        .qa-table thead th,
        .qa-table tbody td {
            padding: 0.875rem 0.5rem;
            font-size: 0.8125rem;
        }

        .qa-btn-sm {
            padding: 0.4rem 0.75rem;
            font-size: 0.8125rem;
            margin: 0.25rem 0.125rem;
        }

        .modal-body {
            padding: 1.5rem;
        }

        .modal-header {
            padding: 1.25rem 1.5rem;
        }

        .modal-footer {
            padding: 1.25rem 1.5rem;
        }
    }

    @media (max-width: 576px) {
        .qa-page-container {
            padding: 1rem 0.5rem;
        }

        .qa-page-header {
            padding: 1.75rem 1rem;
            border-radius: 14px;
        }

        .qa-page-header h1 {
            font-size: 1.75rem;
        }

        .qa-page-header .qa-subtitle {
            font-size: 0.9375rem;
        }

        .qa-form-card {
            padding: 1.25rem;
        }

        .qa-form-card-title {
            font-size: 1.125rem;
            flex-direction: column;
            align-items: flex-start;
            gap: 0.5rem;
        }

        .qa-table-container {
            padding: 0.75rem;
        }

        .qa-table-title {
            font-size: 1.125rem;
        }

        .qa-table {
            min-width: 500px;
        }

        .qa-table thead th {
            font-size: 0.75rem;
            padding: 0.75rem 0.5rem;
        }

        .qa-table tbody td {
            font-size: 0.75rem;
            padding: 0.75rem 0.5rem;
        }

        .qa-btn-sm {
            padding: 0.35rem 0.6rem;
            font-size: 0.75rem;
            display: block;
            width: 100%;
            margin: 0.5rem 0;
        }

        .qa-table tbody td:last-child {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
        }

        .modal-dialog {
            margin: 0.5rem;
        }

        .modal-content {
            border-radius: 12px;
        }

        .modal-header {
            padding: 1rem;
        }

        .modal-title {
            font-size: 1.25rem;
        }

        .modal-body {
            padding: 1.25rem;
        }

        .modal-footer {
            padding: 1rem;
            flex-direction: column;
            gap: 0.5rem;
        }

        .qa-btn-success,
        .qa-btn-secondary {
            width: 100%;
            justify-content: center;
        }
    }

    @media (max-width: 400px) {
        .qa-page-header h1 {
            font-size: 1.5rem;
        }

        .qa-table {
            min-width: 450px;
        }
    }

    /* Print Styles */
    @media print {
        body {
            background: white;
        }

        .qa-page-header {
            background: var(--qa-primary);
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .qa-form-card,
        .qa-table-container {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid var(--qa-border);
            page-break-inside: avoid;
        }

        .qa-btn {
            display: none;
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
    .qa-btn:focus,
    .qa-form-control:focus {
        outline: 3px solid var(--qa-primary);
        outline-offset: 2px;
    }

    .qa-btn:focus:not(:focus-visible),
    .qa-form-control:focus:not(:focus-visible) {
        outline: none;
    }
</style>

<!-- Fix dashboard link -->
<script>
    document.addEventListener("DOMContentLoaded", function () {
        const dashboardLink = document.querySelector("a.navbar-brand");
        if (dashboardLink) {
            dashboardLink.setAttribute("href", "quality_assurance.php");
        }
    });
</script>

<div class="qa-page-container">
    <!-- Scientific Header -->
    <div class="qa-page-header">
        <div class="qa-page-header-content">
            <h1>
                <i class="fas fa-tags qa-page-header-icon"></i>
                Manage QA Activity Types
            </h1>
            <p class="qa-subtitle">Define, modify, and organize different types of quality assurance activities</p>
        </div>
    </div>

    <!-- Add New Type Form -->
    <div class="qa-form-card">
        <h2 class="qa-form-card-title">
            <i class="fas fa-plus-circle"></i>
            Add New Activity Type
        </h2>
        <form method="POST" class="qa-form-row">
            <div class="qa-form-group">
                <label class="qa-form-label" for="type_name">
                    <i class="fas fa-tag"></i>
                    Activity Type Name
                </label>
                <input type="text" 
                       id="type_name"
                       name="type_name" 
                       class="qa-form-control" 
                       placeholder="Enter activity type name" 
                       required>
            </div>
            <div class="qa-form-group">
                <label class="qa-form-label" for="default_points">
                    <i class="fas fa-star"></i>
                    Default Points
                </label>
                <input type="number" 
                       id="default_points"
                       name="default_points" 
                       class="qa-form-control" 
                       placeholder="Enter default points" 
                       min="0" 
                       step="1" 
                       required>
            </div>
            <div class="qa-form-group">
                <button type="submit" name="add_type" class="qa-btn qa-btn-primary">
                    <i class="fas fa-plus"></i>
                    Add Type
                </button>
            </div>
        </form>
    </div>

    <!-- Activity Types Table -->
    <div class="qa-table-container">
        <h2 class="qa-table-title">
            <i class="fas fa-list"></i>
            Activity Types List
        </h2>
        <div class="qa-table-wrapper">
            <table class="qa-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Activity Type</th>
                        <th>Default Points</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php 
                $i = 1; 
                $has_data = false;
                while ($row = $types->fetch_assoc()): 
                    $has_data = true;
                ?>
                    <tr>
                        <td><?= $i++ ?></td>
                        <td><?= htmlspecialchars($row['type_name']) ?></td>
                        <td><?= intval($row['default_points']) ?></td>
                        <td>
                            <button class="qa-btn-sm qa-btn-warning" 
                                    data-bs-toggle="modal" 
                                    data-bs-target="#editModal<?= $row['type_id'] ?>">
                                <i class="fas fa-edit"></i>
                                Edit
                            </button>
                            <a href="?delete_id=<?= $row['type_id'] ?>" 
                               class="qa-btn-sm qa-btn-danger"
                               onclick="return confirm('Are you sure you want to delete this activity type? This action cannot be undone.')">
                                <i class="fas fa-trash"></i>
                                Delete
                            </a>
                        </td>
                    </tr>

                    <!-- Edit Modal -->
                    <div class="modal fade" 
                         id="editModal<?= $row['type_id'] ?>" 
                         tabindex="-1" 
                         aria-labelledby="editModalLabel<?= $row['type_id'] ?>" 
                         aria-hidden="true">
                      <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                          <form method="POST" action="manage_qa_activity_types.php">
                            <div class="modal-header">
                              <h5 class="modal-title" id="editModalLabel<?= $row['type_id'] ?>">
                                  <i class="fas fa-edit"></i>
                                  Edit Activity Type
                              </h5>
                              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                              <input type="hidden" name="type_id" value="<?= $row['type_id'] ?>">
                              <div class="qa-form-group">
                                <label class="qa-form-label" for="edit_type_name_<?= $row['type_id'] ?>">
                                    <i class="fas fa-tag"></i>
                                    Activity Type Name
                                </label>
                                <input type="text" 
                                       id="edit_type_name_<?= $row['type_id'] ?>"
                                       name="type_name" 
                                       class="qa-form-control" 
                                       value="<?= htmlspecialchars($row['type_name']) ?>" 
                                       required>
                              </div>
                              <div class="qa-form-group">
                                <label class="qa-form-label" for="edit_default_points_<?= $row['type_id'] ?>">
                                    <i class="fas fa-star"></i>
                                    Default Points
                                </label>
                                <input type="number" 
                                       id="edit_default_points_<?= $row['type_id'] ?>"
                                       name="default_points" 
                                       class="qa-form-control" 
                                       value="<?= intval($row['default_points']) ?>" 
                                       min="0" 
                                       step="1" 
                                       required>
                              </div>
                            </div>
                            <div class="modal-footer">
                              <button type="submit" name="edit_type" class="qa-btn-success">
                                  <i class="fas fa-save"></i>
                                  Save Changes
                              </button>
                              <button type="button" class="qa-btn-secondary" data-bs-dismiss="modal">
                                  <i class="fas fa-times"></i>
                                  Cancel
                              </button>
                            </div>
                          </form>
                        </div>
                      </div>
                    </div>

                <?php endwhile; ?>
                <?php if (!$has_data): ?>
                    <tr>
                        <td colspan="4">
                            <div class="qa-empty-state">
                                <i class="fas fa-inbox"></i>
                                <p>No activity types found. Add your first activity type above.</p>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Include Bootstrap JS if not already -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<?php
include 'footer.php';
ob_end_flush();
?>

