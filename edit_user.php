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

// Get the user ID from the URL
$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

if ($user_id <= 0) {
    header("Location: manage_users.php");
    exit();
}

// Fetch user details
$stmt = $conn->prepare("SELECT username, email, role_id FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    header("Location: manage_users.php");
    exit();
}

$user = $result->fetch_assoc();
$stmt->close();

// Fetch roles from the roles table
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
    $role_id = (int)$_POST['role_id'];

    if (!empty($username) && !empty($email) && $role_id) {
        // Check if username or email is already taken by another user
        $check_stmt = $conn->prepare("SELECT user_id FROM users WHERE (username = ? OR email = ?) AND user_id != ?");
        $check_stmt->bind_param("ssi", $username, $email, $user_id);
        $check_stmt->execute();
        $check_stmt->store_result();

        if ($check_stmt->num_rows > 0) {
            $error = "Username or email is already taken by another user.";
        } else {
            // Update user details
            $update_stmt = $conn->prepare("UPDATE users SET username = ?, email = ?, role_id = ? WHERE user_id = ?");
            $update_stmt->bind_param("ssii", $username, $email, $role_id, $user_id);

            if ($update_stmt->execute()) {
                $success = "User updated successfully.";
                // Refresh user data
                $user['username'] = $username;
                $user['email'] = $email;
                $user['role_id'] = $role_id;
            } else {
                $error = "Failed to update user. Please try again later.";
            }
            $update_stmt->close();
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
        <h2 class="text-center mb-4">Edit User</h2>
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
                <input type="text" class="form-control" id="username" name="username" value="<?php echo htmlspecialchars($user['username']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="email" class="form-label">Email</label>
                <input type="email" class="form-control" id="email" name="email" value="<?php echo htmlspecialchars($user['email']); ?>" required>
            </div>
            <div class="mb-3">
                <label for="role_id" class="form-label">Role</label>
                <select class="form-select" id="role_id" name="role_id" required>
                    <option value="" disabled>Select role</option>
                    <?php foreach ($roles as $role_id => $role_name): ?>
                        <option value="<?php echo $role_id; ?>" <?php echo $user['role_id'] == $role_id ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($role_name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Update User</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
