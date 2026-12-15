<?php
// Start session
session_start();

// Check if the user is logged in as an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$courses = [];
$students = [];
$success = "";
$error = "";
$selected_course_id = $_POST['course_id'] ?? null;
$selected_group = $_POST['group_selection'] ?? "Theory A"; // Default group
$selected_stage = isset($_POST['stage']) ? intval($_POST['stage']) : 1;
if ($selected_stage < 1 || $selected_stage > 2) $selected_stage = 1;
$date = $_POST['date'] ?? date("Y-m-d");
$time_from = $_POST['time_from'] ?? "09:00";
$time_to = $_POST['time_to'] ?? "12:00";

// Detect if `students` table has a `stage` column
$has_stage_column = false;
$col_check = $conn->query("SHOW COLUMNS FROM students LIKE 'stage'");
if ($col_check && $col_check->num_rows > 0) {
    $has_stage_column = true;
}

// Fetch all courses with department name and year
$course_stmt = $conn->prepare("
    SELECT c.course_id, c.course_name, d.department_name, c.year
    FROM courses c
    JOIN department d ON c.department_id = d.department_id
    ORDER BY c.course_name
");
$course_stmt->execute();
$course_result = $course_stmt->get_result();
while ($row = $course_result->fetch_assoc()) {
    $courses[] = $row;
}
$course_stmt->close();

// Handle course selection and fetch students
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['course_id'])) {
    $selected_course_id = intval($_POST['course_id']);

    // Extract only A, B, or C by removing "Theory " or "Practice "
    $group_value = str_replace(["Theory ", "Practice "], "", $selected_group);

    if ($selected_group == "All Students") {
        // Fetch all students in the department (ignoring theory/practice groups)
        $query = "SELECT student_id, full_name FROM students 
                  WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?)";
        if ($has_stage_column) {
            $query .= " AND stage = ?";
        }
        $student_stmt = $conn->prepare($query);
        if ($has_stage_column) {
            $student_stmt->bind_param("ii", $selected_course_id, $selected_stage);
        } else {
            $student_stmt->bind_param("i", $selected_course_id);
        }
    } else {
        // Determine which column to filter by
        if (strpos($selected_group, "Theory") !== false) {
            $query = "SELECT student_id, full_name FROM students 
                      WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                      AND theory_group = ?";
        } else {
            $query = "SELECT student_id, full_name FROM students 
                      WHERE department_id = (SELECT department_id FROM courses WHERE course_id = ?) 
                      AND practice_group = ?";
        }
        if ($has_stage_column) {
            $query .= " AND stage = ?";
        }
        $student_stmt = $conn->prepare($query);
        if ($has_stage_column) {
            $student_stmt->bind_param("isi", $selected_course_id, $group_value, $selected_stage);
        } else {
            $student_stmt->bind_param("is", $selected_course_id, $group_value);
        }
    }

    // Execute the query
    $student_stmt->execute();
    $student_result = $student_stmt->get_result();
    while ($row = $student_result->fetch_assoc()) {
        $students[] = $row;
    }
    $student_stmt->close();
}

// Handle attendance submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['attendance'])) {
    $course_id = intval($_POST['course_id']);
    $attendance_data = $_POST['attendance'];

    // Get the assigned teacher ID for the course
    $teacher_id = null;
    $teacher_stmt = $conn->prepare("
        SELECT teacher_id FROM assign_teachers_courses WHERE course_id = ? ORDER BY assign_id LIMIT 1
    ");
    $teacher_stmt->bind_param("i", $course_id);
    $teacher_stmt->execute();
    $teacher_stmt->bind_result($teacher_id);
    $teacher_stmt->fetch();
    $teacher_stmt->close();

    if (!$teacher_id) {
        $default_teacher_stmt = $conn->prepare("SELECT teacher_id FROM teachers ORDER BY teacher_id LIMIT 1");
        $default_teacher_stmt->execute();
        $default_teacher_stmt->bind_result($teacher_id);
        $default_teacher_stmt->fetch();
        $default_teacher_stmt->close();
    }

    // Insert attendance records
    $insert_stmt = $conn->prepare("
        INSERT INTO attendance (student_id, course_id, attendance_date, status, teacher_id, time_from, time_to)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    if (!$insert_stmt) {
        $error = "Error preparing statement: " . $conn->error;
    }

    try {
        foreach ($attendance_data as $student_id => $status) {
            $insert_stmt->bind_param("iississ", $student_id, $course_id, $date, $status, $teacher_id, $time_from, $time_to);
            $insert_stmt->execute();
        }
        $insert_stmt->close();
        $success = "Attendance recorded successfully!";
    } catch (Exception $e) {
        $error = "Error saving attendance: " . $e->getMessage();
    }
}
include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Take Attendance (Admin)</h1>

        <!-- Display Success or Error Messages -->
        <?php if (!empty($success)): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Attendance Form -->
        <form method="POST" class="mb-4">
            <div class="mb-3">
                <label for="date" class="form-label">Select Date</label>
                <input type="date" class="form-control" name="date" id="date" value="<?php echo $date; ?>" required>
            </div>
            <div class="mb-3">
                <label for="time_from" class="form-label">From Time</label>
                <input type="time" class="form-control" name="time_from" id="time_from" 
                       value="<?php echo $time_from; ?>" 
                       min="09:00" max="14:00" required>

            </div>
            <div class="mb-3">
                <label for="time_to" class="form-label">To Time</label>
                <input type="time" class="form-control" name="time_to" id="time_to" 
                       value="<?php echo $time_to; ?>" 
                       min="10:00" max="15:00" required>

            </div>
            <div class="mb-3">
                <label for="course_id" class="form-label">Select Course</label>
                <select class="form-select" name="course_id" id="course_id" required>
                    <option value="" disabled>Select a Course</option>
                    <?php foreach ($courses as $course): ?>
                        <option value="<?php echo $course['course_id']; ?>" <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($course['course_name'] . " (" . $course['department_name'] . " - " . $course['year'] . ")"); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="mb-3">
                <label for="stage" class="form-label">Stage</label>
                <select class="form-select" name="stage" id="stage">
                    <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                    <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                </select>
            </div>

            <!-- Group Selection -->
            <div class="mb-3">
                <label for="group_selection" class="form-label">Select Group</label>
                <select class="form-select" name="group_selection">
                    <option value="Theory A" <?php echo ($selected_group == "Theory A") ? 'selected' : ''; ?>>Theory A</option>
                    <option value="Theory B" <?php echo ($selected_group == "Theory B") ? 'selected' : ''; ?>>Theory B</option>
                    <option value="Practice A" <?php echo ($selected_group == "Practice A") ? 'selected' : ''; ?>>Practice A</option>
                    <option value="Practice B" <?php echo ($selected_group == "Practice B") ? 'selected' : ''; ?>>Practice B</option>
                    <option value="Practice C" <?php echo ($selected_group == "Practice C") ? 'selected' : ''; ?>>Practice C</option>
                    <option value="All Students" <?php echo ($selected_group == "All Students") ? 'selected' : ''; ?>>(All students)</option>
                </select>
            </div>

            <button type="submit" class="btn btn-primary mt-3">Load Students</button>
        </form>
        <!-- Show Students if Course is Selected -->
        <?php if (!empty($students)): ?>
            <p><?php echo $date; ?></p>
            <form method="POST">
                <input type="hidden" name="course_id" value="<?php echo htmlspecialchars($selected_course_id); ?>">
                <input type="hidden" name="stage" value="<?php echo htmlspecialchars($selected_stage); ?>">
                <input type="hidden" name="date" value="<?php echo htmlspecialchars($date); ?>">
                <input type="hidden" name="time_from" value="<?php echo htmlspecialchars($time_from); ?>">
                <input type="hidden" name="time_to" value="<?php echo htmlspecialchars($time_to); ?>">

                <table class="table table-bordered">
                    <thead>
                        <tr>
                            <th>Student Name</th>
                            <th>Attendance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($students as $student): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                <td>
                                    <select name="attendance[<?php echo $student['student_id']; ?>]" class="form-select">
                                        <option value="Present">Present</option>
                                        <option value="Absent">Absent</option>
                                        <option value="Late">Late</option>
                                        <option value="Excused">Excused</option>
                                    </select>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="submit" class="btn btn-success">Submit Attendance</button>
            </form>
        <?php endif; ?>
    </div>
<?php include 'footer.php'; ?>
