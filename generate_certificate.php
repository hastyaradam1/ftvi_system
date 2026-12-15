<?php

require_once 'db_connection.php';

require_once 'tcpdf/tcpdf.php';

require_once 'phpqrcode/qrlib.php';



$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;

$year = $_GET['year'] ?? '';



if ($teacher_id <= 0 || empty($year)) {

    die("Invalid parameters.");

}



// Fetch teacher name

$stmt = $conn->prepare("SELECT full_name FROM teachers WHERE teacher_id = ?");

$stmt->bind_param("i", $teacher_id);

$stmt->execute();

$stmt->bind_result($teacher_name);

$stmt->fetch();

$stmt->close();



// Fetch QA activities for the academic year

$stmt = $conn->prepare("

    SELECT qap.title, qap.event_date, qat.type_name, qat_t.point, qat_t.role

    FROM qa_activities_teachers qat_t

    JOIN qa_activity_profiles qap ON qat_t.activity_profile_id = qap.activity_profile_id

    JOIN qa_activity_types qat ON qat_t.type_id = qat.type_id

    WHERE qat_t.teacher_id = ? AND qap.academic_year = ?

    ORDER BY qap.event_date ASC

");

$stmt->bind_param("is", $teacher_id, $year);

$stmt->execute();

$result = $stmt->get_result();



// Prepare data

$activities = [];

$total_points = 0;

while ($row = $result->fetch_assoc()) {

    $activities[] = $row;

    $total_points += floatval($row['point']); // Both active/passive get full points

}

$stmt->close();



// Generate QR code

$qr_data = "Teacher: $teacher_name\nAcademic Year: $year\nPoints: $total_points\nVerified by FTVI QA Dept.";

$qr_path = 'qrcodes/qa_' . $teacher_id . '.png';

if (!file_exists('qrcodes'))
    mkdir('qrcodes', 0777, true);

QRcode::png($qr_data, $qr_path, QR_ECLEVEL_H, 3);



// Create PDF with professional scientific design

$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);

$pdf->SetCreator('FTVI Quality Assurance Department');

$pdf->SetAuthor('FTVI');

$pdf->SetTitle("Quality Assurance Certificate - $teacher_name");

$pdf->setPrintHeader(false);

$pdf->setPrintFooter(false);

$pdf->SetMargins(12, 15, 12);

$pdf->AddPage();



// Define colors for scientific design

$pdf->SetDrawColor(50, 50, 50);  // Dark gray for borders

$pdf->SetFillColor(245, 245, 245);  // Light gray for backgrounds

$pdf->SetTextColor(30, 30, 30);  // Dark text



// Draw decorative border frame

$pdf->SetLineWidth(0.5);

$pdf->Rect(10, 10, 190, 277, 'D');  // Outer border

$pdf->SetLineWidth(0.3);

$pdf->Rect(12, 12, 186, 273, 'D');  // Inner border



// Add logo at the top center

$logo_path = __DIR__ . '/assets/FAM.png';

$logo_y = 18;

if (file_exists($logo_path)) {

    $logo_width = 35;

    $logo_x = (210 - $logo_width) / 2;

    try {

        $pdf->Image($logo_path, $logo_x, $logo_y, $logo_width, '', 'ICO', '', 'T', false, 72, '', false, false, 0, false, false, false);

    } catch (Exception $e) {

        error_log("Logo loading error: " . $e->getMessage());

    }

    $pdf->SetY($logo_y + 32);

} else {

    $pdf->SetY(25);

}



// Draw decorative line under logo

$pdf->SetLineWidth(0.5);

$pdf->SetDrawColor(100, 100, 100);

$pdf->Line(30, $pdf->GetY() - 0.5, 180, $pdf->GetY() - 0.5);



// Main Title with scientific styling

$pdf->SetY($pdf->GetY() + 5);

$pdf->SetFont('helvetica', 'B', 22);

$pdf->SetTextColor(40, 40, 40);

$pdf->Cell(0, 12, 'QUALITY ASSURANCE CERTIFICATE', 0, 1, 'C', false, '', 0, false, 'T', 'M');



// Subtitle

$pdf->SetFont('helvetica', 'I', 10);

$pdf->SetTextColor(100, 100, 100);

$pdf->Cell(0, 6, 'Academic Excellence Recognition', 0, 1, 'C');



$pdf->Ln(8);



// Certificate text with professional formatting - name on same line

$pdf->SetX(20);

// Write "This is to certify that: " first

$pdf->SetFont('helvetica', '', 11);

$pdf->SetTextColor(30, 30, 30);

$pdf->Write(7, "This is to certify that: ", '', false, 'L', false, 0, false, false, 0, false, false);

// Immediately continue with the name using Write() which continues from current position

$pdf->SetFont('helvetica', 'B', 14);

$pdf->SetTextColor(50, 50, 150);

$pdf->Write(7, $teacher_name, '', false, 'L', true, 0, false, false, 0, false, false);



// Continue with the rest of the text

$pdf->SetX(20);

$pdf->SetFont('helvetica', '', 11);

$pdf->SetTextColor(30, 30, 30);

$pdf->MultiCell(170, 7, "has actively participated in Quality Assurance activities during the academic year $year, demonstrating commitment to professional development and institutional excellence.", 0, 'J', false, 1, '', '', true, 0, false, true, 0, 'T', false);



$pdf->Ln(8);



// Section header for activities table

$pdf->SetFont('helvetica', 'B', 12);

$pdf->SetTextColor(40, 40, 40);

$pdf->SetX(20);

$pdf->Cell(170, 8, 'Participated Activities:', 0, 1, 'L');

$pdf->Ln(3);



// Professional table with scientific styling

$pdf->SetFont('helvetica', '', 9);

$html = '<style>

    .table-header { background-color: #2c3e50; color: #ffffff; font-weight: bold; font-size: 10pt; padding: 6px; }

    .table-cell { padding: 5px; font-size: 9pt; border: 0.5px solid #cccccc; }

    .table-row-even { background-color: #f8f9fa; }

    .table-row-odd { background-color: #ffffff; }

    .total-row { background-color: #e8e8e8; font-weight: bold; }

</style>

<table border="0" cellpadding="0" cellspacing="0" style="width:100%; border-collapse:collapse; margin: 0 auto;">';



// Table header

$html .= '<tr>

    <th class="table-header" style="width:4%; text-align:center; vertical-align:middle;">#</th>

    <th class="table-header" style="width:50%; text-align:center; vertical-align:middle;">Activity Title</th>

    <th class="table-header" style="width:26%; text-align:center; vertical-align:middle;">Type</th>

    <th class="table-header" style="width:12%; text-align:center; vertical-align:middle;">Date</th>

    <th class="table-header" style="width:8%; text-align:center; vertical-align:middle;">Points</th>

</tr>';



// Table rows with alternating colors

foreach ($activities as $i => $act) {

    $row_class = ($i % 2 == 0) ? 'table-row-even' : 'table-row-odd';

    $html .= '<tr class="' . $row_class . '">

        <td class="table-cell" style="width:4%; text-align:center; vertical-align:middle;">' . ($i + 1) . '</td>

        <td class="table-cell" style="width:50%; text-align:center; vertical-align:middle;">' . htmlspecialchars($act['title']) . '</td>

        <td class="table-cell" style="width:26%; text-align:center; vertical-align:middle;">' . htmlspecialchars($act['type_name']) . '</td>

        <td class="table-cell" style="width:12%; text-align:center; vertical-align:middle;">' . $act['event_date'] . '</td>

        <td class="table-cell" style="width:8%; text-align:center; vertical-align:middle;">' . number_format($act['point'], 1) . '</td>

    </tr>';

}

// Total row

$html .= '<tr class="total-row">

    <td class="table-cell" colspan="4" style="text-align:right; vertical-align:middle; padding-right: 10px;"><strong>Total Points:</strong></td>

    <td class="table-cell" style="width:8%; text-align:center; vertical-align:middle;"><strong>' . number_format($total_points, 1) . '</strong></td>

</tr>';

$html .= '</table>';



$pdf->writeHTML($html, true, false, false, false, '');



// Add spacing before QR code section

$pdf->Ln(10);



// QR Code section with professional styling

// $qr_y = $pdf->GetY();

// $pdf->SetLineWidth(0.3);

// $pdf->SetDrawColor(200, 200, 200);

// $pdf->Rect(20, $qr_y, 75, 35, 'D');  // QR code boxt



// Add QR Code

// $pdf->Image($qr_path, 25, $qr_y + 2.5, 30, 30, 'PNG');



// QR Code label

// $pdf->SetFont('helvetica', 'I', 8);

// $pdf->SetTextColor(100, 100, 100);

// $pdf->SetXY(25, $qr_y + 33);

// $pdf->Cell(30, 4, 'Verification Code', 0, 0, 'C');



// Verification text on the right

// $pdf->SetXY(100, $qr_y + 5);

// $pdf->SetFont('helvetica', '', 9);

// $pdf->SetTextColor(30, 30, 30);

// $pdf->MultiCell(90, 5, "This certificate can be verified by scanning the QR code or contacting the Quality Assurance Department.", 0, 'L', false, 1, '', '', true, 0, false, true, 0, 'T', false);



// Footer section

$footer_y = 250;

$pdf->SetLineWidth(0.3);

$pdf->SetDrawColor(200, 200, 200);

$pdf->Line(20, $footer_y, 190, $footer_y);



$pdf->SetY($footer_y + 5);

$pdf->SetFont('helvetica', 'I', 8);

$pdf->SetTextColor(100, 100, 100);

$pdf->Cell(0, 5, 'Issued by: FTVI Quality Assurance Department', 0, 1, 'C');



$pdf->SetFont('helvetica', '', 8);

$pdf->SetTextColor(80, 80, 80);

$pdf->Cell(0, 5, 'Certificate ID: QA-' . $teacher_id . '-' . str_replace('-', '', $year), 0, 1, 'C');



// $pdf->SetFont('helvetica', 'I', 7);

// $pdf->SetTextColor(120, 120, 120);

// $pdf->Cell(0, 4, 'This is an official document. Unauthorized reproduction is prohibited.', 0, 1, 'C');



// Output PDF

$pdf->Output('qa_certificate_' . $teacher_id . '_' . str_replace('-', '', $year) . '.pdf', 'I');

?>