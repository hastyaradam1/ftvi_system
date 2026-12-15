<?php
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$user_id = $_SESSION['user_id'];
$selected_semester = isset($_GET['semester']) ? (int)$_GET['semester'] : null;

try {
    $stmt = $conn->prepare("SELECT s.student_id, s.full_name, d.department_name, s.year, s.department_id FROM students s JOIN department d ON s.department_id = d.department_id WHERE s.user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($student_id, $full_name, $department_name, $year, $department_id);
    $stmt->fetch();
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

$student_name = htmlspecialchars($full_name);

// Fetch available semesters
$semesters = [];
try {
    $stmt = $conn->prepare("SELECT DISTINCT semester FROM courses WHERE department_id = ? AND year = ?");
    $stmt->bind_param("ii", $department_id, $year);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $semesters[] = $row['semester'];
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

if (!$selected_semester && !empty($semesters)) {
    $selected_semester = $semesters[0];
}

$courses = [];
$total_weighted_score = 0;
$total_ects = 0;

try {
    $stmt = $conn->prepare("
        SELECT c.course_name, c.ects,
               COALESCE(SUM(g.grade), 0) AS total_score
        FROM courses c
        LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
        LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE c.department_id = ? AND c.year = ? AND c.semester = ? AND gc.category_name != 'attempt'
        GROUP BY c.course_id
    ");
    $stmt->bind_param("iiii", $student_id, $department_id, $year, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $row['weighted_score'] = $row['total_score'] * $row['ects'];
        $row['grade'] = convertToGrade($row['total_score']);
        $courses[] = $row;
        $total_weighted_score += $row['weighted_score'];
        $total_ects += $row['ects'];
    }
    $stmt->close();
} catch (Exception $e) {
    error_log($e->getMessage());
}

// Calculate average grade
$average_grade = ($total_ects > 0) ? convertToGrade(round($total_weighted_score / $total_ects, 2)) : "F";

// Calculate department rank
$ranking = [];
try {
    $stmt = $conn->prepare("
        SELECT s.student_id, SUM(g.grade * c.ects) AS weighted_score, SUM(c.ects) AS total_ects
        FROM students s
        JOIN grades g ON s.student_id = g.student_id
        JOIN grade_categories gc ON g.category_id = gc.category_id
        JOIN courses c ON g.course_id = c.course_id
        WHERE s.department_id = ? AND s.year = ? AND c.semester = ? AND gc.category_name != 'attempt'
        GROUP BY s.student_id
    ");
    $stmt->bind_param("iii", $department_id, $year, $selected_semester);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $avg = ($row['total_ects'] > 0) ? round($row['weighted_score'] / $row['total_ects'], 2) : 0;
        $ranking[] = ['student_id' => $row['student_id'], 'avg' => $avg];
    }
    $stmt->close();

    usort($ranking, function($a, $b) {
        return $b['avg'] <=> $a['avg'];
    });

    $dept_rank = '-';
    foreach ($ranking as $index => $entry) {
        if ($entry['student_id'] == $student_id) {
            $dept_rank = $index + 1;
            break;
        }
    }
} catch (Exception $e) {
    error_log($e->getMessage());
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

<style>
@media print {
    @page { size: A4 landscape; margin: 10mm; }
    body * { visibility: hidden; }
    #printableArea, #printableArea * { visibility: visible; }
    #printableArea { position: absolute; left: 0; top: 0; width: 100%; }
    .print-button, .semester-form { display: none !important; }
}
</style>

<div class="container mt-5">
    <form method="get" class="semester-form mb-4">
        <label for="semester">Select Semester:</label>
        <select name="semester" id="semester" onchange="this.form.submit()" class="form-select" style="width: 200px; display: inline-block;">
            <?php foreach ($semesters as $sem): ?>
                <option value="<?= $sem ?>" <?= ($sem == $selected_semester) ? 'selected' : '' ?>>Semester <?= $sem ?></option>
            <?php endforeach; ?>
        </select>
    </form>

    <div class="text-left mb-4">
        <button class="btn btn-primary print-button" onclick="printCertificate();">Print</button>
    </div>

    <?php if ($can_show_certificate): ?>
    <div id="printableArea">
        <div class="row mb-4 align-items-center">
            <table>
                <tr>
                    <td><img src="https://ftvi.edu.krd/images/FAM.PNG" width="150px"></td>
                    <td>
                        <h5><strong>Fam Technical & Vocational Institute</strong></h5>
                        <h5><strong>Department:</strong> <?= htmlspecialchars($department_name) ?></h5>
                        <h5><strong>Year:</strong> <?= htmlspecialchars($year) ?> | <strong>Semester:</strong> <?= htmlspecialchars($selected_semester) ?></h5>
                    </td>
                    <td>
                        <h5><strong>Name:</strong> <?= $student_name ?></h5>
                        <h5><strong>Attempt:</strong> First</h5>
                    </td>
                </tr>
            </table>
        </div>

        <div class="table-responsive">
            <table class="table table-bordered">
                <thead><tr><th>Course Name</th><th>Grade</th></tr></thead>
                <tbody>
                    <?php if (!empty($courses)): ?>
                        <?php foreach ($courses as $course): ?>
                            <tr <?= ($course['grade'] == 'F') ? 'style="background-color: red; color: white;"' : '' ?>>
                                <td><?= htmlspecialchars($course['course_name']) ?></td>
                                <td><?= $course['grade'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="2" class="text-center">No grades available.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="row mt-4">
            <table>
                <tr>
                    <td style="padding-left: 30px;"><h5><strong>Average Grade:</strong> <?= $average_grade ?></h5></td>
                    <td></td>
                    <td style="padding-right: 30px;"><h5 style="text-align:right;"><strong>Department Rank:</strong> #<?= $dept_rank ?? '-' ?></h5></td>
                </tr>
                <tr>
                    <td></td>
                    <td><br><br><br><h5 style="text-align: center;">Head of Examination Committee</h5></td>
                    <td></td>
                </tr>
                <tr>
                    <td colspan="3">
                        <br>
                        <p> 🔹 This certificate is for informational purposes only and is not legally valid for official use.</p>
                        <p> 🔹 The student's rank is based on their first attempt and may change with future attempts.</p>
                    </td>
                </tr>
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

<script>
function printCertificate() {
    setTimeout(() => {
        window.print();
    }, 500);
}
</script>

<?php include 'footer.php'; ?>