<?php
require_once('tcpdf/tcpdf.php');
require_once('db_connection.php');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    die("Unauthorized");
}

$selected_dept = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$selected_year = isset($_GET['year']) ? $_GET['year'] : '';
$selected_round = isset($_GET['round']) ? $_GET['round'] : 'all';

function normScore($v) {
    return round((float)$v, 2);
}

function getGraduationAcademicYear($year) {
    $year = trim($year);
    if (empty($year)) return 'All Years';

    if (preg_match('/^(\d{4})\s*[\-–\/]\s*(\d{4})$/', $year, $matches)) {
        $y1 = (int)$matches[1] + 1;
        $y2 = (int)$matches[2] + 1;
        return $y1 . '-' . $y2;
    }

    if (preg_match('/^(\d{4})$/', $year, $matches)) {
        return (string)((int)$matches[1] + 1);
    }

    return $year;
}

function getEnglishGrade($avg) {
    if ($avg >= 90) return 'Excellent';
    if ($avg >= 80) return 'Very Good';
    if ($avg >= 70) return 'Good';
    if ($avg >= 60) return 'Medium';
    if ($avg >= 50) return 'Pass';
    return 'Fail';
}

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

// Initialize TCPDF in Portrait
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('FTVI');
$pdf->SetAuthor('FTVI');
$pdf->SetTitle("Graduated Students Report - Ministry");
$pdf->SetMargins(10, 10, 10);
$pdf->SetAutoPageBreak(TRUE, 15);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$pdf->SetRTL(false);

$col_w = [10, 65, 15, 30, 30, 20, 20]; // Total = 190mm (Exact A4 usable width)

$has_any_data = false;

while ($dept = $departments->fetch_assoc()) {
    $dept_id = (int)$dept['department_id'];
    $dept_name = htmlspecialchars($dept['department_name']);

    if ($selected_dept > 0 && $selected_dept !== $dept_id) continue;

    $dept_year_cond = '';
    $params = [$dept_id];
    $types = 'i';

    if ($selected_year !== '') {
        $dept_year_cond = ' AND s.year = ?';
        $params[] = $selected_year;
        $types .= 's';
    }

    $sql = "SELECT DISTINCT s.student_id, s.full_name, s.stage, s.year
            FROM students s
            JOIN grades g ON s.student_id = g.student_id
            JOIN courses c ON g.course_id = c.course_id
            WHERE c.department_id = ? $dept_year_cond
            ORDER BY s.full_name ASC";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $students = $stmt->get_result();
    $stmt->close();

    $student_ids = [];
    $student_map = [];
    while ($st = $students->fetch_assoc()) {
        $student_ids[] = (int)$st['student_id'];
        $student_map[(int)$st['student_id']] = $st;
    }

    if (empty($student_ids)) continue;

    $ids_str = implode(',', $student_ids);

    $grade_data = $conn->query("
        SELECT g.student_id, g.course_id, gc.category_name, g.grade, g.absent_1st, g.absent_2nd, c.semester, c.course_name, c.ects
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        JOIN courses c ON g.course_id = c.course_id
        WHERE g.student_id IN ($ids_str)
        ORDER BY g.student_id, c.semester, gc.category_name
    ");

    $student_grades = [];
    $student_courses = [];
    while ($row = $grade_data->fetch_assoc()) {
        $sid = (int)$row['student_id'];
        $cid = (int)$row['course_id'];
        $student_grades[$sid][$cid][] = $row;
        $student_courses[$sid][$cid] = [
            'semester' => (int)$row['semester'],
            'course_name' => $row['course_name'],
            'ects' => (float)$row['ects']
        ];
    }

    $dept_students = [];

    foreach ($student_ids as $sid) {
        $courses_by_stage = [1 => [], 2 => []];
        $all_semesters = [];
        foreach ($student_courses[$sid] ?? [] as $cid => $info) {
            $sem = (int)$info['semester'];
            $all_semesters[$sem] = true;
            $stage = ($sem <= 2) ? 1 : 2;
            $courses_by_stage[$stage][] = [
                'course_id' => $cid,
                'course_name' => $info['course_name'],
                'ects' => $info['ects'],
                'semester' => $sem
            ];
        }

        if (!isset($all_semesters[1]) || !isset($all_semesters[2]) || !isset($all_semesters[3]) || !isset($all_semesters[4])) {
            continue;
        }

        $failed_any = false;
        $any_second_attempt = false;
        $stage_averages = [];

        for ($stg = 1; $stg <= 2; $stg++) {
            $stage_courses = $courses_by_stage[$stg] ?? [];
            $stg_score_ects = 0;
            $stg_total_ects = 0;

            foreach ($stage_courses as $course) {
                $cid = $course['course_id'];
                $grades = $student_grades[$sid][$cid] ?? [];

                // 1st attempt
                $first_total = 0;
                $absent_1st = 0;
                foreach ($grades as $g) {
                    $cat = strtolower($g['category_name']);
                    if (strpos($cat, '2nd') !== false || strpos($cat, 'second') !== false || strpos($cat, 'attempt') !== false ||
                        strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false ||
                        strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false) {
                        continue;
                    }
                    $first_total += (float)$g['grade'];
                    if ((int)$g['absent_1st'] === 1) $absent_1st = 1;
                }

                $course_final = 0;
                $used_attempt = 1;

                if (!$absent_1st && $first_total >= 50) {
                    $course_final = $first_total;
                    $used_attempt = 1;
                } else {
                    // 2nd attempt
                    $second_grade = null;
                    $absent_2nd = 0;
                    $prefinal = 0;

                    foreach ($grades as $g) {
                        $cat = strtolower($g['category_name']);
                        if ($cat === 'final exam 2nd attempt' || strpos($cat, '2nd attempt') !== false) {
                            $second_grade = $g['grade'];
                            $absent_2nd = (int)$g['absent_2nd'];
                        }
                        if ((strpos($cat, 'midterm') !== false && strpos($cat, '2') === false) ||
                            (strpos($cat, 'daily') !== false && strpos($cat, '2') === false)) {
                            $prefinal += (float)$g['grade'];
                        }
                    }

                    if ($second_grade !== null && !$absent_2nd) {
                        $second_total = normScore($prefinal + (float)$second_grade);
                        if ($second_total >= 50) {
                            $course_final = $second_total;
                            $used_attempt = 2;
                        }
                    }

                    // 3rd & 4th attempt
                    $midterm2 = 0;
                    $daily2 = 0;
                    $final3rd = null;
                    $absent3rd = 0;
                    $final4th = null;
                    $absent4th = 0;

                    foreach ($grades as $g) {
                        $cat = strtolower($g['category_name']);
                        if (strpos($cat, 'midterm2') !== false) $midterm2 += (float)$g['grade'];
                        if (strpos($cat, 'daily activities2') !== false || (strpos($cat, 'daily') !== false && strpos($cat, '2') !== false)) $daily2 += (float)$g['grade'];
                        if (strpos($cat, 'final') !== false && (strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false)) {
                            $final3rd = $g['grade'];
                            $absent3rd = (int)$g['absent_1st'];
                        }
                        if (strpos($cat, 'final') !== false && (strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false)) {
                            $final4th = $g['grade'];
                            $absent4th = (int)$g['absent_2nd'];
                        }
                    }

                    $prefinal2 = normScore($midterm2 + $daily2);
                    if ($prefinal2 == 0) $prefinal2 = $prefinal;

                    if ($course_final < 50) {
                        if ($final4th !== null && !$absent4th && normScore($prefinal2 + (float)$final4th) >= 50) {
                            $course_final = normScore($prefinal2 + (float)$final4th);
                            $used_attempt = 4;
                        } elseif ($final3rd !== null && !$absent3rd && normScore($prefinal2 + (float)$final3rd) >= 50) {
                            $course_final = normScore($prefinal2 + (float)$final3rd);
                            $used_attempt = 3;
                        }
                    }
                }

                if ($course_final < 50) {
                    $failed_any = true;
                }

                if ($used_attempt > 1) {
                    $any_second_attempt = true;
                }

                $ects = ($course['ects'] > 0) ? $course['ects'] : 1;
                $stg_score_ects += ($course_final * $ects);
                $stg_total_ects += $ects;
            }

            $stage_averages[$stg] = ($stg_total_ects > 0) ? ($stg_score_ects / $stg_total_ects) : 0;
        }

        if ($failed_any) continue;

        $round = $any_second_attempt ? 2 : 1;
        if ($selected_round === '1' && $round !== 1) continue;
        if ($selected_round === '2' && $round !== 2) continue;

        $stage1 = $stage_averages[1] * 0.50;
        $stage2 = $stage_averages[2] * 0.50;
        $total_avg = $stage1 + $stage2;
        $grade = getEnglishGrade($total_avg);

        $dept_students[] = [
            'id' => $sid,
            'name' => htmlspecialchars($student_map[$sid]['full_name']),
            'round' => $round,
            'stage1' => $stage1,
            'stage2' => $stage2,
            'total' => $total_avg,
            'grade' => $grade,
        ];
    }

    if (empty($dept_students)) continue;

    // Sort descending by total
    usort($dept_students, fn($a, $b) => $b['total'] <=> $a['total']);

    $has_any_data = true;
    $pdf->AddPage();

    $year_display = getGraduationAcademicYear($selected_year);
    
    $round_text = '1<sup>st</sup> &amp; 2<sup>nd</sup> Attempt';
    if ($selected_round === '1') $round_text = '1<sup>st</sup> Attempt';
    if ($selected_round === '2') $round_text = '2<sup>nd</sup> Attempt';

    // Logo
    $img_file = __DIR__ . '/assets/FAM_small.jpg';
    if (file_exists($img_file)) {
        $img_w = 26;
        $img_info = @getimagesize($img_file);
        $aspect = $img_info ? ($img_info[1] / $img_info[0]) : 1;
        $img_h = $img_w * $aspect;
        $img_x = ($pdf->getPageWidth() - $img_w) / 2;
        $img_y = 8;
        $pdf->Image($img_file, $img_x, $img_y, $img_w, $img_h, 'JPG');
        $pdf->SetY($img_y + $img_h + 2);
    } else {
        $pdf->SetY(10);
    }

    // Title
    $pdf->SetFont('helvetica', 'B', 13);
    $pdf->Cell(0, 6, 'Fam Technical & Vocational Institute', 0, 1, 'C');
    $pdf->SetFont('helvetica', 'B', 10.5);
    $pdf->Cell(0, 6, "Passed Students List – Department of {$dept_name}", 0, 1, 'C');
    $pdf->SetFont('helvetica', '', 9.5);
    $pdf->writeHTMLCell(0, 5, '', '', "Academic Year: {$year_display} ({$round_text})", 0, 1, 0, true, 'C');
    $pdf->Ln(4);

    // Draw Header
    $drawTableHeader = function() use ($pdf, $col_w) {
        $pdf->SetFillColor(44, 62, 80);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell($col_w[0], 8, '#', 1, 0, 'C', true);
        $pdf->Cell($col_w[1], 8, '  Student Full Name', 1, 0, 'L', true);
        $pdf->Cell($col_w[2], 8, 'Round', 1, 0, 'C', true);
        $pdf->Cell($col_w[3], 8, 'Stage 1 (50%)', 1, 0, 'C', true);
        $pdf->Cell($col_w[4], 8, 'Stage 2 (50%)', 1, 0, 'C', true);
        $pdf->Cell($col_w[5], 8, 'Total', 1, 0, 'C', true);
        $pdf->Cell($col_w[6], 8, 'Grade', 1, 1, 'C', true);
    };

    $drawTableHeader();

    $fill = false;
    foreach ($dept_students as $i => $s) {
        $h = 7.5;
        if ($pdf->getY() + $h > $pdf->getPageHeight() - 15) {
            $pdf->AddPage();
            $drawTableHeader();
        }

        if ($fill) {
            $pdf->SetFillColor(248, 250, 252);
        } else {
            $pdf->SetFillColor(255, 255, 255);
        }

        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', '', 9);

        // #
        $pdf->Cell($col_w[0], $h, (string)($i + 1), 1, 0, 'C', $fill);

        // Name
        $pdf->Cell($col_w[1], $h, '  ' . $s['name'], 1, 0, 'L', $fill);

        // Round
        if ($s['round'] == 1) {
            $pdf->SetTextColor(5, 150, 105);
        } else {
            $pdf->SetTextColor(217, 119, 6);
        }
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell($col_w[2], $h, (string)$s['round'], 1, 0, 'C', $fill);

        // Stage 1
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->Cell($col_w[3], $h, number_format($s['stage1'], 3), 1, 0, 'C', $fill);

        // Stage 2
        $pdf->Cell($col_w[4], $h, number_format($s['stage2'], 3), 1, 0, 'C', $fill);

        // Total (Centered with bold blue text)
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->SetTextColor(30, 64, 175);
        $pdf->Cell($col_w[5], $h, number_format($s['total'], 3), 1, 0, 'C', $fill);

        // Grade (Centered with bold black text)
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Cell($col_w[6], $h, $s['grade'], 1, 1, 'C', $fill);

        $fill = !$fill;
    }
}

if (!$has_any_data) {
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 12);
    $pdf->Cell(0, 20, 'No students found matching the selected filters.', 0, 1, 'C');
}

$pdf->Output('Ministry_Passed_Students_Report.pdf', 'I');
