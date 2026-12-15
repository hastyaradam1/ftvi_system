<?php
session_start();
require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

$profile_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($profile_id <= 0) {
    die("Invalid profile ID.");
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $type = trim($_POST['type']);
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $location = trim($_POST['location']);
    $event_date = $_POST['event_date'];
    $start_time = $_POST['start_time'];
    $end_time = $_POST['end_time'];
    $academic_year = $_POST['academic_year'];

    $stmt = $conn->prepare("UPDATE qa_activity_profiles SET type = ?, title = ?, description = ?, location = ?, event_date = ?, start_time = ?, end_time = ?, academic_year = ? WHERE activity_profile_id = ?");
    $stmt->bind_param("ssssssssi", $type, $title, $description, $location, $event_date, $start_time, $end_time, $academic_year, $profile_id);
    $stmt->execute();
    $stmt->close();

    header("Location: manage_activity_profile_qa.php");
    exit();
}

// Fetch existing profile
$stmt = $conn->prepare("SELECT * FROM qa_activity_profiles WHERE activity_profile_id = ?");
$stmt->bind_param("i", $profile_id);
$stmt->execute();
$result = $stmt->get_result();
$profile = $result->fetch_assoc();
$stmt->close();

if (!$profile) {
    die("Profile not found.");
}

include 'header.php';
include 'navbar.php';
?>

<div class="container my-5">
    <h3>Edit QA Activity Profile</h3>
    <form method="POST" class="mt-4">
        <input type="hidden" name="update_profile" value="1">
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label">Activity Type</label>
                <input type="text" name="type" class="form-control" value="<?= htmlspecialchars($profile['type']) ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label">Academic Year</label>
                <input type="text" name="academic_year" class="form-control" value="<?= htmlspecialchars($profile['academic_year']) ?>" required>
            </div>
            <div class="col-md-12">
                <label class="form-label">Title</label>
                <input type="text" name="title" class="form-control" value="<?= htmlspecialchars($profile['title']) ?>" required>
            </div>
            <div class="col-md-12">
                <label class="form-label">Description</label>
                <textarea name="description" class="form-control" rows="3"><?= htmlspecialchars($profile['description']) ?></textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label">Location</label>
                <input type="text" name="location" class="form-control" value="<?= htmlspecialchars($profile['location']) ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label">Date</label>
                <input type="date" name="event_date" class="form-control" value="<?= $profile['event_date'] ?>" required>
            </div>
            <div class="col-md-3">
                <label class="form-label">Time</label>
                <div class="input-group">
                    <input type="time" name="start_time" class="form-control" value="<?= $profile['start_time'] ?>" required>
                    <span class="input-group-text">to</span>
                    <input type="time" name="end_time" class="form-control" value="<?= $profile['end_time'] ?>" required>
                </div>
            </div>
        </div>
        <div class="mt-4 text-end">
            <button type="submit" class="btn btn-primary">Update</button>
            <a href="manage_activity_profile_qa.php" class="btn btn-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php include 'footer.php'; ?>
