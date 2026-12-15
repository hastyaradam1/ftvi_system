<?php

require_once 'db_connection.php';
require_once 'tcpdf/tcpdf.php';

$teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;
$year = $_GET['year'] ?? '';
$student_feedback = isset($_GET['student_feedback']) ? floatval($_GET['student_feedback']) : 0.0;
$teacher_portfolio = isset($_GET['teacher_portfolio']) ? floatval($_GET['teacher_portfolio']) : 0.0;
$cad = isset($_GET['cad']) ? floatval($_GET['cad']) : 0.0;
$is_official = isset($_GET['is_official']) ? intval($_GET['is_official']) : 1;
$department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;

$department_name = '';
if ($department_id > 0) {
    $dept_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
    if ($dept_stmt) {
        $dept_stmt->bind_param("i", $department_id);
        $dept_stmt->execute();
        $dept_stmt->bind_result($department_name);
        $dept_stmt->fetch();
        $dept_stmt->close();
    }
}

if ($teacher_id <= 0 || empty($year)) {
    die("Invalid parameters.");
}

// Fetch teacher details and credentials
$stmt = $conn->prepare("SELECT full_name, academic_title FROM teachers WHERE teacher_id = ?");
$stmt->bind_param("i", $teacher_id);
$stmt->execute();
$stmt->bind_result($teacher_name, $academic_title);
if (!$stmt->fetch()) {
    $stmt->close();
    die("Teacher not found.");
}
$stmt->close();

// Determine Scientific Title - use stored academic_title if set
$scientific_title = !empty($academic_title) ? $academic_title : 'Assistant Lecturer';

// Create new PDF document in Landscape (L), A4 format
$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);

// Set document information
$pdf->SetCreator('FAM TVI Quality Assurance');
$pdf->SetAuthor('FAM Technical and Vocational Institute');
$pdf->SetTitle("QA Certificate - " . $teacher_name);

// Remove default header/footer
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);

// Set margins to 0 to enable absolute placement
$pdf->SetMargins(0, 0, 0);
$pdf->SetAutoPageBreak(false, 0);

// Add page
$pdf->AddPage();

// Draw background image covering the entire page based on official/not official status
$bg_image = ($is_official === 1) ? 'QA_Certificate_official.jpg' : 'QA_Certificate_not_official.jpg';
if (!file_exists($bg_image)) {
    $bg_image = 'QA_Certificate.png';
}

if (file_exists($bg_image)) {
    $pdf->Image($bg_image, 0, 0, 297, 210, '', '', '', false, 300, '', false, false, 0);
} else {
    // Fallback if background image is missing
    $pdf->SetFillColor(240, 240, 250);
    $pdf->Rect(0, 0, 297, 210, 'F');
    $pdf->SetTextColor(255, 0, 0);
    $pdf->SetFont('helvetica', 'B', 16);
    $pdf->Text(20, 20, "Background image " . $bg_image . " not found.");
}

// Define text color (Dark Blue matching the header/border theme)
$text_color_dark = [29, 35, 92]; // RGB
$pdf->SetTextColor($text_color_dark[0], $text_color_dark[1], $text_color_dark[2]);

// 1. Selected Academic Year (Position 1)
$pdf->SetFont('helvetica', 'B', 18);
$pdf->SetXY(158, 93.5);
$pdf->Cell(50, 10, $year, 0, 0, 'L');

// 2. Teacher Name (Position 2)
$pdf->SetFont('helvetica', 'B', 17);
$pdf->SetXY(53, 112.5);
$pdf->Cell(150, 10, $teacher_name, 0, 0, 'L');

// 3. Scientific Title (Position 3)
$pdf->SetFont('helvetica', 'B', 17);
$pdf->SetXY(75, 120.3);
$pdf->Cell(150, 10, $scientific_title, 0, 0, 'L');

// 3b. Department (Position 3b)
$pdf->SetFont('helvetica', 'B', 17);
$pdf->SetXY(71, 128);
$pdf->Cell(150, 10, $department_name, 0, 0, 'L');

// Define color for evaluation scores (Dark Blue / Purple matching table header)
$score_color = [44, 30, 80]; // RGB
$pdf->SetTextColor($score_color[0], $score_color[1], $score_color[2]);
$pdf->SetFont('helvetica', 'B', 18);

// Determine Student Feedback letter grade
$feedback_letter = '';
if ($student_feedback >= 1.0 && $student_feedback < 1.5) {
    $feedback_letter = 'D';
} elseif ($student_feedback >= 1.5 && $student_feedback < 2.0) {
    $feedback_letter = 'C';
} elseif ($student_feedback >= 2.0 && $student_feedback < 2.5) {
    $feedback_letter = 'B';
} elseif ($student_feedback >= 2.5 && $student_feedback < 4.5) {
    $feedback_letter = 'A';
} elseif ($student_feedback >= 4.5 && $student_feedback <= 5.0) {
    $feedback_letter = 'A+';
}

$feedback_display = number_format($student_feedback, 2);
if ($feedback_letter !== '') {
    $feedback_display .= ' (' . $feedback_letter . ')';
}

// 4. Student Feedback (Position 4)
$pdf->SetXY(32, 152.3);
$pdf->Cell(78, 14, $feedback_display, 0, 0, 'C');

// Determine Teacher Portfolio letter grade
$portfolio_letter = '';
if ($teacher_portfolio >= 0.0 && $teacher_portfolio < 2.0) {
    $portfolio_letter = 'D';
} elseif ($teacher_portfolio >= 2.0 && $teacher_portfolio < 3.5) {
    $portfolio_letter = 'C';
} elseif ($teacher_portfolio >= 3.5 && $teacher_portfolio < 4.5) {
    $portfolio_letter = 'B';
} elseif ($teacher_portfolio >= 4.5 && $teacher_portfolio <= 5.0) {
    $portfolio_letter = 'A';
}

$portfolio_display = number_format($teacher_portfolio, 2);
if ($portfolio_letter !== '') {
    $portfolio_display .= ' (' . $portfolio_letter . ')';
}

// 5. Teacher Portfolio (Position 5)
$pdf->SetXY(110, 152.3);
$pdf->Cell(78, 14, $portfolio_display, 0, 0, 'C');

// Determine CAD letter grade based on Scientific Title
$cad_letter = '';
if ($scientific_title === 'Assistant Lecturer') {
    if ($cad >= 0.0 && $cad < 6.0) {
        $cad_letter = 'E';
    } elseif ($cad >= 6.0 && $cad < 11.0) {
        $cad_letter = 'D';
    } elseif ($cad >= 11.0 && $cad < 18.0) {
        $cad_letter = 'C';
    } elseif ($cad >= 18.0 && $cad < 25.0) {
        $cad_letter = 'B';
    } elseif ($cad >= 25.0 && $cad < 45.0) {
        $cad_letter = 'A';
    } elseif ($cad >= 45.0) {
        $cad_letter = 'A+';
    }
} elseif ($scientific_title === 'Lecturer') {
    if ($cad >= 0.0 && $cad < 6.0) {
        $cad_letter = 'E';
    } elseif ($cad >= 6.0 && $cad < 17.0) {
        $cad_letter = 'D';
    } elseif ($cad >= 17.0 && $cad < 24.0) {
        $cad_letter = 'C';
    } elseif ($cad >= 24.0 && $cad < 35.0) {
        $cad_letter = 'B';
    } elseif ($cad >= 35.0 && $cad < 55.0) {
        $cad_letter = 'A';
    } elseif ($cad >= 55.0) {
        $cad_letter = 'A+';
    }
} elseif ($scientific_title === 'Assistant Professor') {
    if ($cad >= 0.0 && $cad < 6.0) {
        $cad_letter = 'E';
    } elseif ($cad >= 6.0 && $cad < 20.0) {
        $cad_letter = 'D';
    } elseif ($cad >= 20.0 && $cad < 35.0) {
        $cad_letter = 'C';
    } elseif ($cad >= 35.0 && $cad < 50.0) {
        $cad_letter = 'B';
    } elseif ($cad >= 50.0 && $cad < 70.0) {
        $cad_letter = 'A';
    } elseif ($cad >= 70.0) {
        $cad_letter = 'A+';
    }
} elseif ($scientific_title === 'Professor') {
    if ($cad >= 0.0 && $cad < 6.0) {
        $cad_letter = 'E';
    } elseif ($cad >= 6.0 && $cad < 20.0) {
        $cad_letter = 'D';
    } elseif ($cad >= 20.0 && $cad < 45.0) {
        $cad_letter = 'C';
    } elseif ($cad >= 45.0 && $cad < 60.0) {
        $cad_letter = 'B';
    } elseif ($cad >= 60.0 && $cad < 80.0) {
        $cad_letter = 'A';
    } elseif ($cad >= 80.0) {
        $cad_letter = 'A+';
    }
}

$cad_display = number_format($cad, 2);
if ($cad_letter !== '') {
    $cad_display .= ' (' . $cad_letter . ')';
}

// 6. CAD (Position 6)
$pdf->SetXY(188, 152.3);
$pdf->Cell(78, 14, $cad_display, 0, 0, 'C');

// Add Shwan's signature above the "Director of Quality Assurance and Scientific Affairs" text
if ($is_official !== 1) {
    $signature_path = 'signitureShwan.png';
    if (file_exists($signature_path)) {
        $pdf->Image($signature_path, 35, 155, 120, '', 'PNG', '', 'T', false, 300, '', false, false, 0);
    }
}

// Add "Dean of FTVI" on the bottom right (only when official)
if ($is_official === 1) {
    $pdf->SetFont('helvetica', 'B', 13);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetXY(170, 176);
    $pdf->Cell(75, 8, 'Dean of FTVI', 0, 0, 'R');
}

// Output PDF in browser inline format
$pdf->Output('qa_certificate_' . $teacher_id . '_' . str_replace('-', '', $year) . '.pdf', 'I');

