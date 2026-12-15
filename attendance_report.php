<?php
/**
 * Advanced Scientific Attendance Report System
 * Comprehensive Analytics & Data Visualization
 */

// Error handling
if (($_SERVER['SERVER_NAME'] ?? '') !== 'production') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('log_errors', 1);
}

session_start();

// Check authentication (admin or role 6)
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

// Fetch all courses
$courses = [];
$course_stmt = $conn->prepare("
    SELECT c.course_id, c.course_name, d.department_name 
    FROM courses c 
    JOIN department d ON c.department_id = d.department_id
    ORDER BY d.department_name, c.course_name
");
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Initialize variables
$attendance_records = [];
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$selected_from_date = isset($_GET['from_date']) ? $_GET['from_date'] : date('Y-m-01');
$selected_to_date = isset($_GET['to_date']) ? $_GET['to_date'] : date('Y-m-d');
$search_student = isset($_GET['student_name']) ? trim($_GET['student_name']) : '';
$status_filter = isset($_GET['status_filter']) ? $_GET['status_filter'] : 'all';

// Statistics variables
$stats = [
    'total_records' => 0,
    'total_students' => 0,
    'present' => 0,
    'absent' => 0,
    'late' => 0,
    'excused' => 0,
    'attendance_rate' => 0,
    'average_daily' => 0,
    'peak_hour' => null,
    'trend' => 'stable'
];

// Fetch attendance records and statistics if a course is selected
if ($selected_course_id > 0) {
    // Get total unique students in course
    $total_students_stmt = $conn->prepare("
        SELECT COUNT(DISTINCT student_id) as total 
        FROM attendance 
        WHERE course_id = ? AND attendance_date BETWEEN ? AND ?
    ");
    $total_students_stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    $total_students_stmt->execute();
    $total_students_result = $total_students_stmt->get_result();
    $stats['total_students'] = $total_students_result->fetch_assoc()['total'] ?? 0;
    $total_students_stmt->close();
    
    // Build query with filters
    $query = "
        SELECT 
            a.attendance_id,
            a.attendance_date, 
            a.time_from, 
            a.time_to, 
            s.student_id,
            s.full_name, 
            a.status,
            d.department_name,
            c.course_name
        FROM attendance a
        JOIN students s ON a.student_id = s.student_id
        JOIN courses c ON a.course_id = c.course_id
        LEFT JOIN department d ON s.department_id = d.department_id
        WHERE a.course_id = ? AND a.attendance_date BETWEEN ? AND ?
    ";

    $params = [$selected_course_id, $selected_from_date, $selected_to_date];
    $param_types = "iss";

    if (!empty($search_student)) {
        $query .= " AND s.full_name LIKE ?";
        $params[] = "%" . $search_student . "%";
        $param_types .= "s";
    }

    if ($status_filter !== 'all') {
        $query .= " AND a.status = ?";
        $params[] = $status_filter;
        $param_types .= "s";
    }
    
    $query .= " ORDER BY a.attendance_date DESC, s.full_name ASC";
    
    $attendance_stmt = $conn->prepare($query);
    if ($attendance_stmt) {
        $attendance_stmt->bind_param($param_types, ...$params);
        $attendance_stmt->execute();
        $attendance_result = $attendance_stmt->get_result();
        while ($row = $attendance_result->fetch_assoc()) {
            $attendance_records[] = $row;
        }
        $attendance_stmt->close();
    }

    // Calculate comprehensive statistics
    $stats_query = "
        SELECT 
            COUNT(*) as total_records,
            SUM(CASE WHEN status = 'Present' THEN 1 ELSE 0 END) as present,
            SUM(CASE WHEN status = 'Absent' THEN 1 ELSE 0 END) as absent,
            SUM(CASE WHEN status = 'Late' THEN 1 ELSE 0 END) as late,
            SUM(CASE WHEN status = 'Excused' THEN 1 ELSE 0 END) as excused,
            COUNT(DISTINCT DATE(attendance_date)) as days
        FROM attendance
        WHERE course_id = ? AND attendance_date BETWEEN ? AND ?
    ";
    
    if (!empty($search_student)) {
        $stats_query = "
            SELECT 
                COUNT(*) as total_records,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) as present,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) as absent,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) as late,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) as excused,
                COUNT(DISTINCT DATE(a.attendance_date)) as days
            FROM attendance a
            JOIN students s ON a.student_id = s.student_id
            WHERE a.course_id = ? AND a.attendance_date BETWEEN ? AND ? 
            AND s.full_name LIKE ?
        ";
    }
    
    $stats_stmt = $conn->prepare($stats_query);
    if (!empty($search_student)) {
        $search_param = "%" . $search_student . "%";
        $stats_stmt->bind_param("isss", $selected_course_id, $selected_from_date, $selected_to_date, $search_param);
    } else {
        $stats_stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    }
    
    $stats_stmt->execute();
    $stats_result = $stats_stmt->get_result();
    $stats_row = $stats_result->fetch_assoc();
    
    $stats['total_records'] = $stats_row['total_records'] ?? 0;
    $stats['present'] = $stats_row['present'] ?? 0;
    $stats['absent'] = $stats_row['absent'] ?? 0;
    $stats['late'] = $stats_row['late'] ?? 0;
    $stats['excused'] = $stats_row['excused'] ?? 0;
    
    if ($stats['total_records'] > 0) {
        $total_present = $stats['present'] + $stats['late'] + $stats['excused'];
        $stats['attendance_rate'] = round(($total_present / $stats['total_records']) * 100, 2);
        $stats['average_daily'] = round($stats['total_records'] / max($stats_row['days'] ?? 1, 1), 1);
    }
    
    $stats_stmt->close();
    
    // Get peak hour
    $peak_stmt = $conn->prepare("
        SELECT HOUR(time_from) as hour, COUNT(*) as count
        FROM attendance
        WHERE course_id = ? AND attendance_date BETWEEN ? AND ?
        GROUP BY HOUR(time_from)
        ORDER BY count DESC
        LIMIT 1
    ");
    $peak_stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    $peak_stmt->execute();
    $peak_result = $peak_stmt->get_result();
    if ($peak_row = $peak_result->fetch_assoc()) {
        $stats['peak_hour'] = $peak_row['hour'] . ':00';
    }
    $peak_stmt->close();
}

// Handle CSV download
if (isset($_GET['download_csv']) && $selected_course_id > 0) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance_report_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM
    
    // Write header row
    fputcsv($output, ['Date', 'From', 'To', 'Student ID', 'Student Name', 'Department', 'Status']);
    
    // Write data rows
    foreach ($attendance_records as $record) {
        fputcsv($output, [
            $record['attendance_date'],
            $record['time_from'],
            $record['time_to'],
            $record['student_id'],
            $record['full_name'],
            $record['department_name'] ?? 'N/A',
            $record['status']
        ]);
    }
    
    fclose($output);
    exit();
}

include 'header.php';
include 'navbar.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scientific Attendance Report | Advanced Analytics</title>
    
    <!-- Preconnect for Performance -->
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    
    <!-- DataTables CSS -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.7/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
    
    <style>
        :root {
            --primary-color: #2563eb;
            --success-color: #10b981;
            --danger-color: #ef4444;
            --warning-color: #f59e0b;
            --info-color: #06b6d4;
            --purple-color: #8b5cf6;
            --dark-color: #1e293b;
            --light-bg: #f8fafc;
            --border-color: #e2e8f0;
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
            --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: linear-gradient(135deg, #f1f5f9 0%, #e2e8f0 100%);
            min-height: 100vh;
            padding: 20px;
        }

        .dashboard-container {
            max-width: 1800px;
            margin: 0 auto;
            background: white;
            border-radius: 20px;
            box-shadow: var(--shadow-xl);
            overflow: hidden;
        }

        .dashboard-header {
            background: linear-gradient(135deg, var(--primary-color) 0%, #1e40af 100%);
            color: white;
            padding: 40px 50px;
            position: relative;
            overflow: hidden;
        }

        .dashboard-header::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(255,255,255,0.15) 0%, transparent 70%);
            animation: pulse 20s infinite;
        }

        @keyframes pulse {
            0%, 100% { transform: scale(1) rotate(0deg); opacity: 1; }
            50% { transform: scale(1.1) rotate(180deg); opacity: 0.8; }
        }

        .dashboard-header h1 {
            font-size: 2.5rem;
            font-weight: 800;
            margin-bottom: 10px;
            position: relative;
            z-index: 1;
            text-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }

        .dashboard-header .subtitle {
            font-size: 1.1rem;
            opacity: 0.95;
            position: relative;
            z-index: 1;
        }

        .filter-section {
            padding: 30px 50px;
            background: var(--light-bg);
            border-bottom: 2px solid var(--border-color);
        }

        .filter-card {
            background: white;
            padding: 25px;
            border-radius: 16px;
            box-shadow: var(--shadow-md);
            margin-bottom: 20px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            padding: 20px 30px;
            background: var(--light-bg);
        }

        .stat-card {
            background: white;
            padding: 15px 18px;
            border-radius: 12px;
            box-shadow: var(--shadow-md);
            transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);
            border-top: 3px solid var(--primary-color);
            position: relative;
            overflow: hidden;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: linear-gradient(90deg, var(--primary-color), var(--success-color));
            transform: scaleX(0);
            transition: transform 0.4s ease;
        }

        .stat-card:hover {
            transform: translateY(-4px) scale(1.01);
            box-shadow: var(--shadow-lg);
        }

        .stat-card:hover::before {
            transform: scaleX(1);
        }

        .stat-card.total { border-top-color: var(--primary-color); }
        .stat-card.present { border-top-color: var(--success-color); }
        .stat-card.absent { border-top-color: var(--danger-color); }
        .stat-card.late { border-top-color: var(--warning-color); }
        .stat-card.excused { border-top-color: var(--info-color); }
        .stat-card.rate { border-top-color: var(--purple-color); }

        .stat-value {
            font-size: 1.8rem;
            font-weight: 800;
            color: var(--dark-color);
            margin-bottom: 4px;
            background: linear-gradient(135deg, var(--primary-color), var(--success-color));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
            line-height: 1.2;
        }

        .stat-label {
            font-size: 0.75rem;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
            line-height: 1.3;
        }

        .table-container {
            padding: 30px 50px;
            background: white;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .table-container::-webkit-scrollbar {
            height: 8px;
        }

        .table-container::-webkit-scrollbar-track {
            background: var(--light-bg);
            border-radius: 10px;
        }

        .table-container::-webkit-scrollbar-thumb {
            background: var(--primary-color);
            border-radius: 10px;
        }

        .table-container::-webkit-scrollbar-thumb:hover {
            background: #1e40af;
        }

        .table-modern {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            min-width: 800px;
        }

        .table-modern thead th {
            background: linear-gradient(135deg, var(--light-bg), #e2e8f0);
            color: var(--dark-color);
            font-weight: 700;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 1px;
            padding: 18px 15px;
            border-bottom: 3px solid var(--border-color);
        }

        .table-modern tbody td {
            padding: 16px 15px;
            vertical-align: middle;
            border-bottom: 1px solid var(--border-color);
        }

        .table-modern tbody tr:hover {
            background: linear-gradient(90deg, var(--light-bg), white);
            transform: scale(1.01);
            box-shadow: var(--shadow-sm);
        }

        .badge-status {
            padding: 8px 14px;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge-present {
            background: linear-gradient(135deg, var(--success-color), #059669);
            color: white;
        }

        .badge-absent {
            background: linear-gradient(135deg, var(--danger-color), #dc2626);
            color: white;
        }

        .badge-late {
            background: linear-gradient(135deg, var(--warning-color), #d97706);
            color: white;
        }

        .badge-excused {
            background: linear-gradient(135deg, var(--info-color), #0891b2);
            color: white;
        }

        .btn-modern {
            padding: 12px 24px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 10px;
            text-decoration: none;
            box-shadow: var(--shadow-sm);
        }

        .btn-modern:hover {
            transform: translateY(-3px);
            box-shadow: var(--shadow-lg);
        }

        .btn-success-modern {
            background: linear-gradient(135deg, var(--success-color), #059669);
            color: white;
        }

        .form-control-modern {
            border-radius: 10px;
            border: 2px solid var(--border-color);
            padding: 12px 16px;
            transition: all 0.3s ease;
            font-size: 0.95rem;
        }

        .form-control-modern:focus {
            border-color: var(--primary-color);
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1);
            outline: none;
            transform: scale(1.02);
        }

        @media (max-width: 768px) {
            .dashboard-header {
                padding: 25px 20px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
                padding: 20px;
            }

            .filter-section, .table-container {
                padding: 20px;
            }

            .table-modern {
                min-width: 600px;
                font-size: 0.85rem;
            }

            .table-modern thead th {
                padding: 12px 8px;
                font-size: 0.7rem;
            }

            .table-modern tbody td {
                padding: 12px 8px;
                font-size: 0.85rem;
            }
        }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <div class="dashboard-header">
            <h1><i class="fas fa-chart-line me-2"></i>Scientific Attendance Analytics</h1>
            <p class="subtitle">Comprehensive attendance analysis with advanced statistical insights and data visualization</p>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <form method="GET" class="filter-card">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label for="course_id" class="form-label fw-bold">
                            <i class="fas fa-book me-2"></i>Select Course
                        </label>
                        <select class="form-select form-control-modern" id="course_id" name="course_id" required>
                            <option value="" disabled selected>Choose a course...</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['course_id']; ?>" 
                                    <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_name'] . " (" . $course['department_name'] . ")"); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label for="from_date" class="form-label fw-bold">
                            <i class="fas fa-calendar-alt me-2"></i>From Date
                        </label>
                        <input type="date" class="form-control form-control-modern" name="from_date" id="from_date" 
                            value="<?php echo htmlspecialchars($selected_from_date); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label for="to_date" class="form-label fw-bold">
                            <i class="fas fa-calendar-check me-2"></i>To Date
                        </label>
                        <input type="date" class="form-control form-control-modern" name="to_date" id="to_date" 
                            value="<?php echo htmlspecialchars($selected_to_date); ?>" required>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100 btn-modern">
                            <i class="fas fa-search"></i> Generate
                        </button>
                    </div>
                </div>
                <div class="row g-3 mt-2">
                    <div class="col-md-6">
                        <label for="student_name" class="form-label fw-bold">
                            <i class="fas fa-user me-2"></i>Search Student
                        </label>
                        <input type="text" class="form-control form-control-modern" name="student_name" 
                            id="student_name" value="<?php echo htmlspecialchars($search_student); ?>" 
                            placeholder="Enter student name">
                    </div>
                    <div class="col-md-4">
                        <label for="status_filter" class="form-label fw-bold">
                            <i class="fas fa-filter me-2"></i>Filter by Status
                        </label>
                        <select class="form-select form-control-modern" name="status_filter" id="status_filter">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="Present" <?php echo $status_filter === 'Present' ? 'selected' : ''; ?>>Present</option>
                            <option value="Absent" <?php echo $status_filter === 'Absent' ? 'selected' : ''; ?>>Absent</option>
                            <option value="Late" <?php echo $status_filter === 'Late' ? 'selected' : ''; ?>>Late</option>
                            <option value="Excused" <?php echo $status_filter === 'Excused' ? 'selected' : ''; ?>>Excused</option>
                        </select>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <?php if ($selected_course_id && !empty($attendance_records)): ?>
                            <a href="?course_id=<?php echo $selected_course_id; ?>&from_date=<?php echo $selected_from_date; ?>&to_date=<?php echo $selected_to_date; ?>&student_name=<?php echo urlencode($search_student); ?>&status_filter=<?php echo $status_filter; ?>&download_csv=1" 
                               class="btn btn-success-modern w-100 btn-modern">
                                <i class="fas fa-download"></i> CSV
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php if ($selected_course_id > 0): ?>
            <!-- Statistics Overview -->
            <div class="stats-grid">
                <div class="stat-card total">
                    <div class="stat-value"><?php echo number_format($stats['total_records']); ?></div>
                    <div class="stat-label"><i class="fas fa-list me-1"></i>Total Records</div>
                </div>
                <div class="stat-card present">
                    <div class="stat-value"><?php echo number_format($stats['present']); ?></div>
                    <div class="stat-label"><i class="fas fa-check-circle me-1"></i>Present</div>
                </div>
                <div class="stat-card absent">
                    <div class="stat-value"><?php echo number_format($stats['absent']); ?></div>
                    <div class="stat-label"><i class="fas fa-times-circle me-1"></i>Absent</div>
                </div>
                <div class="stat-card late">
                    <div class="stat-value"><?php echo number_format($stats['late']); ?></div>
                    <div class="stat-label"><i class="fas fa-clock me-1"></i>Late</div>
                </div>
                <div class="stat-card excused">
                    <div class="stat-value"><?php echo number_format($stats['excused']); ?></div>
                    <div class="stat-label"><i class="fas fa-user-clock me-1"></i>Excused</div>
                </div>
                <div class="stat-card rate">
                    <div class="stat-value"><?php echo $stats['attendance_rate']; ?>%</div>
                    <div class="stat-label"><i class="fas fa-percentage me-1"></i>Attendance Rate</div>
                </div>
                <div class="stat-card total">
                    <div class="stat-value"><?php echo number_format($stats['total_students']); ?></div>
                    <div class="stat-label"><i class="fas fa-users me-1"></i>Unique Students</div>
                </div>
                <div class="stat-card present">
                    <div class="stat-value"><?php echo $stats['average_daily']; ?></div>
                    <div class="stat-label"><i class="fas fa-chart-bar me-1"></i>Avg Daily Records</div>
                </div>
                <?php if ($stats['peak_hour']): ?>
                <div class="stat-card excused">
                    <div class="stat-value"><?php echo $stats['peak_hour']; ?></div>
                    <div class="stat-label"><i class="fas fa-hourglass-half me-1"></i>Peak Hour</div>
                </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Attendance Records Table -->
        <div class="table-container">
            <?php if (!empty($attendance_records)): ?>
                <h3 class="mb-4">
                    <i class="fas fa-table me-2"></i>Attendance Records
                    <span class="badge bg-primary ms-2"><?php echo count($attendance_records); ?> records</span>
                </h3>
                <table id="attendanceTable" class="table table-modern table-hover align-middle">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Date</th>
                            <th>From</th>
                            <th>To</th>
                            <th>Student ID</th>
                            <th>Student Name</th>
                            <th>Department</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $i = 0;
                        foreach ($attendance_records as $record): 
                            $i++;
                            $status_class = strtolower($record['status']);
                        ?>
                            <tr>
                                <td><strong><?php echo $i; ?></strong></td>
                                <td><?php echo htmlspecialchars($record['attendance_date']); ?></td>
                                <td><?php echo htmlspecialchars($record['time_from']); ?></td>
                                <td><?php echo htmlspecialchars($record['time_to']); ?></td>
                                <td><strong><?php echo htmlspecialchars($record['student_id']); ?></strong></td>
                                <td><strong><?php echo htmlspecialchars($record['full_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($record['department_name'] ?? 'N/A'); ?></td>
                                <td>
                                    <span class="badge-status badge-<?php echo $status_class; ?>">
                                        <?php echo htmlspecialchars($record['status']); ?>
                                    </span>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="fas fa-inbox fa-4x text-muted mb-3"></i>
                    <p class="text-muted fs-5">No attendance records found for the selected filters.</p>
                    <p class="text-muted">Please select a course and date range to generate a report.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" integrity="sha384-C6RzsynM9kWDrMNeT87bh95OGNyZPhcTNXj1NW7RuBCsyN/o0jlpcV8Qyq46cDfL" crossorigin="anonymous"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.7/js/dataTables.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
    <script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
    <script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function() {
            // Initialize DataTable
            const dataTable = $('#attendanceTable').DataTable({
                responsive: false,
                scrollX: true,
                autoWidth: false,
                dom: '<"row"<"col-sm-12 col-md-6"l><"col-sm-12 col-md-6"f>>rt<"row"<"col-sm-12 col-md-5"i><"col-sm-12 col-md-7"p>>B',
                buttons: [
                    'copy', 'csv', 'excel', 'pdf', 'print'
                ],
                pageLength: 25,
                lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
                order: [[1, 'desc']],
                language: {
                    search: "",
                    searchPlaceholder: "Search records...",
                    lengthMenu: "Show _MENU_ entries",
                    info: "Showing _START_ to _END_ of _TOTAL_ records",
                    infoEmpty: "No records found",
                    infoFiltered: "(filtered from _MAX_ total records)",
                    zeroRecords: "No matching records found"
                }
            });

            // Auto-submit form on date/course change
            $('#course_id, #from_date, #to_date, #status_filter').on('change', function() {
                if ($('#course_id').val()) {
                    $('form').submit();
                }
            });
        });
    </script>

    <?php include 'footer.php'; ?>
</body>
</html>

<?php
// Close database connection
if (isset($conn)) {
    $conn->close();
}
?>

