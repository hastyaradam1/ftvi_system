<?php
// Start session
session_start();

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Check if the user is logged in and has the appropriate role (Admin or Grades Admin)
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";

// Fetch roles from the database
$roles = [];
$roles_result = $conn->query("SELECT role_id, role_name FROM roles");
if ($roles_result && $roles_result->num_rows > 0) {
    while ($row = $roles_result->fetch_assoc()) {
        $roles[$row['role_id']] = $row['role_name'];
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $password = trim($_POST['password']);
    $role_id = (int)$_POST['role_id'];

    if (!empty($username) && !empty($email) && !empty($password) && $role_id) {
        // Check if username or email already exists
        $check_stmt = $conn->prepare("SELECT * FROM users WHERE username = ? OR email = ?");
        $check_stmt->bind_param("ss", $username, $email);
        $check_stmt->execute();
        $check_stmt->store_result();

        if ($check_stmt->num_rows > 0) {
            $error = "Username or email already exists.";
        } else {
            // Hash the password
            $password_hash = password_hash($password, PASSWORD_DEFAULT);

            // Insert new user into the database
            $stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, role_id) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("sssi", $username, $email, $password_hash, $role_id);

            if ($stmt->execute()) {
                $success = "User added successfully.";
            } else {
                $error = "Failed to add user. Please try again.";
            }
            $stmt->close();
        }
        $check_stmt->close();
    } else {
        $error = "All fields are required.";
    }
}
include 'header.php';
include 'navbar.php'; 

?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Add New User</h2>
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
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control" id="email" name="email" required>
            </div>
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <input type="password" class="form-control" id="password" name="password" required>
            </div>
            <div class="mb-3">
                <label for="role_id" class="form-label">Role</label>
                <select class="form-select" id="role_id" name="role_id" required>
                    <option value="" disabled selected>Select role</option>
                    <?php foreach ($roles as $role_id => $role_name): ?>
                        <option value="<?php echo $role_id; ?>"><?php echo htmlspecialchars($role_name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Add User</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
