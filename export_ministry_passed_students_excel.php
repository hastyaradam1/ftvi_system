<?php
require_once('db_connection.php');
require_once(__DIR__ . '/vendor/autoload.php');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role_id'] != 1 && $_SESSION['role_id'] != 6)) {
    die("Unauthorized");
}

$selected_dept = isset($_GET['department_id']) ? (int) $_GET['department_id'] : 0;
$selected_year = isset($_GET['year']) ? $_GET['year'] : '';
$selected_round = isset($_GET['round']) ? $_GET['round'] : 'all';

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

function getEnglishGrade($avg)
{
    if ($avg >= 90)
        return 'Excellent';
    if ($avg >= 80)
        return 'Very Good';
    if ($avg >= 70)
        return 'Good';
    if ($avg >= 60)
        return 'Medium';
    if ($avg >= 50)
        return 'Pass';
    return 'Fail';
}

$departments = $conn->query("SELECT * FROM department ORDER BY department_name ASC");

$ministry_data = [];

while ($dept = $departments->fetch_assoc()) {
    $dept_id = (int) $dept['department_id'];
    $dept_name = $dept['department_name'];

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
        $student_ids[] = (int) $st['student_id'];
        $student_map[(int) $st['student_id']] = $st;
    }

    if (empty($student_ids))
        continue;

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
        $sid = (int) $row['student_id'];
        $cid = (int) $row['course_id'];
        $student_grades[$sid][$cid][] = $row;
        $student_courses[$sid][$cid] = [
            'semester' => (int) $row['semester'],
            'course_name' => $row['course_name'],
            'ects' => (float) $row['ects']
        ];
    }

    $dept_students = [];

    foreach ($student_ids as $sid) {
        $courses_by_stage = [1 => [], 2 => []];
        $all_semesters = [];
        foreach ($student_courses[$sid] ?? [] as $cid => $info) {
            $sem = (int) $info['semester'];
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
                    if (
                        strpos($cat, '2nd') !== false || strpos($cat, 'second') !== false || strpos($cat, 'attempt') !== false ||
                        strpos($cat, '3rd') !== false || strpos($cat, 'third') !== false ||
                        strpos($cat, '4th') !== false || strpos($cat, 'fourth') !== false
                    ) {
                        continue;
                    }
                    $first_total += (float) $g['grade'];
                    if ((int) $g['absent_1st'] === 1)
                        $absent_1st = 1;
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

                    if ($course_final < 50) {
                        if ($final4th !== null && !$absent4th && normScore($prefinal2 + (float) $final4th) >= 50) {
                            $course_final = normScore($prefinal2 + (float) $final4th);
                            $used_attempt = 4;
                        } elseif ($final3rd !== null && !$absent3rd && normScore($prefinal2 + (float) $final3rd) >= 50) {
                            $course_final = normScore($prefinal2 + (float) $final3rd);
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

        if ($failed_any)
            continue;

        $round = $any_second_attempt ? 2 : 1;
        if ($selected_round === '1' && $round !== 1)
            continue;
        if ($selected_round === '2' && $round !== 2)
            continue;

        $stage1 = $stage_averages[1] * 0.50;
        $stage2 = $stage_averages[2] * 0.50;
        $total_avg = $stage1 + $stage2;
        $grade = getEnglishGrade($total_avg);

        $dept_students[] = [
            'id' => $sid,
            'name' => $student_map[$sid]['full_name'],
            'round' => $round,
            'stage1' => $stage1,
            'stage2' => $stage2,
            'total' => $total_avg,
            'grade' => $grade,
        ];
    }

    if (!empty($dept_students)) {
        usort($dept_students, fn($a, $b) => $b['total'] <=> $a['total']);
        $ministry_data[$dept_name] = $dept_students;
    }
}

$year_display = getGraduationAcademicYear($selected_year);
$round_text = '1ˢᵗ & 2ⁿᵈ Attempt';
if ($selected_round === '1')
    $round_text = '1ˢᵗ Attempt';
if ($selected_round === '2')
    $round_text = '2ⁿᵈ Attempt';

$filename_dept = ($selected_dept > 0 && !empty($ministry_data)) ? array_key_first($ministry_data) : 'All_Departments';
$filename_dept = preg_replace('/[^a-zA-Z0-9_-]/', '_', $filename_dept);
$clean_year = preg_replace('/[^a-zA-Z0-9_-]/', '_', $year_display);
$filename = "Ministry_Passed_Students_{$filename_dept}_{$clean_year}.xlsx";

// Create Spreadsheet
$spreadsheet = new Spreadsheet();
$spreadsheet->getProperties()
    ->setCreator('FTVI')
    ->setTitle('Ministry Passed Students Report');

$logoFile = __DIR__ . '/assets/FAM.png';

if (empty($ministry_data)) {
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Passed Students');

    // Page Setup: Portrait, Narrow Margins, Fit to 1 page wide
    $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
    $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4);
    $sheet->getPageSetup()->setFitToPage(true);
    $sheet->getPageSetup()->setFitToWidth(1);
    $sheet->getPageSetup()->setFitToHeight(0);
    $sheet->getPageSetup()->setHorizontalCentered(true);
    $sheet->setShowGridLines(true);

    $sheet->getPageMargins()->setTop(0.5);
    $sheet->getPageMargins()->setBottom(0.5);
    $sheet->getPageMargins()->setLeft(0.25);
    $sheet->getPageMargins()->setRight(0.25);
    $sheet->getPageMargins()->setHeader(0.3);
    $sheet->getPageMargins()->setFooter(0.3);

    // Column Widths (A through G)
    $sheet->getColumnDimension('A')->setWidth(5.5);
    $sheet->getColumnDimension('B')->setWidth(36.0);
    $sheet->getColumnDimension('C')->setWidth(8.0);
    $sheet->getColumnDimension('D')->setWidth(23.0);
    $sheet->getColumnDimension('E')->setWidth(13.5);
    $sheet->getColumnDimension('F')->setWidth(11.5);
    $sheet->getColumnDimension('G')->setWidth(11.5);

    // Set Header Rows (Rows 1 to 4)
    $sheet->mergeCells('A1:C1');
    $sheet->setCellValue('A1', 'Kurdistan Region – Iraq');
    $sheet->mergeCells('A2:C2');
    $sheet->setCellValue('A2', 'Ministry of Higher Education and Scientific Research');
    $sheet->mergeCells('A3:C3');
    $sheet->setCellValue('A3', 'Fam Technical and Vocational Institute');
    $sheet->mergeCells('A4:C4');
    $sheet->setCellValue('A4', 'Directorate of Registration');

    $sheet->mergeCells('E1:G1');
    $sheet->setCellValue('E1', 'هه‌رێمی كوردستان – عێراق');
    $sheet->mergeCells('E2:G2');
    $sheet->setCellValue('E2', 'وه‌زاره‌تی خوێندنی باڵا و توێژینه‌وه‌ی زانستی');
    $sheet->mergeCells('E3:G3');
    $sheet->setCellValue('E3', 'په‌یمانگه‌ی ته‌كنیكی و پیشه‌یی فام');
    $sheet->mergeCells('E4:G4');
    $sheet->setCellValue('E4', 'بەڕێوەبەرێتی تۆمار');

    $headerLeftRightStyle = [
        'font' => [
            'name' => 'Calibri',
            'bold' => true,
            'size' => 11,
            'color' => ['rgb' => '0F172A'],
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical' => Alignment::VERTICAL_CENTER,
            'wrapText' => false,
        ],
    ];
    $sheet->getStyle('A1:C4')->applyFromArray($headerLeftRightStyle);
    $sheet->getStyle('E1:G4')->applyFromArray($headerLeftRightStyle);
    $sheet->getStyle('A1')->getFont()->setSize(12.5);
    $sheet->getStyle('E1')->getFont()->setSize(12.5);
    $sheet->getStyle('A4')->getFont()->setSize(11.5);
    $sheet->getStyle('E4')->getFont()->setSize(11.5);

    $sheet->getRowDimension(1)->setRowHeight(20);
    $sheet->getRowDimension(2)->setRowHeight(20);
    $sheet->getRowDimension(3)->setRowHeight(20);
    $sheet->getRowDimension(4)->setRowHeight(20);

    $sheet->mergeCells('D1:D5');
    $sheet->getStyle('D1:D5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);

    if (file_exists($logoFile)) {
        $drawing = new Drawing();
        $drawing->setName('FAM Logo');
        $drawing->setDescription('FAM Logo');
        $drawing->setPath($logoFile);
        $drawing->setCoordinates('D1');
        $drawing->setHeight(165);
        $drawing->setOffsetX(4);
        $drawing->setOffsetY(-8);
        $drawing->setWorksheet($sheet);
    }

    $sheet->getRowDimension(5)->setRowHeight(60);
    $sheet->getStyle('A5:G5')->getBorders()->getBottom()->applyFromArray([
        'borderStyle' => Border::BORDER_MEDIUM,
        'color' => ['rgb' => '84CC16'],
    ]);

    $sheet->mergeCells("A7:G7");
    $sheet->setCellValue("A7", 'No passed students found matching the selected filters.');
    $sheet->getStyle("A7")->applyFromArray([
        'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '64748B']],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getRowDimension(7)->setRowHeight(30);
} else {
    $dept_names = array_keys($ministry_data);

    foreach ($dept_names as $dept_idx => $dept_name) {
        $students = $ministry_data[$dept_name];

        if ($dept_idx === 0) {
            $sheet = $spreadsheet->getActiveSheet();
        } else {
            $sheet = $spreadsheet->createSheet();
        }

        // Set Tab Title (max 31 chars, sanitized for Excel)
        $clean_tab_title = preg_replace('/[\\\\\/*?:\[\]]/', '', $dept_name);
        $clean_tab_title = trim($clean_tab_title);
        if (empty($clean_tab_title)) {
            $clean_tab_title = 'Dept ' . ($dept_idx + 1);
        }
        $clean_tab_title = mb_substr($clean_tab_title, 0, 31, 'UTF-8');
        $orig_title = $clean_tab_title;
        $suffix = 1;
        while ($spreadsheet->sheetNameExists($clean_tab_title)) {
            $clean_tab_title = mb_substr($orig_title, 0, 28, 'UTF-8') . '_' . $suffix;
            $suffix++;
        }
        $sheet->setTitle($clean_tab_title);

        // Page Setup: Portrait, Narrow Margins, Fit to 1 page wide
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4);
        $sheet->getPageSetup()->setFitToPage(true);
        $sheet->getPageSetup()->setFitToWidth(1);
        $sheet->getPageSetup()->setFitToHeight(0);
        $sheet->getPageSetup()->setHorizontalCentered(true);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 10);
        $sheet->setShowGridLines(true);

        $sheet->getPageMargins()->setTop(0.5);
        $sheet->getPageMargins()->setBottom(0.5);
        $sheet->getPageMargins()->setLeft(0.25);
        $sheet->getPageMargins()->setRight(0.25);
        $sheet->getPageMargins()->setHeader(0.3);
        $sheet->getPageMargins()->setFooter(0.3);

        // Column Widths (A through G)
        $sheet->getColumnDimension('A')->setWidth(5.5);
        $sheet->getColumnDimension('B')->setWidth(36.0);
        $sheet->getColumnDimension('C')->setWidth(8.0);
        $sheet->getColumnDimension('D')->setWidth(23.0);
        $sheet->getColumnDimension('E')->setWidth(13.5);
        $sheet->getColumnDimension('F')->setWidth(11.5);
        $sheet->getColumnDimension('G')->setWidth(11.5);

        // Set Header Rows (Rows 1 to 4)
        // English Left Header (Columns A:C)
        $sheet->mergeCells('A1:C1');
        $sheet->setCellValue('A1', 'Kurdistan Region – Iraq');
        $sheet->mergeCells('A2:C2');
        $sheet->setCellValue('A2', 'Ministry of Higher Education and Scientific Research');
        $sheet->mergeCells('A3:C3');
        $sheet->setCellValue('A3', 'Fam Technical and Vocational Institute');
        $sheet->mergeCells('A4:C4');
        $sheet->setCellValue('A4', 'Directorate of Registration');

        // Kurdish Right Header (Columns E:G)
        $sheet->mergeCells('E1:G1');
        $sheet->setCellValue('E1', 'هه‌رێمی كوردستان – عێراق');
        $sheet->mergeCells('E2:G2');
        $sheet->setCellValue('E2', 'وه‌زاره‌تی خوێندنی باڵا و توێژینه‌وه‌ی زانستی');
        $sheet->mergeCells('E3:G3');
        $sheet->setCellValue('E3', 'په‌یمانگه‌ی ته‌كنیكی و پیشه‌یی فام');
        $sheet->mergeCells('E4:G4');
        $sheet->setCellValue('E4', 'بەڕێوەبەرێتی تۆمار');

        // Style English & Kurdish Headers
        $headerLeftRightStyle = [
            'font' => [
                'name' => 'Calibri',
                'bold' => true,
                'size' => 11,
                'color' => ['rgb' => '0F172A'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => false,
            ],
        ];
        $sheet->getStyle('A1:C4')->applyFromArray($headerLeftRightStyle);
        $sheet->getStyle('E1:G4')->applyFromArray($headerLeftRightStyle);

        // Top Title line slightly bolder / larger
        $sheet->getStyle('A1')->getFont()->setSize(12.5);
        $sheet->getStyle('E1')->getFont()->setSize(12.5);
        $sheet->getStyle('A4')->getFont()->setSize(11.5);
        $sheet->getStyle('E4')->getFont()->setSize(11.5);

        $sheet->getRowDimension(1)->setRowHeight(20);
        $sheet->getRowDimension(2)->setRowHeight(20);
        $sheet->getRowDimension(3)->setRowHeight(20);
        $sheet->getRowDimension(4)->setRowHeight(20);

        // Center Column D for Logo
        $sheet->mergeCells('D1:D5');
        $sheet->getStyle('D1:D5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);

        // Insert Logo Image into D1
        if (file_exists($logoFile)) {
            $drawing = new Drawing();
            $drawing->setName('FAM Logo');
            $drawing->setDescription('FAM Logo');
            $drawing->setPath($logoFile);
            $drawing->setCoordinates('D1');
            $drawing->setHeight(165);
            $drawing->setOffsetX(4);
            $drawing->setOffsetY(-8);
            $drawing->setWorksheet($sheet);
        }

        // Row 5: Green decorative separator bar
        $sheet->getRowDimension(5)->setRowHeight(60);
        $sheet->getStyle('A5:G5')->getBorders()->getBottom()->applyFromArray([
            'borderStyle' => Border::BORDER_MEDIUM,
            'color' => ['rgb' => '84CC16'], // FAM Green Accent
        ]);

        // Department Title
        $sheet->mergeCells("A7:G7");
        $sheet->setCellValue("A7", "Passed Students List – Department of " . $dept_name);
        $sheet->getStyle("A7")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => '0F294A']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(7)->setRowHeight(22);

        // Meta (Academic Year & Attempt)
        $sheet->mergeCells("A8:G8");
        $sheet->setCellValue("A8", "Academic Year: " . $year_display . " (" . $round_text . ")");
        $sheet->getStyle("A8")->applyFromArray([
            'font' => ['italic' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(8)->setRowHeight(18);

        // Spacer before table headers
        $sheet->getRowDimension(9)->setRowHeight(6);

        // Table Header Row
        $headerTitles = ['#', 'Student Full Name', 'Round', 'Stage 1 (50%)', 'Stage 2 (50%)', 'Total', 'Grade'];
        $cols = ['A', 'B', 'C', 'D', 'E', 'F', 'G'];
        foreach ($headerTitles as $idx => $t) {
            $sheet->setCellValue($cols[$idx] . '10', $t);
        }

        $sheet->getStyle("A10:G10")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '2C3E50']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ]);
        $sheet->getStyle("B10")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $sheet->getRowDimension(10)->setRowHeight(24);

        $curr_row = 11;

        // Table Data Rows
        foreach ($students as $i => $s) {
            $is_zebra = ($i % 2 === 1);
            $bg_color = $is_zebra ? 'F8FAFC' : 'FFFFFF';

            $sheet->setCellValue("A{$curr_row}", $i + 1);
            $sheet->setCellValue("B{$curr_row}", $s['name']);
            $sheet->setCellValue("C{$curr_row}", $s['round']);
            $sheet->setCellValue("D{$curr_row}", (float) number_format($s['stage1'], 3, '.', ''));
            $sheet->setCellValue("E{$curr_row}", (float) number_format($s['stage2'], 3, '.', ''));
            $sheet->setCellValue("F{$curr_row}", (float) number_format($s['total'], 3, '.', ''));
            $sheet->setCellValue("G{$curr_row}", $s['grade']);

            // General Data Row Styling
            $sheet->getStyle("A{$curr_row}:G{$curr_row}")->applyFromArray([
                'font' => ['name' => 'Calibri', 'size' => 10, 'color' => ['rgb' => '1E293B']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg_color]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                ],
            ]);

            // Specific Column Alignments & Styles
            $sheet->getStyle("B{$curr_row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

            // Round color (Round 1: Green, Round 2: Orange)
            $roundColor = ($s['round'] === 1) ? '059669' : 'D97706';
            $sheet->getStyle("C{$curr_row}")->getFont()->setBold(true)->getColor()->setRGB($roundColor);

            // Number Formats
            $sheet->getStyle("D{$curr_row}:F{$curr_row}")->getNumberFormat()->setFormatCode('0.000');

            // Total Score Bold Blue
            $sheet->getStyle("F{$curr_row}")->getFont()->setBold(true)->getColor()->setRGB('1E40AF');

            // Grade Bold
            $sheet->getStyle("G{$curr_row}")->getFont()->setBold(true);

            $sheet->getRowDimension($curr_row)->setRowHeight(20);
            $curr_row++;
        }
    }

    $spreadsheet->setActiveSheetIndex(0);
}

// Send output to browser as XLSX download
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;