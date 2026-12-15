<?php
session_start();
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [1, 4, 6])) {
    http_response_code(403);
    die("Unauthorized access.");
}
require_once('tcpdf/tcpdf.php');
require_once('db_connection.php');

$year = intval($_POST['year'] ?? date('Y'));
$semester = intval($_POST['semester'] ?? 2);
$attempt_filter = ($_POST['attempt'] ?? '1st') === '2nd' ? '2nd' : '1st';

$year2 = $year - 1;

// Initialize PDF
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Passing Rates Kurdish Report");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 10);
$pdf->AddPage();

// Load Kurdish font
$fontname = TCPDF_FONTS::addTTFfont('K24KurdishBold-Bold.ttf', 'TrueTypeUnicode', '', 96);
$pdf->SetFont($fontname, '', 13, '', true);
$pdf->SetRTL(true);

// Header title
$attempt_text = ($attempt_filter == '1st') ? 'یەکەم' : 'دووەم';
$pdf->writeHTMLCell(0, 10, '', '', '
    <h2 style="text-align:center;">
        📊 ڕاپۆرتی ڕێژەی تێپەڕبوون – ساڵی ئەکادیمی '.$year2.'-'.$year.' | ساڵی هەموول: '.$semester.' | هەوڵ: '.$attempt_text.'
    </h2>
', 0, 1, false, true, 'C', true);

$pdf->Ln(2);
$pdf->SetFont($fontname, '', 11);

$html = '<style>
th, td { border: 1px solid #000; padding: 4px; }
h4 { background: #eee; padding: 4px; }
ul { margin: 0; padding-right: 15px; }
</style>';

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

while ($dept = $departments->fetch_assoc()) {
    $department_id = $dept['department_id'];
    $department_name = htmlspecialchars($dept['department_name']);

    $courses = [];
    $students = [];

    $course_query = $conn->query("SELECT * FROM courses WHERE department_id = '$department_id' AND year = '$year' AND semester = '$semester'");
    while ($row = $course_query->fetch_assoc()) $courses[] = $row;

    $student_query = $conn->query("SELECT * FROM students WHERE department_id = '$department_id'");
    while ($row = $student_query->fetch_assoc()) $students[] = $row;

    if (empty($courses)) continue;

    $html .= "<h4>$department_name</h4>";
    $html .= '<table cellpadding="3" nobr="true"><thead><tr>';
    $html .= '<th>#</th><th>ناوی وانە</th>';
    if ($attempt_filter === '1st') $html .= '<th>تێپەڕ نەبوون (هەوڵی یەکەم)</th>';
    if ($attempt_filter === '2nd') $html .= '<th>تێپەڕ نەبوون (هەوڵی دووەم)</th>';
    $html .= '</tr></thead><tbody>';

    $i = 1;
    $dept_failed = 0;
    $module_failed_students = [];

    foreach ($courses as $course) {
        $cid = $course['course_id'];
        $course_name = htmlspecialchars($course['course_name']);
        $fail_1st = 0;
        $fail_2nd = 0;
        $students_failed_1st = [];
        $students_failed_2nd = [];

        foreach ($students as $student) {
            $sid = $student['student_id'];
            $sname = htmlspecialchars($student['full_name']);

            $g1 = $conn->query("SELECT SUM(g.grade) AS total FROM grades g 
                JOIN grade_categories gc ON g.category_id = gc.category_id 
                WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name != 'attempt'")
                ->fetch_assoc()['total'] ?? 0;

            if ($g1 < 50) {
                $fail_1st++;
                $students_failed_1st[] = $sname;

                $attempt = $conn->query("SELECT grade FROM grades g 
                    JOIN grade_categories gc ON g.category_id = gc.category_id 
                    WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name = 'attempt'")
                    ->fetch_assoc()['grade'] ?? null;

                if ($attempt !== null) {
                    $prefinal = $conn->query("SELECT SUM(g.grade) AS prefinal FROM grades g 
                        JOIN grade_categories gc ON g.category_id = gc.category_id 
                        WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name IN ('daily activities', 'midterm')")
                        ->fetch_assoc()['prefinal'] ?? 0;

                    $g2 = ($attempt == -1) ? $prefinal : $prefinal + $attempt;
                    if ($g2 < 50) {
                        $fail_2nd++;
                        $students_failed_2nd[] = $sname;
                    }
                }
            }
        }

        $dept_failed += ($attempt_filter === '1st') ? $fail_1st : $fail_2nd;

        $module_failed_students[] = [
            'name' => $course_name,
            'fail_1st' => $fail_1st,
            'fail_2nd' => $fail_2nd,
            'students_1st' => $students_failed_1st,
            'students_2nd' => $students_failed_2nd,
        ];

        $html .= "<tr><td>$i</td><td>$course_name</td>";
        if ($attempt_filter === '1st') $html .= "<td>" . $fail_1st . "</td>";
        if ($attempt_filter === '2nd') $html .= "<td>" . $fail_2nd . "</td>";
        $html .= "</tr>";
        $i++;
    }

    $html .= '</tbody></table>';

    if ($dept_failed > 0) {
        $html .= '<h5>🧾 لیستی خوێندکارانی نەسەرکەوتوو بە پێی وانە</h5>';
        foreach ($module_failed_students as $mod) {
            $fail_list = ($attempt_filter === '1st') ? $mod['students_1st'] : $mod['students_2nd'];

            $html .= "<p><strong>{$mod['name']}</strong><br>خوێندکارانی نەسەرکەوتوو: " . count($fail_list);
            if (count($fail_list) > 0) {
                $html .= "<ul>";
                foreach ($fail_list as $name) {
                    $html .= "<li>$name</li>";
                }
                $html .= "</ul>";
            } else {
                $html .= " – نیە<br>";
            }
            $html .= "</p>";
        }
    } else {
        $html .= '<p><strong>✅ هەموو خوێندکارەکان سەرکەوتوو بوون. هیچ شکاوتنێک نییە.</strong></p>';
    }
}

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Passing_Rates_Kurdish_Report_$year_Sem$semester.pdf", 'I');
?>
<?php
require_once('tcpdf/tcpdf.php');
require_once('db_connection.php');

$year = $_POST['year'] ?? date('Y');
$semester = $_POST['semester'] ?? 2;
$attempt_filter = $_POST['attempt'] ?? '1st'; // Only '1st' or '2nd'

$year2 = $year - 1;

// Initialize PDF
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Passing Rates Kurdish Report");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 10);
$pdf->AddPage();

// Load Kurdish font
$fontname = TCPDF_FONTS::addTTFfont('K24KurdishBold-Bold.ttf', 'TrueTypeUnicode', '', 96);
$pdf->SetFont($fontname, '', 13, '', true);
$pdf->SetRTL(true);

// Header title
$attempt_text = ($attempt_filter == '1st') ? 'یەکەم' : 'دووەم';
$pdf->writeHTMLCell(0, 10, '', '', '
    <h2 style="text-align:center;">
        📊 ڕاپۆرتی ڕێژەی تێپەڕبوون – ساڵی ئەکادیمی '.$year2.'-'.$year.' | ساڵی هەموول: '.$semester.' | هەوڵ: '.$attempt_text.'
    </h2>
', 0, 1, false, true, 'C', true);

$pdf->Ln(2);
$pdf->SetFont($fontname, '', 11);

$html = '<style>
th, td { border: 1px solid #000; padding: 4px; }
h4 { background: #eee; padding: 4px; }
ul { margin: 0; padding-right: 15px; }
</style>';

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

while ($dept = $departments->fetch_assoc()) {
    $department_id = $dept['department_id'];
    $department_name = htmlspecialchars($dept['department_name']);

    $courses = [];
    $students = [];

    $course_query = $conn->query("SELECT * FROM courses WHERE department_id = '$department_id' AND year = '$year' AND semester = '$semester'");
    while ($row = $course_query->fetch_assoc()) $courses[] = $row;

    $student_query = $conn->query("SELECT * FROM students WHERE department_id = '$department_id'");
    while ($row = $student_query->fetch_assoc()) $students[] = $row;

    if (empty($courses)) continue;

    $html .= "<h4>$department_name</h4>";
    $html .= '<table cellpadding="3" nobr="true"><thead><tr>';
    $html .= '<th>#</th><th>ناوی وانە</th>';
    if ($attempt_filter === '1st') $html .= '<th>تێپەڕ نەبوون (هەوڵی یەکەم)</th>';
    if ($attempt_filter === '2nd') $html .= '<th>تێپەڕ نەبوون (هەوڵی دووەم)</th>';
    $html .= '</tr></thead><tbody>';

    $i = 1;
    $dept_failed = 0;
    $module_failed_students = [];

    foreach ($courses as $course) {
        $cid = $course['course_id'];
        $course_name = htmlspecialchars($course['course_name']);
        $fail_1st = 0;
        $fail_2nd = 0;
        $students_failed_1st = [];
        $students_failed_2nd = [];

        foreach ($students as $student) {
            $sid = $student['student_id'];
            $sname = htmlspecialchars($student['full_name']);

            $g1 = $conn->query("SELECT SUM(g.grade) AS total FROM grades g 
                JOIN grade_categories gc ON g.category_id = gc.category_id 
                WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name != 'attempt'")
                ->fetch_assoc()['total'] ?? 0;

            if ($g1 < 50) {
                $fail_1st++;
                $students_failed_1st[] = $sname;

                $attempt = $conn->query("SELECT grade FROM grades g 
                    JOIN grade_categories gc ON g.category_id = gc.category_id 
                    WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name = 'attempt'")
                    ->fetch_assoc()['grade'] ?? null;

                if ($attempt !== null) {
                    $prefinal = $conn->query("SELECT SUM(g.grade) AS prefinal FROM grades g 
                        JOIN grade_categories gc ON g.category_id = gc.category_id 
                        WHERE g.student_id = '$sid' AND g.course_id = '$cid' AND gc.category_name IN ('daily activities', 'midterm')")
                        ->fetch_assoc()['prefinal'] ?? 0;

                    $g2 = ($attempt == -1) ? $prefinal : $prefinal + $attempt;
                    if ($g2 < 50) {
                        $fail_2nd++;
                        $students_failed_2nd[] = $sname;
                    }
                }
            }
        }

        $dept_failed += ($attempt_filter === '1st') ? $fail_1st : $fail_2nd;

        $module_failed_students[] = [
            'name' => $course_name,
            'fail_1st' => $fail_1st,
            'fail_2nd' => $fail_2nd,
            'students_1st' => $students_failed_1st,
            'students_2nd' => $students_failed_2nd,
        ];

        $html .= "<tr><td>$i</td><td>$course_name</td>";
        if ($attempt_filter === '1st') $html .= "<td>" . $fail_1st . "</td>";
        if ($attempt_filter === '2nd') $html .= "<td>" . $fail_2nd . "</td>";
        $html .= "</tr>";
        $i++;
    }

    $html .= '</tbody></table>';

    if ($dept_failed > 0) {
        $html .= '<h5>🧾 لیستی خوێندکارانی نەسەرکەوتوو بە پێی وانە</h5>';
        foreach ($module_failed_students as $mod) {
            $fail_list = ($attempt_filter === '1st') ? $mod['students_1st'] : $mod['students_2nd'];

            $html .= "<p><strong>{$mod['name']}</strong><br>خوێندکارانی نەسەرکەوتوو: " . count($fail_list);
            if (count($fail_list) > 0) {
                $html .= "<ul>";
                foreach ($fail_list as $name) {
                    $html .= "<li>$name</li>";
                }
                $html .= "</ul>";
            } else {
                $html .= " – نیە<br>";
            }
            $html .= "</p>";
        }
    } else {
        $html .= '<p><strong>✅ هەموو خوێندکارەکان سەرکەوتوو بوون. هیچ شکاوتنێک نییە.</strong></p>';
    }
}

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Passing_Rates_Kurdish_Report_$year_Sem$semester.pdf", 'I');
?>
