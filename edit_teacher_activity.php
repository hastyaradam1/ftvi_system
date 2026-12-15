<?php
session_start();
require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

$activity_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

if ($activity_id <= 0 || $teacher_id <= 0) {
    die("Invalid access");
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_activity'])) {
    $profile_id = intval($_POST['activity_profile_id']);
    $type_id = intval($_POST['type_id']);
    $role = $_POST['role'];

    $stmt = $conn->prepare("
        UPDATE qa_activities_teachers
        SET activity_profile_id = ?, type_id = ?, role = ?
        WHERE id = ? AND teacher_id = ?
    ");
    // Fixed bind_param to match: int, int, string, int, int
    $stmt->bind_param("iisii", $profile_id, $type_id, $role, $activity_id, $teacher_id);
    $stmt->execute();
    $stmt->close();

    header("Location: view_teacher_qa.php?teacher_id=$teacher_id");
    exit();
}

// Fetch existing record
$stmt = $conn->prepare("
    SELECT activity_profile_id, type_id, role
    FROM qa_activities_teachers
    WHERE id = ? AND teacher_id = ?
");
$stmt->bind_param("ii", $activity_id, $teacher_id);
$stmt->execute();
$result = $stmt->get_result();
$data = $result->fetch_assoc();
$stmt->close();

if (!$data) {
    die("Activity not found or unauthorized access.");
}

include 'header.php';
include 'navbar.php';
?>

<div class="container mt-5">
    <h3>Edit Assigned Activity</h3>
    <form method="POST" class="mt-4">
        <input type="hidden" name="update_activity" value="1">

        <div class="mb-3">
            <label class="form-label">Activity Profile</label>
            <select name="activity_profile_id" class="form-select" required>
                <option value="">-- Select Event --</option>
                <?php
                $profiles = $conn->query("SELECT activity_profile_id, title, event_date FROM qa_activity_profiles ORDER BY event_date DESC");
                while ($p = $profiles->fetch_assoc()):
                ?>
                    <option value="<?= $p['activity_profile_id'] ?>" <?= ($data['activity_profile_id'] == $p['activity_profile_id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($p['title']) ?> (<?= $p['event_date'] ?>)
                    </option>
                <?php endwhile; ?>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label">Activity Type</label>
            <select name="type_id" class="form-select" required>
                <option value="">-- Select Type --</option>
                <?php
                $types = $conn->query("SELECT type_id, type_name FROM qa_activity_types ORDER BY type_name");
                while ($t = $types->fetch_assoc()):
                ?>
                    <option value="<?= $t['type_id'] ?>" <?= ($data['type_id'] == $t['type_id']) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($t['type_name']) ?>
                    </option>
                <?php endwhile; ?>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label">Role</label>
            <select name="role" class="form-select" required>
                <option value="active" <?= ($data['role'] == 'active') ? 'selected' : '' ?>>Active</option>
                <option value="passive" <?= ($data['role'] == 'passive') ? 'selected' : '' ?>>Passive</option>
            </select>
        </div>

        <button type="submit" class="btn btn-primary">Update</button>
        <a href="view_teacher_qa.php?teacher_id=<?= $teacher_id ?>" class="btn btn-secondary">Cancel</a>
    </form>
</div>

<?php include 'footer.php'; ?>
