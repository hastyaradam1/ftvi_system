<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user_id = (int)$_SESSION['user_id'];
$student_id = 0;
$full_name = 'Unknown';
$department_name = 'Unknown';

try {
    $stmt = $conn->prepare("SELECT s.student_id, s.full_name, d.department_name FROM students s LEFT JOIN department d ON s.department_id = d.department_id WHERE s.user_id = ? LIMIT 1");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($student_id, $full_name, $department_name);
    $stmt->fetch();
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$student_name = htmlspecialchars($full_name ?: 'Unknown');
$conditioned_courses = [];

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

if ($student_id > 0) {
    try {
        $sql = "
            SELECT
                c.course_name,
                c.year,
                c.semester,
                SUM(CASE
                    WHEN LOWER(gc.category_name) LIKE '%midterm2%'
                    THEN COALESCE(g.grade, 0)
                    ELSE 0
                END) AS midterm2,
                SUM(CASE
                    WHEN LOWER(gc.category_name) LIKE '%daily activities2%'
                      OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%')
                    THEN COALESCE(g.grade, 0)
                    ELSE 0
                END) AS daily2,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%')
                    THEN g.grade
                END) AS final3rd,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%')
                    THEN g.absent_1st
                END) AS absent3rd,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%')
                    THEN g.grade
                END) AS final4th,
                MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%')
                    THEN g.absent_2nd
                END) AS absent4th
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            JOIN courses c ON g.course_id = c.course_id
            WHERE g.student_id = ?
            GROUP BY c.course_id, c.course_name, c.year, c.semester
            HAVING
                MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%3rd%' OR LOWER(gc.category_name) LIKE '%third%') THEN 1 ELSE 0 END) = 1
                OR MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%fourth%') THEN 1 ELSE 0 END) = 1
            ORDER BY c.year DESC, c.semester DESC, c.course_name ASC
        ";

        $stmt = $conn->prepare($sql);
        $stmt->bind_param("i", $student_id);
        $stmt->execute();
        $res = $stmt->get_result();

        while ($row = $res->fetch_assoc()) {
            $prefinal2 = round((float)($row['midterm2'] ?? 0) + (float)($row['daily2'] ?? 0), 2);

            $has_4th = $row['final4th'] !== null || (int)($row['absent4th'] ?? 0) === 1;
            $has_3rd = $row['final3rd'] !== null || (int)($row['absent3rd'] ?? 0) === 1;
            $use_4th = ((int)($row['absent4th'] ?? 0) === 1)
                || ($row['final4th'] !== null && (float)$row['final4th'] != 0.0);

            $attempt_label = '-';
            $result_value = '-';
            $result_letter = '-';
            $is_fail = false;

            if ($has_4th && $use_4th) {
                $attempt_label = '4th';
                if ((int)($row['absent4th'] ?? 0) === 1) {
                    $result_value = 'Absent';
                    $is_fail = true;
                } else {
                    $result_value = round($prefinal2 + (float)$row['final4th'], 2);
                    $is_fail = is_numeric($result_value) && (float)$result_value < 50;
                }
            } elseif ($has_3rd) {
                $attempt_label = '3rd';
                if ((int)($row['absent3rd'] ?? 0) === 1) {
                    $result_value = 'Absent';
                    $is_fail = true;
                } else {
                    $result_value = round($prefinal2 + (float)$row['final3rd'], 2);
                    $is_fail = is_numeric($result_value) && (float)$result_value < 50;
                }
            } elseif ($has_4th) {
                $attempt_label = '4th';
                $result_value = round($prefinal2 + (float)($row['final4th'] ?? 0), 2);
                $is_fail = is_numeric($result_value) && (float)$result_value < 50;
            }

            if ($result_value === 'Absent') {
                $result_letter = 'F (Absent)';
                $is_fail = true;
            } elseif (is_numeric($result_value)) {
                $result_letter = convertToGrade((float)$result_value);
                $is_fail = ($result_letter === 'F');
            }

            $row['attempt_label'] = $attempt_label;
            $row['result_value'] = $result_value;
            $row['result_letter'] = $result_letter;
            $row['is_fail'] = $is_fail;
            $conditioned_courses[] = $row;
        }

        $stmt->close();
    } catch (Exception $e) {
        error_log($e->getMessage());
    }
}

function settings_column_exists(mysqli $conn, string $column_name): bool
{
    $escaped_column = $conn->real_escape_string($column_name);
    $check_result = $conn->query("SHOW COLUMNS FROM settings LIKE '{$escaped_column}'");
    if (!$check_result) {
        return false;
    }

    $column_exists = $check_result->num_rows > 0;
    $check_result->close();

    return $column_exists;
}

function ensure_feedback_stage_columns(mysqli $conn): void
{
    $required_columns = [
        'student_conditional_pass_stage1_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage1_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ],
        'student_conditional_pass_stage2_visible' => [
            'alter' => "ALTER TABLE settings ADD COLUMN student_conditional_pass_stage2_visible TINYINT(1) NOT NULL DEFAULT 1",
            'legacy' => null
        ]
    ];

    foreach ($required_columns as $column_name => $config) {
        if (!settings_column_exists($conn, $column_name)) {
            $conn->query($config['alter']);
        }
    }
}

ensure_feedback_stage_columns($conn);

$student_conditional_pass_stage_visibility = [
    1 => 1,
    2 => 1
];

try {
    $settings_sql = "SELECT "
        . (settings_column_exists($conn, 'student_conditional_pass_stage1_visible') ? "student_conditional_pass_stage1_visible" : "1")
        . " AS student_conditional_pass_stage1_visible, "
        . (settings_column_exists($conn, 'student_conditional_pass_stage2_visible') ? "student_conditional_pass_stage2_visible" : "1")
        . " AS student_conditional_pass_stage2_visible
        FROM settings
        LIMIT 1";

    $settings_stmt = $conn->prepare($settings_sql);
    if ($settings_stmt) {
        $settings_stmt->execute();
        $settings_row = $settings_stmt->get_result()->fetch_assoc();
        if ($settings_row) {
            $student_conditional_pass_stage_visibility[1] = isset($settings_row['student_conditional_pass_stage1_visible']) ? (int) $settings_row['student_conditional_pass_stage1_visible'] : 1;
            $student_conditional_pass_stage_visibility[2] = isset($settings_row['student_conditional_pass_stage2_visible']) ? (int) $settings_row['student_conditional_pass_stage2_visible'] : 1;
        }
        $settings_stmt->close();
    }
} catch (Exception $e) {
    $student_conditional_pass_stage_visibility = [
        1 => 1,
        2 => 1
    ];
}

// Fetch student stage for the visibility check
$student_stage_id = 0;
try {
    $stage_stmt = $conn->prepare("SELECT stage FROM students WHERE user_id = ?");
    if ($stage_stmt) {
        $stage_stmt->bind_param("i", $user_id);
        $stage_stmt->execute();
        $stage_stmt->bind_result($student_stage_id);
        $stage_stmt->fetch();
        $stage_stmt->close();
    }
} catch (Exception $e) {
    error_log($e->getMessage());
}

if (isset($student_conditional_pass_stage_visibility[$student_stage_id]) && (int) $student_conditional_pass_stage_visibility[$student_stage_id] !== 1) {
    header("Location: student_dashboard.php");
    exit();
}

include 'header.php';
include 'navbar.php';
?>

<div class="container mt-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="mb-0">Conditioned Grades</h3>
        <button class="btn btn-primary" onclick="window.print();">Print</button>
    </div>

    <div class="mb-3">
        <strong>Student:</strong> <?= $student_name ?><br>
        <strong>Department:</strong> <?= htmlspecialchars($department_name ?: 'Unknown') ?>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered">
            <thead>
                <tr>
                    <th>Course</th>
                    <th>Year</th>
                    <th>Semester</th>
                    <th>Conditioned Result</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($conditioned_courses)): ?>
                    <?php foreach ($conditioned_courses as $course): ?>
                        <tr>
                            <td><?= htmlspecialchars($course['course_name']) ?></td>
                            <td><?= htmlspecialchars($course['year']) ?></td>
                            <td><?= htmlspecialchars($course['semester']) ?></td>
                            <td>
                                <?php if ($course['is_fail']): ?>
                                    <span style="background:#dc3545;color:#fff;padding:2px 8px;border-radius:4px;display:inline-block;">
                                        <?= htmlspecialchars($course['result_letter']) ?>
                                    </span>
                                <?php else: ?>
                                    <?= htmlspecialchars($course['result_letter']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="4" class="text-center">No conditioned grades found.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'footer.php'; ?>
