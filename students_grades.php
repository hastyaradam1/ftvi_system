<?php
session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';
include 'header.php';
include 'navbar.php';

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
    if ($score >= 50) return "E";   // ✅ 50 now maps to E
    return "F";                     // anything below 50 is F
}

$selected_department = $_GET['department_id'] ?? '';
$selected_semester   = $_GET['semester'] ?? '';
$selected_academic_year = $_GET['academic_year'] ?? '';
$selected_stage = $_GET['stage'] ?? '';
$show_graduated = isset($_GET['graduated']) && $_GET['graduated'] == '1';
$student_status_filter = $show_graduated ? 'graduated' : 'active';

// Keep the user's chosen semester. Stage is used for year calculation only.
?>

<style>
.fail-grade {
    color: red !important;
    font-weight: bold !important;
    position: relative;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
}
.fail-grade::after {
    content: "";
    display: block;
    height: 0;
    border-bottom: 2px solid red;
    width: 100%;
    position: absolute;
    left: 0;
    bottom: 0;
}
@media print {
    @page { size: A4 landscape; margin: 10mm; }
    body * { visibility: hidden; }
    .print-area, .print-area * { visibility: visible; }
    .print-area { position: absolute; left: 0; top: 0; width: 100%; }
    .print-button { display: none !important; }
    .fail-grade {
        font-size: 14pt !important;
        color: red !important;
        font-weight: bold !important;
    }
}
</style>

<div class="container mt-5">
    <h2>Students' Certificates Viewer</h2>
    <form method="GET" class="row mb-4">
        <div class="col-md-3">
            <label>Department</label>
            <select class="form-select" name="department_id" required>
                <option value="">-- Select Department --</option>
                <?php
                $res = $conn->query("SELECT * FROM department ORDER BY department_name");
                while ($d = $res->fetch_assoc()):
                ?>
                    <option value="<?= $d['department_id'] ?>" <?= $selected_department == $d['department_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($d['department_name']) ?>
                    </option>
                <?php endwhile; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label>Academic Year</label>
            <select class="form-select" name="academic_year" required>
                <option value="">-- Select Academic Year --</option>
                <?php for ($y = 2025; $y <= 2030; $y++): ?>
                    <option value="<?= ($y-1) . '-' . $y ?>" <?= $selected_academic_year == (($y-1) . '-' . $y) ? 'selected' : '' ?>><?= ($y-1) . '-' . $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label>Stage</label>
            <select class="form-select" name="stage" required>
                <option value="">-- Select Stage --</option>
                <option value="1" <?= $selected_stage == '1' ? 'selected' : '' ?>>1</option>
                <option value="2" <?= $selected_stage == '2' ? 'selected' : '' ?>>2</option>
            </select>
        </div>
        <div class="col-md-2">
            <label>Semester</label>
            <select class="form-select" name="semester" required>
                <option value="">-- Select Semester --</option>
                <?php for ($i = 1; $i <= 4; $i++): ?>
                    <option value="<?= $i ?>" <?= $selected_semester == $i ? 'selected' : '' ?>><?= $i ?></option>
                <?php endfor; ?>
            </select>
        </div>
        
        <div class="col-md-2 d-flex align-items-end">
            <button class="btn btn-primary w-100">Filter</button>
        </div>
        <div class="col-md-6 d-flex align-items-end">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="graduated" value="1" id="graduated" <?= $show_graduated ? 'checked' : ''; ?>>
                <label class="form-check-label" for="graduated">Show graduated students instead of active students</label>
            </div>
        </div>
    </form>

<?php
if ($selected_department && $selected_semester && $selected_academic_year):
    $query_year_students = (int) explode('-', $selected_academic_year)[0];
    $query_year_courses = $query_year_students;
    if ($selected_semester >= 3) $query_year_courses += 1;
    if ($selected_stage == '2') {
        $query_year_students -= 1;
        $query_year_courses -= 1;
    }
    $display_year = (int) explode('-', $selected_academic_year)[1];
    $year2 = $display_year - 1;
    $dep_stmt = $conn->prepare("SELECT department_name FROM department WHERE department_id = ?");
    $dep_stmt->bind_param("i", $selected_department);
    $dep_stmt->execute();
    $dep_stmt->bind_result($department_name);
    $dep_stmt->fetch();
    $dep_stmt->close();

    $students_stmt = $conn->prepare("SELECT DISTINCT s.* FROM students s JOIN grades g ON s.student_id = g.student_id JOIN courses c ON g.course_id = c.course_id WHERE c.department_id = ? AND c.year = ? AND c.semester = ? AND s.year = ? AND s.status = ?");
    $students_stmt->bind_param("iiiis", $selected_department, $query_year_courses, $selected_semester, $query_year_students, $student_status_filter);
    $students_stmt->execute();
    $students_result = $students_stmt->get_result();

    while ($student = $students_result->fetch_assoc()):
        $student_id   = $student['student_id'];
        $year         = $query_year_courses;
        $student_name = $student['full_name'];        $student_courses = [];
        $second_attempt_map = [];
        $total_weighted_score = 0;
        $total_ects = 0;

        $has_overall_fail = false;

        // ===== Second Attempt (and map) =====
        $stmt = $conn->prepare("
            SELECT c.course_id, c.course_name, c.ects,
                   MAX(CASE WHEN gc.category_name = 'midterm' THEN g.grade ELSE 0 END) AS midterm,
                   MAX(CASE WHEN gc.category_name = 'daily activities' THEN g.grade ELSE 0 END) AS daily,
                   MAX(CASE WHEN gc.category_name = 'final' THEN g.grade ELSE 0 END) AS final,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 2nd Attempt' THEN g.grade ELSE NULL END) AS attempt,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 2nd Attempt' THEN g.absent_2nd ELSE 0 END) AS absent_2nd
            FROM courses c
            LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
            LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
            GROUP BY c.course_id
            HAVING attempt IS NOT NULL OR absent_2nd = 1
        ");
        $stmt->bind_param("iiii", $student_id, $selected_department, $query_year_courses, $selected_semester);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            // force numeric types
            $midterm = (float)$row['midterm'];
            $daily   = (float)$row['daily'];
            $attempt = ($row['attempt'] === null) ? null : (float)$row['attempt'];
            $absent_2nd = (int)$row['absent_2nd'];

            $prefinal = $midterm + $daily;

            if ($absent_2nd === 1 || $attempt === -1.0) {
                // Absent
                $total = 0.00;
                $grade = "F (Absent)";
            } else {
                // Round before converting to letter
                $total = round($prefinal + (float)$attempt, 2);
                if ($total == 48 || $total == 49) {
                    $total = 50;
                }
                $grade = convertToGrade($total);
            }

            // store both score and grade
            $second_attempt_map[(int)$row['course_id']] = [
                'total' => $total,
                'grade' => $grade
            ];
        }
        $stmt->close();

        // ===== 3rd and 4th Attempt (Conditioned Pass) =====
        $stmt = $conn->prepare("
            SELECT c.course_id, c.course_name, c.ects,
                   SUM(CASE WHEN LOWER(gc.category_name) IN ('midterm', 'daily activities', 'midterm exam') THEN g.grade ELSE 0 END) AS prefinal_1,
                   SUM(CASE WHEN LOWER(gc.category_name) IN ('midterm2', 'daily activities2') THEN g.grade ELSE 0 END) AS prefinal_2,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 3rd Attempt' THEN g.grade ELSE NULL END) AS attempt_3,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 3rd Attempt' THEN g.absent_1st ELSE 0 END) AS absent_3,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 4th Attempt' THEN g.grade ELSE NULL END) AS attempt_4,
                   MAX(CASE WHEN gc.category_name = 'Final Exam 4th Attempt' THEN g.absent_2nd ELSE 0 END) AS absent_4
            FROM courses c
            LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
            LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
            GROUP BY c.course_id
        ");
        $stmt->bind_param("iiii", $student_id, $selected_department, $query_year_courses, $selected_semester);
        $stmt->execute();
        $result = $stmt->get_result();

        $conditioned_pass_map = [];

        while ($row = $result->fetch_assoc()) {
            $prefinal_1 = (float)$row['prefinal_1'];
            $prefinal_2 = (float)$row['prefinal_2'];
            $active_prefinal = ($prefinal_2 > 0) ? $prefinal_2 : $prefinal_1;

            $attempt_3 = $row['attempt_3'] !== null ? (float)$row['attempt_3'] : null;
            $absent_3  = (int)$row['absent_3'];
            $attempt_4 = $row['attempt_4'] !== null ? (float)$row['attempt_4'] : null;
            $absent_4  = (int)$row['absent_4'];

            $course_id = (int)$row['course_id'];

            $total_3 = null;
            $grade_3 = null;
            if ($attempt_3 !== null) {
                if ($absent_3 === 1 || $attempt_3 === -1.0) {
                    $total_3 = 0.00;
                    $grade_3 = "F (Absent)";
                } else {
                    $total_3 = round($active_prefinal + $attempt_3, 2);
                    if ($total_3 == 48 || $total_3 == 49) {
                        $total_3 = 50.00;
                    }
                    $grade_3 = convertToGrade($total_3);
                }
            }

            $total_4 = null;
            $grade_4 = null;
            if ($attempt_4 !== null) {
                if ($absent_4 === 1 || $attempt_4 === -1.0) {
                    $total_4 = 0.00;
                    $grade_4 = "F (Absent)";
                } else {
                    $total_4 = round($active_prefinal + $attempt_4, 2);
                    if ($total_4 == 48 || $total_4 == 49) {
                        $total_4 = 50.00;
                    }
                    $grade_4 = convertToGrade($total_4);
                }
            }

            if ($total_3 !== null || $total_4 !== null) {
                $cond_total = null;
                $cond_grade = null;

                if ($total_3 !== null && $total_4 !== null) {
                    if ($total_4 >= $total_3) {
                        $cond_total = $total_4;
                        $cond_grade = $grade_4;
                    } else {
                        $cond_total = $total_3;
                        $cond_grade = $grade_3;
                    }
                } elseif ($total_4 !== null) {
                    $cond_total = $total_4;
                    $cond_grade = $grade_4;
                } else {
                    $cond_total = $total_3;
                    $cond_grade = $grade_3;
                }

                $conditioned_pass_map[$course_id] = [
                    'total' => $cond_total,
                    'grade' => $cond_grade
                ];
            }
        }
        $stmt->close();

        // ===== First Attempt (and compute weighted average based on final score considering all attempts) =====
        $stmt = $conn->prepare("
            SELECT c.course_id, c.course_name, c.ects, 
                   COALESCE(SUM(CASE WHEN LOWER(gc.category_name) IN ('midterm', 'daily activities', 'final', 'midterm exam') THEN g.grade ELSE 0 END), 0) AS total_score
            FROM courses c
            LEFT JOIN grades g ON g.course_id = c.course_id AND g.student_id = ?
            LEFT JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE c.department_id = ? AND c.year = ? AND c.semester = ?
            GROUP BY c.course_id
        ");
        $stmt->bind_param("iiii", $student_id, $selected_department, $query_year_courses, $selected_semester);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $course_id   = $row['course_id'];
            $ects        = (float)$row['ects'];
            $first_score = round((float)$row['total_score'], 2);
            if ($first_score == 48 || $first_score == 49) {
                $first_score = 50;
            }

            // Only consider 2nd attempt if the student failed the 1st attempt
            $second_score = null;
            $second_grade = null;
            if ($first_score < 50) {
                $second_score = isset($second_attempt_map[$course_id]) ? $second_attempt_map[$course_id]['total'] : null;
                $second_grade = isset($second_attempt_map[$course_id]) ? $second_attempt_map[$course_id]['grade'] : null;
            }

            // Only consider conditioned pass if student failed 1st attempt AND failed/absent on 2nd attempt
            $cond_score = null;
            $cond_grade = null;
            $failed_second = ($second_score === null || $second_score < 50 || strpos((string)$second_grade, 'Absent') !== false);
            if ($first_score < 50 && $failed_second) {
                $cond_score = isset($conditioned_pass_map[$course_id]) ? $conditioned_pass_map[$course_id]['total'] : null;
                $cond_grade = isset($conditioned_pass_map[$course_id]) ? $conditioned_pass_map[$course_id]['grade'] : null;
            }

            // Use highest trial score when available (only considering valid eligible attempts)
            $final_score = $first_score;
            if ($second_score !== null) {
                $final_score = max($final_score, $second_score);
            }
            if ($cond_score !== null) {
                $final_score = max($final_score, $cond_score);
            }

            if ($final_score < 50) {
                $has_overall_fail = true;
            }

            $total_weighted_score += $final_score * $ects;
            $total_ects           += $ects;

            $student_courses[] = [
                'course_name'  => $row['course_name'],
                'first_total'  => $first_score,
                'first_grade'  => convertToGrade($first_score),
                'second_total' => $second_score,
                'second_grade' => $second_grade,
                'cond_total'   => $cond_score,
                'cond_grade'   => $cond_grade
            ];
        }
        $stmt->close();

        $year2 = $year - 1;
        $stage = ($selected_semester == 1 || $selected_semester == 2) ? 1 : 2;
        if (empty($student_courses)) continue;

        $numeric_average = $total_ects ? round($total_weighted_score / $total_ects, 2) : 0;
        $letter_average  = convertToGrade($numeric_average);
        $average_grade   = "{$numeric_average} ({$letter_average})";

        $show_second_column = false;
        $show_cond_column = false;
        foreach ($student_courses as $c) {
            if ($c['second_total'] !== null) {
                $show_second_column = true;
            }
            if ($c['cond_total'] !== null) {
                $show_cond_column = true;
            }
        }
?>
        <div class="card mt-4">
            <div class="card-body">
                <div class="text-left mb-4">
                    <button class="btn btn-primary print-button" onclick="printStudent('print-<?= $student_id ?>');">Print</button>
                </div>
                <div class="print-area" id="print-<?= $student_id ?>">
                    <div class="row mb-4 align-items-center">
                        <table>
                            <tr>
                                <td>
                                    <h5><span style="color:white;">..</span><strong>Fam Technical & Vocational Institute</strong></h5>
                                    <h5><span style="color:white;">..</span><strong>Department:</strong> <?= htmlspecialchars($department_name) ?></h5>
                                    <h5><span style="color:white;">..</span><strong>Academic Year:</strong> <?= htmlspecialchars($selected_academic_year) ?></h5>
                                </td>
                                <td><img src="https://re.ftvi.edu.iq/assets/FAM.png" width="150px" alt="FTVI Logo"></td>
                                <td>
                                    <h5><strong>Name:</strong> <?= htmlspecialchars($student_name) ?></h5>
                                    <h5><strong>Stage:</strong> <?= $stage ?> </h5>
                                    <h5><strong>Semester:</strong> <?= $selected_semester ?></h5>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <h5 class="mt-3"><strong>Course Grades</strong></h5>
                    <div class="table-responsive">
                        <table class="table table-bordered">
                            <thead>
                                <tr>
                                    <th>Course Name</th>
                                    <th>1st Attempt</th>
                                    <?php if ($show_second_column): ?>
                                        <th>2nd Attempt</th>
                                    <?php endif; ?>
                                    <?php if ($show_cond_column): ?>
                                        <th>Conditioned Pass</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($student_courses as $c): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($c['course_name']) ?></td>
                                        
                                        <!-- 1st Attempt -->
                                        <?php 
                                            $isFirstFail = (strpos($c['first_grade'], 'F') !== false);
                                            $firstClass = $isFirstFail ? ' class="fail-grade"' : '';
                                        ?>
                                        <td<?= $firstClass ?>><?= $c['first_total'] ?> (<?= $c['first_grade'] ?>)</td>
                                        
                                        <!-- 2nd Attempt -->
                                        <?php if ($show_second_column): ?>
                                            <?php if ($c['second_total'] !== null): ?>
                                                <?php 
                                                    $isSecondFail = (strpos($c['second_grade'], 'F') !== false);
                                                    $secondClass = $isSecondFail ? ' class="fail-grade"' : '';
                                                ?>
                                                <td<?= $secondClass ?>><?= $c['second_total'] ?> (<?= $c['second_grade'] ?>)</td>
                                            <?php else: ?>
                                                <td>-</td>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        
                                        <!-- Conditioned Pass -->
                                        <?php if ($show_cond_column): ?>
                                            <?php if ($c['cond_total'] !== null): ?>
                                                <?php 
                                                    $isCondFail = (strpos($c['cond_grade'], 'F') !== false);
                                                    $condClass = $isCondFail ? ' class="fail-grade"' : '';
                                                ?>
                                                <td<?= $condClass ?>><?= $c['cond_total'] ?> (<?= $c['cond_grade'] ?>)</td>
                                            <?php else: ?>
                                                <td>-</td>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if (!$has_overall_fail): ?>
                        <h5 class="mt-4"><strong>Average Grade:</strong> <?= $average_grade ?></h5>
                    <?php endif; ?>

                    <div class="row mb-4 align-items-center">
                        <table>
                            <tr><td></td><td><br><br></td><td></td></tr>
                            <tr>
                                <td><p style="color:white;">.</p></td>
                                <td><h5>Head of Examination Committee</h5></td>
                                <td><h5>Dean</h5></td>
                            </tr>
                        </table>
                    </div>
                </div>
            </div>
        </div>
<?php
    endwhile;
endif;
?>
</div>

<script>
function printStudent(id) {
    const printContents = document.getElementById(id).innerHTML;
    const originalContents = document.body.innerHTML;
    document.body.innerHTML = printContents;
    window.print();
    document.body.innerHTML = originalContents;
    location.reload();
}
</script>

<?php include 'footer.php'; ?>
