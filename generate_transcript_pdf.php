<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Check if the user is logged in and has role 1
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection and composer autoloader
include 'db_connection.php';
require_once __DIR__ . '/vendor/autoload.php';

// Auto-create transcript_documents table if it doesn't exist (e.g. on production / other database environments)
$conn->query("
    CREATE TABLE IF NOT EXISTS transcript_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        doc_number VARCHAR(100) NOT NULL,
        degree_type VARCHAR(50) NOT NULL DEFAULT 'technical',
        generated_by INT NOT NULL,
        generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(student_id),
        FOREIGN KEY (generated_by) REFERENCES users(user_id)
    )
");

$student_id = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;

if ($student_id == 0) {
    die("Invalid student ID.");
}

// Retrieve doc_number and degree_type from GET param
$doc_number = isset($_GET['doc_number']) ? trim($_GET['doc_number']) : '';
$degree_type = isset($_GET['degree_type']) ? trim($_GET['degree_type']) : 'technical';
if (!in_array($degree_type, ['technical', 'vocational'], true)) {
    $degree_type = 'technical';
}

$degree_title_text = ($degree_type === 'vocational') ? 'Vocational Diploma degree' : 'Technical Diploma degree';

// Ensure degree_type column exists in database
$col_check = $conn->query("SHOW COLUMNS FROM transcript_documents LIKE 'degree_type'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE transcript_documents ADD COLUMN degree_type VARCHAR(50) NOT NULL DEFAULT 'technical' AFTER doc_number");
}

// If empty, look up the last one saved for this student
if (empty($doc_number)) {
    $doc_stmt = $conn->prepare("SELECT doc_number, degree_type FROM transcript_documents WHERE student_id = ? ORDER BY generated_at DESC LIMIT 1");
    if ($doc_stmt) {
        $doc_stmt->bind_param("i", $student_id);
        $doc_stmt->execute();
        $doc_stmt->bind_result($last_doc_number, $last_degree_type);
        if ($doc_stmt->fetch()) {
            $doc_number = $last_doc_number;
            if (!empty($last_degree_type)) {
                $degree_type = $last_degree_type;
                $degree_title_text = ($degree_type === 'vocational') ? 'Vocational Diploma degree' : 'Technical Diploma degree';
            }
        }
        $doc_stmt->close();
    }
}

// Fallback if still empty
if (empty($doc_number)) {
    $doc_number = '1';
} else {
    // If we have a non-empty doc_number and it's passed via GET, record it in history (if new)
    if (isset($_GET['doc_number']) && !empty($_GET['doc_number'])) {
        $last_rec = '';
        $check_stmt = $conn->prepare("SELECT doc_number FROM transcript_documents WHERE student_id = ? ORDER BY generated_at DESC LIMIT 1");
        if ($check_stmt) {
            $check_stmt->bind_param("i", $student_id);
            $check_stmt->execute();
            $check_stmt->bind_result($last_rec);
            $check_stmt->fetch();
            $check_stmt->close();
        }

        if ($last_rec !== $doc_number) {
            $insert_stmt = $conn->prepare("INSERT INTO transcript_documents (student_id, doc_number, degree_type, generated_by) VALUES (?, ?, ?, ?)");
            if ($insert_stmt) {
                $user_id = $_SESSION['user_id'];
                $insert_stmt->bind_param("issi", $student_id, $doc_number, $degree_type, $user_id);
                $insert_stmt->execute();
                $insert_stmt->close();
            }
        }
    }
}

// Fetch student info
$stmt = $conn->prepare("
    SELECT s.*, d.department_name
    FROM students s
    LEFT JOIN department d ON s.department_id = d.department_id
    WHERE s.student_id = ?
");
$stmt->bind_param("i", $student_id);
$stmt->execute();
$student_result = $stmt->get_result();
$student = $student_result->fetch_assoc();
$stmt->close();

if (!$student) {
    die("Student not found.");
}

// Fetch settings for signatures
$settings_query = "SELECT dean_name, dean_title, registrar_name, registrar_title FROM settings LIMIT 1";
$settings_result = $conn->query($settings_query);
$settings = $settings_result ? $settings_result->fetch_assoc() : null;

$dean_name = $settings['dean_name'] ?? '';
$dean_title = $settings['dean_title'] ?? 'Dean';
$registrar_name = $settings['registrar_name'] ?? '';
$registrar_title = $settings['registrar_title'] ?? 'General Registrar';

// Fetch Head of Department name from the student's department
$hod_name = '';
$hod_title = 'Head of Department';
if (!empty($student['department_id'])) {
    $hod_query = "
        SELECT t.full_name
        FROM department d
        LEFT JOIN teachers t ON d.head_user_id = t.user_id
        WHERE d.department_id = ?
    ";
    $hod_stmt = $conn->prepare($hod_query);
    if ($hod_stmt) {
        $hod_stmt->bind_param("i", $student['department_id']);
        $hod_stmt->execute();
        $hod_stmt->bind_result($hod_name);
        $hod_stmt->fetch();
        $hod_stmt->close();
    }
}

$query = "
    SELECT c.course_id, c.course_name, c.ects, c.year, c.semester, c.total_hours,
           SUM(CASE WHEN gc.category_name IN ('Midterm','Daily Activities','Midterm Exam') THEN g.grade ELSE 0 END) AS prefinal_1,
           SUM(CASE WHEN gc.category_name IN ('Midterm2','Daily Activities2') THEN g.grade ELSE 0 END) AS prefinal_2,
           MAX(CASE WHEN gc.category_name IN ('Final') THEN g.grade ELSE NULL END) AS final_1,
           MAX(CASE WHEN gc.category_name IN ('Final Exam 2nd Attempt') THEN g.grade ELSE NULL END) AS final_2,
           MAX(CASE WHEN gc.category_name IN ('Final Exam 3rd Attempt') THEN g.grade ELSE NULL END) AS final_3,
           MAX(CASE WHEN gc.category_name IN ('Final Exam 4th Attempt') THEN g.grade ELSE NULL END) AS final_4
    FROM courses c
    JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
    JOIN grade_categories gc ON g.category_id = gc.category_id
    GROUP BY c.course_id
    ORDER BY c.year ASC, c.ects DESC
";

$stmt = $conn->prepare($query);
$stmt->bind_param("i", $student_id);
$stmt->execute();
$result = $stmt->get_result();

$courses_by_year = [];
$total_weighted_score = 0;
$total_ects = 0;

while ($row = $result->fetch_assoc()) {
    $prefinal_1 = (float) $row['prefinal_1'];
    $prefinal_2 = (float) $row['prefinal_2'];
    $active_prefinal_3_4 = ($prefinal_2 > 0) ? $prefinal_2 : $prefinal_1;

    $final_1 = $row['final_1'] !== null ? (float) $row['final_1'] : 0;
    $total_1 = $prefinal_1 + $final_1;

    $total_2 = 0;
    if ($row['final_2'] !== null) {
        $total_2 = $prefinal_1 + (float) $row['final_2'];
    }

    $total_3 = 0;
    if ($row['final_3'] !== null) {
        $total_3 = $active_prefinal_3_4 + (float) $row['final_3'];
    }

    $total_4 = 0;
    if ($row['final_4'] !== null) {
        $total_4 = $active_prefinal_3_4 + (float) $row['final_4'];
    }

    $final_mark = max($total_1, $total_2, $total_3, $total_4);

    // Identify which trial gave the max score
    $trial = 1;
    if ($final_mark == $total_4 && $row['final_4'] !== null) {
        $trial = 4;
    } else if ($final_mark == $total_3 && $row['final_3'] !== null) {
        $trial = 3;
    } else if ($final_mark == $total_2 && $row['final_2'] !== null) {
        $trial = 2;
    }

    // Determine conditional pass (48/49 acts as pass -> 50)
    $is_conditional = false;
    if ($final_mark == 48 || $final_mark == 49) {
        $final_mark = 50;
        $is_conditional = true;
    }

    $final_mark = round($final_mark);

    $row['final_mark'] = $final_mark;
    $row['grade_letter'] = convertToGrade($final_mark);
    $row['trial'] = $trial;
    $row['is_conditional'] = $is_conditional;

    $year = $row['year'];
    $semester = $row['semester'];
    $courses_by_year[$year][$semester][] = $row;

    $total_weighted_score += ($final_mark * $row['ects']);
    $total_ects += $row['ects'];
}
$stmt->close();

$overall_average = ($total_ects > 0) ? round($total_weighted_score / $total_ects, 2) : 0;
$overall_standard = convertToGrade($overall_average);

// Rank calculation among true graduates (students who passed all courses and/or have status 'graduated')
$rank_ordinal = "N/A";
$total_graduates = 0;
$department_id = (int) $student['department_id'];
$student_year = $student['year'];

// Identify the highest trial required by the student across all courses
$student_highest_trial = 1;
foreach ($courses_by_year as $yr => $sems) {
    foreach ($sems as $sem => $courses) {
        foreach ($courses as $c) {
            if ($c['trial'] > $student_highest_trial) {
                $student_highest_trial = $c['trial'];
            }
        }
    }
}
$trial_words = [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth'];
$student_trial_text = ($trial_words[$student_highest_trial] ?? 'First') . ' trial';

// Query all students in this department and year
$dept_students_stmt = $conn->prepare("SELECT student_id, full_name, status FROM students WHERE department_id = ? AND year = ?");
if ($dept_students_stmt) {
    $dept_students_stmt->bind_param("is", $department_id, $student_year);
    $dept_students_stmt->execute();
    $all_dept_students = $dept_students_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $dept_students_stmt->close();

    $graduates_ranking = [];

    foreach ($all_dept_students as $st) {
        $sid = (int) $st['student_id'];

        $gstmt = $conn->prepare("
            SELECT c.course_id, c.ects,
                   SUM(CASE WHEN gc.category_name IN ('Midterm','Daily Activities','Midterm Exam') THEN g.grade ELSE 0 END) AS prefinal_1,
                   SUM(CASE WHEN gc.category_name IN ('Midterm2','Daily Activities2') THEN g.grade ELSE 0 END) AS prefinal_2,
                   MAX(CASE WHEN gc.category_name IN ('Final') THEN g.grade ELSE NULL END) AS final_1,
                   MAX(CASE WHEN gc.category_name IN ('Final Exam 2nd Attempt') THEN g.grade ELSE NULL END) AS final_2,
                   MAX(CASE WHEN gc.category_name IN ('Final Exam 3rd Attempt') THEN g.grade ELSE NULL END) AS final_3,
                   MAX(CASE WHEN gc.category_name IN ('Final Exam 4th Attempt') THEN g.grade ELSE NULL END) AS final_4
            FROM courses c
            JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE c.department_id = ?
            GROUP BY c.course_id
        ");

        if ($gstmt) {
            $gstmt->bind_param("ii", $sid, $department_id);
            $gstmt->execute();
            $gres = $gstmt->get_result();

            $failed_courses = 0;
            $course_count = 0;
            $total_weighted = 0;
            $total_ects_st = 0;

            while ($r = $gres->fetch_assoc()) {
                $course_count++;
                $p1 = (float) $r['prefinal_1'];
                $p2 = (float) $r['prefinal_2'];
                $p3 = ($p2 > 0) ? $p2 : $p1;

                $f1 = $r['final_1'] !== null ? (float) $r['final_1'] : 0;
                $t1 = $p1 + $f1;
                $t2 = ($r['final_2'] !== null) ? $p1 + (float) $r['final_2'] : 0;
                $t3 = ($r['final_3'] !== null) ? $p3 + (float) $r['final_3'] : 0;
                $t4 = ($r['final_4'] !== null) ? $p3 + (float) $r['final_4'] : 0;

                $final_mark = max($t1, $t2, $t3, $t4);
                if ($final_mark == 48 || $final_mark == 49) {
                    $final_mark = 50;
                }
                $final_mark = round($final_mark);

                if ($final_mark < 50) {
                    $failed_courses++;
                }

                $ects = (float) $r['ects'];
                $total_weighted += ($final_mark * $ects);
                $total_ects_st += $ects;
            }
            $gstmt->close();

            // A student is considered a graduate if status == 'graduated' OR (has completed courses and 0 failed courses)
            $is_graduate = ($st['status'] === 'graduated') || ($course_count > 0 && $failed_courses === 0);

            if ($is_graduate) {
                $avg = ($total_ects_st > 0) ? round($total_weighted / $total_ects_st, 2) : 0;
                $graduates_ranking[] = [
                    'student_id' => $sid,
                    'avg' => $avg
                ];
            }
        }
    }

    usort($graduates_ranking, function ($a, $b) {
        return $b['avg'] <=> $a['avg'];
    });

    $total_graduates = count($graduates_ranking);
    foreach ($graduates_ranking as $index => $r) {
        if ($r['student_id'] == $student_id) {
            $rank = $index + 1;
            $rank_ordinal = numberToOrdinal($rank);
            break;
        }
    }
}

function numberToWords($num)
{
    $num = (int) $num;
    $ones = array(
        0 => 'Zero',
        1 => 'One',
        2 => 'Two',
        3 => 'Three',
        4 => 'Four',
        5 => 'Five',
        6 => 'Six',
        7 => 'Seven',
        8 => 'Eight',
        9 => 'Nine',
        10 => 'Ten',
        11 => 'Eleven',
        12 => 'Twelve',
        13 => 'Thirteen',
        14 => 'Fourteen',
        15 => 'Fifteen',
        16 => 'Sixteen',
        17 => 'Seventeen',
        18 => 'Eighteen',
        19 => 'Nineteen'
    );
    $tens = array(
        2 => 'Twenty',
        3 => 'Thirty',
        4 => 'Forty',
        5 => 'Fifty',
        6 => 'Sixty',
        7 => 'Seventy',
        8 => 'Eighty',
        9 => 'Ninety'
    );

    if ($num < 20) {
        return $ones[$num];
    } elseif ($num < 100) {
        $t = floor($num / 10);
        $rem = $num % 10;
        return $tens[$t] . ($rem > 0 ? ' ' . $ones[$rem] : '');
    } elseif ($num == 100) {
        return 'One Hundred';
    }

    return strval($num);
}

function numberToOrdinal($num, $superscript = true)
{
    $suffix = 'th';
    if (!in_array(($num % 100), array(11, 12, 13))) {
        switch ($num % 10) {
            case 1:
                $suffix = 'st';
                break;
            case 2:
                $suffix = 'nd';
                break;
            case 3:
                $suffix = 'rd';
                break;
        }
    }
    return $superscript ? $num . '<sup>' . $suffix . '</sup>' : $num . $suffix;
}

function convertToGrade($score)
{
    if ($score >= 95)
        return "A+";
    if ($score >= 90)
        return "A";
    if ($score >= 85)
        return "B+";
    if ($score >= 80)
        return "B";
    if ($score >= 75)
        return "C+";
    if ($score >= 70)
        return "C";
    if ($score >= 65)
        return "D+";
    if ($score >= 60)
        return "D";
    if ($score >= 55)
        return "E+";
    if ($score >= 50)
        return "E";
    return "F";
}

// Student details
$name = mb_strtoupper($student['full_name']);
$years = array_keys($courses_by_year);
$years_text = "(2018-2023)";
if (count($years) > 0) {
    $first_year = explode('-', $years[0])[0];
    $last_year = end($years);
    $last_year_parts = explode('-', $last_year);
    $last_year = count($last_year_parts) > 1 ? $last_year_parts[1] : $last_year;
    $years_text = "($first_year-$last_year)";
}
$dept = $student['department_name'] ?? "Dentistry";

$title = "Mr.";
$pronoun = "His";
$pronoun_lower = "his";
if (isset($student['gender']) && strcasecmp($student['gender'], 'Female') === 0) {
    $title = "Ms.";
    $pronoun = "Her";
    $pronoun_lower = "her";
}

// Setup mPDF
$defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
$fontDirs = $defaultConfig['fontDir'];

$defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
$fontData = $defaultFontConfig['fontdata'];

$mpdf = new \Mpdf\Mpdf([
    'mode' => 'utf-8',
    'format' => 'A4',
    'margin_left' => 10,
    'margin_right' => 10,
    'margin_top' => 6,
    'margin_bottom' => 20,
    'margin_header' => 0,
    'margin_footer' => 4,
    'fontDir' => array_merge($fontDirs, [
        __DIR__ . '/assets',
        __DIR__,
        'C:/Windows/Fonts',
    ]),
    'fontdata' => $fontData + [
        'unikurdjino' => [
            'R' => 'UnikurdJino.ttf',
            'B' => 'UnikurdJino.ttf',
            'I' => 'UnikurdJino.ttf',
            'BI' => 'UnikurdJino.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ],
        'unikurd' => [
            'R' => 'UnikurdJino.ttf',
            'B' => 'UnikurdJino.ttf',
            'I' => 'UnikurdJino.ttf',
            'BI' => 'UnikurdJino.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ],
        'k24' => [
            'R' => 'K24KurdishBold-Bold.ttf',
            'B' => 'K24KurdishBold-Bold.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ],
        'calibri' => [
            'R' => 'calibri.ttf',
            'B' => 'calibrib.ttf',
            'I' => 'calibrii.ttf',
            'BI' => 'calibriz.ttf',
            'useOTL' => 0xFF,
            'useKashida' => 75,
        ],

    ],
    'default_font' => 'times',
    'autoScriptToLang' => false,
    'autoLangToFont' => false,
]);

$mpdf->SetTitle('Transcript - ' . $name);
$mpdf->SetAuthor('Fam Technical and Vocational Institute');

// Logo files & watermark setup
$headerLogoFile = __DIR__ . '/assets/FAM_optimized.png';
if (!file_exists($headerLogoFile)) {
    $headerLogoFile = __DIR__ . '/assets/FAM.png';
}

$watermarkFile = __DIR__ . '/assets/FAM.jpg';
if (!file_exists($watermarkFile)) {
    $watermarkFile = __DIR__ . '/assets/FAM.png';
}

if (file_exists($watermarkFile)) {
    $mpdf->SetWatermarkImage($watermarkFile, 0.16, [145, 145], 'P');
    $mpdf->watermarkImgBehind = true;
    $mpdf->showWatermarkImage = true;
}

$logoHtml = file_exists($headerLogoFile) ? '<img src="' . htmlspecialchars($headerLogoFile) . '" style="width: 38mm; max-height: 40mm;" />' : '';

// Build HTML content
$html = '
<style>
    body {
        font-family: "Times New Roman", Times, serif;
        color: #000;
        line-height: 1.25;
    }
    .header-outer {
        border: 1.6px solid #232323;
        border-radius: 5px;
        padding: 1.5px;
        margin-bottom: 2px;
    }
    .header-inner {
        border: 0.8px solid #232323;
        border-radius: 3.5px;
        padding: 4px 6px;
    }
    .header-table {
        width: 100%;
        border-collapse: collapse;
        border: none;
    }
    .header-table td {
        border: none;
        padding: 0;
        vertical-align: middle;
    }
    .eng-header {
        width: 38%;
        text-align: center;
        font-family: Arial, Helvetica, sans-serif;
        font-weight: bold;
        font-size: 9.2pt;
        color: #0a0a0a;
        line-height: 1.25;
    }
    .logo-header {
        width: 24%;
        text-align: center;
    }
    .kurd-header {
        width: 38%;
        text-align: center;
        font-family: "Calibri", "Calibri Body", dejavusans, sans-serif;
        font-weight: bold;
        font-size: 10pt;
        color: #0a0a0a;
        line-height: 1.4;
    }
    .maroon-strip {
        width: 100%;
        height: 3.5mm;
        background-color: #731a28;
        margin-top: 2px;
        margin-bottom: 2.5px;
    }
    .ref-outer {
        border: 1.5px solid #232323;
        border-radius: 4px;
        padding: 1px;
        margin-bottom: 4px;
    }
    .ref-inner {
        border: 0.8px solid #232323;
        border-radius: 3px;
        padding: 2px 10px;
    }
    .ref-table {
        width: 100%;
        border: none;
        border-collapse: collapse;
    }
    .ref-table td {
        border: none;
        padding: 0;
        font-family: Arial, Helvetica, sans-serif;
        font-weight: bold;
        font-size: 9.5pt;
        color: #000;
    }
    .concern-title {
        text-align: center;
        font-family: "Times New Roman", Times, serif;
        font-weight: bold;
        text-decoration: underline;
        font-size: 13pt;
        margin-top: 6px;
        margin-bottom: 12px;
        padding-bottom: 4px;
    }
    .intro-paragraph {
        text-align: justify;
        font-family: "Times New Roman", Times, serif;
        font-size: 10.5pt;
        line-height: 1.35;
        margin-top: 6px;
        margin-bottom: 8px;
    }
    .year-heading {
        text-align: center;
        font-family: "Times New Roman", Times, serif;
        font-weight: bold;
        font-size: 13.5pt;
        margin-top: 4px;
        margin-bottom: 4px;
    }
    table.transcript-table {
        width: 100%;
        border-collapse: collapse;
        font-family: "Times New Roman", Times, serif;
        font-size: 9.5pt;
        text-align: center;
        margin-bottom: 8px;
    }
    table.transcript-table th, table.transcript-table td {
        border: 1px solid #000;
        padding: 3px 4px;
    }
    table.transcript-table th {
        background-color: #f9f9f9;
        font-weight: bold;
        vertical-align: middle;
    }
    .semester-header {
        background-color: #eaeaea;
        font-weight: bold;
        text-align: center !important;
    }
    .result-row {
        background-color: #f9f9f9;
        font-weight: normal;
        text-align: center !important;
    }
    .notes-title {
        font-family: "Times New Roman", Times, serif;
        font-weight: bold;
        text-decoration: underline;
        font-size: 12pt;
        margin-top: 18px;
        margin-bottom: 4px;
        padding-top: 2px;
    }
    .notes-list {
        font-family: "Times New Roman", Times, serif;
        font-size: 12pt;
        line-height: 1.5;
        margin-top: 0;
        padding-left: 20px;
    }
    .signature-table {
        width: 100%;
        border-collapse: collapse;
        border: none;
        text-align: center;
        font-family: "Times New Roman", Times, serif;
        font-size: 10pt;
        margin-top: 75px;
    }
    .signature-table td {
        border: none;
        vertical-align: top;
        padding: 0 5px;
    }
    .footer-bar {
        width: 100%;
        border-top: 1.5px solid #731a28;
        padding-top: 3px;
        text-align: center;
        font-family: "Times New Roman", Times, serif;
        font-size: 8.8pt;
        color: #1e40af;
        line-height: 1.35;
    }
</style>

<htmlpagefooter name="transcriptFooter">
    <div class="footer-bar">
        Fam Technical and Vocational Institute | Ranya, University road, Lutka Str. | Kurdistan Region | Iraq<br>
        <span style="color:#1e40af;">www.ftvi.edu.iq</span> | E-mail: <span style="color:#1e40af;">ftviranya@ftvi.edu.iq</span> | Tel: +964 751 281 5050, +964 772 281 5050
    </div>
</htmlpagefooter>
<sethtmlpagefooter name="transcriptFooter" value="on" />

<!-- Outer Double Border Header -->
<div class="header-outer">
    <div class="header-inner">
        <table class="header-table">
            <tr>
                <td class="eng-header">
                    Kurdistan Regional Government –Iraq<br>
                    Presidency of Ministers Council<br>
                    Ministry of Higher Education &amp;<br>
                    Scientific Research<br>
                    Fam Technical and Vocational Institute
                    <div style="margin-top: 2px;">Directorate of Registration</div>
                </td>
                <td class="logo-header">
                    ' . $logoHtml . '
                </td>
                <td dir="rtl" style="width:38%; text-align:center; font-weight:bold; font-size:10pt; color:#0a0a0a; line-height:1.4;">
                    <span style="font-family:calibri;">حکومەتی هەرێمی کوردستان – عێراق<br>
                    سەرۆکایەتی ئەنجومەنی وەزیران<br>
                    وەزارەتی خوێندنی باڵا و توێژینەوەی زانستی<br>
                    پەیمانگەی تەکنیکی و پیشەیی فام</span>
                    <div style="margin-top: 2px;"><span style="font-family:calibri;"><b>بەڕێوەبەرێتی تۆمار</b></span></div>
                </td>
            </tr>
        </table>
    </div>
</div>

<!-- Maroon Accent Bar -->
<div class="maroon-strip"></div>

<!-- Ref.NO & Date Box -->
<div class="ref-outer">
    <div class="ref-inner">
        <table class="ref-table">
            <tr>
                <td style="text-align: left;">
                    Ref.NO: ' . htmlspecialchars($doc_number) . '
                </td>
                <td style="text-align: right;">
                    Date: ' . date('d/m/Y') . '
                </td>
            </tr>
        </table>
    </div>
</div>

<!-- Title -->
<div class="concern-title">
    To: Whom it may concern
</div>

';

$photoFile = __DIR__ . '/uploads/students/' . $student_id . '.jpg';
$photoHtml = '';
if (file_exists($photoFile)) {
    $photoHtml = '<img src="' . htmlspecialchars($photoFile) . '" style="width: 30mm; height: 40mm; border: 1.5px solid #232323;" />';
} else {
    $photoHtml = '<div style="width: 30mm; height: 40mm; border: 1.5px solid #232323;"></div>';
}

$html .= '
<!-- Introductory Paragraph -->
<table style="width: 100%; border-collapse: collapse; border: none; margin-bottom: 8px;">
    <tr>
        <td style="width: 78%; vertical-align: top; padding-right: 10px; text-align: justify;">
            <div class="intro-paragraph" style="margin-top: 0; margin-bottom: 0;">
                <div style="margin-bottom: 5px;">
                    This is to certify that <b>' . htmlspecialchars($title) . ' ' . htmlspecialchars($name) . '</b> whose photograph is affixed above was a student at the Fam Technical and Vocational Institute during the years ' . htmlspecialchars($years_text) . ', and was awarded a ' . htmlspecialchars($degree_title_text) . ' in ' . htmlspecialchars($dept) . ' with the standard: <b>' . htmlspecialchars($overall_standard) . '</b>
                </div>
                <div style="color:#8B0000; margin-bottom: 7px;">
                    ' . htmlspecialchars($pronoun) . ' average grade for the two academic years (4 semesters) is (' . htmlspecialchars($overall_average) . '%) and stood the ' . $rank_ordinal . ' out of ' . htmlspecialchars($total_graduates) . ' graduates, for the ' . htmlspecialchars($student_trial_text) . '.
                </div>
                <div>
                    Below is the transcript of ' . htmlspecialchars($pronoun_lower) . ' academic records.
                </div>
            </div>
        </td>
        <td style="width: 22%; vertical-align: top; text-align: right;">
            ' . $photoHtml . '
        </td>
    </tr>
</table>
';

// Render Course Tables
$year_index = 1;
$total_years_count = count($courses_by_year);

foreach ($courses_by_year as $year_str => $semesters) {
    if ($year_index == 2) {
        $html .= '<div style="text-align: right; font-style: italic; font-size: 11pt; font-family: \'Times New Roman\', Times, serif; margin-top: 6px; margin-bottom: 2px;">Please turn over...</div>';
        $html .= '<pagebreak /><div style="height: 15mm;"></div>';
    }

    $year_ordinal = numberToOrdinal($year_index);
    $html .= '<div class="year-heading">(' . $year_ordinal . ' Year / ' . htmlspecialchars($year_str) . ')</div>';

    $html .= '
    <table class="transcript-table">
        <thead>
            <tr>
                <th rowspan="2" style="width:50%; vertical-align:middle;">Subjects</th>
                <th rowspan="2" style="width:10%; vertical-align:middle;">ECTS</th>
                <th colspan="2" style="width:40%;">Marks</th>
            </tr>
            <tr>
                <th style="width:15%;">Number</th>
                <th style="width:25%;">Writing</th>
            </tr>
        </thead>
        <tbody>';

    ksort($semesters); // Ensure Semester 1 comes before Semester 2

    foreach ($semesters as $semester => $courses) {
        $ordinal_map = [
            1 => 'First',
            2 => 'Second',
            3 => 'Third',
            4 => 'Fourth',
            5 => 'Fifth',
            6 => 'Sixth',
            7 => 'Seventh',
            8 => 'Eighth'
        ];
        $sem_num = (int) $semester;
        $semester_title = isset($ordinal_map[$sem_num]) ? ($ordinal_map[$sem_num] . ' Semester') : ('Semester ' . $semester);

        $html .= '
        <tr>
            <td colspan="4" class="semester-header">' . htmlspecialchars($semester_title) . '</td>
        </tr>';

        $semester_highest_trial = 1;
        $semester_has_conditional = false;

        foreach ($courses as $c) {
            if ($c['trial'] > $semester_highest_trial) {
                $semester_highest_trial = $c['trial'];
            }
            if ($c['is_conditional']) {
                $semester_has_conditional = true;
            }

            $marks_num = $c['final_mark'];
            $marks_words = numberToWords($marks_num);

            $html .= '
            <tr>
                <td style="text-align:left; padding-left: 6px;">' . htmlspecialchars($c['course_name']) . '</td>
                <td>' . htmlspecialchars($c['ects']) . '</td>
                <td>' . htmlspecialchars($marks_num) . '</td>
                <td>' . htmlspecialchars($marks_words) . '</td>
            </tr>';
        }

        $trial_word = "First";
        if ($semester_highest_trial == 2)
            $trial_word = "Second";
        if ($semester_highest_trial == 3)
            $trial_word = "Third";
        if ($semester_highest_trial == 4)
            $trial_word = "Fourth";

        $result_text = "Result: Passed in the $trial_word attempt";
        if ($semester_has_conditional) {
            $result_text .= " (Conditional Pass)";
        }

        $html .= '
        <tr>
            <td colspan="4" class="result-row">' . htmlspecialchars($result_text) . '</td>
        </tr>';
    }

    $html .= '
        </tbody>
    </table>';

    $year_index++;
}

// Notes Section
$html .= '
<div class="notes-title">Notes:</div>
<ol class="notes-list">
    <li>Language of studying (Theory and Practice) is in English.</li>
    <li>Passing grade is 50%.</li>
    <li>Grading system: (A+ 95-100%), (A 90-94%), (B+ 85-89%), (B 80-84%), (C+ 75-79%), (C 70-74%), (D+ 65-69%), (D 60-64%), (E+ 55-59%), (E 50-54%).</li>
    <li>The average is computed using ECTS unit weightings.</li>
    <li>This document should be free from rubbing, erasure, and distortion.</li>
</ol>
';

// Signatures Section
$html .= '
<table class="signature-table">
    <tr>
        <td style="width:33%;">
            <b>' . htmlspecialchars($dean_name) . '</b><br>
            ' . htmlspecialchars($dean_title) . '
        </td>
        <td style="width:34%;">
            <b>' . htmlspecialchars($hod_name ?: '___________________') . '</b><br>
            ' . htmlspecialchars($hod_title) . '
        </td>
        <td style="width:33%;">
            <b>' . htmlspecialchars($registrar_name) . '</b><br>
            ' . htmlspecialchars($registrar_title) . '
        </td>
    </tr>
</table>
';

// Write HTML and generate PDF output
$mpdf->WriteHTML($html);
$mpdf->Output('transcript_' . $student_id . '.pdf', \Mpdf\Output\Destination::INLINE);