<?php
require_once 'db_connection.php';

$profile_id = intval($_POST['profile_id'] ?? 0);
if ($profile_id <= 0) {
    echo "<div class='alert alert-warning'>Invalid event selected.</div>";
    exit;
}

$stmt = $conn->prepare("
    SELECT t.full_name, qat.role
    FROM qa_activities_teachers qat
    JOIN teachers t ON qat.teacher_id = t.teacher_id
    WHERE qat.activity_profile_id = ?
    ORDER BY t.full_name
");
$stmt->bind_param("i", $profile_id);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo "<div class='text-muted'>No participants found for this event.</div>";
} else {
    echo "<ul class='list-group'>";
    while ($row = $result->fetch_assoc()) {
        echo "<li class='list-group-item d-flex justify-content-between'>
                <span>" . htmlspecialchars($row['full_name']) . "</span>
                <span class='badge bg-" . ($row['role'] == 'active' ? 'success' : 'secondary') . "'>" . ucfirst($row['role']) . "</span>
              </li>";
    }
    echo "</ul>";
}
$stmt->close();
