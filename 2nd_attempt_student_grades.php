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

$user_id = $_SESSION['user_id'];

$department_id = null;

try {
    $stmt = $conn->prepare("
        SELECT s.student_id, s.full_name, d.department_name, s.year, d.department_id,
               (SELECT semester FROM courses WHERE department_id = s.department_id LIMIT 1) AS semester
        FROM students s
        JOIN department d ON s.department_id = d.department_id
        WHERE s.user_id = ?
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($student_id, $full_name, $department_name, $year, $department_id, $semester);
    $stmt->fetch();
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$department_name = $department_name ?? "Unknown";
$year = $year ?? "Unknown";
$semester = $semester ?? "Unknown";
$student_name = htmlspecialchars($full_name);

$courses = [];

try {
    $stmt = $conn->prepare("
        SELECT 
            c.course_id,
            c.course_name,
            c.year,
            c.semester,
            c.ects,
            MAX(CASE WHEN gc.category_name = 'midterm' THEN g.grade ELSE 0 END) AS midterm,
            MAX(CASE WHEN gc.category_name = 'daily activities' THEN g.grade ELSE 0 END) AS daily,
            MAX(CASE WHEN gc.category_name = 'final' THEN g.grade ELSE 0 END) AS final,
            MAX(CASE WHEN gc.category_name = 'Final Exam 2nd Attempt' THEN g.grade ELSE NULL END) AS attempt
        FROM courses c
        LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
        LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE c.department_id = (SELECT department_id FROM students WHERE user_id = ?)
          AND c.year = (
              SELECT MAX(c2.year) 
              FROM courses c2 
              LEFT JOIN grades g2 ON g2.course_id = c2.course_id 
              LEFT JOIN grade_categories gc2 ON g2.category_id = gc2.category_id 
              WHERE c2.department_id = (SELECT department_id FROM students WHERE user_id = ?) 
                AND g2.student_id = ? 
                AND gc2.category_name = 'Final Exam 2nd Attempt' 
                AND g2.grade IS NOT NULL AND g2.grade != 0
          )
        GROUP BY c.course_id
        HAVING attempt IS NOT NULL AND attempt != 0
        ORDER BY c.semester DESC
    ");
    $stmt->bind_param("iiii", $student_id, $user_id, $user_id, $student_id);
    $stmt->execute();
    $result = $stmt->get_result();

    $latest_year = null;
    $has_failed = false;
    while ($row = $result->fetch_assoc()) {
        if ($latest_year === null) {
            $latest_year = $row['year'];
        }
        $prefinal = $row['midterm'] + $row['daily'];

        if ($row['attempt'] == -1) {
            $used_final = 0;
            $total = 0;
            $row['grade'] = "F";
            $row['note'] = "Absent";
        } else {
            $used_final = $row['attempt'] > 0 ? $row['attempt'] : $row['final'];
            $total = $prefinal + $used_final;
            $row['grade'] = convertToGrade($total);
            $row['note'] = "";
        }

        if ($row['grade'] == 'F') {
            $has_failed = true;
        }

        $row['total'] = $total;
        $row['used_final'] = $used_final;
        $courses[] = $row;
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$total_ects = array_sum(array_column($courses, 'ects'));

// Calculate rank - match board_grades.php logic: rank against ALL students in same department/year/semester
$student_rank = null;
$total_ranked = 0;
if ($department_id && !empty($courses) && $total_ects > 0) {
    // Get the year and semester from courses (same as board_grades.php)
    $first_course = reset($courses);
    $course_year = $first_course['year'];
    $course_semester = $first_course['semester'];
    
    // Get ALL students who have grades in the same year/semester courses (matching board_grades.php)
    $course_ids = implode(',', array_column($courses, 'course_id'));
    $all_students_query = "
        SELECT DISTINCT s.student_id, s.full_name
        FROM students s
        INNER JOIN grades g ON s.student_id = g.student_id
        WHERE s.department_id = '$department_id'
          AND g.course_id IN ($course_ids)
        ORDER BY s.full_name ASC
    ";
    $all_students = $conn->query($all_students_query);
    
    $student_averages = [];
    while ($stu = $all_students->fetch_assoc()) {
        $sum_weighted = 0.0;
        $has_all_courses = true;
        
        foreach ($courses as $course) {
            $cid = $course['course_id'];
            $course_ects = $course['ects'];
            
            // Get prefinal (midterm + daily activities) - same for both attempts
            $prefinal_result = $conn->query("SELECT SUM(g.grade) AS prefinal FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE g.student_id = '{$stu['student_id']}' AND g.course_id = '$cid' AND gc.category_name IN ('daily activities','midterm')");
            $prefinal = $prefinal_result ? ($prefinal_result->fetch_assoc()['prefinal'] ?? 0) : 0;
            $prefinal = round((float)$prefinal, 2);
            
            // Get first attempt final exam
            $first_attempt_data = $conn->query("
                SELECT SUM(g.grade) AS total, MAX(g.absent_1st) AS absent_1st
                FROM grades g
                JOIN grade_categories gc ON g.category_id = gc.category_id
                WHERE g.student_id = '{$stu['student_id']}'
                  AND g.course_id = '$cid'
                  AND LOWER(gc.category_name) NOT LIKE '%2nd%' 
                  AND LOWER(gc.category_name) NOT LIKE '%second%'
                  AND LOWER(gc.category_name) NOT LIKE '%attempt%'
            ")->fetch_assoc();
            
            $g1 = $first_attempt_data['total'] ?? 0;
            $absent_1st = $first_attempt_data['absent_1st'] ?? 0;
            $g1 = round((float)$g1, 2);
            
            // Get 2nd attempt grade
            $attempt_data = $conn->query("
                SELECT grade, absent_2nd
                FROM grades g
                JOIN grade_categories gc ON g.category_id = gc.category_id
                WHERE g.student_id = '{$stu['student_id']}'
                  AND g.course_id = '$cid'
                  AND LOWER(gc.category_name) = 'final exam 2nd attempt'
            ")->fetch_assoc();
            
            $attempt = $attempt_data['grade'] ?? null;
            $absent_2nd = $attempt_data['absent_2nd'] ?? 0;
            
            // Determine which grade to use (matching board_grades.php logic)
            $grade_to_use = 0;
            $has_grade = false;
            
            // Check if failed first attempt (grade < 50 or absent)
            $failed_first = $absent_1st || (is_numeric($g1) && $g1 < 50);
            
            if ($failed_first && $attempt !== null) {
                // Student took 2nd attempt - use 2nd attempt result
                if ($absent_2nd) {
                    $grade_to_use = 0;
                } else {
                    $grade_to_use = $prefinal + ((float)$attempt == -1.0 ? 0 : (float)$attempt);
                }
                $has_grade = true;
            } else {
                // Use first attempt grade
                if ($absent_1st) {
                    $grade_to_use = 0;
                } else {
                    $grade_to_use = $g1;
                }
                $has_grade = true;
            }
            
            if ($has_grade) {
                $sum_weighted += $grade_to_use * $course_ects;
            } else {
                $has_all_courses = false;
            }
        }
        
        // Include student if they have grades for all courses
        if ($has_all_courses && $total_ects > 0) {
            $average = round($sum_weighted / $total_ects, 2);
            $student_averages[] = ['student_id' => $stu['student_id'], 'average' => $average];
        }
    }
    
    // Sort by average descending (same as board_grades.php)
    usort($student_averages, fn($a, $b) => $b['average'] <=> $a['average']);
    
    // Calculate rank with tie handling (same as board_grades.php)
    $rank = 1;
    $previous_average = null;
    foreach ($student_averages as $index => $entry) {
        if ($previous_average !== null && $entry['average'] < $previous_average) {
            $rank = $index + 1;
        }
        if ($entry['student_id'] == $student_id) {
            $student_rank = $rank;
            break;
        }
        $previous_average = $entry['average'];
    }
    $total_ranked = count($student_averages);
}

// Collect unique semesters for display
$semesters = [];
if (!empty($courses)) {
    $semesters = array_unique(array_column($courses, 'semester'));
    sort($semesters);
}

// Check if certificate can be shown
$can_show_certificate = false;
try {
    $stmt = $conn->prepare("SELECT show_certificate, finance_check FROM students WHERE student_id = ?");
    $stmt->bind_param("i", $student_id);
    $stmt->execute();
    $stmt->bind_result($show_certificate, $finance_check);
    $stmt->fetch();
    $stmt->close();

    if ($show_certificate != 0 && $finance_check != 0) {
        $can_show_certificate = true;
    }
} catch (Exception $e) {
    error_log($e->getMessage());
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

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>2nd Attempt Grades</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <style>
        @media print {
            @page { size: A4 landscape; margin: 10mm; }
            body * { visibility: hidden; }
            #printableArea, #printableArea * { visibility: visible; }
            #printableArea { position: absolute; left: 0; top: 0; width: 100%; }
            .print-button { display: none !important; }
        }
    </style>
</head>
<body>
<div class="container mt-5">
    <div class="text-left mb-4">
        <button class="btn btn-primary print-button" onclick="window.print();">Print</button>
    </div>
    <?php if ($can_show_certificate): ?>
    <div id="printableArea">
        <div class="row mb-4 align-items-center">
            <table>
                <tr>
                    <td><img src="https://re.ftvi.edu.iq/assets/FAM.png" alt="FAM Logo" class="logo mb-4" width="150px"></td>
                    <td>
                        <h5><strong>Fam Technical & Vocational Institute</strong></h5>
                        <h5><strong>Department:</strong> <?php echo htmlspecialchars($department_name); ?></h5>
                        <h5><strong>Year:</strong> <?php echo htmlspecialchars($latest_year ?? 'N/A'); ?><?php if (!empty($semesters)): ?> | <strong>Semesters:</strong> <?php echo htmlspecialchars(implode(', ', $semesters)); ?><?php endif; ?></h5>
                    </td>
                    <td>
                        <h5><strong>Name:</strong> <?php echo htmlspecialchars($student_name); ?></h5>
                        <h5><strong>Attempt:</strong> Second</h5>
                    </td>
                </tr>
            </table>
        </div>

        <?php if (!$has_failed): ?>
        <h5><strong>Your Rank:</strong> <?php echo $student_rank ? "$student_rank out of $total_ranked" : "NA"; ?></h5>
        <?php endif; ?>

        <div class="table-responsive">
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Course Name</th>
                        <th>Grade</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($courses)): ?>
                        <?php foreach ($courses as $course): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($course['course_name']); ?></td>
                                <td><?php 
                                    $grade_text = $course['grade'] . ($course['note'] ? " ({$course['note']})" : "");
                                    if ($course['grade'] == 'F') {
                                        echo '<span style="color: red; font-weight: bold;">' . htmlspecialchars($grade_text) . '</span>';
                                    } else {
                                        echo htmlspecialchars($grade_text);
                                    }
                                ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="2" class="text-center">No second attempt grades available.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="mt-5">
            <h4><strong>Grading Criteria</strong></h4>
            <table class="table table-bordered">
                <thead><tr><th>Grade</th><th>Score Range</th><th>Description</th></tr></thead>
                <tbody>
                    <tr><td>A+</td><td>95 - 100</td><td>Outstanding</td></tr>
                    <tr><td>A</td><td>90 - 94</td><td>Excellent</td></tr>
                    <tr><td>B+</td><td>85 - 89</td><td>Very Good</td></tr>
                    <tr><td>B</td><td>80 - 84</td><td>Good</td></tr>
                    <tr><td>C+</td><td>75 - 79</td><td>Above Average</td></tr>
                    <tr><td>C</td><td>70 - 74</td><td>Average</td></tr>
                    <tr><td>D+</td><td>65 - 69</td><td>Below Average</td></tr>
                    <tr><td>D</td><td>60 - 64</td><td>Pass</td></tr>
                    <tr><td>E+</td><td>55 - 59</td><td>Weak</td></tr>
                    <tr><td>E</td><td>50 - 54</td><td>Very Weak</td></tr>
                    <tr><td>F</td><td>Below 50</td><td>Fail</td></tr>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>
</body>
<?php include 'footer.php'; ?>
