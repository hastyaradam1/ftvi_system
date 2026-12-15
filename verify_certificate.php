<?php
require_once 'db_connection.php';

// Sanitize and validate input
$assignment_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

if ($assignment_id <= 0 || $teacher_id <= 0) {
    die("<div style='color:red; text-align:center; margin-top:50px;'>Invalid verification link.</div>");
}

// Prepare secure query
$stmt = $conn->prepare("
    SELECT 
        t.full_name AS teacher_name,
        qap.title, qap.event_date, qap.start_time, qap.end_time, qap.location, qap.academic_year,
        qat.type_name, qat_t.role
    FROM qa_activities_teachers qat_t
    JOIN teachers t ON qat_t.teacher_id = t.teacher_id
    JOIN qa_activity_profiles qap ON qat_t.activity_profile_id = qap.activity_profile_id
    JOIN qa_activity_types qat ON qat_t.type_id = qat.type_id
    WHERE qat_t.id = ? AND qat_t.teacher_id = ?
");
$stmt->bind_param("ii", $assignment_id, $teacher_id);
$stmt->execute();
$result = $stmt->get_result();
$data = $result->fetch_assoc();
$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Certificate Verification</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            padding: 40px;
            text-align: center;
            background-color: #f9f9f9;
        }
        .card {
            background-color: white;
            padding: 40px;
            max-width: 700px;
            margin: auto;
            box-shadow: 0 0 15px rgba(0,0,0,0.1);
            border-radius: 12px;
        }
        h1 {
            color: #007bff;
        }
        p {
            font-size: 18px;
            margin: 8px 0;
        }
        .fail {
            color: red;
        }
    </style>
</head>
<body>
    <div class="card">
        <img src="https://ftvi.edu.krd/images/FAM.PNG" alt="FTVI Logo" width="100" style="margin-bottom: 20px;">
        <h1>Certificate Verification</h1>

        <?php if ($data): ?>
            <p><strong>Verified Certificate</strong></p>
            <p><strong>Name:</strong> <?= htmlspecialchars($data['teacher_name']) ?></p>
            <!--p><strong>Role:</strong> <?= ucfirst($data['role']) ?></p-->
            <p><strong>Event:</strong> <?= htmlspecialchars($data['type_name']) ?> — <?= htmlspecialchars($data['title']) ?></p>
            <p><strong>Date:</strong> <?= htmlspecialchars($data['event_date']) ?> | <strong>Location:</strong> <?= htmlspecialchars($data['location']) ?></p>
            <p><strong>Academic Year:</strong> <?= htmlspecialchars($data['academic_year']) ?></p>
        <?php else: ?>
            <p class="fail">❌ Certificate not found or details are incorrect.</p>
        <?php endif; ?>
    </div>
</body>
</html>
