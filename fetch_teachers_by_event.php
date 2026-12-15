<?php
require_once 'db_connection.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['profile_id'])) {
    $profile_id = intval($_POST['profile_id']);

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
        echo '<li class="list-group-item text-center text-muted">No teachers found.</li>';
    } else {
        while ($row = $result->fetch_assoc()) {
            echo '<li class="list-group-item d-flex justify-content-between align-items-center">';
            echo htmlspecialchars($row['full_name']);
            echo '<span class="badge bg-' . ($row['role'] == 'active' ? 'success' : 'secondary') . '">' . ucfirst($row['role']) . '</span>';
            echo '</li>';
        }
    }
    $stmt->close();
}
?>
