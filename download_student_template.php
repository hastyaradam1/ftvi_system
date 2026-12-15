<?php

// Log fatal errors to a file so deploy issues can be diagnosed
ini_set('log_errors', '1');
ini_set('display_errors', '0');
error_reporting(E_ALL);

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        $line = date('c') . ' | ' . $err['message'] . ' | ' . $err['file'] . ':' . $err['line'] . PHP_EOL;
        @file_put_contents(__DIR__ . '/download_student_template_error.log', $line, FILE_APPEND);
        if (isset($_GET['debug'])) {
            if (!headers_sent()) {
                header('Content-Type: text/plain; charset=UTF-8');
            }
            echo "\n\nTemplate error: " . $err['message'] . ' in ' . $err['file'] . ':' . $err['line'] . "\n";
        }
    }
});

// Start session
session_start();

// Only admins can download the template
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection (the template still works without it)
$conn = null;
try {
    include 'db_connection.php';
} catch (Throwable $e) {
    $conn = null;
}

// ---------------------------------------------------------------------------
// Load department names (used for the Department dropdown in the template)
// ---------------------------------------------------------------------------
$departments = [];
$dept_result = ($conn instanceof mysqli) ? $conn->query("SELECT department_name FROM department ORDER BY department_name") : false;
if ($dept_result) {
    while ($dept_row = $dept_result->fetch_assoc()) {
        $dept_name = trim($dept_row['department_name']);
        if ($dept_name !== '') {
            $departments[] = $dept_name;
        }
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------
function xml_esc($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

$shared_strings = [];

function shared_index(&$shared, $value)
{
    $key = (string)$value;
    $index = array_search($key, $shared, true);
    if ($index === false) {
        $shared[] = $key;
        $index = count($shared) - 1;
    }
    return $index;
}

function s_cell(&$shared, $ref, $value, $style = 0)
{
    $index = shared_index($shared, $value);
    return '<c r="' . $ref . '" t="s" s="' . $style . '"><v>' . $index . '</v></c>';
}

function n_cell($ref, $value, $style = 0)
{
    return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
}

function excel_serial($date)
{
    $dt = DateTime::createFromFormat('Y-m-d', $date, new DateTimeZone('UTC'));
    if (!$dt) {
        return 0;
    }
    return (int)round($dt->getTimestamp() / 86400) + 25569;
}

$headers = [
    'Username', 'Password', 'Full Name', 'Email', 'Date of Birth',
    'Gender', 'Blood Type', 'Address', 'Phone Number', 'Last Graduated Place',
    'Last Graduated Year', 'Grade', 'Department Name',
];
$widths = [18, 16, 24, 28, 16, 12, 14, 30, 18, 26, 18, 10, 32];
$letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M'];

// ---------------------------------------------------------------------------
// Sheet 1: Students
// ---------------------------------------------------------------------------
$cols = '';
foreach ($widths as $i => $width) {
    $n = $i + 1;
    $cols .= '<col min="' . $n . '" max="' . $n . '" width="' . $width . '" customWidth="1"/>';
}

$header_row = '<row r="1" ht="26" customHeight="1">';
foreach ($headers as $i => $header) {
    $header_row .= s_cell($shared_strings, $letters[$i] . '1', $header, 1);
}
$header_row .= '</row>';

$sample_dept_1 = isset($departments[0]) ? $departments[0] : '';
$sample_dept_2 = isset($departments[1]) ? $departments[1] : $sample_dept_1;

// Sample row data: Full Name, Date of Birth, Gender, Blood Type, Address, Phone Number, Last Graduated Place, Last Graduated Year, Grade, Department Name
$samples = [
    [
        'full_name' => 'Ahmed Ali',
        'dob' => '2004-05-15',
        'gender' => 'Male',
        'blood_type' => 'O+',
        'address' => 'Erbil - Kuran',
        'phone' => '07501234567',
        'school' => 'Raparin High School',
        'year' => '2024',
        'grade' => '85.5',
        'dept' => $sample_dept_1,
    ],
    [
        'full_name' => 'Sara Hassan',
        'dob' => '2005-09-02',
        'gender' => 'Female',
        'blood_type' => 'A+',
        'address' => 'Sulaymaniyah - Salim Street',
        'phone' => '07709876543',
        'school' => 'Raparin High School',
        'year' => '2023',
        'grade' => '91',
        'dept' => $sample_dept_2,
    ],
];

// Helper to generate username from full name: first.second in lowercase
function make_username_from_fullname($name)
{
    $name = trim($name);
    $parts = preg_split('/\s+/', $name);
    $first = isset($parts[0]) ? preg_replace('/[^a-zA-Z0-9]/', '', $parts[0]) : '';
    $second = isset($parts[1]) ? preg_replace('/[^a-zA-Z0-9]/', '', $parts[1]) : '';
    $user = strtolower(trim($first . ($second !== '' ? '.' . $second : '')));
    return $user !== '' ? $user : 'student';
}

// Password is generated from the last 6 digits of the phone number
function phone_password($phone)
{
    $digits = preg_replace('/\D/', '', (string)$phone);
    return substr($digits, -6);
}

$sample_rows = '';
foreach ($samples as $row_offset => $sample) {
    $row_number = $row_offset + 2;
    $computed_user = make_username_from_fullname($sample['full_name']);
    $sample_rows .= '<row r="' . $row_number . '">';
    // Column A: Username formula (lower(first.second) from C), with fallback value
    $sample_rows .= '<c r="A' . $row_number . '" t="str">'
        . '<f>IF(C' . $row_number . '="","",LOWER(IF(ISNUMBER(FIND(" ",TRIM(C' . $row_number . '))),LEFT(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))-1)&amp;"."&amp;LEFT(MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255),IF(ISNUMBER(FIND(" ",MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255))),FIND(" ",MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255))-1,LEN(MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255)))),TRIM(C' . $row_number . '))))</f>'
        . '<v>' . xml_esc($computed_user) . '</v></c>';

    // Column B: Password formula taking last 6 digits of Phone Number (I)
    $sample_rows .= '<c r="B' . $row_number . '" t="str"><f>RIGHT(I' . $row_number . ',6)</f>'
        . '<v>' . xml_esc(phone_password($sample['phone'])) . '</v></c>';

    // Column C: Full Name
    $sample_rows .= s_cell($shared_strings, 'C' . $row_number, $sample['full_name'], 0);

    // Column D: Email formula built from Username (A)
    $sample_rows .= '<c r="D' . $row_number . '" t="str">'
        . '<f>IF(A' . $row_number . '="","",A' . $row_number . '&amp;"@ftvi.edu.iq")</f>'
        . '<v>' . xml_esc($computed_user . '@ftvi.edu.iq') . '</v></c>';

    // Column E: Date of Birth
    $sample_rows .= n_cell('E' . $row_number, excel_serial($sample['dob']), 2);

    // Column F: Gender
    $sample_rows .= s_cell($shared_strings, 'F' . $row_number, $sample['gender'], 0);

    // Column G: Blood Type
    $sample_rows .= s_cell($shared_strings, 'G' . $row_number, $sample['blood_type'], 0);

    // Column H: Address
    $sample_rows .= s_cell($shared_strings, 'H' . $row_number, $sample['address'], 0);

    // Column I: Phone Number (Style 5 = Text format to guarantee leading 0 is preserved)
    $sample_rows .= s_cell($shared_strings, 'I' . $row_number, $sample['phone'], 5);

    // Column J: Last Graduated Place
    $sample_rows .= s_cell($shared_strings, 'J' . $row_number, $sample['school'], 0);

    // Column K: Last Graduated Year
    $sample_rows .= s_cell($shared_strings, 'K' . $row_number, $sample['year'], 5);

    // Column L: Grade
    $sample_rows .= s_cell($shared_strings, 'L' . $row_number, $sample['grade'], 0);

    // Column M: Department Name
    $sample_rows .= s_cell($shared_strings, 'M' . $row_number, $sample['dept'], 0);

    $sample_rows .= '</row>';
}

// Pre-fill the username, password, and email formulas for blank rows so they auto-fill
for ($row_number = 4; $row_number <= 101; $row_number++) {
    $sample_rows .= '<row r="' . $row_number . '">'
        . '<c r="A' . $row_number . '" t="str">'
        . '<f>IF(C' . $row_number . '="","",LOWER(IF(ISNUMBER(FIND(" ",TRIM(C' . $row_number . '))),LEFT(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))-1)&amp;"."&amp;LEFT(MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255),IF(ISNUMBER(FIND(" ",MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255))),FIND(" ",MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255))-1,LEN(MID(TRIM(C' . $row_number . '),FIND(" ",TRIM(C' . $row_number . '))+1,255)))),TRIM(C' . $row_number . '))))</f></c>'
        . '<c r="B' . $row_number . '" t="str"><f>RIGHT(I' . $row_number . ',6)</f></c>'
        . '<c r="D' . $row_number . '" t="str"><f>IF(A' . $row_number . '="","",A' . $row_number . '&amp;"@ftvi.edu.iq")</f></c>'
        . '</row>';
}

$validations = '';
$validation_count = 0;

// Gender dropdown (Column F)
$validations .= '<dataValidation type="list" allowBlank="0" showInputMessage="1" showErrorMessage="1" '
    . 'promptTitle="Gender" prompt="Select Male, Female, or Other." '
    . 'errorTitle="Invalid gender" error="Please select Male, Female, or Other from the dropdown." '
    . 'sqref="F2:F1000"><formula1>"Male,Female,Other"</formula1></dataValidation>';
$validation_count++;

// Blood Type dropdown (Column G)
$validations .= '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" '
    . 'promptTitle="Blood Type" prompt="Select Blood Type (e.g., A+, O+, B-, etc.)." '
    . 'errorTitle="Invalid blood type" error="Please select a valid blood type from the dropdown." '
    . 'sqref="G2:G1000"><formula1>"A+,A-,B+,B-,AB+,AB-,O+,O-"</formula1></dataValidation>';
$validation_count++;

// Department dropdown (Column M) (falls back to a required-text validation when none exist)
if (count($departments) > 0) {
    $last_list_row = count($departments) + 1;
    $validations .= '<dataValidation type="list" allowBlank="0" showInputMessage="1" showErrorMessage="1" '
        . 'promptTitle="Department" prompt="Select a department from the dropdown." '
        . 'errorTitle="Invalid department" error="Please choose a department from the dropdown." '
        . 'sqref="M2:M1000"><formula1>Departments!$A$2:$A$' . $last_list_row . '</formula1></dataValidation>';
} else {
    $validations .= '<dataValidation type="custom" allowBlank="0" showInputMessage="1" showErrorMessage="1" '
        . 'promptTitle="Department" prompt="Enter a department name exactly as registered in the system." '
        . 'errorTitle="Department required" error="Department name is required." '
        . 'sqref="M2:M1000"><formula1>LEN(TRIM(M2))&gt;0</formula1></dataValidation>';
}
$validation_count++;

// Grade between 0 and 100 (Column L)
$validations .= '<dataValidation type="decimal" operator="between" allowBlank="1" showErrorMessage="1" '
    . 'errorTitle="Invalid grade" error="Grade must be a number between 0 and 100." '
    . 'sqref="L2:L1000"><formula1>0</formula1><formula2>100</formula2></dataValidation>';
$validation_count++;

$data_validations = '<dataValidations count="' . $validation_count . '">' . $validations . '</dataValidations>';

$sheet1_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
    . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
    . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
    . '</sheetView></sheetViews>'
    . '<sheetFormatPr defaultRowHeight="18"/>'
    . '<cols>' . $cols . '</cols>'
    . '<sheetData>' . $header_row . $sample_rows . '</sheetData>'
    . $data_validations
    . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
    . '</worksheet>';

// ---------------------------------------------------------------------------
// Sheet 2: Departments (visible reference list of departments in the system)
// ---------------------------------------------------------------------------
$sheet2_rows = '<row r="1" ht="26" customHeight="1">'
    . s_cell($shared_strings, 'A1', 'Department Name', 1)
    . '</row>';

$dept_row_count = count($departments);
for ($i = 0; $i < $dept_row_count; $i++) {
    $row_number = $i + 2;
    $sheet2_rows .= '<row r="' . $row_number . '">'
        . s_cell($shared_strings, 'A' . $row_number, $departments[$i], 0)
        . '</row>';
}

$sheet2_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<sheetViews><sheetView workbookViewId="0">'
    . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
    . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
    . '</sheetView></sheetViews>'
    . '<sheetFormatPr defaultRowHeight="18"/>'
    . '<cols><col min="1" max="1" width="44" customWidth="1"/></cols>'
    . '<sheetData>' . $sheet2_rows . '</sheetData>'
    . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
    . '</worksheet>';

// ---------------------------------------------------------------------------
// Sheet 3: Instructions
// ---------------------------------------------------------------------------
$instructions = [
    ['Student Upload Template - Instructions', 4],
    ['', 0],
    ['1. Fill in the "Students" sheet. Do not change the column order or the header names.', 3],
    ['2. Required fields: Full Name, Gender, Phone Number, and Department Name.', 3],
    ['3. Username: auto-generated from Full Name as "first.second" (lowercase). You can also type a custom username.', 3],
    ['4. Password: leave it empty - it auto-fills as the last 6 digits of the phone number.', 3],
    ['5. Email: leave it empty - it auto-fills as username@ftvi.edu.iq.', 3],
    ['6. Blood Type: choose from dropdown (A+, A-, B+, B-, AB+, AB-, O+, O-).', 3],
    ['7. Phone Number: enter Iraqi phone numbers starting with 0 (e.g. 07501234567). Leading zeros will be preserved.', 3],
    ['8. Date of Birth: enter as YYYY-MM-DD (for example 2004-05-15). Leave blank if unknown.', 3],
    ['9. Gender: choose Male, Female, or Other from the dropdown.', 3],
    ['10. Department Name: choose from the dropdown. It must match a department registered in the system.', 3],
    ['11. Grade: a number between 0 and 100.', 3],
    ['12. Last Graduated Year: the completion year, for example 2024.', 3],
    ['13. Delete the two example rows before uploading the file.', 3],
    ['14. Upload the file on the Upload Students page and select the correct Academic Year.', 3],
    ['', 0],
    ['The whole file is validated first. If any row has an error, no students are uploaded until all errors are fixed.', 3],
    ['Tip: the "Departments" sheet lists every department registered in the system - use it to copy exact names.', 3],
];

$sheet3_rows = '';
foreach ($instructions as $i => $line) {
    $row_number = $i + 1;
    $sheet3_rows .= '<row r="' . $row_number . '">'
        . s_cell($shared_strings, 'A' . $row_number, $line[0], $line[1])
        . '</row>';
}

$sheet3_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<sheetViews><sheetView workbookViewId="0"/></sheetViews>'
    . '<cols><col min="1" max="1" width="120" customWidth="1"/></cols>'
    . '<sheetData>' . $sheet3_rows . '</sheetData>'
    . '</worksheet>';

// ---------------------------------------------------------------------------
// Shared strings
// ---------------------------------------------------------------------------
$sst_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($shared_strings) . '" uniqueCount="' . count($shared_strings) . '">';
foreach ($shared_strings as $string) {
    $sst_xml .= '<si><t xml:space="preserve">' . xml_esc($string) . '</t></si>';
}
$sst_xml .= '</sst>';

// ---------------------------------------------------------------------------
// Styles
// ---------------------------------------------------------------------------
$styles_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
    . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/></numFmts>'
    . '<fonts count="3">'
    . '<font><sz val="11"/><color theme="1"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>'
    . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>'
    . '<font><b/><sz val="12"/><color rgb="FF1E3A8A"/><name val="Calibri"/><family val="2"/><scheme val="minor"/></font>'
    . '</fonts>'
    . '<fills count="3">'
    . '<fill><patternFill patternType="none"/></fill>'
    . '<fill><patternFill patternType="gray125"/></fill>'
    . '<fill><patternFill patternType="solid"><fgColor rgb="FF1E3A8A"/><bgColor indexed="64"/></patternFill></fill>'
    . '</fills>'
    . '<borders count="2">'
    . '<border><left/><right/><top/><bottom/><diagonal/></border>'
    . '<border>'
    . '<left style="thin"><color rgb="FFE2E8F0"/></left>'
    . '<right style="thin"><color rgb="FFE2E8F0"/></right>'
    . '<top style="thin"><color rgb="FFE2E8F0"/></top>'
    . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom>'
    . '<diagonal/>'
    . '</border>'
    . '</borders>'
    . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
    . '<cellXfs count="6">'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
    . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
    . '<alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
    . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
    . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1">'
    . '<alignment vertical="top" wrapText="1"/></xf>'
    . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
    . '<xf numFmtId="49" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
    . '</cellXfs>'
    . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
    . '<dxfs count="0"/>'
    . '<tableStyles count="0" defaultTableStyle="TableStyleMedium2" defaultPivotStyle="PivotStyleLight16"/>'
    . '</styleSheet>';

// ---------------------------------------------------------------------------
// Package parts
// ---------------------------------------------------------------------------
$content_types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
    . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
    . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
    . '</Types>';

$root_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
    . '</Relationships>';

$workbook_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
    . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    . '<bookViews><workbookView activeTab="0"/></bookViews>'
    . '<sheets>'
    . '<sheet name="Students" sheetId="1" r:id="rId1"/>'
    . '<sheet name="Departments" sheetId="2" r:id="rId2"/>'
    . '<sheet name="Instructions" sheetId="3" r:id="rId3"/>'
    . '</sheets>'
    . '<calcPr calcId="191029" fullCalcOnLoad="1"/>'
    . '</workbook>';

$workbook_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
    . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
    . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>'
    . '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
    . '<Relationship Id="rId5" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
    . '</Relationships>';

// ---------------------------------------------------------------------------
// Build and stream the XLSX file (pure PHP - no ZipArchive / temp files needed)
// ---------------------------------------------------------------------------
function build_zip_archive($files)
{
    $local_data = '';
    $central_dir = '';
    $offset = 0;
    $count = 0;
    $dos_time = 0;   // 00:00:00
    $dos_date = 33;  // 1980-01-01

    foreach ($files as $name => $data) {
        $crc = crc32($data);
        $size = strlen($data);
        $name_length = strlen($name);

        $local_header = pack('V', 0x04034b50)
            . pack('v', 20)  // version needed
            . pack('v', 0)   // flags
            . pack('v', 0)   // compression: stored
            . pack('v', $dos_time)
            . pack('v', $dos_date)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', $name_length)
            . pack('v', 0)
            . $name;

        $local_data .= $local_header . $data;

        $central_dir .= pack('V', 0x02014b50)
            . pack('v', 20)  // version made by
            . pack('v', 20)  // version needed
            . pack('v', 0)   // flags
            . pack('v', 0)   // compression: stored
            . pack('v', $dos_time)
            . pack('v', $dos_date)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', $name_length)
            . pack('v', 0)   // extra length
            . pack('v', 0)   // comment length
            . pack('v', 0)   // disk start
            . pack('v', 0)   // internal attributes
            . pack('V', 0)   // external attributes
            . pack('V', $offset)
            . $name;

        $offset += strlen($local_header) + $size;
        $count++;
    }

    $central_offset = $offset;
    $central_size = strlen($central_dir);

    $eocd = pack('V', 0x06054b50)
        . pack('v', 0)
        . pack('v', 0)
        . pack('v', $count)
        . pack('v', $count)
        . pack('V', $central_size)
        . pack('V', $central_offset)
        . pack('v', 0);

    return $local_data . $central_dir . $eocd;
}

$xlsx_data = build_zip_archive([
    '[Content_Types].xml' => $content_types,
    '_rels/.rels' => $root_rels,
    'xl/workbook.xml' => $workbook_xml,
    'xl/_rels/workbook.xml.rels' => $workbook_rels,
    'xl/styles.xml' => $styles_xml,
    'xl/sharedStrings.xml' => $sst_xml,
    'xl/worksheets/sheet1.xml' => $sheet1_xml,
    'xl/worksheets/sheet2.xml' => $sheet2_xml,
    'xl/worksheets/sheet3.xml' => $sheet3_xml,
]);

while (ob_get_level() > 0) {
    if (!@ob_end_clean()) {
        break;
    }
}

if (!headers_sent()) {
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="student_upload_template.xlsx"');
    header('Cache-Control: max-age=0, must-revalidate');
    header('Pragma: public');
}

echo $xlsx_data;
exit;
