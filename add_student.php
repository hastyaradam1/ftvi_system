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

// Initialize variables
$error = "";
$success = "";

// Fetch all departments for the dropdown
$departments = [];
$dept_result = $conn->query("SELECT department_id, department_name FROM department");
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $full_name = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $date_of_birth = trim($_POST['date_of_birth']);
    $gender = trim($_POST['gender']);
    $address = trim($_POST['address']);
    $phone_number = trim($_POST['phone_number']);
    $last_graduated_place = trim($_POST['last_graduated_place']);
    $last_graduated_years = trim($_POST['last_graduated_years']);
    $grade = (float)$_POST['grade'];
    $department_id = (int)$_POST['department_id'];
    $year = trim($_POST['enrollment_year']);

    if (!empty($username) && !empty($password) && !empty($full_name) && !empty($gender) && $department_id && $year) {
        // Check if username or email already exists in Users table
        $check_stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR email = ?");
        $check_stmt->bind_param("ss", $username, $email);
        $check_stmt->execute();
        $check_stmt->store_result();

        if ($check_stmt->num_rows > 0) {
            $error = "Username or email is already associated with another user.";
        } else {
            // Insert user into Users table
            $role_id = 2; // Student role
            $password_hash = password_hash($password, PASSWORD_DEFAULT); // Hash password
            $insert_user_stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, role_id) VALUES (?, ?, ?, ?)");
            $insert_user_stmt->bind_param("sssi", $username, $email, $password_hash, $role_id);

            if ($insert_user_stmt->execute()) {
                $user_id = $insert_user_stmt->insert_id;

                // Insert student details into Students table
                $insert_student_stmt = $conn->prepare("
                    INSERT INTO students (user_id, full_name, date_of_birth, gender, address, phone_number, 
                    last_graduated_place, last_graduated_years, grade, department_id, year) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $insert_student_stmt->bind_param(
                    "issssssddii",
                    $user_id,
                    $full_name,
                    $date_of_birth,
                    $gender,
                    $address,
                    $phone_number,
                    $last_graduated_place,
                    $last_graduated_years,
                    $grade,
                    $department_id,
                    $year
                );

                if ($insert_student_stmt->execute()) {
                    $success = "Student added successfully.";
                } else {
                    $error = "Failed to add student details. Please try again.";
                }
                $insert_student_stmt->close();
            } else {
                $error = "Failed to add user. Please try again.";
            }
            $insert_user_stmt->close();
        }
        $check_stmt->close();
    } else {
        $error = "All required fields must be filled.";
    }
}

include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Add Student</h2>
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
                <input type="text" class="form-control" id="username" name="username" required>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <input type="password" class="form-control" id="password" name="password" required>
            </div>
            <div class="mb-3">
                <label for="full_name" class="form-label">Full Name</label>
                <input type="text" class="form-control" id="full_name" name="full_name" required>
            </div>
            <div class="mb-3">
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control" id="email" name="email">
            </div>
            <div class="mb-3">
                <label for="date_of_birth" class="form-label">Date of Birth</label>
                <input type="date" class="form-control" id="date_of_birth" name="date_of_birth">
            </div>
            <div class="mb-3">
                <label for="gender" class="form-label">Gender</label>
                <select class="form-select" id="gender" name="gender" required>
                    <option value="" disabled selected>Select Gender</option>
                    <option value="Male">Male</option>
                    <option value="Female">Female</option>
                    <option value="Other">Other</option>
                </select>
            </div>
            <div class="mb-3">
                <label for="address" class="form-label">Address</label>
                <textarea class="form-control" id="address" name="address" rows="2"></textarea>
            </div>
            <div class="mb-3">
                <label for="phone_number" class="form-label">Phone Number</label>
                <input type="text" class="form-control" id="phone_number" name="phone_number">
            </div>
            <div class="mb-3">
                <label for="last_graduated_place" class="form-label">Last Graduated Place</label>
                <input type="text" class="form-control" id="last_graduated_place" name="last_graduated_place">
            </div>
            <div class="mb-3">
                <label for="last_graduated_years" class="form-label">Last Graduated Years</label>
                <input type="text" class="form-control" id="last_graduated_years" name="last_graduated_years">
            </div>
            <div class="mb-3">
                <label for="grade" class="form-label">Grade</label>
                <input type="number" step="0.01" class="form-control" id="grade" name="grade">
            </div>
            <div class="mb-3">
                <label for="department_id" class="form-label">Department</label>
                <select class="form-select" id="department_id" name="department_id" required>
                    <option value="" disabled selected>Select Department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo $department['department_id']; ?>">
                            <?php echo htmlspecialchars($department['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label for="enrollment_year" class="form-label">Year</label>
                <select class="form-select" id="enrollment_year" name="enrollment_year" required>
                    <option value="" disabled selected>Select Year</option>
                    <?php 
                    $start = 2024;
                    $end = 2029;
                    for ($y = $start; $y <= $end; $y++) {
                        $display = $y . '-' . ($y+1);
                        echo '<option value="' . $display . '">' . $display . '</option>';
                    }
                    ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Add Student</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
