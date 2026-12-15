<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";
$category = null;

// Check if category ID is provided
if (!isset($_GET['category_id'])) {
    header("Location: manage_course_categories.php");
    exit();
}

$category_id = intval($_GET['category_id']);

// Fetch the category details
$stmt = $conn->prepare("
    SELECT category_id, course_id, category_name, percentage, is_fixed 
    FROM grade_categories 
    WHERE category_id = ?
");
$stmt->bind_param("i", $category_id);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows > 0) {
    $category = $result->fetch_assoc();
} else {
    $error = "Category not found.";
}
$stmt->close();

// Handle category update or delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $category_name = trim($_POST['category_name']);
    $percentage = floatval($_POST['percentage']);

    if ($percentage <= 0) {
        // Delete the category if percentage is 0 or less
        $delete_stmt = $conn->prepare("DELETE FROM grade_categories WHERE category_id = ?");
        $delete_stmt->bind_param("i", $category_id);

        if ($delete_stmt->execute()) {
            $success = "Category deleted successfully.";
            header("Location: manage_course_categories.php?course_id=" . $category['course_id']);
            exit();
        } else {
            $error = "Failed to delete the category.";
        }
        $delete_stmt->close();
    } else {
        // Update the category details
        $update_stmt = $conn->prepare("
            UPDATE grade_categories 
            SET category_name = ?, percentage = ? 
            WHERE category_id = ? AND is_fixed = 0
        ");
        $update_stmt->bind_param("sdi", $category_name, $percentage, $category_id);

        if ($update_stmt->execute()) {
            $success = "Category updated successfully.";
            // Refresh the category data
            $category['category_name'] = $category_name;
            $category['percentage'] = $percentage;
        } else {
            $error = "Failed to update the category.";
        }
        $update_stmt->close();
    }
}
include 'header.php';
include 'navbar.php'; 
?>



    <div class="container mt-5">
        <h1 class="text-center mb-4">Edit Category</h1>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo $error; ?></div>
        <?php endif; ?>

        <?php if ($category): ?>
            <form method="POST">
                <div class="mb-3">
                    <label for="category_name" class="form-label">Category Name</label>
                    <input type="text" class="form-control" id="category_name" name="category_name" value="<?php echo htmlspecialchars($category['category_name']); ?>" required>
                </div>
                <div class="mb-3">
                    <label for="percentage" class="form-label">Percentage</label>
                    <input type="number" class="form-control" id="percentage" name="percentage" step="0.01" value="<?php echo htmlspecialchars($category['percentage']); ?>" required>
                </div>
                <div class="d-flex justify-content-between">
                    <a href="manage_course_categories.php?course_id=<?php echo $category['course_id']; ?>" class="btn btn-secondary">Back to Categories</a>
                    <button type="submit" class="btn btn-primary">Save Changes</button>
                </div>
            </form>
        <?php endif; ?>
    </div>

<?php include 'footer.php'; ?>
