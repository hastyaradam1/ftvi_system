<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$selected_course_id = $_GET['course_id'] ?? 0;
$selected_department_id = $_GET['department_id'] ?? '';
$selected_year = $_GET['year'] ?? '2024-2025';
$selected_semester = $_GET['semester'] ?? 1;
$selected_from_date = $_GET['from_date'] ?? date('Y-m-01');
$selected_to_date = $_GET['to_date'] ?? date('Y-m-d');

$attendance_summary = [];

if ($selected_course_id) {
    $query = "
        SELECT s.student_id, s.full_name, c.total_hours AS course_total_hours,
            SUM(CASE WHEN a.status = 'Present' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS present_hours,
            SUM(CASE WHEN a.status = 'Absent' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS absent_hours,
            SUM(CASE WHEN a.status = 'Late' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS late_hours,
            SUM(CASE WHEN a.status = 'Excused' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS excused_hours,
            COUNT(a.attendance_id) AS total_sessions
        FROM attendance a
        JOIN students s ON a.student_id = s.student_id
        JOIN courses c ON a.course_id = c.course_id
        WHERE a.course_id = ? AND s.status = 'active' AND a.attendance_date BETWEEN ? AND ?
        GROUP BY s.student_id, s.full_name, c.total_hours
        ORDER BY s.full_name ASC
    ";

    $stmt = $conn->prepare($query);
    $stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $row['actual_total_hours'] = $row['present_hours'] + $row['absent_hours'] + $row['late_hours'] + $row['excused_hours'];
        $absent_percent = ($row['course_total_hours'] > 0) ? ($row['absent_hours'] / $row['course_total_hours']) * 100 : 0;
        $row['absent_percent'] = round($absent_percent, 1);
        $row['violation_level'] = '';
        if ($absent_percent >= 10) $row['violation_level'] = 'danger';
        elseif ($absent_percent >= 7) $row['violation_level'] = 'warning';
        elseif ($absent_percent >= 5) $row['violation_level'] = 'info';

        $attendance_summary[] = $row;
    }

    $stmt->close();
}

if (isset($_GET['download_csv']) && $selected_course_id > 0) {
    $course_info_query = "
        SELECT c.course_name, d.department_name 
        FROM courses c
        JOIN department d ON c.department_id = d.department_id
        WHERE c.course_id = ?
    ";
    $stmt = $conn->prepare($course_info_query);
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $course_info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="attendance_violation_report.csv"');

    $output = fopen('php://output', 'w');

    fputcsv($output, ['Course Name:', $course_info['course_name'] ?? '']);
    fputcsv($output, ['Department Name:', $course_info['department_name'] ?? '']);
    fputcsv($output, ['Year:', $selected_year]);
    fputcsv($output, ['Semester:', $selected_semester]);
    fputcsv($output, []);

    fputcsv($output, ['Student Name', 'Present Hours', 'Absent Hours', 'Late Hours', 'Excused Hours', 'Planned Hours', 'Actual Hours', 'Total Sessions', 'Violation %']);

    foreach ($attendance_summary as $record) {
        fputcsv($output, [
            $record['full_name'],
            $record['present_hours'],
            $record['absent_hours'],
            $record['late_hours'],
            $record['excused_hours'],
            $record['course_total_hours'],
            $record['actual_total_hours'],
            $record['total_sessions'],
            $record['absent_percent'] . '%'
        ]);
    }

    fclose($output);
    exit();
}

$total_students = count($attendance_summary);
$total_violations = 0;
$avg_absent = 0;
$course_name = '';

if ($selected_course_id) {
    $cn = $conn->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $cn->bind_param("i", $selected_course_id);
    $cn->execute();
    $cn_res = $cn->get_result();
    if ($cr = $cn_res->fetch_assoc()) $course_name = $cr['course_name'];
    $cn->close();
}

if (!empty($attendance_summary)) {
    $total_violations = count(array_filter($attendance_summary, fn($r) => $r['absent_percent'] >= 5));
    $sum = array_sum(array_column($attendance_summary, 'absent_percent'));
    $avg_absent = round($sum / $total_students, 1);
}

// Build results HTML
$results_html = '';

if (!empty($attendance_summary)) {
    $results_html .= '<div class="stats">';
    $results_html .= '<div class="stat"><div class="stat-icon blue"><i class="fas fa-user-graduate"></i></div><div class="stat-body"><div class="num">' . $total_students . '</div><div class="lbl">Students</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon green"><i class="fas fa-check-circle"></i></div><div class="stat-body"><div class="num">' . ($total_students - $total_violations) . '</div><div class="lbl">Compliant (&lt;5%)</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon amber"><i class="fas fa-wave-square"></i></div><div class="stat-body"><div class="num">' . $avg_absent . '%</div><div class="lbl">Avg absence rate</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon red"><i class="fas fa-flag"></i></div><div class="stat-body"><div class="num">' . $total_violations . '</div><div class="lbl">Violations (&ge;5%)</div></div></div>';
    $results_html .= '</div>';

    $results_html .= '<div class="course-card">';
    $results_html .= '<div class="course-head"><div class="left"><div class="icon"><i class="fas fa-graduation-cap"></i></div><span class="name">' . htmlspecialchars($course_name) . '</span></div><div style="display:flex;align-items:center;gap:0.75rem;flex-wrap:wrap;"><span class="count"><i class="fas fa-users"></i> ' . $total_students . ' students</span><a href="?' . http_build_query($_GET) . '&download_csv=1" class="btn btn-export"><i class="fas fa-download"></i> CSV</a></div></div>';
    $results_html .= '<div class="course-body"><div class="table-wrap"><table class="exportable-table" data-course="' . htmlspecialchars($course_name) . '">';
    $results_html .= '<thead><tr><th>Student</th><th class="num">Present</th><th class="num">Absent</th><th class="num">Late</th><th class="num">Excused</th><th class="num">Planned</th><th class="num">Actual</th><th class="num">Sessions</th><th class="num">Violation</th></tr></thead><tbody>';

    foreach ($attendance_summary as $record) {
        $pct = $record['absent_percent'];
        $badge_class = 'safe';
        if ($pct >= 10) $badge_class = 'danger';
        elseif ($pct >= 7) $badge_class = 'warning';
        elseif ($pct >= 5) $badge_class = 'info';

        $icon = '<i class="fas fa-check-circle"></i>';
        if ($badge_class == 'danger') $icon = '<i class="fas fa-exclamation-circle"></i>';
        elseif ($badge_class == 'warning') $icon = '<i class="fas fa-exclamation-triangle"></i>';
        elseif ($badge_class == 'info') $icon = '<i class="fas fa-info-circle"></i>';

        $violation_class = $record['violation_level'] ? 'tr-' . $record['violation_level'] : '';
        $results_html .= '<tr class="' . $violation_class . '">';
        $results_html .= '<td><i class="fas fa-user user-icon"></i>' . htmlspecialchars($record['full_name']) . '</td>';
        $results_html .= '<td class="num">' . $record['present_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['absent_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['late_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['excused_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['course_total_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['actual_total_hours'] . '</td>';
        $results_html .= '<td class="num">' . $record['total_sessions'] . '</td>';
        $results_html .= '<td class="num"><span class="violation-badge ' . $badge_class . '">' . $icon . ' ' . $pct . '%</span></td>';
        $results_html .= '</tr>';
    }

    $results_html .= '</tbody></table></div></div></div>';
} elseif ($selected_course_id) {
    $results_html .= '<div class="stats">';
    $results_html .= '<div class="stat"><div class="stat-icon blue"><i class="fas fa-user-graduate"></i></div><div class="stat-body"><div class="num">0</div><div class="lbl">Students</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon green"><i class="fas fa-check-circle"></i></div><div class="stat-body"><div class="num">0</div><div class="lbl">Compliant (&lt;5%)</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon amber"><i class="fas fa-wave-square"></i></div><div class="stat-body"><div class="num">0%</div><div class="lbl">Avg absence rate</div></div></div>';
    $results_html .= '<div class="stat"><div class="stat-icon red"><i class="fas fa-flag"></i></div><div class="stat-body"><div class="num">0</div><div class="lbl">Violations (&ge;5%)</div></div></div>';
    $results_html .= '</div>';

    $results_html .= '<div class="empty-state"><div class="empty-icon"><i class="fas fa-inbox"></i></div><h4>No Data Found</h4><p>No attendance records found for the selected course and date range.</p></div>';
}

// AJAX response
if (isset($_GET['ajax'])) {
    echo $results_html;
    exit;
}

include 'header.php';
include 'navbar.php';
?>

<style>
    *,
    *::before,
    *::after {
        box-sizing: border-box;
    }

    :root {
        --primary: #2563eb;
        --primary-dark: #1d4ed8;
        --primary-light: #60a5fa;
        --primary-subtle: #eff6ff;
        --secondary: #7c3aed;
        --accent: #0f172a;
        --success: #059669;
        --success-subtle: #ecfdf5;
        --warning: #d97706;
        --warning-subtle: #fffbeb;
        --danger: #dc2626;
        --danger-subtle: #fef2f2;
        --info: #0284c7;
        --info-subtle: #f0f9ff;
        --gray-50: #f8fafc;
        --gray-100: #f1f5f9;
        --gray-200: #e2e8f0;
        --gray-300: #cbd5e1;
        --gray-400: #94a3b8;
        --gray-500: #64748b;
        --gray-600: #475569;
        --gray-700: #334155;
        --gray-800: #1e293b;
        --gray-900: #0f172a;
        --white: #ffffff;
        --shadow-xs: 0 1px 3px rgba(15, 23, 42, 0.04);
        --shadow-sm: 0 2px 8px rgba(15, 23, 42, 0.06);
        --shadow: 0 8px 24px rgba(15, 23, 42, 0.08);
        --shadow-lg: 0 18px 48px rgba(37, 99, 235, 0.15);
        --radius: 20px;
        --radius-md: 14px;
        --radius-sm: 10px;
    }

    body {
        background: linear-gradient(180deg, #eff6ff 0%, #f8fafc 32%, #ffffff 100%);
        font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
    }

    .page {
        min-height: 100vh;
        padding: 2rem 1.5rem 3rem;
        animation: fadeIn 0.4s ease;
    }

    @keyframes fadeIn {
        from { opacity: 0; transform: translateY(12px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    @keyframes slideUp {
        from { opacity: 0; transform: translateY(24px); }
        to   { opacity: 1; transform: translateY(0); }
    }

    .container {
        max-width: 1440px;
        margin: 0 auto;
    }

    /* ── Hero ── */
    .hero {
        position: relative;
        overflow: hidden;
        background: var(--gray-900);
        border-radius: var(--radius);
        padding: 2.5rem 2.75rem;
        margin-bottom: 2rem;
        isolation: isolate;
    }

    .hero::before {
        content: '';
        position: absolute;
        inset: 0;
        background:
            radial-gradient(ellipse 80% 60% at 20% 20%, rgba(37, 99, 235, 0.35) 0%, transparent 70%),
            radial-gradient(ellipse 60% 50% at 90% 80%, rgba(124, 58, 237, 0.25) 0%, transparent 60%);
        z-index: 0;
    }

    .hero::after {
        content: '';
        position: absolute;
        inset: 0;
        background-image: url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Ccircle cx='30' cy='30' r='1.5'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
        z-index: 0;
    }

    .hero-content {
        position: relative;
        z-index: 1;
        display: flex;
        justify-content: space-between;
        gap: 2rem;
        align-items: flex-start;
        flex-wrap: wrap;
    }

    .hero-tag {
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        padding: 0.35rem 1rem;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.1);
        border: 1px solid rgba(255, 255, 255, 0.08);
        font-size: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: rgba(255, 255, 255, 0.7);
        margin-bottom: 0.75rem;
        backdrop-filter: blur(4px);
        width: fit-content;
    }

    .hero h1 {
        margin: 0;
        font-size: 2rem;
        font-weight: 700;
        color: var(--white);
        display: flex;
        align-items: center;
        gap: 0.75rem;
        line-height: 1.3;
    }

    .hero h1 i {
        color: var(--primary-light);
    }

    .hero p {
        margin: 0.5rem 0 0;
        max-width: 640px;
        color: rgba(255, 255, 255, 0.65);
        font-size: 0.95rem;
        line-height: 1.7;
    }

    .hero-meta {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 0.75rem;
        min-width: 290px;
        flex-shrink: 0;
    }

    .hero-chip {
        background: rgba(255, 255, 255, 0.07);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: var(--radius-sm);
        padding: 0.75rem 1rem;
        backdrop-filter: blur(8px);
        transition: background 0.2s ease;
    }

    .hero-chip:hover {
        background: rgba(255, 255, 255, 0.1);
    }

    .hero-chip .label {
        display: block;
        font-size: 0.7rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: rgba(255, 255, 255, 0.5);
        margin-bottom: 0.2rem;
    }

    .hero-chip .value {
        display: block;
        font-size: 0.92rem;
        font-weight: 600;
        color: rgba(255, 255, 255, 0.9);
    }

    /* ── Stats ── */
    .stats {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 1rem;
        margin-bottom: 2rem;
    }

    .stat {
        background: var(--white);
        border-radius: var(--radius-md);
        padding: 1.25rem 1.5rem;
        display: flex;
        align-items: center;
        gap: 1.25rem;
        box-shadow: var(--shadow-xs);
        border: 1px solid var(--gray-200);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
        animation: slideUp 0.4s ease backwards;
    }

    .stat:nth-child(1) { animation-delay: 0.05s; }
    .stat:nth-child(2) { animation-delay: 0.1s; }
    .stat:nth-child(3) { animation-delay: 0.15s; }
    .stat:nth-child(4) { animation-delay: 0.2s; }

    .stat:hover {
        transform: translateY(-3px);
        box-shadow: var(--shadow);
    }

    .stat-icon {
        width: 52px;
        height: 52px;
        border-radius: 16px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.2rem;
        flex-shrink: 0;
    }

    .stat-icon.blue {
        background: linear-gradient(135deg, #dbeafe, #eff6ff);
        color: var(--primary);
    }

    .stat-icon.green {
        background: linear-gradient(135deg, #d1fae5, #ecfdf5);
        color: var(--success);
    }

    .stat-icon.amber {
        background: linear-gradient(135deg, #fde68a, #fef3c7);
        color: #b45309;
    }

    .stat-icon.red {
        background: linear-gradient(135deg, #fecaca, #fee2e2);
        color: var(--danger);
    }

    .stat-body .num {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--gray-900);
        line-height: 1.2;
    }

    .stat-body .lbl {
        font-size: 0.82rem;
        font-weight: 500;
        color: var(--gray-500);
        margin-top: 0.15rem;
    }

    /* ── Filter ── */
    .filter-card {
        background: var(--white);
        border-radius: var(--radius);
        padding: 1.75rem 2rem;
        margin-bottom: 2rem;
        box-shadow: var(--shadow-xs);
        border: 1px solid var(--gray-200);
        animation: slideUp 0.5s ease backwards;
        animation-delay: 0.1s;
    }

    .filter-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        margin-bottom: 1.5rem;
        flex-wrap: wrap;
    }

    .filter-header h2 {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--gray-900);
        margin: 0;
        display: flex;
        align-items: center;
        gap: 0.6rem;
    }

    .filter-header h2 i {
        color: var(--primary);
    }

    .filter-header p {
        margin: 0.2rem 0 0;
        font-size: 0.88rem;
        color: var(--gray-500);
    }

    .filter-card .form-label {
        font-size: 0.82rem;
        font-weight: 600;
        color: var(--gray-700);
        margin-bottom: 0.4rem;
    }

    .filter-card .form-control,
    .filter-card .form-select {
        height: 46px;
        border: 1.5px solid var(--gray-200);
        border-radius: var(--radius-sm);
        padding: 0.65rem 0.9rem;
        font-size: 0.9rem;
        background: var(--white);
        color: var(--gray-800);
        transition: all 0.2s ease;
    }

    .filter-card .form-select {
        padding-right: 2.25rem;
    }

    .filter-card .form-control:focus,
    .filter-card .form-select:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.1);
    }

    .filter-card .form-select option {
        color: var(--gray-800);
        background: var(--white);
    }

    .filter-card .form-select option:disabled {
        color: var(--gray-400);
    }

    .filter-actions {
        display: flex;
        align-items: flex-end;
        gap: 0.75rem;
        height: 100%;
    }

    .filter-actions .btn {
        flex: 1;
    }

    .btn {
        border: none;
        border-radius: var(--radius-sm);
        height: 46px;
        padding: 0.65rem 1.4rem;
        font-size: 0.9rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        transition: all 0.2s ease;
    }

    .btn-primary {
        background: linear-gradient(135deg, var(--primary), var(--secondary));
        color: var(--white);
    }

    .btn-primary:hover {
        color: var(--white);
        transform: translateY(-2px);
        box-shadow: 0 12px 28px rgba(79, 70, 229, 0.25);
    }

    .btn-success {
        background: linear-gradient(135deg, var(--success), #10b981);
        color: var(--white);
    }

    .btn-success:hover {
        color: var(--white);
        transform: translateY(-2px);
        box-shadow: 0 12px 28px rgba(5, 150, 105, 0.25);
    }

    .btn-export {
        background: var(--white);
        color: var(--gray-700);
        border: 1.5px solid var(--gray-200);
        height: 40px;
        padding: 0.45rem 1.1rem;
        font-size: 0.85rem;
        border-radius: var(--radius-sm);
    }

    .btn-export:hover {
        background: var(--gray-50);
        border-color: var(--gray-300);
        color: var(--gray-900);
    }

    /* ── Course Card ── */
    .course-card {
        background: var(--white);
        border-radius: var(--radius);
        box-shadow: var(--shadow-xs);
        border: 1px solid var(--gray-200);
        overflow: hidden;
        animation: slideUp 0.5s ease backwards;
        animation-delay: 0.2s;
    }

    .course-head {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 1rem;
        padding: 1.15rem 1.5rem;
        background: var(--gray-50);
        border-bottom: 1px solid var(--gray-200);
        flex-wrap: wrap;
    }

    .course-head .left {
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .course-head .icon {
        width: 38px;
        height: 38px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: var(--primary-subtle);
        color: var(--primary);
        flex-shrink: 0;
        font-size: 0.95rem;
    }

    .course-head .name {
        font-size: 1rem;
        font-weight: 700;
        color: var(--gray-900);
    }

    .course-head .count {
        display: inline-flex;
        align-items: center;
        gap: 0.4rem;
        padding: 0.35rem 0.85rem;
        border-radius: 999px;
        background: var(--gray-100);
        color: var(--gray-600);
        font-size: 0.8rem;
        font-weight: 600;
    }

    .course-body {
        padding: 0;
        overflow-x: auto;
    }

    /* ── Table ── */
    .table-wrap {
        width: 100%;
        overflow-x: auto;
    }

    .table-wrap table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.88rem;
    }

    .table-wrap thead th {
        background: var(--gray-900);
        color: rgba(255, 255, 255, 0.85);
        padding: 0.85rem 1rem;
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        white-space: nowrap;
        text-align: left;
    }

    .table-wrap thead th.num {
        text-align: center;
    }

    .table-wrap tbody td {
        padding: 0.8rem 1rem;
        border-bottom: 1px solid var(--gray-100);
        color: var(--gray-700);
        vertical-align: middle;
        background: var(--white);
    }

    .table-wrap tbody td.num {
        text-align: center;
        font-variant-numeric: tabular-nums;
    }

    .table-wrap tbody tr:last-child td {
        border-bottom: none;
    }

    .table-wrap tbody tr:hover td {
        background: #f8fbff;
    }

    .table-wrap tbody td:first-child {
        font-weight: 600;
        color: var(--gray-800);
    }

    .table-wrap tbody td .user-icon {
        margin-right: 0.5rem;
        color: var(--gray-400);
    }

    .tr-info td    { background: #f0f9ff !important; }
    .tr-warning td { background: #fff7ed !important; }
    .tr-danger td  { background: #fef2f2 !important; }
    .tr-info:hover td    { background: #e0f2fe !important; }
    .tr-warning:hover td { background: #ffedd5 !important; }
    .tr-danger:hover td  { background: #fee2e2 !important; }

    .violation-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 0.35rem;
        min-width: 80px;
        padding: 0.35rem 0.75rem;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        white-space: nowrap;
    }

    .violation-badge.safe   { background: #d1fae5; color: #065f46; }
    .violation-badge.info   { background: #dbeafe; color: #1e40af; }
    .violation-badge.warning{ background: #fde68a; color: #92400e; }
    .violation-badge.danger { background: #fecaca; color: #991b1b; }

    /* ── Empty ── */
    .empty-state {
        text-align: center;
        padding: 4rem 2rem;
        background: var(--white);
        border-radius: var(--radius);
        box-shadow: var(--shadow-xs);
        border: 1px solid var(--gray-200);
        animation: slideUp 0.5s ease backwards;
        animation-delay: 0.2s;
    }

    .empty-state .empty-icon {
        width: 80px;
        height: 80px;
        margin: 0 auto 1.25rem;
        border-radius: 24px;
        background: linear-gradient(135deg, var(--primary-subtle), #f0f0ff);
        color: var(--primary);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 2rem;
    }

    .empty-state h4 {
        margin: 0 0 0.4rem;
        font-size: 1.15rem;
        font-weight: 700;
        color: var(--gray-900);
    }

    .empty-state p {
        margin: 0;
        color: var(--gray-500);
        font-size: 0.92rem;
        max-width: 420px;
        margin: 0 auto;
    }

    #results-container { transition: opacity 0.25s ease; }

    /* ── DataTables ── */
    div.dataTables_wrapper div.dt-buttons {
        display: flex;
        gap: 0.5rem;
        margin: 0.6rem 0 0.5rem;
    }

    .dt-buttons .btn {
        min-height: 30px;
        padding: 4px 10px;
        font-size: 12px;
        font-weight: 600;
        border-radius: 999px;
        border: 1.5px solid transparent;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        transition: all 0.2s ease;
        box-shadow: none;
    }

    .dt-buttons .btn::before {
        font-family: 'Font Awesome 6 Free';
        font-weight: 900;
        font-size: 13px;
    }

    .dt-buttons .buttons-excel {
        background: #ecfdf5;
        color: #065f46;
        border-color: #a7f3d0;
    }

    .dt-buttons .buttons-excel:hover {
        background: #d1fae5;
        color: #065f46;
        border-color: #6ee7b7;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(5, 150, 105, 0.15);
    }

    .dt-buttons .buttons-excel::before {
        content: '\f1c3';
    }

    .dt-buttons .buttons-pdf {
        background: #fef2f2;
        color: #991b1b;
        border-color: #fecaca;
    }

    .dt-buttons .buttons-pdf:hover {
        background: #fee2e2;
        color: #991b1b;
        border-color: #fca5a5;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(220, 38, 38, 0.15);
    }

    .dt-buttons .buttons-pdf::before {
        content: '\f1c1';
    }

    .dt-buttons .buttons-print {
        background: #eff6ff;
        color: #1e40af;
        border-color: #bfdbfe;
    }

    .dt-buttons .buttons-print:hover {
        background: #dbeafe;
        color: #1e3a8a;
        border-color: #93c5fd;
        transform: translateY(-1px);
        box-shadow: 0 4px 12px rgba(37, 99, 235, 0.15);
    }

    .dt-buttons .buttons-print::before {
        content: '\f02f';
    }

    /* ── Responsive ── */
    @media (max-width: 992px) {
        .hero-content {
            flex-direction: column;
        }

        .hero-meta {
            width: 100%;
            min-width: 100%;
        }
    }

    @media (max-width: 768px) {
        .page {
            padding: 0.75rem 0.5rem 1.5rem;
        }

        .hero {
            padding: 1.5rem 1.25rem;
            border-radius: var(--radius-md);
            margin-bottom: 1.25rem;
        }

        .hero h1 {
            font-size: 1.25rem;
        }

        .hero h1 i {
            font-size: 1.1rem;
        }

        .hero p {
            font-size: 0.85rem;
        }

        .hero-meta {
            grid-template-columns: 1fr 1fr;
            gap: 0.5rem;
        }

        .hero-chip {
            padding: 0.55rem 0.75rem;
        }

        .hero-chip .value {
            font-size: 0.8rem;
        }

        .hero-tag {
            font-size: 0.65rem;
            padding: 0.25rem 0.75rem;
        }

        .stats {
            grid-template-columns: 1fr 1fr;
            gap: 0.65rem;
            margin-bottom: 1.25rem;
        }

        .stat {
            padding: 0.9rem 1rem;
            gap: 0.85rem;
        }

        .stat-icon {
            width: 42px;
            height: 42px;
            font-size: 1rem;
            border-radius: 12px;
        }

        .stat-body .num {
            font-size: 1.2rem;
        }

        .stat-body .lbl {
            font-size: 0.72rem;
        }

        .filter-card {
            padding: 1.1rem;
            margin-bottom: 1.25rem;
            border-radius: var(--radius-md);
        }

        .filter-card .row {
            --bs-gutter-y: 0.65rem;
        }

        .filter-header {
            margin-bottom: 1rem;
        }

        .filter-header h2 {
            font-size: 0.95rem;
        }

        .filter-header p {
            font-size: 0.8rem;
        }

        .filter-card .form-label {
            font-size: 0.75rem;
        }

        .filter-card .form-control,
        .filter-card .form-select {
            height: 42px;
            font-size: 0.85rem;
            padding: 0.5rem 0.75rem;
        }

        .filter-card .form-select {
            padding-right: 2rem;
        }

        .filter-actions {
            align-items: stretch;
        }

        .btn {
            height: 42px;
            padding: 0.5rem 1rem;
            font-size: 0.85rem;
        }

        .course-head {
            padding: 0.9rem 1rem;
        }

        .course-head .icon {
            width: 32px;
            height: 32px;
            font-size: 0.8rem;
            border-radius: 10px;
        }

        .course-head .name {
            font-size: 0.85rem;
        }

        .course-head .count {
            font-size: 0.72rem;
            padding: 0.25rem 0.65rem;
        }

        .table-wrap table {
            font-size: 0.75rem;
        }

        .table-wrap thead th {
            padding: 0.55rem 0.5rem;
            font-size: 0.62rem;
        }

        .table-wrap tbody td {
            padding: 0.5rem;
            font-size: 0.75rem;
        }

        .table-wrap tbody td:first-child {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 100px;
        }

        .violation-badge {
            min-width: 60px;
            padding: 0.25rem 0.5rem;
            font-size: 0.68rem;
            gap: 0.2rem;
        }

        .violation-badge i {
            font-size: 0.6rem;
        }

        .empty-state {
            padding: 2.5rem 1rem;
        }

        .empty-state .empty-icon {
            width: 60px;
            height: 60px;
            font-size: 1.4rem;
            border-radius: 18px;
        }

        .empty-state h4 {
            font-size: 1rem;
        }

        .empty-state p {
            font-size: 0.82rem;
        }

        div.dataTables_wrapper div.dt-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            margin: 0.4rem 0 0.35rem;
        }

        .dt-buttons .btn {
            min-height: 28px;
            padding: 3px 10px;
            font-size: 11px;
        }

        .btn-export {
            height: 36px;
            padding: 0.35rem 0.9rem;
            font-size: 0.8rem;
            width: 100%;
        }
    }

    @media (max-width: 576px) {
        .page {
            padding: 0.5rem 0.4rem 1.25rem;
        }

        .hero {
            padding: 1.1rem 0.9rem;
            border-radius: 14px;
        }

        .hero h1 {
            font-size: 1.05rem;
            gap: 0.5rem;
        }

        .hero h1 i {
            font-size: 0.95rem;
        }

        .hero p {
            font-size: 0.78rem;
            margin-top: 0.3rem;
        }

        .hero-meta {
            grid-template-columns: 1fr;
            gap: 0.4rem;
        }

        .hero-chip {
            padding: 0.45rem 0.65rem;
        }

        .hero-chip .label {
            font-size: 0.6rem;
        }

        .hero-chip .value {
            font-size: 0.75rem;
        }

        .hero-tag {
            font-size: 0.6rem;
            padding: 0.2rem 0.6rem;
            margin-bottom: 0.5rem;
        }

        .stats {
            grid-template-columns: 1fr 1fr;
            gap: 0.5rem;
            margin-bottom: 1rem;
        }

        .stat {
            padding: 0.7rem 0.75rem;
            gap: 0.65rem;
        }

        .stat-icon {
            width: 36px;
            height: 36px;
            font-size: 0.85rem;
            border-radius: 10px;
        }

        .stat-body .num {
            font-size: 1rem;
        }

        .stat-body .lbl {
            font-size: 0.65rem;
        }

        .filter-card {
            padding: 0.85rem;
            border-radius: 14px;
        }

        .filter-card .row {
            --bs-gutter-y: 0.5rem;
        }

        .filter-header h2 {
            font-size: 0.88rem;
        }

        .filter-header p {
            font-size: 0.75rem;
        }

        .filter-card .form-label {
            font-size: 0.7rem;
            margin-bottom: 0.25rem;
        }

        .filter-card .form-control,
        .filter-card .form-select {
            height: 38px;
            font-size: 0.8rem;
            padding: 0.4rem 0.6rem;
            border-radius: 8px;
        }

        .filter-card .form-select {
            padding-right: 1.8rem;
        }

        .btn {
            height: 38px;
            padding: 0.4rem 1rem;
            font-size: 0.82rem;
            border-radius: 8px;
        }

        .course-head {
            padding: 0.6rem 0.75rem;
        }

        .course-head .icon {
            width: 28px;
            height: 28px;
            font-size: 0.7rem;
            border-radius: 8px;
        }

        .course-head .name {
            font-size: 0.78rem;
        }

        .course-head .count {
            font-size: 0.65rem;
            padding: 0.2rem 0.5rem;
        }

        .table-wrap table {
            font-size: 0.7rem;
        }

        .table-wrap thead th {
            padding: 0.45rem 0.4rem;
            font-size: 0.58rem;
        }

        .table-wrap tbody td {
            padding: 0.4rem;
            font-size: 0.7rem;
        }

        .table-wrap tbody td:first-child {
            max-width: 80px;
            font-size: 0.68rem;
        }

        .table-wrap tbody td .user-icon {
            display: none;
        }

        .violation-badge {
            min-width: 50px;
            padding: 0.2rem 0.4rem;
            font-size: 0.62rem;
        }

        .violation-badge i {
            display: none;
        }

        .empty-state {
            padding: 2rem 0.75rem;
        }

        .empty-state .empty-icon {
            width: 50px;
            height: 50px;
            font-size: 1.2rem;
        }

        .empty-state h4 {
            font-size: 0.9rem;
        }

        .empty-state p {
            font-size: 0.78rem;
        }
    }
</style>

<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

<div class="page">
    <div class="container">

        <!-- Hero -->
        <div class="hero">
            <div class="hero-content">
                <div>
                    <div class="hero-tag"><i class="fas fa-chart-bar"></i> Course Report</div>
                    <h1><i class="fas fa-exclamation-triangle"></i> Attendance Violation Report</h1>
                    <p>View attendance violation data for a specific course, year, semester, and date range.</p>
                </div>
                <div class="hero-meta">
                    <div class="hero-chip">
                        <span class="label">Department</span>
                        <span class="value" id="chip-dept">
                            <?php
                            if ($selected_department_id) {
                                $dn = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
                                $dn->bind_param("i", $selected_department_id);
                                $dn->execute();
                                $dn_res = $dn->get_result();
                                echo htmlspecialchars($dn_res->fetch_assoc()['department_name'] ?? 'Not selected');
                                $dn->close();
                            } else {
                                echo 'Not selected';
                            }
                            ?>
                        </span>
                    </div>
                    <div class="hero-chip">
                        <span class="label">Course</span>
                        <span class="value" id="chip-course"><?php echo htmlspecialchars($course_name ?: 'Not selected'); ?></span>
                    </div>
                    <div class="hero-chip">
                        <span class="label">Year / Semester</span>
                        <span class="value" id="chip-year"><?php echo htmlspecialchars($selected_year); ?> / Sem <?php echo htmlspecialchars($selected_semester); ?></span>
                    </div>
                    <div class="hero-chip">
                        <span class="label">Date Range</span>
                        <span class="value" id="chip-dates"><?php echo htmlspecialchars($selected_from_date); ?> &rarr; <?php echo htmlspecialchars($selected_to_date); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filter -->
        <div class="filter-card">
            <div class="filter-header">
                <div>
                    <h2><i class="fas fa-sliders-h"></i> Filter Report</h2>
                    <p>Select department, year, semester, course, and date range to generate the report.</p>
                </div>
            </div>
            <form method="GET" id="filterForm">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label for="department_id" class="form-label">Department</label>
                        <select class="form-select" id="department_id" name="department_id" required>
                            <option value="" disabled <?php echo $selected_department_id ? '' : 'selected'; ?>>&mdash; Select Department &mdash;</option>
                            <?php
                            $dept_result = $conn->query("SELECT * FROM department ORDER BY department_name ASC");
                            while ($dept = $dept_result->fetch_assoc()):
                            ?>
                                <option value="<?php echo $dept['department_id']; ?>" <?php echo ($selected_department_id == $dept['department_id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($dept['department_name']); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <label for="year" class="form-label">Academic Year</label>
                        <select class="form-select" name="year" id="year" required>
                            <?php for ($y = 2024; $y <= 2029; $y++): 
                                $val = $y . '-' . ($y + 1);
                            ?>
                                <option value="<?php echo $val; ?>" <?php echo ($selected_year == $val) ? 'selected' : ''; ?>><?php echo $val; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <label for="semester" class="form-label">Semester</label>
                        <select class="form-select" name="semester" id="semester" required>
                            <option value="1" <?php echo ($selected_semester == 1) ? 'selected' : ''; ?>>1</option>
                            <option value="2" <?php echo ($selected_semester == 2) ? 'selected' : ''; ?>>2</option>
                            <option value="3" <?php echo ($selected_semester == 3) ? 'selected' : ''; ?>>3</option>
                            <option value="4" <?php echo ($selected_semester == 4) ? 'selected' : ''; ?>>4</option>
                        </select>
                    </div>

                    <div class="col-md-3">
                        <label for="course_id" class="form-label">Course</label>
                        <select class="form-select" id="course_id" name="course_id" required>
                            <option value="">-- Select a course --</option>
                        </select>
                    </div>

                    <div class="col-md-2">
                        <label class="form-label invisible">&nbsp;</label>
                        <button type="submit" class="btn btn-primary w-100">Generate</button>
                    </div>
                </div>

                <div class="row g-3 mt-2">
                    <div class="col-md-3">
                        <label for="from_date" class="form-label">From Date</label>
                        <input type="date" class="form-control" name="from_date" id="from_date" value="<?php echo htmlspecialchars($selected_from_date); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label for="to_date" class="form-label">To Date</label>
                        <input type="date" class="form-control" name="to_date" id="to_date" value="<?php echo htmlspecialchars($selected_to_date); ?>" required>
                    </div>
                </div>
            </form>
        </div>

        <div id="results-container">
            <?php echo $results_html; ?>
        </div>

    </div>
</div>

<?php include 'footer.php'; ?>

<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js"></script>

<script>
    document.addEventListener("DOMContentLoaded", function () {
        let loadReq = 0;

        function loadCourses() {
            const deptId = document.getElementById("department_id").value;
            const year = document.getElementById("year").value;
            const semester = document.getElementById("semester").value;

            if (deptId && year && semester) {
                const courseSelect = document.getElementById("course_id");
                courseSelect.innerHTML = '<option value="">-- Select a course --</option>';

                const reqId = ++loadReq;
                fetch(`fetch_courses.php?department_id=${deptId}&year=${year}&semester=${semester}`)
                    .then(res => res.json())
                    .then(data => {
                        if (reqId !== loadReq) return;
                        courseSelect.innerHTML = '<option value="">-- Select a course --</option>';
                        data.forEach(course => {
                            const option = document.createElement("option");
                            option.value = course.course_id;
                            option.textContent = course.course_name;
                            courseSelect.appendChild(option);
                        });
                        courseSelect.selectedIndex = 0;
                    });
            }
        }

        document.getElementById("department_id").addEventListener("change", loadCourses);
        document.getElementById("year").addEventListener("change", loadCourses);
        document.getElementById("semester").addEventListener("change", loadCourses);

        loadCourses();

        // Preselect course on initial page load only
        const preselected = "<?php echo $selected_course_id; ?>";
        if (preselected) {
            (function waitForCourses() {
                const cs = document.getElementById('course_id');
                if (cs.options.length > 1 && cs.options[0].value === '') {
                    if (Array.from(cs.options).some(o => o.value === preselected)) {
                        cs.value = preselected;
                        return;
                    }
                }
                setTimeout(waitForCourses, 50);
            })();
        }

        function initExportableTable() {
            const fromDate = document.getElementById('from_date')?.value || '';
            const toDate = document.getElementById('to_date')?.value || '';
            const year = document.getElementById('year')?.value || '';
            const semester = document.getElementById('semester')?.value || '';
            const courseSelect = document.getElementById('course_id');
            const courseName = courseSelect.options[courseSelect.selectedIndex]?.text || '';

            $('.exportable-table').each(function () {
                if ($.fn.DataTable.isDataTable(this)) {
                    $(this).DataTable().destroy();
                }
                const safeCourse = String(courseName).replace(/[^a-zA-Z0-9_\- ]/g, '');
                const fileName = `${safeCourse}_${year}_Sem${semester}_${fromDate}_to_${toDate}`.replace(/\s+/g, '_');
                const titleText = `${courseName} (${year} - Sem ${semester}) ${fromDate} to ${toDate}`;

                $(this).DataTable({
                    dom: 'Brtp',
                    paging: false,
                    searching: false,
                    ordering: false,
                    buttons: [
                        {
                            extend: 'excelHtml5',
                            text: 'Excel',
                            titleAttr: 'Export to Excel',
                            title: titleText,
                            filename: fileName,
                            exportOptions: { columns: ':visible' },
                            messageTop: `Course: ${courseName}\nYear: ${year}\nSemester: ${semester}\nPeriod: ${fromDate} to ${toDate}`
                        },
                        {
                            extend: 'pdfHtml5',
                            text: 'PDF',
                            titleAttr: 'Export to PDF',
                            title: titleText,
                            filename: fileName,
                            orientation: 'landscape',
                            pageSize: 'A4',
                            exportOptions: { columns: ':visible' },
                            messageTop: `Course: ${courseName} | Year: ${year} | Semester: ${semester} | Period: ${fromDate} to ${toDate}`
                        },
                        {
                            extend: 'print',
                            text: 'Print',
                            titleAttr: 'Print',
                            title: titleText,
                            exportOptions: { columns: ':visible' },
                            messageTop: `<strong>Course:</strong> ${courseName}<br><strong>Year:</strong> ${year}<br><strong>Semester:</strong> ${semester}<br><strong>Period:</strong> ${fromDate} to ${toDate}`
                        }
                    ]
                });
            });
        }

        // Init DataTables on page load
        initExportableTable();

        // AJAX form submit
        document.getElementById('filterForm').addEventListener('submit', function (e) {
            e.preventDefault();

            const form = this;
            const params = new URLSearchParams(new FormData(form));
            params.set('ajax', '1');

            const container = document.getElementById('results-container');
            container.style.opacity = '0.4';

            fetch('?' + params.toString())
                .then(res => res.text())
                .then(html => {
                    container.innerHTML = html;
                    container.style.opacity = '1';

                    // Update hero chips
                    const deptSelect = document.getElementById('department_id');
                    const deptText = deptSelect.options[deptSelect.selectedIndex]?.text || 'Not selected';
                    document.getElementById('chip-dept').textContent = deptText;

                    const courseSelect = document.getElementById('course_id');
                    const courseText = courseSelect.options[courseSelect.selectedIndex]?.text || 'Not selected';
                    document.getElementById('chip-course').textContent = courseText;

                    const yearVal = document.getElementById('year').value;
                    const semVal = document.getElementById('semester').value;
                    document.getElementById('chip-year').textContent = yearVal + ' / Sem ' + semVal;

                    const fromVal = document.getElementById('from_date').value;
                    const toVal = document.getElementById('to_date').value;
                    document.getElementById('chip-dates').textContent = fromVal + ' \u2192 ' + toVal;

                    initExportableTable();
                })
                .catch(() => {
                    container.style.opacity = '1';
                });
        });
    });
</script>
