<?php
/**
 * Export Employee & Teachers Leaves to Excel (.xlsx)
 * Designed with PhpSpreadsheet for high visual quality
 */

require_once('db_connection.php');
require_once(__DIR__ . '/vendor/autoload.php');

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Security: Only Admins (Role 1: Super Admin, Role 8: Administration) can export
if (!isset($_SESSION['user_id']) || !in_array((int)$_SESSION['role_id'], [1, 8])) {
    die("دەسەڵاتت نییە بۆ دەرکردنی ئەم ڕاپۆرتە.");
}

// Gather filters
$export_scope = trim($_GET['export_scope'] ?? 'all');
$teacher_name = trim($_GET['teacher_name'] ?? '');
$status_filter = trim($_GET['status'] ?? 'all');
$leave_type_filter = trim($_GET['leave_type'] ?? 'all');
$from_date = trim($_GET['from_date'] ?? '');
$to_date = trim($_GET['to_date'] ?? '');

// If teacher_name was provided, treat as specific
if (!empty($teacher_name) && $export_scope === 'all') {
    $export_scope = 'specific';
}

// Build SQL Query
$sql = "SELECT * FROM employee_leaves WHERE 1=1";
$params = [];
$types = "";

if ($export_scope === 'specific' && !empty($teacher_name)) {
    $sql .= " AND employee_name = ?";
    $params[] = $teacher_name;
    $types .= "s";
}

if (!empty($status_filter) && $status_filter !== 'all') {
    $sql .= " AND status = ?";
    $params[] = $status_filter;
    $types .= "s";
}

if (!empty($leave_type_filter) && $leave_type_filter !== 'all') {
    $sql .= " AND leave_type = ?";
    $params[] = $leave_type_filter;
    $types .= "s";
}

if (!empty($from_date)) {
    $sql .= " AND start_date >= ?";
    $params[] = $from_date;
    $types .= "s";
}

if (!empty($to_date)) {
    $sql .= " AND end_date <= ?";
    $params[] = $to_date;
    $types .= "s";
}

$sql .= " ORDER BY employee_name ASC, start_date ASC";

$stmt = $conn->prepare($sql);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$grouped_leaves = [];
$total_approved_days_all = 0;
$total_records_all = 0;

while ($row = $result->fetch_assoc()) {
    $name = trim($row['employee_name']);
    if (empty($name)) {
        $name = 'نەزانراو';
    }
    if (!isset($grouped_leaves[$name])) {
        $grouped_leaves[$name] = [
            'name' => $name,
            'dept' => trim($row['department_name'] ?? ''),
            'type' => trim($row['employee_type'] ?? ''),
            'leaves' => [],
            'approved_days' => 0,
            'total_days' => 0,
            'approved_count' => 0,
            'pending_count' => 0,
            'rejected_count' => 0,
        ];
    }
    $grouped_leaves[$name]['leaves'][] = $row;
    $days = (int)($row['days_count'] ?? 1);
    $grouped_leaves[$name]['total_days'] += $days;
    $total_records_all++;

    if ($row['status'] === 'پەسەندکراو') {
        $grouped_leaves[$name]['approved_days'] += $days;
        $grouped_leaves[$name]['approved_count']++;
        $total_approved_days_all += $days;
    } elseif ($row['status'] === 'چاوەڕوانکراو') {
        $grouped_leaves[$name]['pending_count']++;
    } else {
        $grouped_leaves[$name]['rejected_count']++;
    }
}
$stmt->close();

// Initialize PhpSpreadsheet
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('ڕاپۆرتی مۆڵەتەکان');
$sheet->setRightToLeft(true);
$sheet->setShowGridLines(true);

// Set default font to Arial
$spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);

// Palette definitions
$c_indigo_dark = '1E1B4B';
$c_indigo_main = '3730A3';
$c_indigo_light = 'EEF2FF';
$c_indigo_sub = '4F46E5';
$c_emerald_dark = '065F46';
$c_emerald_bg = 'D1FAE5';
$c_amber_bg = 'FEF3C7';
$c_amber_dark = '92400E';
$c_rose_bg = 'FEE2E2';
$c_rose_dark = '991B1B';
$c_slate_50 = 'F8FAFC';
$c_slate_100 = 'F1F5F9';
$c_slate_200 = 'E2E8F0';
$c_slate_700 = '334155';

// Border styles
$style_border_all = [
    'borders' => [
        'allBorders' => [
            'borderStyle' => Border::BORDER_THIN,
            'color' => ['rgb' => 'CBD5E1'],
        ],
    ],
];
$style_border_summary = [
    'borders' => [
        'top' => [
            'borderStyle' => Border::BORDER_MEDIUM,
            'color' => ['rgb' => '10B981'],
        ],
        'bottom' => [
            'borderStyle' => Border::BORDER_DOUBLE,
            'color' => ['rgb' => '047857'],
        ],
        'left' => [
            'borderStyle' => Border::BORDER_THIN,
            'color' => ['rgb' => 'A7F3D0'],
        ],
        'right' => [
            'borderStyle' => Border::BORDER_THIN,
            'color' => ['rgb' => 'A7F3D0'],
        ],
    ],
];

// Row 1: Spacer
$row_idx = 1;
$sheet->getRowDimension($row_idx)->setRowHeight(8);

// Row 2: Main Banner Title
$row_idx = 2;
$sheet->mergeCells("A{$row_idx}:K{$row_idx}");
$report_main_title = ($export_scope === 'specific' && !empty($teacher_name))
    ? "ڕاپۆرتی مۆڵەتەکانی مامۆستا / کارمەند: " . $teacher_name
    : "ڕاپۆرتی گشتی مۆڵەتەکانی ستاف و مامۆستایان";
$sheet->setCellValue("A{$row_idx}", $report_main_title);
$sheet->getStyle("A{$row_idx}")->applyFromArray([
    'font' => [
        'bold' => true,
        'size' => 16,
        'color' => ['rgb' => 'FFFFFF'],
    ],
    'fill' => [
        'fillType' => Fill::FILL_SOLID,
        'startColor' => ['rgb' => $c_indigo_main],
    ],
    'alignment' => [
        'horizontal' => Alignment::HORIZONTAL_CENTER,
        'vertical' => Alignment::VERTICAL_CENTER,
    ],
]);
$sheet->getRowDimension($row_idx)->setRowHeight(40);

// Row 3: Subtitle / Metadata Info
$row_idx = 3;
$sheet->mergeCells("A{$row_idx}:K{$row_idx}");
$meta_text = "بەرواری ئامادەکردن: " . date('Y-m-d H:i') .
    "  |  دۆخ: " . ($status_filter === 'all' ? 'هەموو دۆخەکان' : $status_filter) .
    "  |  جۆری مۆڵەت: " . ($leave_type_filter === 'all' ? 'هەموو جۆرەکان' : $leave_type_filter) .
    (!empty($from_date) || !empty($to_date) ? "  |  ماوە: (" . ($from_date ?: 'سەرەتا') . " تا " . ($to_date ?: 'ئێستا') . ")" : "");
$sheet->setCellValue("A{$row_idx}", $meta_text);
$sheet->getStyle("A{$row_idx}")->applyFromArray([
    'font' => [
        'bold' => true,
        'size' => 10,
        'color' => ['rgb' => $c_indigo_dark],
    ],
    'fill' => [
        'fillType' => Fill::FILL_SOLID,
        'startColor' => ['rgb' => $c_indigo_light],
    ],
    'alignment' => [
        'horizontal' => Alignment::HORIZONTAL_CENTER,
        'vertical' => Alignment::VERTICAL_CENTER,
    ],
]);
$sheet->getRowDimension($row_idx)->setRowHeight(24);

// Row 4: Spacer
$row_idx = 4;
$sheet->getRowDimension($row_idx)->setRowHeight(12);

if (empty($grouped_leaves)) {
    // Empty state row
    $row_idx = 5;
    $sheet->mergeCells("A{$row_idx}:K{$row_idx}");
    $sheet->setCellValue("A{$row_idx}", "هیچ مۆڵەتێک بەپێی ئەم فلتەرانە نەدۆزرایەوە.");
    $sheet->getStyle("A{$row_idx}")->applyFromArray([
        'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => '64748B']],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ]);
    $sheet->getRowDimension($row_idx)->setRowHeight(35);
} else {
    // Column Header Definitions
    $cols_headers = [
        'A' => '#',
        'B' => 'ناوی مامۆستا / کارمەند',
        'C' => 'جۆری ستاف',
        'D' => 'بەش یان یەکە',
        'E' => 'جۆری مۆڵەت',
        'F' => 'لە بەرواری',
        'G' => 'تا بەرواری',
        'H' => 'ماوە (ڕۆژ)',
        'I' => 'دۆخی مۆڵەت',
        'J' => 'هۆکار و تێبینی',
        'K' => 'بەرواری تۆمارکردن'
    ];

    $teacher_counter = 0;

    foreach ($grouped_leaves as $emp_name => $emp_info) {
        $teacher_counter++;

        // Teacher Header Bar (Only if multiple teachers or all scope)
        if ($export_scope !== 'specific' || count($grouped_leaves) > 1) {
            $row_idx++;
            $sheet->mergeCells("A{$row_idx}:K{$row_idx}");
            $teacher_header_text = "👤 مامۆستا / کارمەند #{$teacher_counter}: {$emp_name}" .
                (!empty($emp_info['dept']) ? "  —  بەش: {$emp_info['dept']}" : "") .
                (!empty($emp_info['type']) ? "  —  ({$emp_info['type']})" : "");
            $sheet->setCellValue("A{$row_idx}", $teacher_header_text);
            $sheet->getStyle("A{$row_idx}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '1E293B']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray([
                'borders' => [
                    'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']],
                    'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '6366F1']],
                ]
            ]);
            $sheet->getRowDimension($row_idx)->setRowHeight(28);
        }

        // Table Header Row
        $row_idx++;
        $header_row = $row_idx;
        foreach ($cols_headers as $col_letter => $col_title) {
            $sheet->setCellValue("{$col_letter}{$row_idx}", $col_title);
        }
        $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_indigo_sub]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray($style_border_all);
        $sheet->getRowDimension($row_idx)->setRowHeight(26);

        // Render Leaves Data Rows
        $leave_num = 0;
        foreach ($emp_info['leaves'] as $leave) {
            $row_idx++;
            $leave_num++;
            $is_even = ($leave_num % 2 === 0);
            $row_bg = $is_even ? $c_slate_50 : 'FFFFFF';

            $sheet->setCellValue("A{$row_idx}", $leave_num);
            $sheet->setCellValue("B{$row_idx}", $leave['employee_name']);
            $sheet->setCellValue("C{$row_idx}", $leave['employee_type']);
            $sheet->setCellValue("D{$row_idx}", $leave['department_name'] ?: 'دیارینەکراو');
            $sheet->setCellValue("E{$row_idx}", $leave['leave_type']);
            $sheet->setCellValue("F{$row_idx}", $leave['start_date']);
            $sheet->setCellValue("G{$row_idx}", $leave['end_date']);
            $sheet->setCellValue("H{$row_idx}", (int)$leave['days_count']);
            $sheet->setCellValue("I{$row_idx}", $leave['status']);
            $sheet->setCellValue("J{$row_idx}", $leave['reason'] ?: '—');
            $sheet->setCellValue("K{$row_idx}", substr($leave['created_at'] ?? '', 0, 10));

            // Base cell styling
            $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $row_bg]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray($style_border_all);

            // Centering for numbers, dates, status
            $sheet->getStyle("A{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$row_idx}:H{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("I{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("K{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            // Bold on Days count
            $sheet->getStyle("H{$row_idx}")->getFont()->setBold(true);

            // Status Badge Coloring
            $status_val = $leave['status'];
            if ($status_val === 'پەسەندکراو') {
                $sheet->getStyle("I{$row_idx}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $c_emerald_dark]],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_emerald_bg]],
                ]);
            } elseif ($status_val === 'چاوەڕوانکراو') {
                $sheet->getStyle("I{$row_idx}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $c_amber_dark]],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_amber_bg]],
                ]);
            } elseif ($status_val === 'ڕەتکراوە') {
                $sheet->getStyle("I{$row_idx}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $c_rose_dark]],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_rose_bg]],
                ]);
            }

            $sheet->getRowDimension($row_idx)->setRowHeight(22);
        }

        // ======================================================================
        // BOTTOM SUMMARY ROW FOR THIS TEACHER: CALCULATED APPROVED DAYS COUNT
        // ======================================================================
        $row_idx++;
        $sheet->mergeCells("A{$row_idx}:G{$row_idx}");
        $calc_label = "کۆی ڕۆژەکانی مۆڵەتی پەسەندکراو بۆ ({$emp_name}):";
        $sheet->setCellValue("A{$row_idx}", $calc_label);
        $sheet->setCellValue("H{$row_idx}", (int)$emp_info['approved_days']);
        $sheet->mergeCells("I{$row_idx}:K{$row_idx}");
        $sheet->setCellValue("I{$row_idx}", "ڕۆژی پەسەندکراو (لە کۆی {$emp_info['total_days']} ڕۆژ تۆمارکراو)");

        $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $c_emerald_dark]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_emerald_bg]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("A{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("H{$row_idx}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '047857']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle("I{$row_idx}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A{$row_idx}:K{$row_idx}")->applyFromArray($style_border_summary);
        $sheet->getRowDimension($row_idx)->setRowHeight(28);

        // Spacer between teachers
        $row_idx++;
        $sheet->getRowDimension($row_idx)->setRowHeight(14);
    }

    // ==========================================================================
    // GRAND TOTAL SUMMARY CARD AT THE BOTTOM (If more than 1 teacher)
    // ==========================================================================
    if (count($grouped_leaves) > 1) {
        $row_idx++;
        $sheet->mergeCells("A{$row_idx}:K{$row_idx}");
        $grand_text = "کۆی گشتی هەموو مامۆستایان و کارمەندان: " . count($grouped_leaves) . " کەس  |  " .
            "کۆی گشتی مۆڵەتەکان: " . $total_records_all . " مۆڵەت  |  " .
            "کۆی گشتی هەموو ڕۆژە پەسەندکراوەکان: " . $total_approved_days_all . " ڕۆژ";
        $sheet->setCellValue("A{$row_idx}", $grand_text);
        $sheet->getStyle("A{$row_idx}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $c_indigo_main]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => '312E81']],
            ],
        ]);
        $sheet->getRowDimension($row_idx)->setRowHeight(32);
    }
}

// Auto-size columns with sensible min/max constraints
foreach (range('A', 'K') as $columnID) {
    $sheet->getColumnDimension($columnID)->setAutoSize(true);
}

// Specific column width polish
$sheet->getColumnDimension('A')->setAutoSize(false)->setWidth(7);
$sheet->getColumnDimension('B')->setAutoSize(false)->setWidth(26);
$sheet->getColumnDimension('C')->setAutoSize(false)->setWidth(18);
$sheet->getColumnDimension('D')->setAutoSize(false)->setWidth(22);
$sheet->getColumnDimension('E')->setAutoSize(false)->setWidth(18);
$sheet->getColumnDimension('F')->setAutoSize(false)->setWidth(15);
$sheet->getColumnDimension('G')->setAutoSize(false)->setWidth(15);
$sheet->getColumnDimension('H')->setAutoSize(false)->setWidth(14);
$sheet->getColumnDimension('I')->setAutoSize(false)->setWidth(16);
$sheet->getColumnDimension('J')->setAutoSize(false)->setWidth(30);
$sheet->getColumnDimension('K')->setAutoSize(false)->setWidth(16);

// Clean filename
$safe_filename = 'leaves_report_';
if ($export_scope === 'specific' && !empty($teacher_name)) {
    $safe_filename .= preg_replace('/[^A-Za-z0-9_\-]/', '_', $teacher_name) . '_';
} else {
    $safe_filename .= 'all_teachers_';
}
$safe_filename .= date('Ymd_His') . '.xlsx';

// Send HTTP download headers
ob_end_clean();
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $safe_filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;
