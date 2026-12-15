<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in as an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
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
$attendance_summary = [];
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : 0;
$selected_from_date = isset($_GET['from_date']) ? $_GET['from_date'] : date('Y-m-01'); // Default: First day of current month
$selected_to_date = isset($_GET['to_date']) ? $_GET['to_date'] : date('Y-m-d'); // Default: Today's date
$search_student = isset($_GET['student_name']) ? trim($_GET['student_name']) : '';

// Fetch attendance summary if a course is selected
if ($selected_course_id > 0) {
    $query = "
        SELECT s.student_id, s.full_name,
            SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
            SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
            SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
            SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count,
            COUNT(a.attendance_id) AS total_sessions,
            SUM(CASE WHEN a.status = 'Present' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS present_hours,
            SUM(CASE WHEN a.status = 'Absent' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS absent_hours,
            SUM(CASE WHEN a.status = 'Late' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS late_hours,
            SUM(CASE WHEN a.status = 'Excused' THEN TIMESTAMPDIFF(HOUR, a.time_from, a.time_to) ELSE 0 END) AS excused_hours,
            SUM(TIMESTAMPDIFF(HOUR, a.time_from, a.time_to)) AS total_hours
        FROM attendance a
        JOIN students s ON a.student_id = s.student_id
        WHERE a.course_id = ? AND a.attendance_date BETWEEN ? AND ?
    ";

    // If filtering by student name
    if (!empty($search_student)) {
        $query .= " AND s.full_name LIKE ?";
    }
    
    $query .= " GROUP BY s.student_id, s.full_name ORDER BY s.full_name ASC";
    
    $attendance_stmt = $conn->prepare($query);

    if (!empty($search_student)) {
        $search_param = "%" . $search_student . "%";
        $attendance_stmt->bind_param("isss", $selected_course_id, $selected_from_date, $selected_to_date, $search_param);
    } else {
        $attendance_stmt->bind_param("iss", $selected_course_id, $selected_from_date, $selected_to_date);
    }

    $attendance_stmt->execute();
    $attendance_result = $attendance_stmt->get_result();
    while ($row = $attendance_result->fetch_assoc()) {
        // Calculate absentee rate
        $row['absent_rate'] = ($row['total_sessions'] > 0) ? round(($row['absent_count'] / $row['total_sessions']) * 100, 2) . "%" : "N/A";
        $attendance_summary[] = $row;
    }
    $attendance_stmt->close();
}

// Handle CSV download
if (isset($_GET['download_csv']) && $selected_course_id > 0) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="average_attendance_report.csv"');

    $output = fopen('php://output', 'w');

    // Write header row
    fputcsv($output, ['Student Name', 'Present Hours', 'Absent Hours', 'Late Hours', 'Excused Hours', 'Total Hours', 'Total Sessions', 'Absentee Rate']);

    // Write data rows
    foreach ($attendance_summary as $record) {
        fputcsv($output, [$record['full_name'], $record['present_hours'], $record['absent_hours'], $record['late_hours'], $record['excused_hours'], $record['total_hours'], $record['total_sessions'], $record['absent_rate']]);
    }

    fclose($output);
    exit();
}

include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Average Attendance Report</h1>

        <!-- Attendance Filter Form -->
        <form method="GET" class="mb-4">
            <div class="row">
                <div class="col-md-4">
                    <label for="course_id" class="form-label">Select Course</label>
                    <select class="form-select" id="course_id" name="course_id" required>
                        <option value="" disabled selected>Select a course</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?php echo $course['course_id']; ?>" <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($course['course_name'] . " (" . $course['department_name'] . ")"); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="from_date" class="form-label">From Date</label>
                    <input type="date" class="form-control" name="from_date" id="from_date" value="<?php echo htmlspecialchars($selected_from_date); ?>" required>
                </div>
                <div class="col-md-3">
                    <label for="to_date" class="form-label">To Date</label>
                    <input type="date" class="form-control" name="to_date" id="to_date" value="<?php echo htmlspecialchars($selected_to_date); ?>" required>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">Generate</button>
                </div>
            </div>
        </form>

        <!-- Display Attendance Summary -->
        <?php if (!empty($attendance_summary)): ?>
            <h3 class="mb-3">Attendance Summary</h3>
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Student Name</th>
                        <th>Present Hours</th>
                        <th>Absent Hours</th>
                        <th>Late Hours</th>
                        <th>Excused Hours</th>
                        <th>Total Hours</th>
                        <th>Total Sessions</th>
                        <th>Absentee Rate</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($attendance_summary as $record): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($record['full_name']); ?></td>
                            <td><?php echo $record['present_hours']; ?></td>
                            <td><?php echo $record['absent_hours']; ?></td>
                            <td><?php echo $record['late_hours']; ?></td>
                            <td><?php echo $record['excused_hours']; ?></td>
                            <td><?php echo $record['total_hours']; ?></td>
                            <td><?php echo $record['total_sessions']; ?></td>
                            <td><?php echo $record['absent_rate']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="text-center">No attendance records found.</p>
        <?php endif; ?>
    </div>
<?php include 'footer.php'; ?>
