<?php
// Start session
session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Ensure withdrawal_reason column exists in students table
$check_col = $conn->query("SHOW COLUMNS FROM students LIKE 'withdrawal_reason'");
if ($check_col && $check_col->num_rows === 0) {
    $conn->query("ALTER TABLE students ADD COLUMN withdrawal_reason TEXT NULL AFTER status");
}

// Initialize variables
$error = "";
$success = "";

// Check if `student_id` is provided in the URL
if (!isset($_GET['student_id'])) {
    header("Location: manage_students.php");
    exit();
}

$student_id = $_GET['student_id'];

// Fetch student details (Ensure blood_type, grade, and department are included)
$stmt = $conn->prepare("
    SELECT s.*, u.email, u.username, d.department_name, s.blood_type
    FROM students s 
    JOIN users u ON s.user_id = u.user_id 
    LEFT JOIN department d ON s.department_id = d.department_id 
    WHERE s.student_id = ?
");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();
$student = $result->fetch_assoc();
$stmt->close();

if (!$student) {
    header("Location: manage_students.php");
    exit();
}

// Fetch all departments for the dropdown
$departments = [];
$dept_result = $conn->query("SELECT department_id, department_name FROM department");
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $full_name = trim($_POST['full_name']);
    $date_of_birth = trim($_POST['date_of_birth']);
    $gender = trim($_POST['gender']);
    $address = trim($_POST['address']);
    $phone_number = trim($_POST['phone_number']);
    $last_graduated_place = trim($_POST['last_graduated_place']);
    $last_graduated_years = trim($_POST['last_graduated_years']);
    $grade = (float)$_POST['grade'];
    $blood_type = trim($_POST['blood_type']);
    $department_id = (int)$_POST['department_id'];
    $status = isset($_POST['status']) ? trim($_POST['status']) : 'active';
    $withdrawal_reason = ($status === 'withdrawn') ? trim($_POST['withdrawal_reason'] ?? '') : null;

    if ($status === 'withdrawn' && empty($withdrawal_reason)) {
        $error = "Please provide a reason for withdrawal.";
    } elseif (!empty($username) && !empty($full_name) && !empty($gender) && $department_id) {
        // Update user details
        $update_user_stmt = $conn->prepare("UPDATE users SET username = ?, email = ? WHERE user_id = ?");
        $update_user_stmt->bind_param("ssi", $username, $email, $student['user_id']);

        // Update student details, including grade, blood type, status, and withdrawal_reason
        $update_student_stmt = $conn->prepare("
            UPDATE students 
            SET full_name = ?, date_of_birth = ?, gender = ?, address = ?, phone_number = ?, 
                last_graduated_place = ?, last_graduated_years = ?, grade = ?, blood_type = ?, 
                department_id = ?, status = ?, withdrawal_reason = ?
            WHERE student_id = ?
        ");
        $update_student_stmt->bind_param(
            "sssssssdsissi",
            $full_name, $date_of_birth, $gender, $address, $phone_number,
            $last_graduated_place, $last_graduated_years, $grade, $blood_type, $department_id, $status, $withdrawal_reason, $student_id
        );

        if ($update_user_stmt->execute() && $update_student_stmt->execute()) {
            // Sync lock status with student status
            $lock_value = ($status === 'graduated' || $status === 'withdrawn') ? 1 : 0;
            $lock_stmt = $conn->prepare("UPDATE users SET is_login_locked = ? WHERE user_id = ?");
            $lock_stmt->bind_param("ii", $lock_value, $student['user_id']);
            $lock_stmt->execute();
            $lock_stmt->close();
            
            $success = "Student details updated successfully.";
            // Refresh student data
            $student['username'] = $username;
            $student['email'] = $email;
            $student['full_name'] = $full_name;
            $student['blood_type'] = $blood_type;
            $student['grade'] = $grade;
            $student['department_id'] = $department_id;
            $student['status'] = $status;
            $student['withdrawal_reason'] = $withdrawal_reason;
        } else {
            $error = "Failed to update student details. Please try again.";
        }

        $update_user_stmt->close();
        $update_student_stmt->close();
    } else {
        $error = "All required fields must be filled.";
    }
}

include 'header.php';
include 'navbar.php'; 
?>

<div class="container mt-5">
    <h2 class="text-center mb-4">Edit Student</h2>
    <?php if ($success): ?>
        <div class="alert alert-success" role="alert">
            <?php echo $success; ?>
        </div>
    <?php elseif ($error): ?>
        <div class="alert alert-danger" role="alert">
            <?php echo $error; ?>
        </div>
    <?php endif; ?>
    <form method="POST" action="">
        <div class="mb-3">
            <label for="username" class="form-label">Username</label>
            <input type="text" class="form-control" id="username" name="username" value="<?php echo htmlspecialchars($student['username']); ?>" required>
        </div>
        <div class="mb-3">
            <label for="email" class="form-label">Email</label>
            <input type="email" class="form-control" id="email" name="email" value="<?php echo htmlspecialchars($student['email']); ?>">
        </div>
        <div class="mb-3">
            <label for="full_name" class="form-label">Full Name</label>
            <input type="text" class="form-control" id="full_name" name="full_name" value="<?php echo htmlspecialchars($student['full_name']); ?>" required>
        </div>
        <div class="mb-3">
            <label for="date_of_birth" class="form-label">Date of Birth</label>
            <input type="date" class="form-control" id="date_of_birth" name="date_of_birth" value="<?php echo htmlspecialchars($student['date_of_birth']); ?>">
        </div>
        <div class="mb-3">
            <label for="gender" class="form-label">Gender</label>
            <select class="form-select" id="gender" name="gender" required>
                <option value="Male" <?php echo $student['gender'] == 'Male' ? 'selected' : ''; ?>>Male</option>
                <option value="Female" <?php echo $student['gender'] == 'Female' ? 'selected' : ''; ?>>Female</option>
                <option value="Other" <?php echo $student['gender'] == 'Other' ? 'selected' : ''; ?>>Other</option>
            </select>
        </div>
        <div class="mb-3">
            <label for="address" class="form-label">Address</label>
            <textarea class="form-control" id="address" name="address" rows="2"><?php echo htmlspecialchars($student['address']); ?></textarea>
        </div>
        <div class="mb-3">
            <label for="phone_number" class="form-label">Phone Number</label>
            <input type="text" class="form-control" id="phone_number" name="phone_number" value="<?php echo htmlspecialchars($student['phone_number']); ?>">
        </div>
        <div class="mb-3">
            <label for="last_graduated_place" class="form-label">Last Graduated Place</label>
            <input type="text" class="form-control" id="last_graduated_place" name="last_graduated_place" value="<?php echo htmlspecialchars($student['last_graduated_place']); ?>">
        </div>
        <div class="mb-3">
            <label for="last_graduated_years" class="form-label">Last Graduated Years</label>
            <input type="text" class="form-control" id="last_graduated_years" name="last_graduated_years" value="<?php echo htmlspecialchars($student['last_graduated_years']); ?>">
        </div>
        <div class="mb-3">
            <label for="grade" class="form-label">Grade</label>
            <input type="number" step="0.01" class="form-control" id="grade" name="grade" value="<?php echo htmlspecialchars($student['grade']); ?>">
        </div>
        <div class="mb-3">
            <label for="department_id" class="form-label">Department</label>
            <select class="form-select" id="department_id" name="department_id" required>
                <?php foreach ($departments as $department): ?>
                    <option value="<?php echo $department['department_id']; ?>" <?php echo $student['department_id'] == $department['department_id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($department['department_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="mb-3">
            <label for="blood_type" class="form-label">Blood Type</label>
            <select class="form-select" id="blood_type" name="blood_type">
                <option value="">Select Blood Type</option>
                <?php 
                $blood_types = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
                foreach ($blood_types as $type): ?>
                    <option value="<?php echo $type; ?>" <?php echo ($student['blood_type'] == $type) ? 'selected' : ''; ?>>
                        <?php echo $type; ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="mb-3">
            <label for="status" class="form-label">Status</label>
            <select class="form-select" id="status" name="status">
                <option value="active" <?php echo ($student['status'] ?? 'active') == 'active' ? 'selected' : ''; ?>>Active</option>
                <option value="graduated" <?php echo ($student['status'] ?? '') == 'graduated' ? 'selected' : ''; ?>>Graduated</option>
                <option value="withdrawn" <?php echo ($student['status'] ?? '') == 'withdrawn' ? 'selected' : ''; ?>>Withdrawn</option>
            </select>
        </div>
        <div class="mb-3" id="withdrawal_reason_container" style="<?php echo (($student['status'] ?? '') === 'withdrawn') ? '' : 'display: none;'; ?>">
            <label for="withdrawal_reason" class="form-label text-danger fw-bold">
                <i class="fas fa-exclamation-circle me-1"></i>Reason for Withdrawal <span class="text-danger">*</span>
            </label>
            <textarea class="form-control" id="withdrawal_reason" name="withdrawal_reason" rows="3" placeholder="Enter the reason why this student is withdrawn..."><?php echo htmlspecialchars($student['withdrawal_reason'] ?? ''); ?></textarea>
        </div>
        <button type="submit" class="btn btn-primary">Update Student</button>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const statusSelect = document.getElementById('status');
    const reasonContainer = document.getElementById('withdrawal_reason_container');
    const reasonInput = document.getElementById('withdrawal_reason');

    function toggleReason() {
        if (statusSelect.value === 'withdrawn') {
            reasonContainer.style.display = 'block';
            reasonInput.setAttribute('required', 'required');
        } else {
            reasonContainer.style.display = 'none';
            reasonInput.removeAttribute('required');
        }
    }

    statusSelect.addEventListener('change', toggleReason);
    toggleReason();
});
</script>

<?php include 'footer.php'; ?>
