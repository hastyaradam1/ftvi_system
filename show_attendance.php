<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in as a teacher
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Fetch teacher's assigned courses
$user_id = $_SESSION['user_id'];
$courses = [];

$course_stmt = $conn->prepare("
    SELECT c.course_id, c.course_name, d.department_name 
    FROM assign_teachers_courses a
    JOIN courses c ON a.course_id = c.course_id
    JOIN department d ON c.department_id = d.department_id
    JOIN teachers t ON a.teacher_id = t.teacher_id
    WHERE t.user_id = ? AND a.suspended = 0 AND c.state = 1
");
$course_stmt->bind_param("i", $user_id);
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Initialize variables
$attendance_records = [];
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$selected_date = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d'); // Default: Today's date

// Only allow viewing attendance for a course assigned to this teacher
$selected_course = null;
foreach ($courses as $course) {
    if ((int) $course['course_id'] === $selected_course_id) {
        $selected_course = $course;
        break;
    }
}
if ($selected_course === null) {
    $selected_course_id = 0;
}

// Fetch attendance records if a valid course is selected
if ($selected_course_id > 0) {
    $attendance_stmt = $conn->prepare("
        SELECT a.attendance_date, a.time_from, a.time_to, s.full_name, a.status 
        FROM attendance a
        JOIN students s ON a.student_id = s.student_id
        WHERE a.course_id = ? AND a.attendance_date = ?
        ORDER BY s.full_name ASC
    ");
    $attendance_stmt->bind_param("is", $selected_course_id, $selected_date);
    $attendance_stmt->execute();
    $attendance_result = $attendance_stmt->get_result();
    while ($row = $attendance_result->fetch_assoc()) {
        $attendance_records[] = $row;
    }
    $attendance_stmt->close();
}

// Status totals for the summary cards
$status_counts = ['Present' => 0, 'Absent' => 0, 'Late' => 0, 'Excused' => 0];
foreach ($attendance_records as $record) {
    if (isset($status_counts[$record['status']])) {
        $status_counts[$record['status']]++;
    }
}
$total_records = count($attendance_records);
$attendance_rate = $total_records > 0
    ? round((($status_counts['Present'] + $status_counts['Late']) / $total_records) * 100)
    : 0;

$status_styles = [
    'Present' => ['class' => 'status-present', 'symbol' => '&#10003;'],
    'Absent'  => ['class' => 'status-absent',  'symbol' => '&#10007;'],
    'Late'    => ['class' => 'status-late',    'symbol' => '&#9201;'],
    'Excused' => ['class' => 'status-excused', 'symbol' => '&#9998;'],
];

$format_time = function ($value) {
    $timestamp = strtotime((string) $value);
    return $timestamp ? date('h:i A', $timestamp) : (string) $value;
};

include 'header.php';
include 'navbar.php';
?>

<style>
    :root {
        --sa-primary: #1e40af;
        --sa-primary-light: #3b82f6;
        --sa-primary-dark: #1e3a8a;
        --sa-ink: #0f172a;
        --sa-muted: #64748b;
        --sa-border: #e2e8f0;
    }

    .sa-page {
        background: linear-gradient(160deg, #f8fafc 0%, #eef2ff 45%, #e0e7ff 100%);
        min-height: calc(100vh - 120px);
        padding: 2.25rem 0 3rem;
    }

    .sa-hero {
        position: relative;
        overflow: hidden;
        border-radius: 18px;
        background: linear-gradient(135deg, var(--sa-primary-dark), var(--sa-primary) 55%, var(--sa-primary-light));
        color: #fff;
        box-shadow: 0 18px 40px -18px rgba(30, 64, 175, .65);
    }

    .sa-hero::after {
        content: "";
        position: absolute;
        top: -70px;
        right: -50px;
        width: 260px;
        height: 260px;
        border-radius: 50%;
        background: rgba(255, 255, 255, .1);
    }

    .sa-hero::before {
        content: "";
        position: absolute;
        bottom: -100px;
        right: 120px;
        width: 180px;
        height: 180px;
        border-radius: 50%;
        background: rgba(255, 255, 255, .07);
    }

    .sa-hero-icon {
        width: 62px;
        height: 62px;
        flex: 0 0 62px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border-radius: 16px;
        background: rgba(255, 255, 255, .16);
        border: 1px solid rgba(255, 255, 255, .25);
        font-size: 1.6rem;
    }

    .sa-hero-subtitle {
        color: rgba(255, 255, 255, .8);
    }

    .sa-hero-badge {
        background: rgba(255, 255, 255, .15);
        border: 1px solid rgba(255, 255, 255, .3);
        color: #fff;
        font-weight: 600;
        letter-spacing: .01em;
        backdrop-filter: blur(4px);
    }

    .sa-card {
        border: 1px solid var(--sa-border);
        border-radius: 16px;
        background: #fff;
        box-shadow: 0 10px 30px -18px rgba(15, 23, 42, .35);
    }

    .sa-form-label {
        font-size: .8125rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .06em;
        color: var(--sa-muted);
        margin-bottom: .5rem;
    }

    .sa-page .form-select,
    .sa-page .form-control {
        border: 1.5px solid var(--sa-border);
        border-radius: 10px;
        padding: .7rem .9rem;
        font-size: .9375rem;
        color: var(--sa-ink);
    }

    .sa-page .form-select:focus,
    .sa-page .form-control:focus {
        border-color: var(--sa-primary-light);
        box-shadow: 0 0 0 4px rgba(59, 130, 246, .14);
    }

    .sa-btn-primary {
        background: linear-gradient(135deg, var(--sa-primary), var(--sa-primary-light));
        border: none;
        border-radius: 10px;
        padding: .7rem 1.25rem;
        font-weight: 600;
        color: #fff;
        transition: transform .15s ease, box-shadow .15s ease;
    }

    .sa-btn-primary:hover,
    .sa-btn-primary:focus {
        color: #fff;
        transform: translateY(-1px);
        box-shadow: 0 10px 20px -10px rgba(30, 64, 175, .8);
    }

    .sa-stat {
        border: 1px solid var(--sa-border);
        border-radius: 14px;
        background: #fff;
        height: 100%;
        padding: 1.1rem 1.25rem;
        box-shadow: 0 8px 24px -20px rgba(15, 23, 42, .5);
        transition: transform .15s ease, box-shadow .15s ease;
    }

    .sa-stat:hover {
        transform: translateY(-2px);
        box-shadow: 0 14px 28px -18px rgba(15, 23, 42, .45);
    }

    .sa-stat-label {
        font-size: .75rem;
        font-weight: 700;
        letter-spacing: .07em;
        text-transform: uppercase;
        color: var(--sa-muted);
    }

    .sa-stat-value {
        font-size: 1.75rem;
        font-weight: 800;
        line-height: 1.2;
        color: var(--sa-ink);
    }

    .sa-stat-dot {
        width: 40px;
        height: 40px;
        border-radius: 12px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.05rem;
    }

    .sa-dot-total    { background: #eef2ff; color: #3730a3; }
    .sa-dot-present  { background: #d1fae5; color: #047857; }
    .sa-dot-absent   { background: #fee2e2; color: #b91c1c; }
    .sa-dot-late     { background: #fef3c7; color: #b45309; }
    .sa-dot-rate     { background: #e0f2fe; color: #0369a1; }

    .sa-table {
        margin-bottom: 0;
    }

    .sa-table thead th {
        background: #f8fafc;
        border-bottom: 1px solid var(--sa-border);
        color: var(--sa-muted);
        font-size: .75rem;
        font-weight: 700;
        letter-spacing: .07em;
        text-transform: uppercase;
        padding: .9rem 1.25rem;
        white-space: nowrap;
    }

    .sa-table tbody td {
        padding: 1rem 1.25rem;
        vertical-align: middle;
        border-bottom: 1px solid #f1f5f9;
        color: #334155;
    }

    .sa-table tbody tr:last-child td {
        border-bottom: none;
    }

    .sa-table tbody tr:hover {
        background: #f8fafc;
    }

    .sa-avatar {
        width: 38px;
        height: 38px;
        flex: 0 0 38px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: linear-gradient(135deg, #e0e7ff, #c7d2fe);
        color: #3730a3;
        font-weight: 700;
        font-size: .875rem;
        text-transform: uppercase;
    }

    .sa-time {
        display: inline-flex;
        align-items: center;
        gap: .4rem;
        background: #f1f5f9;
        color: #475569;
        border-radius: 999px;
        padding: .3rem .7rem;
        font-size: .8125rem;
        font-weight: 600;
        white-space: nowrap;
    }

    .sa-badge {
        display: inline-flex;
        align-items: center;
        gap: .35rem;
        border-radius: 999px;
        padding: .38rem .8rem;
        font-size: .8125rem;
        font-weight: 700;
        letter-spacing: .01em;
        white-space: nowrap;
    }

    .status-present { background: #d1fae5; color: #047857; }
    .status-absent  { background: #fee2e2; color: #b91c1c; }
    .status-late    { background: #fef3c7; color: #b45309; }
    .status-excused { background: #e0f2fe; color: #0369a1; }

    .sa-empty {
        border: 1px dashed #cbd5e1;
        border-radius: 16px;
        background: #fff;
        padding: 3.5rem 1.5rem;
        text-align: center;
    }

    .sa-empty-icon {
        width: 74px;
        height: 74px;
        margin: 0 auto 1rem;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #eef2ff;
        color: var(--sa-primary);
        font-size: 2rem;
    }

    @media (max-width: 576px) {
        .sa-page {
            padding: 1.25rem 0 2rem;
        }

        .sa-hero .card-body {
            padding: 1.5rem;
        }

        .sa-table thead th,
        .sa-table tbody td {
            padding: .8rem .9rem;
        }
    }
</style>

<div class="sa-page">
    <div class="container">

        <!-- Page hero -->
        <div class="sa-hero mb-4">
            <div class="card-body p-4 p-lg-5 d-flex flex-column flex-md-row align-items-md-center gap-3 position-relative">
                <div class="sa-hero-icon">
                    <span aria-hidden="true">&#128203;</span>
                </div>
                <div class="flex-grow-1">
                    <h1 class="h3 fw-bold mb-1">View Attendance</h1>
                    <p class="sa-hero-subtitle mb-0">Browse and review student attendance records for your assigned courses.</p>
                </div>
                <span class="badge sa-hero-badge rounded-pill px-3 py-2 align-self-start align-self-md-center">
                    &#128197; <?php echo htmlspecialchars(date('D, M j, Y', strtotime($selected_date))); ?>
                </span>
            </div>
        </div>

        <!-- Attendance Filter Form -->
        <div class="sa-card p-3 p-md-4 mb-4">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-lg-6">
                    <label for="course_id" class="form-label sa-form-label">Select Course</label>
                    <select class="form-select" id="course_id" name="course_id" required>
                        <option value="" disabled <?php echo $selected_course_id === 0 ? 'selected' : ''; ?>>Choose a course...</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?php echo (int) $course['course_id']; ?>" <?php echo ($selected_course_id === (int) $course['course_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($course['course_name'] . " (" . $course['department_name'] . ")"); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 col-lg-3">
                    <label for="date" class="form-label sa-form-label">Select Date</label>
                    <input type="date" class="form-control" name="date" id="date" value="<?php echo htmlspecialchars($selected_date); ?>" required>
                </div>
                <div class="col-md-6 col-lg-3">
                    <button type="submit" class="btn sa-btn-primary w-100">
                        &#128269; View Attendance
                    </button>
                </div>
            </form>
        </div>

        <?php if ($selected_course !== null): ?>
            <!-- Summary cards -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-xl">
                    <div class="sa-stat d-flex align-items-center justify-content-between">
                        <div>
                            <div class="sa-stat-label">Total</div>
                            <div class="sa-stat-value"><?php echo (int) $total_records; ?></div>
                        </div>
                        <span class="sa-stat-dot sa-dot-total" aria-hidden="true">&#128101;</span>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="sa-stat d-flex align-items-center justify-content-between">
                        <div>
                            <div class="sa-stat-label">Present</div>
                            <div class="sa-stat-value text-success"><?php echo (int) $status_counts['Present']; ?></div>
                        </div>
                        <span class="sa-stat-dot sa-dot-present" aria-hidden="true">&#10003;</span>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-xl">
                    <div class="sa-stat d-flex align-items-center justify-content-between">
                        <div>
                            <div class="sa-stat-label">Absent</div>
                            <div class="sa-stat-value text-danger"><?php echo (int) $status_counts['Absent']; ?></div>
                        </div>
                        <span class="sa-stat-dot sa-dot-absent" aria-hidden="true">&#10007;</span>
                    </div>
                </div>
                <div class="col-6 col-md-6 col-xl">
                    <div class="sa-stat d-flex align-items-center justify-content-between">
                        <div>
                            <div class="sa-stat-label">Late</div>
                            <div class="sa-stat-value text-warning"><?php echo (int) $status_counts['Late']; ?></div>
                        </div>
                        <span class="sa-stat-dot sa-dot-late" aria-hidden="true">&#9201;</span>
                    </div>
                </div>
                <div class="col-12 col-md-6 col-xl">
                    <div class="sa-stat d-flex align-items-center justify-content-between">
                        <div>
                            <div class="sa-stat-label">Attendance Rate</div>
                            <div class="sa-stat-value"><?php echo (int) $attendance_rate; ?>%</div>
                        </div>
                        <span class="sa-stat-dot sa-dot-rate" aria-hidden="true">&#128200;</span>
                    </div>
                </div>
            </div>

            <div class="sa-card overflow-hidden">
                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 p-3 p-md-4 border-bottom">
                    <div>
                        <h2 class="h5 fw-bold mb-1"><?php echo htmlspecialchars($selected_course['course_name']); ?></h2>
                        <p class="text-muted small mb-0">
                            <?php echo htmlspecialchars($selected_course['department_name']); ?>
                            &middot; <?php echo htmlspecialchars(date('l, F j, Y', strtotime($selected_date))); ?>
                        </p>
                    </div>
                    <span class="badge rounded-pill text-bg-light border px-3 py-2">
                        <?php echo (int) $total_records; ?> record<?php echo $total_records === 1 ? '' : 's'; ?>
                    </span>
                </div>

                <?php if (!empty($attendance_records)): ?>
                    <div class="table-responsive">
                        <table class="table sa-table align-middle">
                            <thead>
                                <tr>
                                    <th scope="col">Student</th>
                                    <th scope="col">From</th>
                                    <th scope="col">To</th>
                                    <th scope="col">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($attendance_records as $record): ?>
                                    <?php
                                        $status = $record['status'];
                                        $style = $status_styles[$status] ?? ['class' => '', 'symbol' => '&#8226;'];
                                        $name = (string) $record['full_name'];
                                        $initial = $name !== '' ? strtoupper(substr(trim($name), 0, 1)) : '?';
                                    ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center gap-3">
                                                <span class="sa-avatar" aria-hidden="true"><?php echo htmlspecialchars($initial); ?></span>
                                                <span class="fw-semibold"><?php echo htmlspecialchars($name); ?></span>
                                            </div>
                                        </td>
                                        <td><span class="sa-time">&#128337; <?php echo htmlspecialchars($format_time($record['time_from'])); ?></span></td>
                                        <td><span class="sa-time">&#128337; <?php echo htmlspecialchars($format_time($record['time_to'])); ?></span></td>
                                        <td>
                                            <span class="sa-badge <?php echo htmlspecialchars($style['class']); ?>">
                                                <span aria-hidden="true"><?php echo $style['symbol']; ?></span>
                                                <?php echo htmlspecialchars($status); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="p-4">
                        <div class="sa-empty">
                            <div class="sa-empty-icon" aria-hidden="true">&#128203;</div>
                            <h3 class="h5 fw-bold mb-1">No attendance records</h3>
                            <p class="text-muted mb-0">There are no attendance records for this course on <?php echo htmlspecialchars(date('F j, Y', strtotime($selected_date))); ?>.</p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="sa-card p-4">
                <div class="sa-empty">
                    <div class="sa-empty-icon" aria-hidden="true">&#128218;</div>
                    <h2 class="h5 fw-bold mb-1">Select a course to get started</h2>
                    <p class="text-muted mb-0">Choose one of your courses and a date above to view the attendance records.</p>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include 'footer.php'; ?>
