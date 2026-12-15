<?php
require_once('tcpdf/tcpdf.php');
require_once('db_connection.php');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    die("Unauthorized");
}

$selected_dept = isset($_GET['department_id']) ? (int) $_GET['department_id'] : 0;
$selected_year = isset($_GET['year']) ? $_GET['year'] : '';
$selected_status = isset($_GET['status']) ? $_GET['status'] : 'passed';
if (!in_array($selected_status, ['passed', 'failed', 'all'])) {
    $selected_status = 'passed';
}

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

$all_rows = [];
$total_passed_all = 0;
$total_failed = 0;

function normScore($v)
{
    return round((float) $v, 2);
}

function getGraduationAcademicYear($year)
{
    $year = trim($year);
    if (empty($year))
        return 'All Years';

    if (preg_match('/^(\d{4})\s*[\-–\/]\s*(\d{4})$/', $year, $matches)) {
        $y1 = (int) $matches[1] + 1;
        $y2 = (int) $matches[2] + 1;
        return $y1 . '-' . $y2;
    }

    if (preg_match('/^(\d{4})$/', $year, $matches)) {
        return (string) ((int) $matches[1] + 1);
    }

    return $year;
}

while ($dept = $departments->fetch_assoc()):
    $dept_id = (int) $dept['department_id'];
    $dept_name = htmlspecialchars($dept['department_name']);

    if ($selected_dept > 0 && $selected_dept !== $dept_id)
        continue;

    $dept_year_cond = '';
    $params = [$dept_id];
    $types = 'i';

    if ($selected_year !== '') {
        $dept_year_cond = ' AND s.year = ?';
        $params[] = $selected_year;
        $types .= 's';
    }

    $sql = "SELECT DISTINCT s.student_id, s.full_name
            FROM students s
            JOIN grades g ON s.student_id = g.student_id
            JOIN courses c ON g.course_id = c.course_id
            WHERE c.department_id = ? $dept_year_cond
            ORDER BY s.full_name ASC";

    $students_res = $conn->prepare($sql);
    $students_res->bind_param($types, ...$params);
    $students_res->execute();
    $students = $students_res->get_result();
    $students_res->close();

    $student_ids = [];
    $student_map = [];
    while ($st = $students->fetch_assoc()) {
        $student_ids[] = (int) $st['student_id'];
        $student_map[(int) $st['student_id']] = $st;
    }

    if (empty($student_ids))
        continue;

    $ids_str = implode(',', $student_ids);

    $grade_data = $conn->query("
        SELECT g.student_id, g.course_id, gc.category_name, g.grade, g.absent_1st, g.absent_2nd, c.semester, c.course_name
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        JOIN courses c ON g.course_id = c.course_id
        WHERE g.student_id IN ($ids_str)
        ORDER BY g.student_id, c.semester, gc.category_name
    ");

    $student_grades = [];
    $student_courses = [];
    while ($row = $grade_data->fetch_assoc()) {
        $sid = (int) $row['student_id'];
        $cid = (int) $row['course_id'];
        $student_grades[$sid][$cid][] = $row;
        $student_courses[$sid][$cid] = [
            'semester' => (int) $row['semester'],
            'course_name' => $row['course_name']
        ];
    }

    foreach ($student_ids as $sid):
        $courses_by_sem = [];
        foreach ($student_courses[$sid] ?? [] as $cid => $info) {
            $sem = $info['semester'];
            $courses_by_sem[$sem][] = ['course_id' => $cid, 'course_name' => $info['course_name']];
        }

        $has_all_four = isset($courses_by_sem[1]) && isset($courses_by_sem[2])
            && isset($courses_by_sem[3]) && isset($courses_by_sem[4]);

        if (!$has_all_four)
            continue;

        $failed_courses_count = 0;
        $failed_courses_list = [];

        foreach ($courses_by_sem as $sem => $sem_courses) {
            foreach ($sem_courses as $course) {
                $cid = $course['course_id'];
                $grades = $student_grades[$sid][$cid] ?? [];

                // 1st Attempt Check
                $first_total = 0;
                $absent_1st = 0;
                foreach ($grades as $g) {
                    $cat = strtolower($g['category_name']);
                    if (
                        strpos($cat, '2nd') !== false || strpos($cat, 'second') !== false || strpos($cat, 'attempt') !== false ||
                        strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false ||
                        strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false
                    )
                        continue;
                    $first_total += (float) $g['grade'];
                    if ((int) $g['absent_1st'] === 1)
                        $absent_1st = 1;
                }

                if (!$absent_1st && $first_total >= 50)
                    continue;

                // 2nd Attempt Check
                $second_grade = null;
                $absent_2nd = 0;
                $prefinal = 0;

                foreach ($grades as $g) {
                    $cat = strtolower($g['category_name']);
                    if ($cat === 'final exam 2nd attempt' || strpos($cat, '2nd attempt') !== false) {
                        $second_grade = $g['grade'];
                        $absent_2nd = (int) $g['absent_2nd'];
                    }
                    if (
                        (strpos($cat, 'midterm') !== false && strpos($cat, '2') === false) ||
                        (strpos($cat, 'daily') !== false && strpos($cat, '2') === false)
                    ) {
                        $prefinal += (float) $g['grade'];
                    }
                }

                if ($second_grade !== null && !$absent_2nd) {
                    $second_total = normScore($prefinal + (float) $second_grade);
                    if ($second_total >= 50)
                        continue;
                }

                // 3rd and 4th Attempt Check
                $extra_passed = false;
                $midterm2 = 0;
                $daily2 = 0;
                $final3rd = null;
                $absent3rd = 0;
                $final4th = null;
                $absent4th = 0;

                foreach ($grades as $g) {
                    $cat = strtolower($g['category_name']);
                    if (strpos($cat, 'midterm2') !== false)
                        $midterm2 += (float) $g['grade'];
                    if (strpos($cat, 'daily activities2') !== false || (strpos($cat, 'daily') !== false && strpos($cat, '2') !== false))
                        $daily2 += (float) $g['grade'];
                    if (strpos($cat, 'final') !== false && (strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false)) {
                        $final3rd = $g['grade'];
                        $absent3rd = (int) $g['absent_1st'];
                    }
                    if (strpos($cat, 'final') !== false && (strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false)) {
                        $final4th = $g['grade'];
                        $absent4th = (int) $g['absent_2nd'];
                    }
                }

                $prefinal2 = normScore($midterm2 + $daily2);
                if ($prefinal2 == 0)
                    $prefinal2 = $prefinal;

                if ($final4th !== null && !$absent4th) {
                    if (normScore($prefinal2 + (float) $final4th) >= 50)
                        $extra_passed = true;
                } elseif ($final3rd !== null && !$absent3rd) {
                    if (normScore($prefinal2 + (float) $final3rd) >= 50)
                        $extra_passed = true;
                }

                if ($extra_passed)
                    continue;

                // Failed this course
                $failed_courses_count++;
                $failed_courses_list[] = $course['course_name'] . ' (Sem ' . $sem . ')';
            }
        }

        if ($failed_courses_count === 0) {
            $status_key = 'passed';
            $status_label = 'Passed All';
            $total_passed_all++;
        } else {
            $status_key = 'failed';
            $status_label = 'Failed ' . $failed_courses_count . ($failed_courses_count === 1 ? ' Course' : ' Courses');
            $total_failed++;
        }

        $all_rows[] = [
            'id' => $sid,
            'name' => $student_map[$sid]['full_name'],
            'department' => $dept_name,
            'status_key' => $status_key,
            'status_label' => $status_label,
            'failed' => $failed_courses_list,
        ];
    endforeach;
endwhile;

if ($selected_status === 'passed') {
    $all_rows = array_values(array_filter($all_rows, fn($r) => $r['status_key'] === 'passed'));
} elseif ($selected_status === 'failed') {
    $all_rows = array_values(array_filter($all_rows, fn($r) => $r['status_key'] === 'failed'));
}

$dept_name_display = '';
if ($selected_dept > 0) {
    $dept_res = $conn->query("SELECT department_name FROM department WHERE department_id = $selected_dept");
    $d = $dept_res->fetch_assoc();
    $dept_name_display = ' - ' . $d['department_name'];
}

$pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle('Students (All 4 Semesters)');
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 12);

// Header
$pdf->AddPage();
$img_file = __DIR__ . '/assets/FAM_small.jpg';
$img_w = 35;
$img_info = @getimagesize($img_file);
$aspect = $img_info ? ($img_info[1] / $img_info[0]) : 1;
$img_h = $img_w * $aspect;
$img_x = ($pdf->getPageWidth() - $img_w) / 2;
$img_y = 8;
$pdf->Image($img_file, $img_x, $img_y, $img_w, $img_h, 'JPG');
$pdf->SetY($img_y + $img_h + 1);
$pdf->SetFont('helvetica', 'B', 12);
$pdf->Cell(0, 7, 'Fam Technical & Vocational Institute', 0, 1, 'C');
$pdf->Ln(4);
$pdf->SetFont('helvetica', 'B', 15);
$status_title = ['passed' => 'Passed Students (All 4 Semesters)', 'failed' => 'Failed Students (All 4 Semesters)', 'all' => 'Students (All 4 Semesters)'];
$pdf->Cell(0, 9, $status_title[$selected_status] . $dept_name_display, 0, 1, 'C');
if ($selected_year !== '') {
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 6, 'Academic Year: ' . htmlspecialchars(getGraduationAcademicYear($selected_year)), 0, 1, 'C');
}
$pdf->Ln(3);
$pdf->SetFont('helvetica', 'I', 8);
$pdf->Cell(0, 5, 'Printed on: ' . date('F j, Y \a\t g:i A'), 0, 1, 'R');
$pdf->Ln(8);

// Column widths (landscape A4 = 277mm usable width with 10mm margins)
$col_w = [10, 22, 100, 45, 30, 60]; // #, ID, Name, Department, Status, Failed Courses
$total_w = array_sum($col_w);
$page_w = $pdf->getPageWidth() - 20;

// Scale to fit page
$scale = $page_w / $total_w;
$col_w = array_map(fn($w) => $w * $scale, $col_w);

// Table header
$pdf->SetFillColor(44, 62, 80);
$pdf->SetTextColor(255, 255, 255);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell($col_w[0], 8, '#', 1, 0, 'C', true);
$pdf->Cell($col_w[1], 8, 'Student ID', 1, 0, 'C', true);
$pdf->Cell($col_w[2], 8, 'Full Name', 1, 0, 'C', true);
$pdf->Cell($col_w[3], 8, 'Department', 1, 0, 'C', true);
$pdf->Cell($col_w[4], 8, 'Status', 1, 0, 'C', true);
$pdf->Cell($col_w[5], 8, 'Failed Courses (Semester)', 1, 1, 'C', true);

// Data rows
$pdf->SetTextColor(0, 0, 0);
$pdf->SetFont('helvetica', '', 8.5);
$fill = false;

foreach ($all_rows as $i => $row):
    if ($fill) {
        $pdf->SetFillColor(248, 249, 250);
    } else {
        $pdf->SetFillColor(255, 255, 255);
    }

    $failed_str = implode(', ', $row['failed']);

    $h_name = $pdf->getStringHeight($col_w[2], $row['name']);
    $h_dept = $pdf->getStringHeight($col_w[3], $row['department']);
    $h_status = $pdf->getStringHeight($col_w[4], $row['status_label']);
    $h_failed = $pdf->getStringHeight($col_w[5], $failed_str);
    $h = max(7, $h_name, $h_dept, $h_status, $h_failed) + 1.5;

    // Check if we need a new page
    if ($pdf->getY() + $h > $pdf->getPageHeight() - 15) {
        $pdf->AddPage();
        // Re-draw header on new page
        $pdf->SetFillColor(44, 62, 80);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell($col_w[0], 8, '#', 1, 0, 'C', true);
        $pdf->Cell($col_w[1], 8, 'Student ID', 1, 0, 'C', true);
        $pdf->Cell($col_w[2], 8, 'Full Name', 1, 0, 'C', true);
        $pdf->Cell($col_w[3], 8, 'Department', 1, 0, 'C', true);
        $pdf->Cell($col_w[4], 8, 'Status', 1, 0, 'C', true);
        $pdf->Cell($col_w[5], 8, 'Failed Courses (Semester)', 1, 1, 'C', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', '', 8.5);
        if ($fill) {
            $pdf->SetFillColor(248, 249, 250);
        } else {
            $pdf->SetFillColor(255, 255, 255);
        }
    }

    $pdf->MultiCell($col_w[0], $h, $i + 1, 1, 'C', $fill, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($col_w[1], $h, $row['id'], 1, 'C', $fill, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($col_w[2], $h, $row['name'], 1, 'L', $fill, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($col_w[3], $h, $row['department'], 1, 'C', $fill, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($col_w[4], $h, $row['status_label'], 1, 'C', $fill, 0, '', '', true, 0, false, true, $h, 'M');
    $pdf->MultiCell($col_w[5], $h, $failed_str, 1, 'L', $fill, 1, '', '', true, 0, false, true, $h, 'M');

    $fill = !$fill;
endforeach;

// Summary
$pdf->Ln(5);
$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(0, 7, 'Total Students Shown: ' . count($all_rows) . ' (Passed All: ' . $total_passed_all . ' | Failed: ' . $total_failed . ')', 0, 1, 'C');

$pdf->Output('Passed_Students_All_4_Semesters.pdf', 'I');
