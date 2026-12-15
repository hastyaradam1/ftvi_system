<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) && $_SESSION['role_id'] == 1) {
    header("Location: index.php");
    exit();
}

// Restrict access to user_id 898 only
if ($_SESSION['user_id'] != 898) {
    header("Location: manage_users.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables for messages
$success = "";
$error = "";

// Handle add new role
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_role'])) {
    $role_name = trim($_POST['role_name']);
    if (!empty($role_name)) {
        $stmt = $conn->prepare("INSERT INTO roles (role_name) VALUES (?)");
        $stmt->bind_param("s", $role_name);
        if ($stmt->execute()) {
            $success = "Role added successfully.";
        } else {
            $error = "Failed to add role. Error: " . $stmt->error;
        }
        $stmt->close();
    } else {
        $error = "Role name cannot be empty.";
    }
}

// Handle delete role
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $role_id = intval($_GET['delete']);
    $stmt = $conn->prepare("DELETE FROM roles WHERE role_id = ?");
    $stmt->bind_param("i", $role_id);
    if ($stmt->execute()) {
        $success = "Role deleted successfully.";
    } else {
        $error = "Failed to delete role. Error: " . $stmt->error;
    }
    $stmt->close();
}

// Fetch all roles
$roles = [];
$result = $conn->query("SELECT role_id, role_name FROM roles");
if ($result && $result->num_rows > 0) {
    while ($row = $result->fetch_assoc()) {
        $roles[] = $row;
    }
}
include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h2 class="text-center mb-4">Manage Roles</h2>

        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <?php echo $success; ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>

        <div class="card mb-4">
            <div class="card-body">
                <form method="POST" class="d-flex">
                    <input type="text" name="role_name" class="form-control me-2" placeholder="Enter new role name" required>
                    <button type="submit" name="add_role" class="btn btn-primary">Add Role</button>
                </form>
            </div>
        </div>

        <table id="rolesTable" class="table table-bordered table-striped">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Role Name</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($roles)): ?>
                    <?php foreach ($roles as $role): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($role['role_id']); ?></td>
                            <td><?php echo htmlspecialchars($role['role_name']); ?></td>
                            <td>
                                <a href="manage_roles.php?delete=<?php echo $role['role_id']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Are you sure you want to delete this role?');">Delete</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="3" class="text-center">No roles found</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
    <!-- jQuery -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <!-- DataTables JS -->
    <script src="https://cdn.datatables.net/1.13.5/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.5/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function() {
            $('#rolesTable').DataTable({
                "paging": true,
                "searching": true,
                "ordering": true,
                "info": true
            });
        });
    </script>
<?php include 'footer.php'; ?>
