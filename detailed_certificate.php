<?php

// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role_id'], [4, 6])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

function isSecondAttemptCategory($category_name) {
    $name = strtolower(trim((string)$category_name));
    return $name === 'attempt'
        || strpos($name, '2nd attempt') !== false
        || strpos($name, 'second attempt') !== false;
}

function hasRealSecondAttemptValue($grade): bool {
    if ($grade === null) {
        return false;
    }

    $numeric_grade = (float)$grade;
    return $numeric_grade != 0.0 || $numeric_grade == -1.0;
}

function getCourseAttemptScores(mysqli $conn, int $student_id, int $course_id, string $attempt_filter = '1st'): ?array {
    $midterm = 0.0;
    $daily_activities = 0.0;
    $final_grade = null;
    $second_attempt_grade = null;

    $stmt = $conn->prepare("
        SELECT gc.category_name, g.grade
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id = ? AND g.course_id = ?
    ");
    $stmt->bind_param("ii", $student_id, $course_id);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $category_name = strtolower(trim((string)$row['category_name']));
        $grade = ($row['grade'] === null) ? null : (float)$row['grade'];

        if ($category_name === 'midterm') {
            $midterm = $grade ?? 0.0;
        } elseif ($category_name === 'daily activities') {
            $daily_activities = $grade ?? 0.0;
        } elseif (isSecondAttemptCategory($category_name)) {
            if (hasRealSecondAttemptValue($grade)) {
                $second_attempt_grade = $grade;
            }
        } elseif ($category_name === 'final') {
            $final_grade = $grade;
        }
    }
    $stmt->close();

    $pre_final = round($midterm + $daily_activities, 2);

    if ($attempt_filter === '2nd') {
        if ($second_attempt_grade === null) {
            return null;
        }

        $used_final = ($second_attempt_grade == -1.0) ? 0.0 : (float)$second_attempt_grade;
        $total_score = round($pre_final + $used_final, 2);

        return [
            'pre_final' => $pre_final,
            'final' => $used_final,
            'total' => $total_score,
            'grade' => ($second_attempt_grade == -1.0) ? 'F' : convertToGrade($total_score),
            'has_attempt' => true
        ];
    }

    $used_final = (float)($final_grade ?? 0.0);
    $total_score = round($pre_final + $used_final, 2);

    return [
        'pre_final' => $pre_final,
        'final' => $used_final,
        'total' => $total_score,
        'grade' => convertToGrade($total_score),
        'has_attempt' => ($second_attempt_grade !== null)
    ];
}

// Handle XLSX download
if (isset($_GET['download_xlsx']) && isset($_GET['student_id'], $_GET['department_id'], $_GET['year'], $_GET['stage'], $_GET['semester'])) {
    $student_id = intval($_GET['student_id']);
    $department_id = intval($_GET['department_id']);
    $year = intval($_GET['year']);
    $stage = intval($_GET['stage']);
    $semester = intval($_GET['semester']);
    $attempt_filter = (isset($_GET['attempt']) && $_GET['attempt'] === '2nd') ? '2nd' : '1st';
    
    // Get student info
    $stmt = $conn->prepare("SELECT full_name FROM students WHERE student_id = ?");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $student = $result->fetch_assoc();
    $student_name = $student['full_name'] ?? 'Unknown';
    $stmt->close();
    
    // Get department name
    $stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
    $stmt->bind_param("i", $department_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $dept = $result->fetch_assoc();
    $dept_name = $dept['department_name'] ?? 'Unknown';
    $stmt->close();
    
    // Get courses
    $courses = [];
    $stmt = $conn->prepare("SELECT course_id, course_name, ects FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
    $stmt->bind_param("iii", $department_id, $year, $semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $courses[] = $row;
    }
    $stmt->close();
    
    // Prepare data
    $data = [];
    $total_weighted_score = 0;
    $total_ects = 0;
    
    foreach ($courses as $course) {
        $score_data = getCourseAttemptScores($conn, $student_id, (int)$course['course_id'], $attempt_filter);
        if ($score_data === null) {
            continue;
        }

        $pre_final = $score_data['pre_final'];
        $final_grade = $score_data['final'];
        $total_score = $score_data['total'];
        $weighted_score = $total_score * $course['ects'];
        $total_weighted_score += $weighted_score;
        $total_ects += $course['ects'];

        $data[] = [
            $course['course_name'],
            number_format($pre_final, 2),
            number_format($final_grade, 2),
            number_format($total_score, 2),
            $course['ects'],
            number_format($weighted_score, 2),
            $score_data['grade']
        ];
    }
    
    $average = $total_ects > 0 ? number_format($total_weighted_score / $total_ects, 2) : 'N/A';
    
    // Generate XLSX file
    $filename = preg_replace('/[^a-z0-9]+/i', '_', $student_name) . '_' . $year . '_Stage' . $stage . '_Sem' . $semester . '_' . $attempt_filter . '_attempt.xlsx';
    
    // Create XLSX content using Office Open XML format
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . "\n";
    $xml .= '<sheetData>' . "\n";
    
    // Helper function to convert column index to Excel column letter
    function getColumnLetter($index) {
        $letter = '';
        while ($index >= 0) {
            $letter = chr(65 + ($index % 26)) . $letter;
            $index = intval($index / 26) - 1;
        }
        return $letter;
    }
    
    // Header row
    $xml .= '<row r="1">' . "\n";
    $headers = ['Course Name', 'Pre-Final', 'Final', 'Total Score', 'ECTS', 'Weighted Score', 'Grade'];
    foreach ($headers as $idx => $header) {
        $col = getColumnLetter($idx);
        $xml .= '<c r="' . $col . '1" t="inlineStr"><is><t>' . htmlspecialchars($header) . '</t></is></c>' . "\n";
    }
    $xml .= '</row>' . "\n";
    
    // Data rows
    foreach ($data as $rowIdx => $rowData) {
        $rowNum = $rowIdx + 2;
        $xml .= '<row r="' . $rowNum . '">' . "\n";
        foreach ($rowData as $colIdx => $cellValue) {
            $col = getColumnLetter($colIdx);
            $xml .= '<c r="' . $col . $rowNum . '" t="inlineStr"><is><t>' . htmlspecialchars($cellValue) . '</t></is></c>' . "\n";
        }
        $xml .= '</row>' . "\n";
    }
    
    // Summary row
    $summaryRow = count($data) + 3;
    $xml .= '<row r="' . $summaryRow . '">' . "\n";
    $xml .= '<c r="' . getColumnLetter(0) . $summaryRow . '" t="inlineStr"><is><t>Average Weighted Score:</t></is></c>' . "\n";
    $xml .= '<c r="' . getColumnLetter(1) . $summaryRow . '" t="inlineStr"><is><t>' . htmlspecialchars($average) . '</t></is></c>' . "\n";
    $xml .= '</row>' . "\n";
    
    $xml .= '</sheetData>' . "\n";
    $xml .= '</worksheet>';
    
    // Create a proper XLSX file structure
    $tempDir = sys_get_temp_dir();
    $tempFile = tempnam($tempDir, 'xlsx_');
    $zip = new ZipArchive();
    
    if ($zip->open($tempFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
        // Add worksheet
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        
        // Add minimal required files for XLSX
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');
        
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');
        
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>');
        
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
<sheets>
<sheet name="Sheet1" sheetId="1" r:id="rId1"/>
</sheets>
</workbook>');
        
        $zip->close();
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tempFile));
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        
        readfile($tempFile);
        unlink($tempFile);
        exit();
    } else {
        die('Error creating XLSX file');
    }
}

// Fetch departments
$departments = [];
$dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
$dept_stmt->execute();
$dept_result = $dept_stmt->get_result();
while ($row = $dept_result->fetch_assoc()) {
    $departments[] = $row;
}
$dept_stmt->close();

$selected_department_id = null;
$selected_year = isset($_GET['year']) ? intval($_GET['year']) : date('Y');
$selected_stage = null;
$selected_semester = null;
$selected_attempt = (isset($_GET['attempt']) && $_GET['attempt'] === '2nd') ? '2nd' : '1st';
$students = [];
$courses = [];

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['department_id'], $_GET['year'], $_GET['stage'], $_GET['semester'])) {
    $selected_department_id = intval($_GET['department_id']);
    $selected_year = isset($_GET['year']) ? intval($_GET['year']) : date('Y');
    $selected_stage = intval($_GET['stage']);
    $selected_semester = intval($_GET['semester']);
    $selected_attempt = (isset($_GET['attempt']) && $_GET['attempt'] === '2nd') ? '2nd' : '1st';

    $current_year = date('Y');
    $is_past_year = ($selected_year < $current_year);
    $students_list = [];

    // PRIMARY STRATEGY: Get students who have grades for courses in the selected year/semester/department
    // This works for ALL years (past, present, future) and shows the actual students who took courses
    try {
        $student_sql = "
            SELECT DISTINCT g.student_id
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            JOIN courses c ON gc.course_id = c.course_id
            WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
        ";
        if ($selected_attempt === '2nd') {
            $student_sql .= " AND (
                (
                    LOWER(gc.category_name) = 'attempt'
                    OR LOWER(gc.category_name) LIKE '%2nd attempt%'
                    OR LOWER(gc.category_name) LIKE '%second attempt%'
                )
                AND (g.grade IS NOT NULL AND g.grade != 0)
            )";
        }

        $stmt = $conn->prepare($student_sql);
        if ($stmt) {
            $stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_semester);
            $stmt->execute();
            $result = $stmt->get_result();
            $student_ids_with_grades = [];
            while ($row = $result->fetch_assoc()) {
                $student_ids_with_grades[] = $row['student_id'];
            }
            $stmt->close();

            // Get student details for those who have grades
            if (!empty($student_ids_with_grades)) {
                $placeholders = implode(',', array_fill(0, count($student_ids_with_grades), '?'));
                $stmt = $conn->prepare("SELECT DISTINCT student_id, full_name FROM students WHERE student_id IN ($placeholders) ORDER BY full_name ASC");
                $types = str_repeat('i', count($student_ids_with_grades));
                $stmt->bind_param($types, ...$student_ids_with_grades);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $students_list[$row['student_id']] = $row;
                }
                $stmt->close();
            }
        }
    } catch (Exception $e) {
        error_log("Error fetching students from grades: " . $e->getMessage());
    }

    // For current/future years: Also add students from students table if no grades exist yet
    if (!$is_past_year && $selected_attempt === '1st') {
        try {
            // Determine expected stage based on semester: sem 1-2 = Stage 1, sem 3-4 = Stage 2
            $expected_stage = ($selected_semester <= 2) ? 1 : 2;
            
            // Only add students if the selected stage matches the expected stage for this semester
            if ($selected_stage == $expected_stage) {
                $stmt = $conn->prepare("
                    SELECT student_id, full_name 
                    FROM students 
                    WHERE department_id = ? AND year = ? AND stage = ?
                    ORDER BY full_name ASC
                ");
                if ($stmt) {
                    $stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_stage);
                    $stmt->execute();
                    $result = $stmt->get_result();
                    while ($row = $result->fetch_assoc()) {
                        // Add if not already in the list (merge with existing students from grades)
                        if (!isset($students_list[$row['student_id']])) {
                            $students_list[$row['student_id']] = $row;
                        }
                    }
                    $stmt->close();
                }
            }
        } catch (Exception $e) {
            error_log("Error fetching students from students table: " . $e->getMessage());
        }
    }

    // Convert associative array to indexed array
    $students = array_values($students_list);

    // Fetch courses
    $course_stmt = $conn->prepare("SELECT course_id, course_name, ects FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
    $course_stmt->bind_param("iii", $selected_department_id, $selected_year, $selected_semester);
    $course_stmt->execute();
    $course_result = $course_stmt->get_result();
    while ($row = $course_result->fetch_assoc()) {
        $courses[] = $row;
    }
    $course_stmt->close();
}

function convertToGrade($score) {
    if ($score >= 95) return "A+";
    if ($score >= 90) return "A";
    if ($score >= 85) return "B+";
    if ($score >= 80) return "B";
    if ($score >= 75) return "C+";
    if ($score >= 70) return "C";
    if ($score >= 65) return "D+";
    if ($score >= 60) return "D";
    if ($score >= 55) return "E+";
    if ($score >= 50) return "E";
    return "F";
}

include 'header.php';
include 'navbar.php';
?>

<style>
    * {
        box-sizing: border-box;
    }

    body {
        background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
        min-height: 100vh;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    }

    .page-container {
        padding: 2rem 1rem;
        max-width: 1600px;
        margin: 0 auto;
    }

    .page-header {
        text-align: center;
        margin-bottom: 2.5rem;
        padding: 2.5rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
        position: relative;
        overflow: hidden;
    }

    .page-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
        animation: pulse 4s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 0.8; }
    }

    .page-header h1 {
        font-size: 2.5rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        position: relative;
        z-index: 1;
    }

    .page-header .subtitle {
        font-size: 1.1rem;
        color: rgba(255, 255, 255, 0.95);
        font-weight: 300;
        position: relative;
        z-index: 1;
    }

    .filter-section {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2.5rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        transition: all 0.3s ease;
    }

    .filter-section:hover {
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.12);
    }

    .filter-header {
        display: flex;
        align-items: center;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid #f0f0f0;
    }

    .filter-header-icon {
        font-size: 1.5rem;
        margin-right: 0.75rem;
        color: #667eea;
    }

    .filter-header h3 {
        margin: 0;
        font-size: 1.5rem;
        font-weight: 600;
        color: #2c3e50;
    }

    .filter-form {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
        gap: 1.5rem;
        align-items: end;
    }

    .form-group {
        margin-bottom: 0;
    }

    .form-label {
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.75rem;
        font-size: 0.95rem;
        display: block;
    }

    .form-label .required {
        color: #dc3545;
        margin-left: 3px;
    }

    .form-select,
    .form-control {
        border: 2px solid #e0e0e0;
        border-radius: 10px;
        padding: 0.875rem 1rem;
        font-size: 0.95rem;
        transition: all 0.3s ease;
        background-color: #ffffff;
        width: 100%;
        appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 12 12'%3E%3Cpath fill='%23333' d='M6 9L1 4h10z'/%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: right 1rem center;
        padding-right: 2.5rem;
    }

    .form-select:focus,
    .form-control:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .form-select:hover,
    .form-control:hover {
        border-color: #c0c0c0;
    }

    .btn-filter {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        border-radius: 10px;
        padding: 0.875rem 2rem;
        color: white;
        font-weight: 600;
        font-size: 1rem;
        cursor: pointer;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 0.5rem;
        height: fit-content;
    }

    .btn-filter:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(102, 126, 234, 0.4);
        background: linear-gradient(135deg, #5568d3 0%, #6a3f8f 100%);
    }

    .btn-filter:active {
        transform: translateY(0);
    }

    .btn-filter-icon {
        font-size: 1.1rem;
    }

    .certificate-container {
        display: grid;
        gap: 2rem;
    }

    .student-certificate {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
        transition: all 0.3s ease;
        animation: fadeIn 0.5s ease-in;
    }

    @keyframes fadeIn {
        from {
            opacity: 0;
            transform: translateY(20px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .student-certificate:hover {
        box-shadow: 0 6px 25px rgba(0, 0, 0, 0.12);
    }

    .student-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 1.5rem;
        padding-bottom: 1rem;
        border-bottom: 2px solid #f0f0f0;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .student-name {
        font-size: 1.5rem;
        font-weight: 700;
        color: #2c3e50;
        margin: 0;
        display: flex;
        align-items: center;
        gap: 0.75rem;
    }

    .student-name-icon {
        font-size: 1.75rem;
        color: #667eea;
    }

    .download-btn {
        background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        border: none;
        border-radius: 10px;
        padding: 0.75rem 1.5rem;
        color: white;
        font-weight: 600;
        font-size: 0.95rem;
        cursor: pointer;
        transition: all 0.3s ease;
        box-shadow: 0 4px 15px rgba(16, 185, 129, 0.3);
        display: inline-flex;
        align-items: center;
        gap: 0.5rem;
        text-decoration: none;
    }

    .download-btn:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 20px rgba(16, 185, 129, 0.4);
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        color: white;
        text-decoration: none;
    }

    .grades-table-container {
        overflow-x: auto;
        margin-bottom: 1.5rem;
        border-radius: 12px;
        border: 1px solid #e0e0e0;
    }

    .grades-table {
        width: 100%;
        border-collapse: collapse;
        background: #ffffff;
        font-size: 0.95rem;
    }

    .grades-table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .grades-table thead th {
        padding: 1rem;
        text-align: left;
        font-weight: 600;
        font-size: 0.9rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        white-space: nowrap;
    }

    .grades-table tbody tr {
        border-bottom: 1px solid #f0f0f0;
        transition: background-color 0.2s ease;
    }

    .grades-table tbody tr:hover {
        background-color: #f8f9fa;
    }

    .grades-table tbody tr:last-child {
        border-bottom: none;
    }

    .grades-table tbody td {
        padding: 1rem;
        color: #2c3e50;
    }

    .grade-badge {
        display: inline-block;
        font-weight: 700;
        font-size: 0.9rem;
        text-align: center;
        min-width: 45px;
    }

    .grade-badge-fail {
        padding: 0.4rem 0.8rem;
        border-radius: 6px;
        color: white;
        background-color: #dc2626;
    }

    .summary-section {
        background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
        border-radius: 12px;
        padding: 1.5rem;
        margin-top: 1.5rem;
        border: 2px solid #e0e0e0;
    }

    .summary-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 1rem;
    }

    .summary-label {
        font-weight: 600;
        color: #2c3e50;
        font-size: 1.1rem;
    }

    .summary-value {
        font-weight: 700;
        color: #667eea;
        font-size: 1.3rem;
    }

    .no-results {
        text-align: center;
        padding: 3rem 2rem;
        background: #ffffff;
        border-radius: 16px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
    }

    .no-results-icon {
        font-size: 4rem;
        margin-bottom: 1rem;
        opacity: 0.5;
    }

    .no-results h3 {
        color: #6b7280;
        font-weight: 600;
        margin-bottom: 0.5rem;
    }

    .no-results p {
        color: #9ca3af;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .page-header h1 {
            font-size: 2rem;
        }

        .student-header {
            flex-direction: column;
            align-items: flex-start;
        }
    }

    @media (max-width: 992px) {
        .page-container {
            padding: 1.5rem 0.75rem;
        }

        .filter-section {
            padding: 1.5rem;
        }

        .filter-form {
            grid-template-columns: 1fr;
        }

        .student-certificate {
            padding: 1.5rem;
        }

        .grades-table-container {
            padding: 0.5rem;
        }

        .grades-table thead th,
        .grades-table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.85rem;
        }
    }

    @media (max-width: 768px) {
        .page-header {
            padding: 1.5rem 1rem;
            border-radius: 12px;
        }

        .page-header h1 {
            font-size: 1.75rem;
        }

        .page-header .subtitle {
            font-size: 1rem;
        }

        .filter-section {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .filter-header h3 {
            font-size: 1.25rem;
        }

        .student-certificate {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .student-name {
            font-size: 1.25rem;
        }

        .grades-table-container {
            border-radius: 8px;
            -webkit-overflow-scrolling: touch;
        }

        .grades-table {
            min-width: 700px;
        }

        .grades-table thead th,
        .grades-table tbody td {
            padding: 0.65rem 0.4rem;
            font-size: 0.8rem;
        }

        .summary-section {
            padding: 1.25rem;
        }

        .summary-label {
            font-size: 1rem;
        }

        .summary-value {
            font-size: 1.15rem;
        }
    }

    @media (max-width: 576px) {
        .page-container {
            padding: 1rem 0.5rem;
        }

        .page-header h1 {
            font-size: 1.5rem;
        }

        .filter-section {
            padding: 1rem;
        }

        .btn-filter {
            width: 100%;
            padding: 1rem;
        }

        .student-certificate {
            padding: 1rem;
        }

        .student-name {
            font-size: 1.1rem;
        }

        .download-btn {
            width: 100%;
            justify-content: center;
        }
    }

    /* Print styles */
    @media print {
        body {
            background: white;
        }

        .page-header {
            background: #667eea;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .filter-section {
            display: none;
        }

        .student-certificate {
            break-inside: avoid;
            box-shadow: none;
            border: 1px solid #ddd;
            margin-bottom: 2rem;
        }

        .download-btn {
            display: none;
        }
    }
</style>

<div class="page-container">
    <div class="page-header">
        <h1>📋 Detailed Certificate</h1>
        <p class="subtitle">Comprehensive Academic Performance Report</p>
    </div>

    <!-- Filter Section -->
    <div class="filter-section">
        <div class="filter-header">
            <span class="filter-header-icon">🔍</span>
            <h3>Filter Criteria</h3>
        </div>
        <form method="GET" class="filter-form">
            <div class="form-group">
                <label class="form-label">
                    Department <span class="required">*</span>
                </label>
                <select name="department_id" class="form-select" required>
                    <option value="">Select a department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo $department['department_id']; ?>" 
                            <?php echo ($selected_department_id == $department['department_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($department['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label">
                    Academic Year <span class="required">*</span>
                </label>
                <select name="year" class="form-select" required>
                    <option value="">Select year</option>
                    <?php 
                    // Show years from 2024-2025 to 2029-2030
                    for ($year = 2024; $year <= 2029; $year++): 
                        $nextYear = $year + 1;
                    ?>
                        <option value="<?php echo $year; ?>" 
                            <?php echo ($selected_year == $year) ? 'selected' : ''; ?>>
                            <?php echo $year . '-' . $nextYear; ?>
                        </option>
                    <?php endfor; ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label">
                    Stage <span class="required">*</span>
                </label>
                <select name="stage" id="stage" class="form-select" required>
                    <option value="">Select stage</option>
                    <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                    <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label">
                    Semester <span class="required">*</span>
                </label>
                <select name="semester" id="semester" class="form-select" required <?php echo (!$selected_stage ? 'disabled' : ''); ?>>
                    <option value="">Select semester</option>
                    <?php 
                    if ($selected_stage == 1) {
                        // Stage 1: semesters 1, 2
                        for ($semester = 1; $semester <= 2; $semester++): ?>
                            <option value="<?php echo $semester; ?>" 
                                <?php echo ($selected_semester == $semester) ? 'selected' : ''; ?>>
                                Semester <?php echo $semester; ?>
                            </option>
                        <?php endfor;
                    } elseif ($selected_stage == 2) {
                        // Stage 2: semesters 3, 4
                        for ($semester = 3; $semester <= 4; $semester++): ?>
                            <option value="<?php echo $semester; ?>" 
                                <?php echo ($selected_semester == $semester) ? 'selected' : ''; ?>>
                                Semester <?php echo $semester; ?>
                            </option>
                        <?php endfor;
                    } else {
                        // No stage selected - show all semesters
                        for ($semester = 1; $semester <= 4; $semester++): ?>
                            <option value="<?php echo $semester; ?>" 
                                <?php echo ($selected_semester == $semester) ? 'selected' : ''; ?>>
                                Semester <?php echo $semester; ?>
                            </option>
                        <?php endfor;
                    }
                    ?>
                </select>
            </div>

            <div class="form-group">
                <label class="form-label">
                    Attempt <span class="required">*</span>
                </label>
                <select name="attempt" class="form-select" required>
                    <option value="1st" <?php echo ($selected_attempt === '1st') ? 'selected' : ''; ?>>1st Attempt</option>
                    <option value="2nd" <?php echo ($selected_attempt === '2nd') ? 'selected' : ''; ?>>2nd Attempt</option>
                </select>
            </div>

            <div class="form-group">
                <button type="submit" class="btn-filter">
                    <span class="btn-filter-icon">🔎</span>
                    Apply Filters
                </button>
            </div>
        </form>
    </div>

    <!-- Results Section -->
    <?php if (!empty($students) && !empty($courses)): ?>
        <div class="certificate-container">
            <?php foreach ($students as $student): ?>
                <div class="student-certificate">
                    <div class="student-header">
                        <h2 class="student-name">
                            <span class="student-name-icon">👤</span>
                            <?php echo htmlspecialchars($student['full_name']); ?>
                        </h2>
                        <a href="?download_xlsx=1&student_id=<?php echo $student['student_id']; ?>&department_id=<?php echo $selected_department_id; ?>&year=<?php echo $selected_year; ?>&stage=<?php echo $selected_stage; ?>&semester=<?php echo $selected_semester; ?>&attempt=<?php echo urlencode($selected_attempt); ?>" 
                           class="download-btn">
                            <span>📥</span>
                            Download XLSX
                        </a>
                    </div>

                    <div class="grades-table-container">
                        <table class="grades-table">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>Pre-Final</th>
                                    <th>Final</th>
                                    <th>Total Score</th>
                                    <th>ECTS</th>
                                    <th>Weighted Score</th>
                                    <th>Grade</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $total_weighted_score = 0;
                                $total_ects = 0;
                                foreach ($courses as $course): 
                                    $score_data = getCourseAttemptScores($conn, (int)$student['student_id'], (int)$course['course_id'], $selected_attempt);
                                    if ($score_data === null) {
                                        continue;
                                    }

                                    $pre_final = $score_data['pre_final'];
                                    $final_grade = $score_data['final'];
                                    $total_score = $score_data['total'];
                                    $weighted_score = $total_score * $course['ects'];
                                    $total_weighted_score += $weighted_score;
                                    $total_ects += $course['ects'];
                                    $grade = $score_data['grade'];
                                    $gradeClass = ($grade === 'F') ? 'grade-badge grade-badge-fail' : 'grade-badge';
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($course['course_name']); ?></strong></td>
                                    <td><?php echo number_format($pre_final, 2); ?></td>
                                    <td><?php echo number_format($final_grade, 2); ?></td>
                                    <td><strong><?php echo number_format($total_score, 2); ?></strong></td>
                                    <td><?php echo $course['ects']; ?></td>
                                    <td><?php echo number_format($weighted_score, 2); ?></td>
                                    <td>
                                        <span class="<?php echo $gradeClass; ?>">
                                            <?php echo $grade; ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="summary-section">
                        <div class="summary-row">
                            <span class="summary-label">Average Weighted Score:</span>
                            <span class="summary-value">
                                <?php echo ($total_ects > 0) ? number_format($total_weighted_score / $total_ects, 2) : 'N/A'; ?>
                            </span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['department_id'], $_GET['year'], $_GET['stage'], $_GET['semester'])): ?>
        <div class="no-results">
            <div class="no-results-icon">📭</div>
            <h3>No Results Found</h3>
            <p>No students or courses match the selected criteria. Please try different filter options.</p>
        </div>
    <?php else: ?>
        <div class="no-results">
            <div class="no-results-icon">🔍</div>
            <h3>Select Filter Criteria</h3>
            <p>Please select a department, year, stage, and semester to view detailed certificates.</p>
        </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const stageSelect = document.getElementById('stage');
    const semesterSelect = document.getElementById('semester');
    
    // Function to update semester options based on selected stage
    function updateSemesters() {
        const stageValue = stageSelect.value;
        
        // Clear current options except the first one
        const firstOption = semesterSelect.querySelector('option[value=""]');
        semesterSelect.innerHTML = '';
        if (firstOption) {
            semesterSelect.appendChild(firstOption);
        } else {
            const defaultOption = document.createElement('option');
            defaultOption.value = '';
            defaultOption.textContent = 'Select semester';
            semesterSelect.appendChild(defaultOption);
        }
        
        if (stageValue === '1') {
            // Stage 1: semesters 1, 2
            for (let i = 1; i <= 2; i++) {
                const option = document.createElement('option');
                option.value = i;
                option.textContent = 'Semester ' + i;
                semesterSelect.appendChild(option);
            }
            semesterSelect.disabled = false;
        } else if (stageValue === '2') {
            // Stage 2: semesters 3, 4
            for (let i = 3; i <= 4; i++) {
                const option = document.createElement('option');
                option.value = i;
                option.textContent = 'Semester ' + i;
                semesterSelect.appendChild(option);
            }
            semesterSelect.disabled = false;
        } else {
            // No stage selected - disable semester
            semesterSelect.disabled = true;
            semesterSelect.value = '';
        }
    }
    
    // Update semesters when stage changes
    stageSelect.addEventListener('change', function() {
        updateSemesters();
    });
    
    // Initialize on page load if stage is already selected
    if (stageSelect.value) {
        updateSemesters();
        // Restore selected semester if it's valid for the stage
        const currentSemester = <?php echo $selected_semester ? $selected_semester : 'null'; ?>;
        if (currentSemester) {
            const option = semesterSelect.querySelector('option[value="' + currentSemester + '"]');
            if (option) {
                semesterSelect.value = currentSemester;
            }
        }
    }
});
</script>

<?php include 'footer.php'; ?>

