<?php
session_start();
require_once 'db_connection.php';
require_once 'phpqrcode/qrlib.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    die("Unauthorized access");
}

$guest_id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($guest_id <= 0) {
    die("Invalid certificate request.");
}

// Fetch guest data
$stmt = $conn->prepare("
    SELECT 
        g.guest_name AS full_name,
        g.place_working,
        g.email,
        g.scientifi_title,
        g.academic_rank,
        g.role,
        g.point,
        qap.title, 
        qap.event_date, 
        qap.start_time, 
        qap.end_time, 
        qap.location, 
        qap.academic_year,
        qat.type_name,
        qat.default_points
    FROM guest_qa g
    JOIN qa_activity_profiles qap ON g.activity_profile_id = qap.activity_profile_id
    LEFT JOIN qa_activity_types qat ON g.type_id = qat.type_id
    WHERE g.id = ?
");
$stmt->bind_param("i", $guest_id);
$stmt->execute();
$result = $stmt->get_result();
$data = $result->fetch_assoc();
$stmt->close();

if (!$data) {
    die("No certificate data found.");
}

// Format time
$time_range = substr($data['start_time'], 0, 5) . ' - ' . substr($data['end_time'], 0, 5);

// Generate QR code
$qr_content = "https://ftvi.edu.krd/re/verify_guest_certificate.php?id=$guest_id";
$qr_path = "qrcodes/guest_cert_$guest_id.png";
if (!is_dir('qrcodes')) mkdir('qrcodes', 0777, true);
QRcode::png($qr_content, $qr_path, QR_ECLEVEL_L, 3);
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
            margin-top: 30px;
        }

        .signature {
            width: 300px;
            margin-top: 0;
        }

        .qr {
            width: 100px;
        }

        .note {
            font-size: 12px;
            color: #a00;
            margin-top: 10px;
        }

        @media print {
            body {
                margin: 0;
                background: none;
            }

            .certificate {
                box-shadow: none;
                margin: 0 auto;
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
            <h1>Certificate of Attendance</h1>
            <p>Awarded to</p>
            <h2><?= htmlspecialchars($data['full_name']) ?></h2>
            <p style="font-size: 21px; line-height: 1.5;">In recognition of your participation in the 1st Scientific and Medical Forum, jointly organized by Fam Technical and Vocational Institute (FTVI) and the General Health Directorate of Raparin, which was held at the FTVI Activity Hall on 6 December 2026. Your presence and engagement contributed significantly to the success of this forum.</p>

            <div class="bottom-section">
                <div>
                    <img src="https://re.ftvi.edu.iq/signitureShwan.png" alt="Signature" width="400px" class="signature">
                    <p>Directorate of Scientific Affairs & Quality Assurance</p>
                </div>
                <!--div>
                    <img src="<?= $qr_path ?>" alt="QR Code" class="qr">
                    <p style="font-size:12px;">Scan to verify</p>
                </div-->
            </div>
        </div>
    </div>

    <div class="note">
        ⚠️ If the background image doesn't appear when printing, make sure to enable "Print backgrounds" in your browser's print settings.
    </div>

    <div style="text-align:center; margin-top:20px;">
        <button onclick="window.print()">🖨️ Print</button>
    </div>

</body>
</html>
