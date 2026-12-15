<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in and has the correct role
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 3) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";
$selected_course_id = null;
$selected_stage = null;

// Check if there is a manually selected stage from GET request
if (isset($_GET['stage'])) {
    $selected_stage = intval($_GET['stage']);
}

// Check if there is a manually selected course from GET request
if (isset($_GET['course_id'])) {
    $selected_course_id = intval($_GET['course_id']);
}

// Fetch teacher's assigned courses filtered by stage
$user_id = $_SESSION['user_id'];
$courses = [];

if ($selected_stage) {
    // Determine semesters based on stage: Stage 1 = semesters 1-2, Stage 2 = semesters 3-4
    $semester_start = ($selected_stage == 1) ? 1 : 3;
    $semester_end = ($selected_stage == 1) ? 2 : 4;

    $course_stmt = $conn->prepare("
        SELECT c.course_id, c.course_name, d.department_name 
        FROM assign_teachers_courses a 
        JOIN courses c ON a.course_id = c.course_id 
        JOIN teachers t ON a.teacher_id = t.teacher_id 
        JOIN department d ON c.department_id = d.department_id 
        WHERE t.user_id = ? AND a.suspended = 0 
        AND c.semester >= ? AND c.semester <= ?
        ORDER BY c.course_name ASC
    ");

    if ($course_stmt) {
        $course_stmt->bind_param("iii", $user_id, $semester_start, $semester_end);
        $course_stmt->execute();
        $course_result = $course_stmt->get_result();

        while ($row = $course_result->fetch_assoc()) {
            $courses[] = $row;
        }
        $course_stmt->close();
    } else {
        $error = "Error preparing course query: " . $conn->error;
    }
}

// Shared filter: drop 'Final' and related retry/final-exam categories
$keep_category = function ($c) {
    $name = strtolower(trim($c['category_name'] ?? ''));
    if ($name === '') return false;
    if (strpos($name, 'final') !== false) return false;
    if (preg_match('/\b2nd\b/i', $name)) return false;
    if (strpos($name, 'second') !== false) return false;
    if (strpos($name, 'resit') !== false) return false;
    if (preg_match('/re[-\s]?exam/', $name)) return false;
    if (strpos($name, 'makeup') !== false) return false;
    return true;
};

// Normalization helper for category names
$normalize = function ($s) {
    $s = mb_strtolower(trim((string)$s));
    $s = preg_replace('/\s+/', ' ', $s);
    return $s;
};

// Strip a trailing percentage label like " (20%)" from a template header
$strip_label = function ($s) {
    return preg_replace('/\s*\(\s*\d+(?:\.\d+)?\s*%\s*\)\s*$/', '', (string)$s);
};

// Locate the header row (must contain 'Student ID' and 'Course ID')
$find_header_row = function (array $rows) {
    foreach ($rows as $i => $row) {
        if (!is_array($row)) continue;
        $vals = [];
        foreach ($row as $v) {
            $vals[] = strtolower(trim((string)$v));
        }
        if (in_array('student id', $vals, true) && in_array('course id', $vals, true)) {
            return $i;
        }
    }
    return -1;
};

// ---------------------------------------------------------------------------
// Designed per-course XLSX template download (like manage_grades.php)
// ---------------------------------------------------------------------------
$download_ok = false;
if (isset($_GET['download_template']) && $selected_course_id && $selected_stage) {
    // Only allow teachers to download the template of their own assigned courses
    $assigned_stmt = $conn->prepare("
        SELECT 1 
        FROM assign_teachers_courses a
        JOIN teachers t ON a.teacher_id = t.teacher_id
        WHERE t.user_id = ? AND a.course_id = ?
        LIMIT 1
    ");
    $assigned_stmt->bind_param('ii', $user_id, $selected_course_id);
    $assigned_stmt->execute();
    $assigned_stmt->store_result();
    $download_ok = ($assigned_stmt->num_rows > 0);
    $assigned_stmt->close();
    if (!$download_ok) {
        $error = "You are not assigned to this course.";
    }
}

if ($download_ok) {
    // Students
    $students = [];
    $student_stmt = $conn->prepare("
        SELECT s.student_id, s.full_name 
        FROM students s 
        JOIN courses c ON c.department_id = s.department_id 
        WHERE c.course_id = ? AND s.stage = ? AND s.status = 'active'
        ORDER BY s.full_name ASC
    ");
    $student_stmt->bind_param("ii", $selected_course_id, $selected_stage);
    $student_stmt->execute();
    $student_result = $student_stmt->get_result();
    while ($row = $student_result->fetch_assoc()) {
        $students[] = $row;
    }
    $student_stmt->close();

    // Categories (final / retake columns excluded)
    $categories = [];
    $category_stmt = $conn->prepare("
        SELECT category_id, category_name, percentage
        FROM grade_categories 
        WHERE course_id = ?
    ");
    $category_stmt->bind_param("i", $selected_course_id);
    $category_stmt->execute();
    $category_result = $category_stmt->get_result();
    while ($row = $category_result->fetch_assoc()) {
        $categories[] = $row;
    }
    $category_stmt->close();
    $categories = array_values(array_filter($categories, $keep_category));

    // Existing grades
    $grades = [];
    $grade_stmt = $conn->prepare("
        SELECT g.student_id, g.category_id, g.grade 
        FROM grades g 
        JOIN grade_categories gc ON g.category_id = gc.category_id 
        WHERE gc.course_id = ?
    ");
    $grade_stmt->bind_param("i", $selected_course_id);
    $grade_stmt->execute();
    $grade_result = $grade_stmt->get_result();
    while ($row = $grade_result->fetch_assoc()) {
        $grades[$row['student_id']][$row['category_id']] = $row['grade'];
    }
    $grade_stmt->close();

    // Course info for the banner
    $course_name = '';
    $dept_name = '';
    $info_stmt = $conn->prepare("
        SELECT c.course_name, d.department_name
        FROM courses c
        JOIN department d ON c.department_id = d.department_id
        WHERE c.course_id = ?
    ");
    $info_stmt->bind_param("i", $selected_course_id);
    $info_stmt->execute();
    $info_result = $info_stmt->get_result();
    if ($info_row = $info_result->fetch_assoc()) {
        $course_name = $info_row['course_name'];
        $dept_name = $info_row['department_name'];
    }
    $info_stmt->close();

    require_once __DIR__ . '/vendor/autoload.php';

    $Coord = 'PhpOffice\PhpSpreadsheet\Cell\Coordinate';
    $DV = 'PhpOffice\PhpSpreadsheet\Cell\DataValidation';

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Grades');
    $sheet->setShowGridLines(true);
    $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

    // Column labels: A=Student ID, B=Course ID, C=Student Name, then categories
    $labels = ['Student ID', 'Course ID', 'Student Name'];
    foreach ($categories as $category) {
        $pct = intval($category['percentage']);
        $labels[] = ($pct > 0)
            ? $category['category_name'] . ' (' . $pct . '%)'
            : $category['category_name'];
    }
    $last_col_idx = count($labels);
    $last_col = $Coord::stringFromColumnIndex($last_col_idx);

    // Row plan: 1 banner | 2 subtitle | 3 spacer | 4 header | 5+ data
    $sheet->getRowDimension(3)->setRowHeight(10);

    // Banner
    $sheet->mergeCells('A1:' . $last_col . '1');
    $sheet->setCellValue('A1', 'Grade Upload Template');
    $sheet->getStyle('A1:' . $last_col . '1')->applyFromArray([
        'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
        'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
        'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getStyle('A1:' . $last_col . '1')->getAlignment()->setShrinkToFit(true);
    $sheet->getRowDimension(1)->setRowHeight(36);

    // Subtitle / metadata
    $sheet->mergeCells('A2:' . $last_col . '2');
    $sheet->setCellValue('A2', $course_name .
        '  |  Stage ' . $selected_stage .
        '  |  ' . $dept_name .
        '  |  ' . count($students) . ' students' .
        '  |  ' . count($categories) . ' categories' .
        '  |  ' . date('Y-m-d'));
    $sheet->getStyle('A2:' . $last_col . '2')->applyFromArray([
        'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '1E3A8A']],
        'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']],
        'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getStyle('A2:' . $last_col . '2')->getAlignment()->setShrinkToFit(true);
    $sheet->getRowDimension(2)->setRowHeight(22);

    // Header row
    foreach ($labels as $i => $label) {
        $sheet->setCellValue($Coord::stringFromColumnIndex($i + 1) . '4', $label);
    }
    $sheet->getStyle('A4:' . $last_col . '4')->applyFromArray([
        'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
        'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F172A']],
        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']]],
        'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
    ]);
    $sheet->getRowDimension(4)->setRowHeight(30);

    // Data rows
    $row_num = 5;
    $end_row = 4;
    foreach ($students as $student) {
        $sheet->setCellValue('A' . $row_num, intval($student['student_id']));
        $sheet->setCellValue('B' . $row_num, $selected_course_id);
        $sheet->setCellValue('C' . $row_num, $student['full_name']);

        foreach ($categories as $i => $category) {
            $col_idx = 4 + $i;
            $value = $grades[$student['student_id']][$category['category_id']] ?? null;
            if ($value !== null && $value !== '') {
                $sheet->setCellValue($Coord::stringFromColumnIndex($col_idx) . $row_num, floatval($value));
            }
        }

        $row_num++;
        $end_row = $row_num - 1;
    }

    if ($end_row >= 5) {
        // Borders, banding, alignment and number format for the data area
        $data_range = 'A5:' . $last_col . $end_row;
        $sheet->getStyle($data_range)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']]],
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle('A5:B' . $end_row)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('D5:' . $last_col . $end_row)->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

        // Alternating row banding
        for ($r = 5; $r <= $end_row; $r++) {
            if (($r - 5) % 2 === 1) {
                $sheet->getStyle('A' . $r . ':' . $last_col . $r)
                    ->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F8FAFC');
            }
        }

        // Re-apply a clear border around the visible name and grade cells
        $sheet->getStyle('C5:' . $last_col . $end_row)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']]],
        ]);

        // Grade columns: default number display (no trailing-dot formats like 0.##)
        if (count($categories) > 0) {
            $sheet->getStyle('D5:' . $last_col . $end_row)->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_GENERAL);
        }

        // Freeze the header (and the visible Student Name column) and filter the table
        $sheet->freezePane('D5');
        $sheet->setAutoFilter('A4:' . $last_col . $end_row);

        // Per-category validation: 0 .. category percentage
        foreach ($categories as $i => $category) {
            $pct = intval($category['percentage']);
            if ($pct <= 0) continue;
            $col = $Coord::stringFromColumnIndex(4 + $i);
            $dv = new $DV();
            $dv->setType($DV::TYPE_DECIMAL)
                ->setOperator($DV::OPERATOR_BETWEEN)
                ->setFormula1('0')
                ->setFormula2((string)$pct)
                ->setAllowBlank(true)
                ->setShowInputMessage(true)
                ->setShowErrorMessage(true)
                ->setErrorStyle($DV::STYLE_STOP)
                ->setPromptTitle($category['category_name'])
                ->setPrompt('Enter a value between 0 and ' . $pct . '.')
                ->setErrorTitle('Invalid grade')
                ->setError('Grade for "' . $category['category_name'] . '" must be between 0 and ' . $pct . '.');
            $sheet->setDataValidation($col . '5:' . $col . $end_row, $dv);
        }
    } else {
        $sheet->freezePane('A5');
        $sheet->mergeCells('A5:' . $last_col . '5');
        $sheet->setCellValue('A5', 'No active students found for this stage in the selected course.');
        $sheet->getStyle('A5:' . $last_col . '5')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '64748B']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
    }

    // Column widths (Student ID and Course ID stay hidden helper columns)
    $sheet->getColumnDimension('A')->setWidth(14)->setVisible(false);
    $sheet->getColumnDimension('B')->setWidth(12)->setVisible(false);
    $sheet->getColumnDimension('C')->setWidth(42);
    for ($i = 0; $i < count($categories); $i++) {
        $sheet->getColumnDimension($Coord::stringFromColumnIndex(4 + $i))->setWidth(24);
    }

    // ------------------------------------------------------------------
    // Instructions sheet
    // ------------------------------------------------------------------
    $instructions = [
        ['Grade Upload Template - Instructions', 4],
        ['', 0],
        ['1. Fill in the "Grades" sheet. Do not change the column order or the header names.', 3],
        ['2. Student ID and Course ID are hidden helper columns - do not show, edit, or delete them.', 3],
        ['3. Student Name is pre-filled for this course - do not edit it.', 3],
        ['4. Each category column shows its maximum in the header, for example "Midterm (20%)" means a maximum of 20.', 3],
        ['5. Leave a cell empty to leave that grade untouched. An empty cell is never saved as 0.', 3],
        ['6. Final and retake categories are excluded from this template on purpose.', 3],
        ['7. Save the file as .xlsx (or CSV) and upload it on the Upload Grades page.', 3],
        ['8. The whole file is validated first. If any row has an error, no grades are saved until the errors are fixed.', 3],
        ['', 0],
        ['Tip: download the template again whenever the categories of this course change.', 3],
    ];

    $ins = $spreadsheet->createSheet();
    $ins->setTitle('Instructions');
    $ins->setShowGridLines(true);
    $ins->getColumnDimension('A')->setWidth(120);
    foreach ($instructions as $i => $line) {
        $r = $i + 1;
        if ($line[0] !== '') {
            $ins->setCellValue('A' . $r, $line[0]);
        }
        if ($line[1] === 4) {
            $ins->getStyle('A' . $r)->applyFromArray([
                'font' => ['bold' => true, 'size' => 15, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A8A']],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $ins->getRowDimension($r)->setRowHeight(30);
        } elseif ($line[1] === 3) {
            $ins->getStyle('A' . $r)->applyFromArray([
                'font' => ['size' => 11, 'color' => ['rgb' => '334155']],
                'alignment' => ['vertical' => 'top', 'wrapText' => true],
            ]);
        }
    }

    $spreadsheet->setActiveSheetIndex(0);

    while (ob_get_level() > 0) {
        if (!@ob_end_clean()) break;
    }

    $filename = 'grades_template_course_' . $selected_course_id . '_stage_' . $selected_stage . '.xlsx';
    if (!headers_sent()) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0, must-revalidate');
        header('Pragma: public');
    }

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
    $writer->save('php://output');
    $spreadsheet->disconnectWorksheets();
    unset($spreadsheet);
    exit();
}

// ---------------------------------------------------------------------------
// Handle file upload (CSV or XLSX)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $file_ok = isset($_FILES['grades_csv']) && $_FILES['grades_csv']['error'] === UPLOAD_ERR_OK;

    if (!$file_ok) {
        $error = "Error uploading file.";
    } else {
        $file_tmp = $_FILES['grades_csv']['tmp_name'];
        $file_ext = strtolower(pathinfo($_FILES['grades_csv']['name'], PATHINFO_EXTENSION));
        $raw_rows = [];

        if ($file_ext === 'csv') {
            if (($handle = fopen($file_tmp, 'r')) !== false) {
                while (($row = fgetcsv($handle)) !== false) {
                    $raw_rows[] = $row;
                }
                fclose($handle);
            } else {
                $error = "Failed to open CSV file.";
            }
        } elseif ($file_ext === 'xlsx') {
            if (!class_exists('ZipArchive')) {
                $error = "The server's PHP does not have the ZIP extension enabled, so XLSX files cannot be read. Please contact the server administrator.";
            } else {
                try {
                    require_once __DIR__ . '/vendor/autoload.php';
                    $reader = new \PhpOffice\PhpSpreadsheet\Reader\Xlsx();
                    $imported = $reader->load($file_tmp);
                    $raw_rows = $imported->getActiveSheet()->toArray(null, false, false);
                    $imported->disconnectWorksheets();
                    unset($imported);
                } catch (\Throwable $e) {
                    $error = "Failed to read XLSX file. It may be corrupted or not a valid XLSX file.";
                }
            }
        } else {
            $error = "Invalid file format. Only CSV or XLSX files are allowed.";
        }

        if (empty($error)) {
            $header_idx = $find_header_row($raw_rows);

            if ($header_idx < 0) {
                $error = "Invalid file format. Ensure the file includes 'Student ID' and 'Course ID' columns.";
            } else {
                $header = [];
                foreach ($raw_rows[$header_idx] as $h) {
                    $header[] = trim((string)$h);
                }
                $header_count = count($header);

                // Locate the Student ID / Course ID columns
                $sid_idx = null;
                $cid_idx = null;
                foreach ($header as $i => $h) {
                    $lh = strtolower(trim($h));
                    if ($lh === 'student id' && $sid_idx === null) $sid_idx = $i;
                    if ($lh === 'course id' && $cid_idx === null) $cid_idx = $i;
                }

                if ($sid_idx === null || $cid_idx === null) {
                    $error = "Invalid file format. Ensure it includes 'Student ID' and 'Course ID' columns, along with grade categories.";
                } else {
                    $data_rows = array_slice($raw_rows, $header_idx + 1);

                    // Course ID comes from the first row that has one
                    $course_id = 0;
                    foreach ($data_rows as $raw) {
                        $raw = is_array($raw) ? array_values($raw) : [];
                        if (count($raw) <= max($sid_idx, $cid_idx)) continue;
                        $candidate = intval((string)$raw[$cid_idx]);
                        if ($candidate > 0) {
                            $course_id = $candidate;
                            break;
                        }
                    }

                    if ($course_id <= 0) {
                        $error = "No valid 'Course ID' value found in the file.";
                    } else {
                        // Extract Course ID and ensure the teacher is assigned to it
                        $teacher_id = $_SESSION['user_id'];

                        $course_stmt = $conn->prepare("
                            SELECT 1 
                            FROM assign_teachers_courses a
                            JOIN teachers t ON a.teacher_id = t.teacher_id
                            WHERE t.user_id = ? AND a.course_id = ?
                        ");
                        $course_stmt->bind_param("ii", $teacher_id, $course_id);
                        $course_stmt->execute();
                        $course_stmt->store_result();

                        if ($course_stmt->num_rows === 0) {
                            $error = "You are not assigned to this course.";
                            $course_stmt->close();
                        } else {
                            $course_stmt->close();

                            // Fetch course categories into a normalized map
                            $categories_map = [];
                            $category_stmt = $conn->prepare("SELECT category_id, category_name, percentage FROM grade_categories WHERE course_id = ?");
                            $category_stmt->bind_param("i", $course_id);
                            $category_stmt->execute();
                            $category_result = $category_stmt->get_result();
                            while ($row = $category_result->fetch_assoc()) {
                                $n = $normalize($row['category_name']);
                                $categories_map[$n] = ['id' => $row['category_id'], 'percentage' => $row['percentage'], 'name' => $row['category_name']];
                            }
                            $category_stmt->close();

                            // Columns that are not grade categories
                            $skip_headers = ['student id', 'course id', 'student name', '#'];
                            $csv_columns = []; // index in the row => original header
                            foreach ($header as $i => $h) {
                                $h_trim = trim($h);
                                if ($h_trim === '') continue;
                                if (in_array(strtolower($h_trim), $skip_headers, true)) continue;
                                $csv_columns[$i] = $h_trim;
                            }

                            // Start transaction
                            $conn->begin_transaction();
                            $error_occurred = false;

                            // Prepare statements
                            $find_cat_stmt = $conn->prepare("SELECT category_id, percentage FROM grade_categories WHERE course_id = ? AND LOWER(TRIM(category_name)) = ? LIMIT 1");
                            $insert_cat_stmt = $conn->prepare("INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) VALUES (?, ?, 0, 0)");
                            $check_grade_stmt = $conn->prepare("SELECT 1 FROM grades WHERE student_id = ? AND course_id = ? AND category_id = ? LIMIT 1");
                            $update_grade_stmt = $conn->prepare("UPDATE grades SET grade = ? WHERE student_id = ? AND course_id = ? AND category_id = ?");
                            $insert_grade_stmt = $conn->prepare("INSERT INTO grades (student_id, course_id, category_id, grade) VALUES (?, ?, ?, ?)");

                            if (!$find_cat_stmt || !$insert_cat_stmt || !$check_grade_stmt || !$update_grade_stmt || !$insert_grade_stmt) {
                                $error = 'Database error preparing statements: ' . $conn->error;
                                $conn->rollback();
                            } else {
                                $processed_rows = 0;

                                // Process each data row in the file
                                foreach ($data_rows as $raw) {
                                    $raw = is_array($raw) ? array_values($raw) : [];
                                    if (count($raw) < $header_count) {
                                        $raw = array_pad($raw, $header_count, null);
                                    } elseif (count($raw) > $header_count) {
                                        $raw = array_slice($raw, 0, $header_count);
                                    }

                                    // Skip completely empty rows (trailing rows, spacers)
                                    $all_empty = true;
                                    foreach ($raw as $v) {
                                        if (trim((string)$v) !== '') {
                                            $all_empty = false;
                                            break;
                                        }
                                    }
                                    if ($all_empty) continue;

                                    $student_id = intval((string)$raw[$sid_idx]);
                                    if ($student_id <= 0) continue;

                                    $processed_rows++;

                                    foreach ($csv_columns as $col_idx => $category_header) {
                                        $cell = $raw[$col_idx];
                                        if ($cell === null || trim((string)$cell) === '') {
                                            // Empty cell = leave the existing grade untouched
                                            continue;
                                        }

                                        $grade = floatval($cell);
                                        $norm_name = $normalize($strip_label($category_header));

                                        // Ensure category exists in map; if not, try to find by normalized name in DB
                                        if (!isset($categories_map[$norm_name])) {
                                            $find_cat_stmt->bind_param('is', $course_id, $norm_name);
                                            $find_cat_stmt->execute();
                                            $fr = $find_cat_stmt->get_result();
                                            if ($fr && $fr->num_rows > 0) {
                                                $frow = $fr->fetch_assoc();
                                                $categories_map[$norm_name] = ['id' => $frow['category_id'], 'percentage' => $frow['percentage'], 'name' => $category_header];
                                            } else {
                                                // create category (store the header without its " (20%)" label)
                                                $create_name = $strip_label($category_header);
                                                $insert_cat_stmt->bind_param('is', $course_id, $create_name);
                                                if (!$insert_cat_stmt->execute()) {
                                                    $error = "Failed to create category '$create_name': " . $conn->error;
                                                    $error_occurred = true;
                                                    break 2;
                                                }
                                                $new_id = $insert_cat_stmt->insert_id;
                                                $categories_map[$norm_name] = ['id' => $new_id, 'percentage' => 0, 'name' => $create_name];
                                            }
                                        }

                                        $category_info = $categories_map[$norm_name];
                                        $category_id = $category_info['id'];
                                        $max_pct = $category_info['percentage'];

                                        // Check if grade exceeds the percentage (if percentage known)
                                        if ($max_pct > 0 && $grade > $max_pct) {
                                            $error = "Grade for category '$category_header' exceeds the maximum percentage ({$max_pct}%).";
                                            $error_occurred = true;
                                            break 2;
                                        }

                                        // Update if exists, otherwise insert
                                        $check_grade_stmt->bind_param('iii', $student_id, $course_id, $category_id);
                                        $check_grade_stmt->execute();
                                        $check_grade_stmt->store_result();
                                        if ($check_grade_stmt->num_rows > 0) {
                                            $update_grade_stmt->bind_param('diii', $grade, $student_id, $course_id, $category_id);
                                            if (!$update_grade_stmt->execute()) {
                                                $error = "Failed to update grade for student ID $student_id in category $category_header.";
                                                $error_occurred = true;
                                                break 2;
                                            }
                                        } else {
                                            $insert_grade_stmt->bind_param('iiid', $student_id, $course_id, $category_id, $grade);
                                            if (!$insert_grade_stmt->execute()) {
                                                $error = "Failed to insert grade for student ID $student_id in category $category_header.";
                                                $error_occurred = true;
                                                break 2;
                                            }
                                        }
                                    }
                                }

                                if ($error_occurred || $error) {
                                    $conn->rollback();
                                } else {
                                    $conn->commit();
                                    $success = ($processed_rows > 0)
                                        ? "Grades uploaded successfully ({$processed_rows} students processed)."
                                        : "No student rows found in the file.";
                                }
                            }

                            // close prepared statements if they exist
                            if (isset($find_cat_stmt) && $find_cat_stmt) $find_cat_stmt->close();
                            if (isset($insert_cat_stmt) && $insert_cat_stmt) $insert_cat_stmt->close();
                            if (isset($check_grade_stmt) && $check_grade_stmt) $check_grade_stmt->close();
                            if (isset($update_grade_stmt) && $update_grade_stmt) $update_grade_stmt->close();
                            if (isset($insert_grade_stmt) && $insert_grade_stmt) $insert_grade_stmt->close();
                        }
                    }
                }
            }
        }
    }
}
include 'header.php';
include 'navbar.php'; 
?>



    <div class="container mt-5">
        <h1 class="text-center mb-4">Upload Grades</h1>
        <?php if ($success): ?>
            <div class="alert alert-success"><?php echo $success; ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Select Stage and Course -->
        <form method="GET" class="mb-4" id="filterForm">
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label for="stage" class="form-label">Select Stage <span class="text-danger">*</span></label>
                    <select class="form-select" id="stage" name="stage" required>
                        <option value="" disabled <?php echo ($selected_stage === null) ? 'selected' : ''; ?>>Select Stage</option>
                        <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                        <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label for="course_id" class="form-label">Select Course <span class="text-danger">*</span></label>
                    <select class="form-select" id="course_id" name="course_id" required <?php echo (!$selected_stage) ? 'disabled' : ''; ?>>
                        <?php if (!$selected_stage): ?>
                            <option value="" disabled selected>Please select stage first</option>
                        <?php elseif (empty($courses)): ?>
                            <option value="" disabled selected>No available courses for this stage (<?php echo count($courses); ?> found)</option>
                        <?php else: ?>
                            <option value="" disabled <?php echo ($selected_course_id === null) ? 'selected' : ''; ?>>Select Course</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?php echo $course['course_id']; ?>" 
                                    <?php echo ($selected_course_id == $course['course_id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($course['course_name'] . ' (' . $course['department_name'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>
            </div>
        </form>

        <!-- Download designed XLSX template for the selected course -->
        <?php if ($selected_course_id && $selected_stage): ?>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-4">
                <form method="GET" class="m-0">
                    <input type="hidden" name="course_id" value="<?php echo $selected_course_id; ?>">
                    <input type="hidden" name="stage" value="<?php echo $selected_stage; ?>">
                    <button type="submit" name="download_template" value="1" class="btn btn-success">
                        <i class="fas fa-file-excel me-1"></i> Download Excel Template
                    </button>
                </form>
                <span class="text-muted small">Template columns match this course's grade categories.</span>
            </div>
        <?php else: ?>
            <p class="text-center text-muted mb-4">Select a stage and course to download its grade template.</p>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label for="grades_csv" class="form-label">Upload File (CSV or Excel)</label>
                <input type="file" class="form-control" id="grades_csv" name="grades_csv" accept=".csv,.xlsx" required>
                <div class="form-text">Download the template above, fill in the grades, then upload it here.</div>
            </div>
            <button type="submit" class="btn btn-primary">Upload Grades</button>
        </form>
    </div>
<?php include 'footer.php'; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const stageSelect = document.getElementById('stage');
    const courseSelect = document.getElementById('course_id');
    const filterForm = document.getElementById('filterForm');

    // Enable course dropdown if stage is already selected on page load
    if (stageSelect.value) {
        courseSelect.disabled = false;
    }

    // Handle stage change
    stageSelect.addEventListener('change', function() {
        if (stageSelect.value) {
            const url = new URL(window.location.href);
            url.searchParams.delete('course_id');
            url.searchParams.set('stage', stageSelect.value);
            url.searchParams.delete('download_template');

            window.location.href = url.toString();
        } else {
            courseSelect.value = '';
            courseSelect.disabled = true;
            courseSelect.innerHTML = '<option value="" disabled selected>Please select stage first</option>';
        }
    });

    // Handle course change
    courseSelect.addEventListener('change', function() {
        if (courseSelect.value && !courseSelect.disabled) {
            filterForm.submit();
        }
    });
});
</script>
