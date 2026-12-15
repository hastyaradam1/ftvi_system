<?php
session_start();
require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [3, 7])) {
    die("Unauthorized access");
}

$assignment_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

if ($assignment_id <= 0 || $teacher_id <= 0) {
    die("Invalid certificate request.");
}

// Fetch data
$stmt = $conn->prepare("
    SELECT 
        t.full_name AS teacher_name,
        qap.title, qap.event_date, qap.start_time, qap.end_time, qap.location, qap.academic_year,
        qat.type_name, qat.default_points,
        qat_t.role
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

if (!$data) {
    die("No certificate data found.");
}

// Format time
$time_range = substr($data['start_time'], 0, 5) . ' - ' . substr($data['end_time'], 0, 5);

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>QA Certificate</title>
    <style>
        body {
            margin: 0;
            padding: 0;
            font-family: Arial, sans-serif;
            background: #f5f5f5;
            text-align: center;
        }

        .certificate {
            position: relative;
            width: 1123px;
            height: 794px;
            margin: 40px auto;
            background: url('https://re.ftvi.edu.iq/background.JPG') no-repeat center center;
            background-size: cover;
            padding: 100px 100px 60px 100px;
            box-sizing: border-box;
            color: #000;
        }

        .certificate-content {
            width: 100%;
            height: 100%;
        }

        .certificate-content h1 {
            font-size: 32px;
            margin-bottom: 10px;
        }

        .certificate-content p {
            font-size: 18px;
            margin: 6px 0;
        }

        h2 {
            margin: 10px 0;
        }

        h3 {
            margin: 14px 0;
        }

        .logo {
            width: 80px;
            margin-bottom: 10px;
        }

        .bottom-section {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            margin-top: 50px;
        }

        .signature {
            width: 300px;
            margin-top: -100px;
        }

        .qr {
            width: 100px;
        }

        .note {
            font-size: 12px;
            color: #a00;
            margin-top: 10px;
        }

        @page {
            size: A4 landscape;
            margin: 0;
        }

        @media print {
            html, body {
                margin: 0;
                padding: 0;
                background: none;
                width: 1123px;
                height: 794px;
                overflow: hidden;
            }

            .certificate {
                box-shadow: none;
                margin: 0;
                page-break-inside: avoid;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            button, .note {
                display: none;
            }
        }
    </style>
</head>
<body>

    <div class="certificate">
        <div class="certificate-content">
            <!--img src="https://ftvi.edu.iq/images/FAM.PNG" alt="FTVI Logo" class="logo"-->
            <br><br><br><br><br><br><br><br>
            <h1>Certificate of Participation</h1>
            <p>This certifies that</p>
            <h2><?= htmlspecialchars($data['teacher_name']) ?></h2>
            <p>has successfully participated as a(n) <strong><?= ucfirst($data['role']) ?></strong> in the</p>
            <h3><?= htmlspecialchars($data['type_name']) ?>: <?= htmlspecialchars($data['title']) ?></h3>
            <p>held on <strong><?= $data['event_date'] ?></strong> at <strong><?= $data['location'] ?></strong></p>
            <!--p>from <strong><?= $time_range ?></strong>, within the <strong><?= $data['academic_year'] ?></strong> academic year.</p-->
            <p><strong>Points Awarded:</strong> <?= $data['default_points'] ?></p>

            <div class="bottom-section">
                <div>
                    <img src="https://re.ftvi.edu.iq/signitureShwan.png" alt="Signature" width="400px" class="signature">
                    <p>Directorate of Quality Assurance</p>
                </div>
            </div>
        </div>
    </div>

    <div class="note">
        ⚠️ If the background image doesn't appear when printing, make sure to enable “Print backgrounds” in your browser’s print settings.
    </div>

    <div style="text-align:center; margin-top:20px;">
        <button onclick="window.print()">🖨️ Print</button>
    </div>

</body>
</html>
