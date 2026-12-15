<?php
// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

// Get selected academic year from URL parameter, default to "All"
$selected_year = isset($_GET['year']) ? $_GET['year'] : 'All';

// Function to get academic year date range
// Academic year format: "2024" means Sep 1, 2024 to Jul 1, 2025
function getAcademicYearDates($academic_year) {
    // Handle format "2024" (single year)
    if (preg_match('/^(\d{4})$/', $academic_year, $matches)) {
        $start_year = intval($matches[1]);
        $end_year = $start_year + 1;
        return [
            'start' => $start_year . '-09-01',
            'end' => $end_year . '-07-01'
        ];
    }
    // Handle format "2024-2025" (for backward compatibility)
    if (preg_match('/^(\d{4})-(\d{4})$/', $academic_year, $matches)) {
        $start_year = intval($matches[1]);
        $end_year = intval($matches[2]);
        return [
            'start' => $start_year . '-09-01',
            'end' => $end_year . '-07-01'
        ];
    }
    return null;
}

// Function to determine academic year from a date
// Returns format "2024" for academic year Sep 1, 2024 to Jul 1, 2025
function getAcademicYearFromDate($date) {
    if (!$date) return null;
    $date_obj = new DateTime($date);
    $year = intval($date_obj->format('Y'));
    $month = intval($date_obj->format('m'));
    $day = intval($date_obj->format('d'));
    
    // September to December: belongs to academic year starting in current year
    // e.g., Sep 2024 to Dec 2024 = Academic Year 2024 (Sep 1, 2024 - Jul 1, 2025)
    if ($month >= 9) {
        return (string)$year;
    }
    
    // January to June: belongs to academic year starting in previous year
    // e.g., Jan 2025 to Jun 2025 = Academic Year 2024 (Sep 1, 2024 - Jul 1, 2025)
    if ($month <= 6) {
        return (string)($year - 1);
    }
    
    // July: day 1 belongs to previous academic year, day 2+ belongs to next academic year
    // e.g., Jul 1, 2025 = Academic Year 2024, Jul 2, 2025 = Academic Year 2025
    if ($month == 7) {
        if ($day <= 1) {
            return (string)($year - 1);
        } else {
            return (string)$year;
        }
    }
    
    // August: belongs to academic year starting in current year
    // e.g., Aug 2025 = Academic Year 2025 (Sep 1, 2025 - Jul 1, 2026)
    if ($month == 8) {
        return (string)$year;
    }
    
    return null;
}

// Get available academic years from database
$available_years = ['All'];
try {
    $years_result = $conn->query("
        SELECT DISTINCT DATE_FORMAT(event_date, '%Y-%m-%d') as event_date
        FROM qa_activity_profiles
        WHERE event_date IS NOT NULL
        ORDER BY event_date DESC
    ");
    
    if ($years_result) {
        $year_set = [];
        while ($row = $years_result->fetch_assoc()) {
            $academic_year = getAcademicYearFromDate($row['event_date']);
            if ($academic_year && !in_array($academic_year, $year_set)) {
                $year_set[] = $academic_year;
            }
        }
        rsort($year_set); // Sort descending
        $available_years = array_merge(['All'], $year_set);
    }
} catch (Exception $e) {
    error_log("Error fetching academic years: " . $e->getMessage());
}

// Build WHERE clause for academic year filter
$year_where_clause = "";
$year_join_clause = "";
if ($selected_year != 'All') {
    $year_dates = getAcademicYearDates($selected_year);
    if ($year_dates) {
        $year_where_clause = " AND qap.event_date >= '{$year_dates['start']}' AND qap.event_date <= '{$year_dates['end']}'";
    }
}

// Prepare data arrays
$teacher_names = [];
$activity_counts = [];
$total_points = [];
$activity_types_data = [];
$monthly_data = [];
$top_performers = [];
$recent_activities = [];
$activity_trends = [];
$role_distribution = [];
$yearly_comparison = [];

// Get comprehensive teacher data with additional metrics
try {
    $result = $conn->query("
        SELECT t.teacher_id, t.full_name, 
               COUNT(DISTINCT qat.id) AS activity_count, 
               COALESCE(SUM(COALESCE(qat.point, qatyp.default_points)), 0) AS total_points,
               COALESCE(SUM(CASE WHEN LOWER(qat.role) = 'active' THEN COALESCE(qat.point, qatyp.default_points) ELSE 0 END), 0) AS active_points,
               COALESCE(SUM(CASE WHEN LOWER(qat.role) = 'passive' THEN COALESCE(qat.point, qatyp.default_points) ELSE 0 END), 0) AS passive_points,
               COALESCE(AVG(COALESCE(qat.point, qatyp.default_points)), 0) AS avg_points_per_activity,
               MAX(qap.event_date) AS last_activity_date,
               MIN(qap.event_date) AS first_activity_date
        FROM teachers t
        LEFT JOIN qa_activities_teachers qat ON qat.teacher_id = t.teacher_id
        LEFT JOIN qa_activity_types qatyp ON qat.type_id = qatyp.type_id
        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE 1=1 {$year_where_clause}
        GROUP BY t.teacher_id, t.full_name
        ORDER BY total_points DESC
    ");

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $teacher_names[] = $row['full_name'];
            $activity_counts[] = (int)$row['activity_count'];
            $total_points[] = (float)$row['total_points'];
            
            // Store detailed data for all teachers
            $top_performers[] = [
                'name' => $row['full_name'],
                'points' => (float)$row['total_points'],
                'active_points' => (float)$row['active_points'],
                'passive_points' => (float)$row['passive_points'],
                'activities' => (int)$row['activity_count'],
                'avg_points' => (float)$row['avg_points_per_activity'],
                'last_activity' => $row['last_activity_date']
            ];
        }
    }
} catch (Exception $e) {
    error_log("Error fetching teacher data: " . $e->getMessage());
}

// Get activity types distribution
try {
    $activity_types_result = $conn->query("
        SELECT qatyp.type_name, COUNT(qat.id) AS count, 
               COALESCE(SUM(COALESCE(qat.point, qatyp.default_points)), 0) AS total_points
        FROM qa_activity_types qatyp
        LEFT JOIN qa_activities_teachers qat ON qat.type_id = qatyp.type_id
        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE 1=1 {$year_where_clause}
        GROUP BY qatyp.type_id
        ORDER BY count DESC
    ");

    if ($activity_types_result) {
        while ($row = $activity_types_result->fetch_assoc()) {
            $activity_types_data[] = [
                'name' => $row['type_name'],
                'count' => (int)$row['count'],
                'points' => (float)$row['total_points']
            ];
        }
    }
} catch (Exception $e) {
    error_log("Error fetching activity types: " . $e->getMessage());
}

// Get monthly activity data with trend analysis
try {
    $monthly_result = $conn->query("
        SELECT DATE_FORMAT(qap.event_date, '%Y-%m') AS month, 
               COUNT(DISTINCT qat.id) AS count,
               COALESCE(SUM(COALESCE(qat.point, qatyp.default_points)), 0) AS total_points,
               COUNT(DISTINCT qat.teacher_id) AS unique_teachers
        FROM qa_activities_teachers qat
        LEFT JOIN qa_activity_types qatyp ON qat.type_id = qatyp.type_id
        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE qap.event_date IS NOT NULL {$year_where_clause}
        GROUP BY month
        ORDER BY month ASC
    ");

    if ($monthly_result) {
        while ($row = $monthly_result->fetch_assoc()) {
            $monthly_data[] = [
                'month' => $row['month'],
                'count' => (int)$row['count'],
                'points' => (float)$row['total_points'],
                'teachers' => (int)$row['unique_teachers']
            ];
        }
    }
} catch (Exception $e) {
    error_log("Error fetching monthly data: " . $e->getMessage());
}

// Get role distribution
try {
    $role_result = $conn->query("
        SELECT qat.role, COUNT(*) AS count, 
               COALESCE(SUM(COALESCE(qat.point, qatyp.default_points)), 0) AS total_points
        FROM qa_activities_teachers qat
        LEFT JOIN qa_activity_types qatyp ON qat.type_id = qatyp.type_id
        WHERE qat.role IS NOT NULL AND qat.role != ''
        GROUP BY qat.role
        ORDER BY count DESC
    ");

    if ($role_result) {
        while ($row = $role_result->fetch_assoc()) {
            $role_distribution[] = [
                'role' => $row['role'],
                'count' => (int)$row['count'],
                'points' => (float)$row['total_points']
            ];
        }
    }
} catch (Exception $e) {
    error_log("Error fetching role distribution: " . $e->getMessage());
}

// Get recent activities (last 30 days)
try {
    $recent_result = $conn->query("
        SELECT DATE(qap.event_date) AS activity_date,
               COUNT(DISTINCT qat.id) AS count,
               COALESCE(SUM(COALESCE(qat.point, qatyp.default_points)), 0) AS total_points
        FROM qa_activities_teachers qat
        LEFT JOIN qa_activity_types qatyp ON qat.type_id = qatyp.type_id
        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
        WHERE qap.event_date IS NOT NULL AND qap.event_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY DATE(qap.event_date)
        ORDER BY activity_date DESC
        LIMIT 30
    ");

    if ($recent_result) {
        while ($row = $recent_result->fetch_assoc()) {
            $recent_activities[] = [
                'date' => $row['activity_date'],
                'count' => (int)$row['count'],
                'points' => (float)$row['total_points']
            ];
        }
        $recent_activities = array_reverse($recent_activities); // Reverse to show chronological order
    }
} catch (Exception $e) {
    error_log("Error fetching recent activities: " . $e->getMessage());
}

// Calculate statistical metrics
$mean_points = count($total_points) > 0 ? array_sum($total_points) / count($total_points) : 0;
$median_points = 0;
if (count($total_points) > 0) {
    $sorted_points = $total_points;
    sort($sorted_points);
    $count = count($sorted_points);
    $median_points = ($count % 2 == 0) 
        ? ($sorted_points[$count/2 - 1] + $sorted_points[$count/2]) / 2 
        : $sorted_points[floor($count/2)];
}

// Calculate standard deviation
$variance = 0;
if (count($total_points) > 0) {
    foreach ($total_points as $point) {
        $variance += pow($point - $mean_points, 2);
    }
    $variance = $variance / count($total_points);
}
$std_dev = sqrt($variance);

$max_points = count($total_points) > 0 ? max($total_points) : 0;
$min_points = count($total_points) > 0 ? min($total_points) : 0;
$total_activities = array_sum($activity_counts);
$total_all_points = array_sum($total_points);
$total_teachers = count($teacher_names);
$active_teachers = count(array_filter($total_points, function($p) { return $p > 0; }));

// Calculate percentiles
$percentiles = [];
if (count($total_points) > 0) {
    $sorted = $total_points;
    sort($sorted);
    $percentiles['p25'] = $sorted[floor(count($sorted) * 0.25)];
    $percentiles['p50'] = $sorted[floor(count($sorted) * 0.50)];
    $percentiles['p75'] = $sorted[floor(count($sorted) * 0.75)];
    $percentiles['p90'] = $sorted[floor(count($sorted) * 0.90)];
}

// Calculate growth rate (comparing last 3 months vs previous 3 months)
$growth_rate = 0;
if (count($monthly_data) >= 6) {
    $recent_3_months = array_slice($monthly_data, -3);
    $previous_3_months = array_slice($monthly_data, -6, 3);
    $recent_total = array_sum(array_column($recent_3_months, 'points'));
    $previous_total = array_sum(array_column($previous_3_months, 'points'));
    if ($previous_total > 0) {
        $growth_rate = (($recent_total - $previous_total) / $previous_total) * 100;
    }
}

// Calculate average points per activity
$avg_points_per_activity = $total_activities > 0 ? $total_all_points / $total_activities : 0;

// Pagination settings
$items_per_page = 20;
$current_page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$total_items = count($top_performers);
$total_pages = ceil($total_items / $items_per_page);
$current_page = min($current_page, $total_pages > 0 ? $total_pages : 1);
$offset = ($current_page - 1) * $items_per_page;
$paginated_performers = array_slice($top_performers, $offset, $items_per_page);

include 'header.php';
include 'navbar.php';
?>

<!-- Bootstrap Icons -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">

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

    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(to bottom, #f8f9fa 0%, #e9ecef 50%, #f0f4f8 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    .page-container {
        padding: 2rem 1rem;
        max-width: 1600px;
        margin: 0 auto;
    }

    .page-header {
        background: var(--science-blue);
        border-radius: 15px;
        padding: 2rem 1.5rem;
        margin-bottom: 2rem;
        box-shadow: 0 10px 30px rgba(30, 60, 114, 0.3);
        color: white;
        position: relative;
        overflow: hidden;
        text-align: center;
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

    .page-header h1 {
        color: white;
        font-weight: 700;
        margin: 0 0 0.5rem 0;
        text-shadow: 0 2px 10px rgba(0,0,0,0.3);
        position: relative;
        z-index: 1;
        font-size: 2rem;
    }

    .page-header .subtitle {
        color: rgba(255, 255, 255, 0.9);
        font-size: 1rem;
        position: relative;
        z-index: 1;
    }

    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 1.25rem;
        margin-bottom: 2rem;
    }

    .stat-card {
        background: white;
        border-radius: 12px;
        padding: 1.5rem;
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
    .stat-card-5::before { background: var(--science-teal); }
    .stat-card-6::before { background: var(--dark-gradient); }

    .stat-card:hover {
        transform: translateY(-8px) scale(1.02);
        box-shadow: 0 20px 50px rgba(0,0,0,0.15);
    }

    .stat-card:hover::before {
        transform: scaleX(1);
    }

    .stat-icon {
        width: 55px;
        height: 55px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.75rem;
        margin-bottom: 1rem;
        transition: all 0.4s ease;
        background: var(--primary-gradient);
        color: white;
    }

    .stat-card-1 .stat-icon { background: var(--primary-gradient); }
    .stat-card-2 .stat-icon { background: var(--success-gradient); }
    .stat-card-3 .stat-icon { background: var(--warning-gradient); }
    .stat-card-4 .stat-icon { background: var(--info-gradient); }
    .stat-card-5 .stat-icon { background: var(--science-teal); }
    .stat-card-6 .stat-icon { background: var(--dark-gradient); }

    .stat-card:hover .stat-icon {
        transform: scale(1.15) rotate(5deg);
    }

    .stat-label {
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 1px;
        font-weight: 600;
        color: #6c757d;
        margin-bottom: 0.5rem;
    }

    .stat-value {
        font-size: 2rem;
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
    .stat-card-5 .stat-value { background: var(--science-teal); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }
    .stat-card-6 .stat-value { background: var(--dark-gradient); -webkit-background-clip: text; -webkit-text-fill-color: transparent; }

    .stat-change {
        font-size: 0.75rem;
        color: #6c757d;
        margin-top: 0.5rem;
    }

    .table {
        margin-bottom: 0;
    }

    .table thead th {
        background: #f8f9fa;
        border-bottom: 2px solid #dee2e6;
        font-weight: 600;
        color: #495057;
        text-transform: uppercase;
        font-size: 0.85rem;
        letter-spacing: 0.5px;
    }

    .table tbody tr {
        transition: background-color 0.2s ease;
    }

    .table tbody tr:hover {
        background-color: #f8f9fa;
    }

    .badge {
        padding: 0.5rem 0.75rem;
        font-weight: 600;
    }

    .pagination {
        margin-top: 1.5rem;
    }

    .page-link {
        color: #667eea;
        border-color: #e9ecef;
        padding: 0.5rem 0.75rem;
        transition: all 0.2s ease;
    }

    .page-link:hover {
        color: #764ba2;
        background-color: #f8f9fa;
        border-color: #667eea;
    }

    .page-item.active .page-link {
        background: var(--primary-gradient);
        border-color: #667eea;
        color: white;
    }

    .page-item.disabled .page-link {
        color: #6c757d;
        pointer-events: none;
        background-color: #fff;
        border-color: #dee2e6;
        opacity: 0.6;
    }

    .chart-section {
        margin-bottom: 2.5rem;
    }

    .chart-card {
        background: white;
        border-radius: 15px;
        padding: 2rem;
        box-shadow: 0 8px 25px rgba(0,0,0,0.1);
        margin-bottom: 2rem;
        border: 1px solid rgba(0,0,0,0.05);
        transition: box-shadow 0.3s ease;
    }

    .chart-card:hover {
        box-shadow: 0 12px 35px rgba(0,0,0,0.15);
    }

    .chart-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid #f0f0f0;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .chart-title {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
    }

    .chart-subtitle {
        font-size: 0.9rem;
        color: #6c757d;
        margin-top: 0.25rem;
    }

    .chart-actions {
        display: flex;
        gap: 0.5rem;
        flex-wrap: wrap;
    }

    .btn-chart-action {
        padding: 0.5rem 1rem;
        border: 2px solid #e0e0e0;
        background: #ffffff;
        border-radius: 8px;
        color: #2c3e50;
        font-size: 0.85rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.3s ease;
        text-decoration: none;
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
    }

    .btn-chart-action:hover {
        border-color: #667eea;
        background: #667eea;
        color: #ffffff;
        transform: translateY(-2px);
    }

    .chart-container {
        position: relative;
        height: 400px;
        width: 100%;
    }

    .chart-container-large {
        height: 500px;
    }

    .chart-container-small {
        height: 300px;
    }

    .scientific-notes {
        background: #f8f9fa;
        border-left: 4px solid #667eea;
        border-radius: 8px;
        padding: 1rem 1.5rem;
        margin-top: 1rem;
        font-size: 0.9rem;
        color: #495057;
    }

    .scientific-notes strong {
        color: #2c3e50;
    }

    .legend-container {
        display: flex;
        flex-wrap: wrap;
        gap: 1rem;
        margin-top: 1rem;
        padding: 1rem;
        background: #f8f9fa;
        border-radius: 8px;
    }

    .legend-item {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        font-size: 0.9rem;
    }

    .legend-color {
        width: 20px;
        height: 20px;
        border-radius: 4px;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .chart-container {
            height: 350px;
        }
        .chart-container-large {
            height: 400px;
        }
    }

    @media (max-width: 992px) {
        .page-header h1 {
            font-size: 2rem;
        }

        .stats-grid {
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1rem;
        }

        .chart-container {
            height: 300px;
        }
        .chart-container-large {
            height: 350px;
        }
    }

    @media (max-width: 768px) {
        .page-container {
            padding: 1rem 0.5rem;
        }

        .page-header {
            padding: 1.5rem 1rem;
            margin-bottom: 1.5rem;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .stats-grid {
            grid-template-columns: repeat(2, 1fr);
            gap: 0.75rem;
        }

        .stat-card {
            padding: 1rem;
        }

        .stat-value {
            font-size: 1.5rem;
        }

        .chart-card {
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }

        .chart-header {
            flex-direction: column;
            align-items: flex-start;
        }

        .chart-title {
            font-size: 1.25rem;
        }

        .chart-container {
            height: 250px;
        }
        .chart-container-large {
            height: 300px;
        }
        .chart-container-small {
            height: 200px;
        }

        .chart-actions {
            width: 100%;
        }

        .btn-chart-action {
            flex: 1;
            justify-content: center;
        }
    }

    @media (max-width: 576px) {
        .page-header h1 {
            font-size: 1.5rem;
        }

        .stats-grid {
            grid-template-columns: 1fr;
        }

        .chart-container {
            height: 200px;
        }
        .chart-container-large {
            height: 250px;
        }
        .chart-container-small {
            height: 180px;
        }
        .chart-container-medium {
            height: 400px;
        }
    }

    /* Print Styles */
    @media print {
        body {
            background: white;
        }

        .page-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .chart-actions {
            display: none;
        }

        .chart-card {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid #ddd;
        }
    }

    /* Loading Animation */
    .loading-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(255, 255, 255, 0.95);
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

</style>
</head>
<body>

<div class="page-container">
    <div class="page-header">
        <h1><i class="bi bi-graph-up-arrow"></i> QA Statistics Dashboard</h1>
        <p class="subtitle">Comprehensive Quality Assurance Activity Analytics</p>
    </div>

    <!-- Academic Year Filter -->
    <div class="chart-section">
        <div class="chart-card">
            <div class="chart-header">
                <div>
                    <h3 class="chart-title"><i class="bi bi-calendar-range"></i> Filter by Academic Year</h3>
                    <p class="chart-subtitle">Select an academic year to filter statistics</p>
                </div>
            </div>
            <form method="GET" action="" class="mb-0">
                <div class="row g-3 align-items-end">
                    <div class="col-12">
                        <label for="year_filter" class="form-label fw-bold">Academic Year:</label>
                        <select name="year" id="year_filter" class="form-select form-select-lg" onchange="this.form.submit()">
                            <?php foreach ($available_years as $year): ?>
                                <option value="<?= htmlspecialchars($year) ?>" <?= $selected_year == $year ? 'selected' : '' ?>>
                                    <?php 
                                    if ($year == 'All') {
                                        echo 'All Years';
                                    } else if (preg_match('/^(\d{4})$/', $year)) {
                                        // Display as "2024-2025" for single year format
                                        echo htmlspecialchars($year) . '-' . (intval($year) + 1);
                                    } else {
                                        echo htmlspecialchars($year);
                                    }
                                    ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- All Teachers Performance Table -->
    <?php if (count($top_performers) > 0): ?>
    <div class="chart-section">
        <div class="chart-card">
            <div class="chart-header">
                <div>
                    <h3 class="chart-title"><i class="bi bi-trophy"></i> All Teachers Performance</h3>
                    <p class="chart-subtitle">Complete list of all teachers with their QA activity statistics (Showing <?= $offset + 1 ?>-<?= min($offset + $items_per_page, $total_items) ?> of <?= $total_items ?>)</p>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th style="width: 60px;">Rank</th>
                            <th>Teacher Name</th>
                            <th class="text-end">Total Points</th>
                            <th class="text-end">Active Points</th>
                            <th class="text-end">Passive Points</th>
                            <th class="text-end">Activities</th>
                            <th class="text-end">Avg Points</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paginated_performers as $index => $performer): 
                            $global_rank = $offset + $index + 1;
                        ?>
                        <tr>
                            <td>
                                <?php if ($global_rank == 1): ?>
                                    <span class="badge bg-warning text-dark"><i class="bi bi-trophy-fill"></i> 1st</span>
                                <?php elseif ($global_rank == 2): ?>
                                    <span class="badge bg-secondary"><i class="bi bi-award-fill"></i> 2nd</span>
                                <?php elseif ($global_rank == 3): ?>
                                    <span class="badge" style="background: #cd7f32; color: white;"><i class="bi bi-award"></i> 3rd</span>
                                <?php else: ?>
                                    <span class="badge bg-light text-dark">#<?= $global_rank ?></span>
                                <?php endif; ?>
                            </td>
                            <td><strong><?= htmlspecialchars($performer['name']) ?></strong></td>
                            <td class="text-end"><strong><?= number_format($performer['points'], 1) ?></strong></td>
                            <td class="text-end"><?= number_format($performer['active_points'], 1) ?></td>
                            <td class="text-end"><?= number_format($performer['passive_points'], 1) ?></td>
                            <td class="text-end"><?= $performer['activities'] ?></td>
                            <td class="text-end"><?= number_format($performer['avg_points'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- Pagination -->
            <?php if ($total_pages > 1): ?>
            <nav aria-label="Teachers pagination" class="mt-4">
                <ul class="pagination justify-content-center">
                    <!-- First Page -->
                    <li class="page-item <?= $current_page == 1 ? 'disabled' : '' ?>">
                        <a class="page-link pagination-link" href="javascript:void(0)" data-page="1" aria-label="First">
                            <span aria-hidden="true">&laquo;&laquo;</span>
                        </a>
                    </li>
                    
                    <!-- Previous Page -->
                    <li class="page-item <?= $current_page == 1 ? 'disabled' : '' ?>">
                        <a class="page-link pagination-link" href="javascript:void(0)" data-page="<?= $current_page - 1 ?>" aria-label="Previous">
                            <span aria-hidden="true">&laquo;</span>
                        </a>
                    </li>
                    
                    <!-- Page Numbers -->
                    <?php
                    $start_page = max(1, $current_page - 2);
                    $end_page = min($total_pages, $current_page + 2);
                    $year_param = $selected_year != 'All' ? '&year=' . urlencode($selected_year) : '';
                    
                    if ($start_page > 1): ?>
                        <li class="page-item">
                            <a class="page-link pagination-link" href="javascript:void(0)" data-page="1">1</a>
                        </li>
                        <?php if ($start_page > 2): ?>
                            <li class="page-item disabled">
                                <span class="page-link">...</span>
                            </li>
                        <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                        <li class="page-item <?= $i == $current_page ? 'active' : '' ?>">
                            <a class="page-link pagination-link" href="javascript:void(0)" data-page="<?= $i ?>"><?= $i ?></a>
                        </li>
                    <?php endfor; ?>
                    
                    <?php if ($end_page < $total_pages): ?>
                        <?php if ($end_page < $total_pages - 1): ?>
                            <li class="page-item disabled">
                                <span class="page-link">...</span>
                            </li>
                        <?php endif; ?>
                        <li class="page-item">
                            <a class="page-link pagination-link" href="javascript:void(0)" data-page="<?= $total_pages ?>"><?= $total_pages ?></a>
                        </li>
                    <?php endif; ?>
                    
                    <!-- Next Page -->
                    <li class="page-item <?= $current_page == $total_pages ? 'disabled' : '' ?>">
                        <a class="page-link pagination-link" href="javascript:void(0)" data-page="<?= $current_page + 1 ?>" aria-label="Next">
                            <span aria-hidden="true">&raquo;</span>
                        </a>
                    </li>
                    
                    <!-- Last Page -->
                    <li class="page-item <?= $current_page == $total_pages ? 'disabled' : '' ?>">
                        <a class="page-link pagination-link" href="javascript:void(0)" data-page="<?= $total_pages ?>" aria-label="Last">
                            <span aria-hidden="true">&raquo;&raquo;</span>
                        </a>
                    </li>
                </ul>
            </nav>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

</div>

<!-- Chart.js CDN -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>

<script>
// Register Chart.js plugins if available
try {
    if (typeof ChartDataLabels !== 'undefined') {
        Chart.register(ChartDataLabels);
    }
} catch(e) {
    console.warn('ChartDataLabels plugin not available:', e);
}

// Data from PHP
const teacherNames = <?= json_encode($teacher_names) ?>;
const totalPoints = <?= json_encode($total_points) ?>;
const activityCounts = <?= json_encode($activity_counts) ?>;
const activityTypesData = <?= json_encode($activity_types_data) ?>;
const monthlyData = <?= json_encode($monthly_data) ?>;
const recentActivitiesData = <?= json_encode($recent_activities) ?>;
const roleDistributionData = <?= json_encode($role_distribution) ?>;
const topPerformersData = <?= json_encode($top_performers) ?>;

// Scientific color palette (ColorBrewer inspired)
const scientificColors = [
    'rgba(102, 126, 234, 0.8)',   // Primary blue
    'rgba(79, 172, 254, 0.8)',    // Success blue
    'rgba(67, 233, 123, 0.8)',    // Info green
    'rgba(250, 112, 154, 0.8)',   // Warning pink
    'rgba(245, 87, 108, 0.8)',    // Danger red
    'rgba(48, 207, 208, 0.8)',    // Teal
    'rgba(255, 159, 64, 0.8)',    // Orange
    'rgba(153, 102, 255, 0.8)',   // Purple
    'rgba(255, 99, 132, 0.8)',    // Pink
    'rgba(54, 162, 235, 0.8)',    // Blue
];

const borderColors = scientificColors.map(c => c.replace('0.8', '1'));

// Generate color array
function generateColors(count) {
    const colors = [];
    for (let i = 0; i < count; i++) {
        colors.push(scientificColors[i % scientificColors.length]);
    }
    return colors;
}

// Common chart options
const commonOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
        legend: {
            display: true,
            position: 'bottom',
            labels: {
                padding: 15,
                font: {
                    size: 12,
                    weight: '500'
                },
                usePointStyle: true
            }
        },
        tooltip: {
            backgroundColor: 'rgba(0, 0, 0, 0.8)',
            padding: 12,
            titleFont: {
                size: 14,
                weight: 'bold'
            },
            bodyFont: {
                size: 13
            },
            borderColor: 'rgba(255, 255, 255, 0.1)',
            borderWidth: 1,
            cornerRadius: 8,
            displayColors: true,
            callbacks: {
                label: function(context) {
                    let label = context.dataset.label || '';
                    if (label) {
                        label += ': ';
                    }
                    if (context.parsed.y !== null) {
                        label += new Intl.NumberFormat('en-US', {
                            minimumFractionDigits: 2,
                            maximumFractionDigits: 2
                        }).format(context.parsed.y);
                    }
                    return label;
                }
            }
        }
    }
};

// All charts removed - keeping it simple with tables only

// Export chart function
function exportChart(canvasId, filename) {
    const canvas = document.getElementById(canvasId);
    const url = canvas.toDataURL('image/png');
    const link = document.createElement('a');
    link.download = filename + '_' + new Date().toISOString().split('T')[0] + '.png';
    link.href = url;
    link.click();
}
    
// Responsive chart resize handler
window.addEventListener('resize', function() {
    Chart.helpers.each(Chart.instances, function(instance) {
        instance.resize();
    });
});

// AJAX Pagination - No page reload
document.addEventListener('DOMContentLoaded', function() {
    const paginationLinks = document.querySelectorAll('.pagination-link');
    const allPerformersData = <?= json_encode($top_performers) ?>;
    const itemsPerPage = <?= $items_per_page ?>;
    const totalItems = <?= $total_items ?>;
    let currentPage = <?= $current_page ?>;

    paginationLinks.forEach(link => {
        link.addEventListener('click', function(e) {
            e.preventDefault();
            const page = parseInt(this.getAttribute('data-page'));
            const parentLi = this.closest('.page-item');
            
            if (parentLi.classList.contains('disabled') || page === currentPage) {
                return;
            }

            currentPage = page;
            updateTable(page);
            updatePagination(page);
            updateURL(page);
        });
    });

    function updateTable(page) {
        const offset = (page - 1) * itemsPerPage;
        const paginatedData = allPerformersData.slice(offset, offset + itemsPerPage);
        const tbody = document.querySelector('.table tbody');
        const subtitle = document.querySelector('.chart-subtitle');
        
        // Update subtitle
        const start = offset + 1;
        const end = Math.min(offset + itemsPerPage, totalItems);
        subtitle.textContent = `Complete list of all teachers with their QA activity statistics (Showing ${start}-${end} of ${totalItems})`;

        // Update table rows
        tbody.innerHTML = '';
        paginatedData.forEach((performer, index) => {
            const globalRank = offset + index + 1;
            let rankBadge = '';
            
            if (globalRank == 1) {
                rankBadge = '<span class="badge bg-warning text-dark"><i class="bi bi-trophy-fill"></i> 1st</span>';
            } else if (globalRank == 2) {
                rankBadge = '<span class="badge bg-secondary"><i class="bi bi-award-fill"></i> 2nd</span>';
            } else if (globalRank == 3) {
                rankBadge = '<span class="badge" style="background: #cd7f32; color: white;"><i class="bi bi-award"></i> 3rd</span>';
            } else {
                rankBadge = `<span class="badge bg-light text-dark">#${globalRank}</span>`;
            }

            const row = `
                <tr>
                    <td>${rankBadge}</td>
                    <td><strong>${escapeHtml(performer.name)}</strong></td>
                    <td class="text-end"><strong>${parseFloat(performer.points).toFixed(1)}</strong></td>
                    <td class="text-end">${parseFloat(performer.active_points || 0).toFixed(1)}</td>
                    <td class="text-end">${parseFloat(performer.passive_points || 0).toFixed(1)}</td>
                    <td class="text-end">${performer.activities}</td>
                    <td class="text-end">${parseFloat(performer.avg_points).toFixed(2)}</td>
                </tr>
            `;
            tbody.innerHTML += row;
        });

        // Scroll to top of table smoothly
        document.querySelector('.chart-card').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function updatePagination(page) {
        const totalPages = Math.ceil(totalItems / itemsPerPage);
        const startPage = Math.max(1, page - 2);
        const endPage = Math.min(totalPages, page + 2);

        // Update active state
        document.querySelectorAll('.pagination .page-item').forEach(item => {
            item.classList.remove('active');
            const link = item.querySelector('.pagination-link');
            if (link) {
                const linkPage = parseInt(link.getAttribute('data-page'));
                if (linkPage === page) {
                    item.classList.add('active');
                }
            }
        });

        // Update disabled states
        document.querySelectorAll('.pagination .page-item').forEach(item => {
            const link = item.querySelector('.pagination-link');
            if (link) {
                const linkPage = parseInt(link.getAttribute('data-page'));
                const isFirst = link.getAttribute('aria-label') === 'First';
                const isPrevious = link.getAttribute('aria-label') === 'Previous';
                const isNext = link.getAttribute('aria-label') === 'Next';
                const isLast = link.getAttribute('aria-label') === 'Last';

                if (isFirst || isPrevious) {
                    item.classList.toggle('disabled', page === 1);
                } else if (isNext || isLast) {
                    item.classList.toggle('disabled', page === totalPages);
                }
            }
        });
    }

    function updateURL(page) {
        const url = new URL(window.location);
        if (page === 1) {
            url.searchParams.delete('page');
        } else {
            url.searchParams.set('page', page);
        }
        // Preserve year filter
        const yearParam = new URLSearchParams(window.location.search).get('year');
        if (yearParam && yearParam !== 'All') {
            url.searchParams.set('year', yearParam);
        }
        window.history.pushState({ page: page }, '', url);
    }

    function escapeHtml(text) {
        const map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return text.replace(/[&<>"']/g, m => map[m]);
    }

    // Handle browser back/forward buttons
    window.addEventListener('popstate', function(e) {
        const urlParams = new URLSearchParams(window.location.search);
        const page = parseInt(urlParams.get('page')) || 1;
        currentPage = page;
        updateTable(page);
        updatePagination(page);
    });
});
</script>

</body>
</html>

