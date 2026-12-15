<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Configure session to work across subdomains
ini_set('session.cookie_domain', '.ftvi.edu.iq');
ini_set('session.cookie_path', '/');
ini_set('session.cookie_samesite', 'Lax');

session_start();

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
    // For AJAX requests, return JSON error instead of redirecting
    if (isset($_GET['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unauthorized', 'message' => 'Please log in']);
        exit();
    }
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

// Handle AJAX request for fetching courses
if (isset($_GET['ajax']) && $_GET['ajax'] === 'fetch_courses') {
    header('Content-Type: application/json');
    
    $department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
    $year = isset($_GET['year']) ? $_GET['year'] : '';
    if (preg_match('/^\d{4}$/', (string)$year)) {
        $year = $year . '-' . ((int)$year + 1);
    }
    $semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
    $student_id = isset($_GET['student_id']) ? intval($_GET['student_id']) : 0;
    
    $courses = [];
    
    if ($department_id > 0 && $year !== '' && $semester > 0) {
        $courses = get_student_conditioned_courses($conn, $student_id, $department_id, $year, $semester);
    }
    
    echo json_encode($courses);
    $conn->close();
    exit();
}

$selected_department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : '';
$selected_year = isset($_GET['year']) ? trim((string)$_GET['year']) : '2024-2025';
if (preg_match('/^\d{4}$/', $selected_year)) {
    $selected_year = $selected_year . '-' . ((int)$selected_year + 1);
}
$selected_semester = isset($_GET['semester']) ? intval($_GET['semester']) : '';
$selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : '';
$selected_student_id = isset($_GET['student_id']) ? intval($_GET['student_id']) : '';

$courses = [];
$students = [];
$grades = [];
$category_ids = [];

function get_previous_academic_year($academic_year) {
    if (!preg_match('/^(\d{4})-(\d{4})$/', $academic_year, $matches)) {
        return '';
    }

    $start_year = intval($matches[1]);
    $prev_start = $start_year - 1;
    return $prev_start . '-' . $start_year;
}

function merge_failed_students_from_previous_year($conn, &$students_map, $department_id, $semester, $current_year, $course_name) {
    $previous_year = get_previous_academic_year($current_year);
    if (!$department_id || !$semester || !$previous_year || !$course_name) {
        return;
    }

    $previous_course_ids = [];
    $stmt = $conn->prepare("SELECT course_id FROM courses WHERE department_id = ? AND semester = ? AND year = ? AND course_name = ?");
    $stmt->bind_param("iiss", $department_id, $semester, $previous_year, $course_name);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $previous_course_ids[] = intval($row['course_id']);
    }
    $stmt->close();

    if (empty($previous_course_ids)) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($previous_course_ids), '?'));
    $types = str_repeat('i', count($previous_course_ids));

    $sql = "
        SELECT DISTINCT s.student_id, s.full_name
        FROM students s
        JOIN (
            SELECT
                g.student_id,
                g.course_id,
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm%' THEN g.grade ELSE 0 END), 0) AS midterm,
                COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily%' THEN g.grade ELSE 0 END), 0) AS daily,
                COALESCE(MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%final%'
                     AND LOWER(gc.category_name) NOT LIKE '%2nd%'
                     AND LOWER(gc.category_name) NOT LIKE '%second%'
                     AND LOWER(gc.category_name) NOT LIKE '%attempt%'
                    THEN g.grade END), 0) AS final_grade,
                COALESCE(MAX(CASE
                    WHEN LOWER(gc.category_name) LIKE '%2nd%'
                      OR LOWER(gc.category_name) LIKE '%second%'
                      OR LOWER(gc.category_name) LIKE '%attempt%'
                    THEN g.grade END), 0) AS attempt_grade,
                COALESCE(MAX(g.absent_1st), 0) AS absent_1st,
                COALESCE(MAX(g.absent_2nd), 0) AS absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.course_id IN ($placeholders)
            GROUP BY g.student_id, g.course_id
        ) fg ON fg.student_id = s.student_id
        WHERE (
            fg.midterm + fg.daily +
            CASE
                WHEN fg.absent_2nd = 1 THEN 0
                WHEN fg.attempt_grade > 0 THEN fg.attempt_grade
                WHEN fg.absent_1st = 1 THEN 0
                ELSE fg.final_grade
            END
        ) < 50
        ORDER BY s.full_name ASC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$previous_course_ids);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        if (!isset($students_map[$row['student_id']])) {
            $students_map[$row['student_id']] = [
                'student_id' => $row['student_id'],
                'full_name' => $row['full_name']
            ];
        }
    }
    $stmt->close();
}

function populate_previous_year_midterm_daily($conn, &$grades_map, $student_ids, $department_id, $semester, $current_year, $course_name) {
    if (empty($student_ids) || !$department_id || !$semester || !$course_name) {
        return;
    }

    $previous_year = get_previous_academic_year($current_year);
    if (!$previous_year) {
        return;
    }

    $previous_course_ids = [];
    $stmt = $conn->prepare("SELECT course_id FROM courses WHERE department_id = ? AND semester = ? AND year = ? AND course_name = ?");
    $stmt->bind_param("iiss", $department_id, $semester, $previous_year, $course_name);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $previous_course_ids[] = intval($row['course_id']);
    }
    $stmt->close();

    if (empty($previous_course_ids)) {
        return;
    }

    $student_placeholders = implode(',', array_fill(0, count($student_ids), '?'));
    $course_placeholders = implode(',', array_fill(0, count($previous_course_ids), '?'));
    $types = str_repeat('i', count($student_ids) + count($previous_course_ids));
    $params = array_merge(array_map('intval', $student_ids), $previous_course_ids);

    $sql = "
        SELECT
            g.student_id,
            COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm%' THEN g.grade ELSE 0 END), 0) AS midterm,
            COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily%' THEN g.grade ELSE 0 END), 0) AS daily
        FROM grades g
        JOIN grade_categories gc ON g.category_id = gc.category_id
        WHERE g.student_id IN ($student_placeholders)
          AND g.course_id IN ($course_placeholders)
        GROUP BY g.student_id
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $sid = $row['student_id'];
        if (!isset($grades_map[$sid]['midterm'])) {
            $grades_map[$sid]['midterm'] = floatval($row['midterm']);
        }
        if (!isset($grades_map[$sid]['daily activities'])) {
            $grades_map[$sid]['daily activities'] = floatval($row['daily']);
        }
    }
    $stmt->close();
}

function conditioned_norm_score($v) {
    return round((float)$v, 2);
}

function conditioned_failed_second_trial($conn, $student_id, $courses) {
    foreach ($courses as $course) {
        $cid = (int)$course['course_id'];

        $first_attempt_data = $conn->query(" 
            SELECT 
                SUM(g.grade) AS total,
                MAX(g.absent_1st) AS absent_1st
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
              AND LOWER(gc.category_name) NOT LIKE '%2nd%'
              AND LOWER(gc.category_name) NOT LIKE '%second%'
              AND LOWER(gc.category_name) NOT LIKE '%attempt%'
        ")->fetch_assoc();

        $g1 = conditioned_norm_score($first_attempt_data['total'] ?? 0);
        $absent_1st = (int)($first_attempt_data['absent_1st'] ?? 0);
        $failed_first = ($absent_1st || $g1 < 50);

        if (!$failed_first) {
            continue;
        }

        $attempt_data = $conn->query(" 
            SELECT grade, absent_2nd
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
                            AND LOWER(gc.category_name) LIKE '%final%'
                            AND (
                                        LOWER(gc.category_name) LIKE '%4th%'
                                 OR LOWER(gc.category_name) LIKE '%2nd%'
                                 OR LOWER(gc.category_name) LIKE '%second%'
                            )
                        LIMIT 1
        ")->fetch_assoc();

        if (!$attempt_data) {
            continue;
        }

        $attempt = $attempt_data['grade'];
        $absent_2nd = (int)($attempt_data['absent_2nd'] ?? 0);

        if ($absent_2nd) {
            return true;
        }

// sum midterm and daily-like categories for prefinal
            $prefinal = $conn->query(" 
            SELECT SUM(g.grade) AS prefinal
            FROM grades g
            JOIN grade_categories gc ON g.category_id = gc.category_id
            WHERE g.student_id = '$student_id'
              AND g.course_id = '$cid'
              AND (LOWER(gc.category_name) LIKE '%midterm%' OR LOWER(gc.category_name) LIKE '%daily%')
        ")->fetch_assoc()['prefinal'] ?? 0;

        $second_total = conditioned_norm_score($prefinal + (float)$attempt);
        if ($second_total < 50) {
            return true;
        }
    }

    return false;
}

function student_failed_specific_course($conn, $student_id, $course_id) {
    // returns true if student failed course according to first/second attempt logic
    if (!$student_id || !$course_id) return false;

    // first attempt
    $stmt = $conn->prepare("SELECT SUM(g.grade) AS total, MAX(g.absent_1st) AS absent_1st FROM grades g JOIN grade_categories gc ON g.category_id=gc.category_id WHERE g.student_id=? AND g.course_id=? AND LOWER(gc.category_name) NOT LIKE '%2nd%' AND LOWER(gc.category_name) NOT LIKE '%second%' AND LOWER(gc.category_name) NOT LIKE '%attempt%'");
    $stmt->bind_param("ii", $student_id, $course_id);
    $stmt->execute();
    $first = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $total = conditioned_norm_score($first['total'] ?? 0);
    $abs1 = (int)($first['absent_1st'] ?? 0);

    if (!$abs1 && $total >= 50) {
        // passed first attempt
        return false;
    }

    // need second attempt data
    $stmt = $conn->prepare("SELECT grade, absent_2nd FROM grades g JOIN grade_categories gc ON g.category_id=gc.category_id WHERE g.student_id=? AND g.course_id=? AND LOWER(gc.category_name) LIKE '%final%' AND (LOWER(gc.category_name) LIKE '%4th%' OR LOWER(gc.category_name) LIKE '%2nd%' OR LOWER(gc.category_name) LIKE '%second%') LIMIT 1");
    $stmt->bind_param("ii", $student_id, $course_id);
    $stmt->execute();
    $sec = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$sec) {
        // no second attempt recorded, treat as did not fail both -> exclude
        return false;
    }

    if ((int)($sec['absent_2nd'] ?? 0)) {
        return true;
    }

    // compute prefinal (match any midterm or daily-like category name)
    $stmt = $conn->prepare(
        "SELECT SUM(g.grade) AS prefinal FROM grades g " .
        "JOIN grade_categories gc ON g.category_id=gc.category_id " .
        "WHERE g.student_id=? AND g.course_id=? " .
        "AND (LOWER(gc.category_name) LIKE '%midterm%' OR LOWER(gc.category_name) LIKE '%daily%')"
    );
    $stmt->bind_param("ii", $student_id, $course_id);
    $stmt->execute();
    $pf = $stmt->get_result()->fetch_assoc()['prefinal'] ?? 0;
    $stmt->close();

    $pf = conditioned_norm_score($pf);
    $second_total = conditioned_norm_score($pf + (float)$sec['grade']);
    return $second_total < 50;
}

function student_has_attempt_grade_record($conn, $student_id, $course_id) {
    if (!$student_id || !$course_id) return false;

    $stmt = $conn->prepare(
        "SELECT 1
         FROM grades g
         JOIN grade_categories gc ON g.category_id = gc.category_id
         WHERE g.student_id = ?
           AND g.course_id = ?
           AND (
                LOWER(gc.category_name) LIKE '%midterm2%'
                OR (LOWER(gc.category_name) LIKE '%daily%' AND LOWER(gc.category_name) LIKE '%2%')
                OR (
                    LOWER(gc.category_name) LIKE '%final%'
                    AND (
                        LOWER(gc.category_name) LIKE '%3rd%'
                        OR LOWER(gc.category_name) LIKE '%third%'
                        OR LOWER(gc.category_name) LIKE '%4th%'
                        OR LOWER(gc.category_name) LIKE '%fourth%'
                    )
                )
           )
           AND (COALESCE(g.grade, 0) <> 0 OR COALESCE(g.absent_1st, 0) = 1 OR COALESCE(g.absent_2nd, 0) = 1)
         LIMIT 1"
    );
    $stmt->bind_param("ii", $student_id, $course_id);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $exists;
}

/**
 * Compute the effective total for a student in a course using the same
 * rules as the UI: prefinal = sum(midterm + daily-like), then
 * final_effective = attempt_grade (if >0) else (absent_1st ? 0 : final_grade)
 * return prefinal + final_effective
 */
function compute_effective_total_for_course($conn, $student_id, $course_id) {
    if (!$student_id || !$course_id) return 0.0;

    $stmt = $conn->prepare(
        "SELECT 
            COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%midterm%' THEN g.grade ELSE 0 END),0) AS midterm,
            COALESCE(SUM(CASE WHEN LOWER(gc.category_name) LIKE '%daily%' THEN g.grade ELSE 0 END),0) AS daily,
            COALESCE(MAX(CASE WHEN LOWER(gc.category_name) LIKE '%final%' AND LOWER(gc.category_name) NOT LIKE '%2nd%' AND LOWER(gc.category_name) NOT LIKE '%second%' AND LOWER(gc.category_name) NOT LIKE '%attempt%' THEN g.grade END),0) AS final_grade,
            MAX(CASE WHEN LOWER(gc.category_name) LIKE '%2nd%' OR LOWER(gc.category_name) LIKE '%second%' OR LOWER(gc.category_name) LIKE '%attempt%' THEN g.grade END) AS attempt_grade,
            COALESCE(MAX(CASE WHEN LOWER(gc.category_name) NOT LIKE '%2nd%' AND LOWER(gc.category_name) NOT LIKE '%second%' AND LOWER(gc.category_name) NOT LIKE '%attempt%' THEN g.absent_1st END),0) AS absent_1st
         FROM grades g
         JOIN grade_categories gc ON g.category_id = gc.category_id
         WHERE g.student_id = ? AND g.course_id = ?"
    );
    $stmt->bind_param('ii', $student_id, $course_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $mid = floatval($row['midterm'] ?? 0);
    $daily = floatval($row['daily'] ?? 0);
    $final = floatval($row['final_grade'] ?? 0);
    $attempt = $row['attempt_grade'];
    $abs1 = intval($row['absent_1st'] ?? 0);

    $prefinal = $mid + $daily;
    if ($attempt !== null) {
        $final_effective = floatval($attempt);
    } else {
        $final_effective = $abs1 ? 0 : $final;
    }

    return round($prefinal + $final_effective, 2);
}

function normalize_fourth_attempt_for_display($midterm, $daily, $final, $attempt, $absent_1st = 0, $absent_2nd = 0) {
    $prefinal = floatval($midterm) + floatval($daily);
    $effective_final = intval($absent_1st) ? 0 : floatval($final);

    // If the student already passes using the 3rd-attempt result,
    // do not surface an old 4th-attempt value in the UI/export.
    if (($prefinal + $effective_final) >= 50) {
        return [
            'attempt' => '',
            'absent_2nd' => 0,
            'total' => round($prefinal + $effective_final, 2),
            'attempt_disabled' => true,
        ];
    }

    $effective_attempt = intval($absent_2nd) ? 0 : floatval($attempt);
    $has_attempt = $attempt !== '' && $attempt !== null;

    return [
        'attempt' => intval($absent_2nd) ? '' : $attempt,
        'absent_2nd' => intval($absent_2nd),
        'total' => round($prefinal + ($has_attempt ? $effective_attempt : $effective_final), 2),
        'attempt_disabled' => false,
    ];
}

function is_final_third_attempt_category($category_name) {
    $name = strtolower(trim((string)$category_name));
    return strpos($name, 'final') !== false
        && (
            strpos($name, '3rd') !== false
            || strpos($name, 'third') !== false
        );
}

function is_final_fourth_attempt_category($category_name) {
    $name = strtolower(trim((string)$category_name));
    return strpos($name, 'final') !== false
        && (
            strpos($name, '4th') !== false
            || strpos($name, 'fourth') !== false
        );
}

function get_student_conditioned_courses($conn, $student_id, $department_id, $academic_year, $semester) {
    $courses = [];
    $stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE department_id = ? AND year = ? AND semester = ? ORDER BY course_name ASC");
    $stmt->bind_param("isi", $department_id, $academic_year, $semester);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $courses[] = $row;
    }
    $stmt->close();

    if ($student_id > 0 && !empty($courses)) {
        $filtered_courses = [];
        $prev_year = get_previous_academic_year($academic_year);
        
        foreach ($courses as $c) {
            $cid = $c['course_id'];
            $cname = $c['course_name'];
            
            $failed_current = student_failed_specific_course($conn, $student_id, $cid);
            $has_attempt = student_has_attempt_grade_record($conn, $student_id, $cid);
            
            $failed_prev = false;
            if ($prev_year) {
                $stmt_prev = $conn->prepare("SELECT course_id FROM courses WHERE department_id = ? AND semester = ? AND year = ? AND course_name = ?");
                $stmt_prev->bind_param("iiss", $department_id, $semester, $prev_year, $cname);
                $stmt_prev->execute();
                $prev_res = $stmt_prev->get_result()->fetch_assoc();
                $prev_course_id = $prev_res['course_id'] ?? 0;
                $stmt_prev->close();
                
                if ($prev_course_id) {
                    $failed_prev = student_failed_specific_course($conn, $student_id, $prev_course_id);
                }
            }
            
            if ($failed_prev || $has_attempt || $failed_current) {
                $effective = compute_effective_total_for_course($conn, $student_id, $cid);
                if ($effective < 50 || $has_attempt) {
                    $filtered_courses[] = $c;
                }
            }
        }
        $courses = $filtered_courses;
    }

    return $courses;
}

function get_filtered_courses_for_filters($conn, $department_id, $academic_year, $semester, $student_id = 0) {
    if (!$department_id || !$academic_year || !$semester) {
        return [];
    }

    return get_student_conditioned_courses($conn, $student_id, $department_id, $academic_year, $semester);
}

function get_conditioned_students_map($conn, $department_id, $academic_year, $semester) {
    if (!$department_id || !$academic_year || !$semester) {
        return [];
    }

    $courses = [];
    $courses_stmt = $conn->prepare("SELECT * FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
    $courses_stmt->bind_param("isi", $department_id, $academic_year, $semester);
    $courses_stmt->execute();
    $courses_result = $courses_stmt->get_result();
    while ($row = $courses_result->fetch_assoc()) {
        $courses[] = $row;
    }
    $courses_stmt->close();

    if (empty($courses)) {
        return [];
    }

    $year_cutoff = intval(substr((string)$academic_year, 0, 4));

    $past_failed_student_ids = [];
    $past_sql = "
        SELECT DISTINCT s.student_id
        FROM students s
        JOIN grades g ON s.student_id = g.student_id
        JOIN grade_categories gc ON g.category_id = gc.category_id
        JOIN courses c ON g.course_id = c.course_id
        WHERE s.department_id = '$department_id'
          AND CAST(LEFT(c.year,4) AS UNSIGNED) = $year_cutoff
          AND c.semester = '$semester'
        GROUP BY s.student_id, c.course_id
        HAVING (MAX(g.absent_1st) = 1) OR (SUM(CASE WHEN LOWER(gc.category_name) NOT LIKE '%attempt%' THEN COALESCE(g.grade, 0) ELSE 0 END) < 50)
    ";
    $past_result = $conn->query($past_sql);
    while ($row = $past_result->fetch_assoc()) {
        $past_failed_student_ids[] = intval($row['student_id']);
    }

    if (empty($past_failed_student_ids)) {
        return [];
    }

    $student_ids_str = implode(',', $past_failed_student_ids);
    $students_result = $conn->query(" 
        SELECT DISTINCT s.student_id, s.full_name
        FROM students s
        WHERE s.student_id IN ($student_ids_str)
          AND s.department_id = '$department_id'
        ORDER BY s.full_name ASC
    ");

    $students = [];
    while ($row = $students_result->fetch_assoc()) {
        if (conditioned_failed_second_trial($conn, $row['student_id'], $courses)) {
            $students[$row['student_id']] = [
                'student_id' => $row['student_id'],
                'full_name' => $row['full_name']
            ];
        }
    }

    return $students;
}

$available_courses_for_filter = [];
if ($selected_department_id && $selected_year && $selected_semester) {
    $available_courses_for_filter = get_filtered_courses_for_filters(
        $conn,
        (int)$selected_department_id,
        (string)$selected_year,
        (int)$selected_semester,
        (int)$selected_student_id
    );

    // if redirect after saving grades caused the filter to return an empty list
    // (because the student/course no longer meet the failure criteria), make sure
    // the previously selected course still appears so the form doesn't go blank.
    if ($selected_course_id) {
        $found = false;
        foreach ($available_courses_for_filter as $c) {
            if ((int)$c['course_id'] === (int)$selected_course_id) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE course_id = ?");
            $stmt->bind_param("i", $selected_course_id);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $available_courses_for_filter[] = $row;
            }
            $stmt->close();
        }
    }

    if (!empty($available_courses_for_filter)) {
        $available_ids = array_map(static function ($row) {
            return (int)$row['course_id'];
        }, $available_courses_for_filter);

        if (!$selected_course_id || !in_array((int)$selected_course_id, $available_ids, true)) {
            $selected_course_id = (int)$available_courses_for_filter[0]['course_id'];
        }
    }
}
if ($selected_course_id) {
    // Fetch grade categories first for saving
    $stmt = $conn->prepare("SELECT category_id, category_name FROM grade_categories WHERE course_id = ?");
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    while ($row = $result->fetch_assoc()) {
        $cat_name_lower = strtolower(trim($row['category_name']));
        
        if (stripos($cat_name_lower, 'midterm') !== false) {
            $category_ids['midterm'] = $row['category_id'];
        } elseif (stripos($cat_name_lower, 'daily') !== false) {
            $category_ids['daily activities'] = $row['category_id'];
        } elseif (is_final_fourth_attempt_category($cat_name_lower)) {
            $category_ids['attempt'] = $row['category_id'];
        } elseif (is_final_third_attempt_category($cat_name_lower)) {
            $category_ids['final'] = $row['category_id'];
        } elseif (stripos($cat_name_lower, 'final') !== false && stripos($cat_name_lower, 'exam') !== false) {
            if (is_final_third_attempt_category($cat_name_lower)) {
                $category_ids['final'] = $row['category_id'];
            } elseif (is_final_fourth_attempt_category($cat_name_lower)) {
                $category_ids['attempt'] = $row['category_id'];
            }
        }
    }
    $stmt->close();
    
    // Auto-create missing categories if they don't exist
    $required_categories = [
        'midterm' => ['Midterm2', 20],
        'daily activities' => ['Daily Activities2', 30],
        'final' => ['Final Exam 3rd Attempt', 50],
        'attempt' => ['Final Exam 4th Attempt', 50]
    ];

    foreach ($required_categories as $key => $category) {
        $exact_name = $category[0];
        $category_percentage = $category[1];
        $category_exists = $conn->prepare("SELECT category_id FROM grade_categories WHERE course_id = ? AND category_name = ?");
        $category_exists->bind_param("is", $selected_course_id, $exact_name);
        $category_exists->execute();
        $exists_result = $category_exists->get_result();
        $exists_row = $exists_result->fetch_assoc();
        $category_exists->close();
        
        if ($exists_row) {
            $category_ids[$key] = $exists_row['category_id'];
        } else {
            // Create the missing category with exact name
            $insert_cat = $conn->prepare("INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) VALUES (?, ?, ?, 0)");
            $insert_cat->bind_param("isd", $selected_course_id, $exact_name, $category_percentage);
            $insert_cat->execute();
            $new_id = $insert_cat->insert_id;
            $insert_cat->close();
            $category_ids[$key] = $new_id;
        }
    }
}

// Save grades
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['grades'])) {
    // Collect all student IDs from grades and absent
    $students_to_process = array_unique(array_merge(array_keys($_POST['grades'] ?? []), array_keys($_POST['absent'] ?? [])));
    
    foreach ($students_to_process as $student_id) {
        $student_grades = $_POST['grades'][$student_id] ?? [];
        $student_absent = $_POST['absent'][$student_id] ?? [];
        
        foreach (['midterm', 'daily activities', 'final', 'attempt'] as $category_name) {
            $has_grade_input = array_key_exists($category_name, $student_grades) && $student_grades[$category_name] !== '';

            if (!$has_grade_input && !isset($student_absent[$category_name])) {
                continue;
            }

            $grade = $has_grade_input && is_numeric($student_grades[$category_name]) ? floatval($student_grades[$category_name]) : 0;

            $absent_1st = 0;
            $absent_2nd = 0;

            if (isset($student_absent[$category_name])) {
                if ($category_name === 'final') {
                    $absent_1st = 1;
                } elseif ($category_name === 'attempt') {
                    $absent_2nd = 1;
                }
                $grade = 0;
            } elseif ($category_name === 'attempt' && !isset($student_grades[$category_name]) && !isset($student_absent[$category_name])) {
                continue;
            }

            if (!isset($category_ids[$category_name])) {
                continue;
            }

            $category_id = $category_ids[$category_name];

            // fast fix: delete any existing grade record for this student/course/category
            // before inserting the new value.  this ensures that if the category names are
            // "Midterm2", "Daily Activities2", "Final Exam 3rd Attempt" or
            // "Final Exam 4th Attempt" (or any other variant) the grade will be
            // updated rather than duplicated.
            $del = $conn->prepare("DELETE FROM grades WHERE student_id = ? AND course_id = ? AND category_id = ?");
            $del->bind_param("iii", $student_id, $selected_course_id, $category_id);
            $del->execute();
            $del->close();

            $insert = $conn->prepare("INSERT INTO grades (student_id, category_id, course_id, grade, absent_1st, absent_2nd) VALUES (?, ?, ?, ?, ?, ?)");
            $insert->bind_param("iiidii", $student_id, $category_id, $selected_course_id, $grade, $absent_1st, $absent_2nd);
            $insert->execute();
            $insert->close();
        }
    }

    // Fetch updated grades after insertion
    $stmt = $conn->prepare("SELECT g.grade, g.absent_1st, g.absent_2nd, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE g.course_id = ? AND g.student_id = ?");
    $stmt->bind_param("ii", $selected_course_id, $selected_student_id);
    $stmt->execute();
    $updated_grades_result = $stmt->get_result();
    $updated_grades = [];
    while ($row = $updated_grades_result->fetch_assoc()) {
        $updated_grades[] = $row;
    }
    $stmt->close();

    // UPDATED REDIRECT URL
    $redirect_student = $selected_student_id ? "&student_id=$selected_student_id" : "";
    header("Location: conditional_pass_degree.php?department_id=$selected_department_id&year=$selected_year&semester=$selected_semester&course_id=$selected_course_id{$redirect_student}&success=1");
    exit();
}

if ($selected_course_id) {

    // Get course info to determine department, year, semester and course name
    $stmt = $conn->prepare("SELECT department_id, year, semester, course_name FROM courses WHERE course_id = ?");
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $course_info_result = $stmt->get_result();
    $course_info = $course_info_result->fetch_assoc();
    $course_department_id = $course_info['department_id'] ?? 0;
    $course_year = $course_info['year'] ?? 0;
    $course_semester = $course_info['semester'] ?? 0;
    $course_name = $course_info['course_name'] ?? '';
    $stmt->close();

    // Fetch students using the same conditioned-pass filters (department + year + semester)
    $students_with_grades = get_conditioned_students_map(
        $conn,
        intval($selected_department_id ?: $course_department_id),
        (string)$selected_year,
        intval($selected_semester ?: $course_semester)
    );

    // When opening from the conditioned pass table with a specific student,
    // keep that student available for editing even if current conditioned
    // filters don't include them anymore.
    if ($selected_student_id && !isset($students_with_grades[$selected_student_id])) {
        $stmt = $conn->prepare("SELECT student_id, full_name FROM students WHERE student_id = ?");
        $stmt->bind_param("i", $selected_student_id);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $students_with_grades[$row['student_id']] = [
                'student_id' => $row['student_id'],
                'full_name' => $row['full_name']
            ];
        }
        $stmt->close();
    }

    // filter out those who passed the selected course
    foreach ($students_with_grades as $sid => $stu) {
        if ($selected_student_id && (int)$sid !== (int)$selected_student_id) {
            unset($students_with_grades[$sid]);
            continue;
        }

        // Compute the actual effective total using the same rules the UI uses.
        $effective = compute_effective_total_for_course($conn, (int)$sid, (int)$selected_course_id);
        // If viewing a specific student, keep them visible even when passed.
        if ($effective >= 50 && !( $selected_student_id && (int)$sid === (int)$selected_student_id)) {
            unset($students_with_grades[$sid]);
            continue;
        }

        // Get previous course ID to check if failed in previous year
        $prev_course_id = 0;
        $prev_year = get_previous_academic_year($selected_year ?: $course_year);
        if ($prev_year) {
            $stmt = $conn->prepare("SELECT course_id FROM courses WHERE department_id = ? AND semester = ? AND year = ? AND course_name = ?");
            $stmt->bind_param("iiss", $course_department_id, $course_semester, $prev_year, $course_name);
            $stmt->execute();
            $prev_res = $stmt->get_result()->fetch_assoc();
            $prev_course_id = $prev_res['course_id'] ?? 0;
            $stmt->close();
        }
        $failed_prev = false;
        if ($prev_course_id) {
            $failed_prev = student_failed_specific_course($conn, $sid, $prev_course_id);
        }

        // Otherwise keep them if they indeed failed or have an attempt record or failed in the previous year
        if (!student_failed_specific_course($conn, $sid, $selected_course_id) && !student_has_attempt_grade_record($conn, $sid, $selected_course_id) && !$failed_prev) {
            if (!($selected_student_id && (int)$sid === (int)$selected_student_id)) {
                unset($students_with_grades[$sid]);
            }
        }
    }

    // if we just saved grades for a particular student and they no longer "fail"
    // the course, the conditioned list will be empty.  when the page is
    // reloaded with success=1 we still want to show that student so the new
    // values can be reviewed.  in that case pull the student record explicitly
    // and merge it back in.
    if (isset($_GET['success']) && $selected_student_id && empty($students_with_grades)) {
        $stmt = $conn->prepare("SELECT student_id, full_name FROM students WHERE student_id = ?");
        $stmt->bind_param("i", $selected_student_id);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $students_with_grades[$row['student_id']] = [
                'student_id' => $row['student_id'],
                'full_name' => $row['full_name']
            ];
        }
        $stmt->close();
    }

    $students = array_values($students_with_grades);

    // Fetch grades
    $stmt = $conn->prepare("SELECT g.student_id, g.category_id, g.grade, g.absent_1st, g.absent_2nd, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ?");
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $cat_name_lower = strtolower(trim($row['category_name']));
        if (stripos($cat_name_lower, 'midterm') !== false) {
            $grades[$row['student_id']]['midterm'] = $row['grade'];
        } elseif (stripos($cat_name_lower, 'daily') !== false) {
            $grades[$row['student_id']]['daily activities'] = $row['grade'];
        } elseif (is_final_fourth_attempt_category($cat_name_lower)) {
            $grades[$row['student_id']]['attempt'] = $row['grade'];
            $grades[$row['student_id']]['absent_2nd'] = $row['absent_2nd'];
        } elseif (is_final_third_attempt_category($cat_name_lower)) {
            $grades[$row['student_id']]['final'] = $row['grade'];
            $grades[$row['student_id']]['absent_1st'] = $row['absent_1st'];
        }
    }
    $stmt->close();

    // For students without current-year midterm/daily, prefill from previous year same course/semester
    $student_ids_for_prefill = array_column($students, 'student_id');
    populate_previous_year_midterm_daily(
        $conn,
        $grades,
        $student_ids_for_prefill,
        intval($course_department_id),
        intval($course_semester),
        (string)$selected_year,
        (string)$course_name
    );
}

// Export to CSV
if (isset($_GET['download_csv']) && $selected_course_id) {
    $stmt = $conn->prepare("
        SELECT c.course_name, d.department_name, c.year, c.semester
        FROM courses c
        JOIN department d ON c.department_id = d.department_id
        WHERE c.course_id = ?
    ");
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $info = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Get department_id from course
    $stmt = $conn->prepare("SELECT c.department_id FROM courses c WHERE c.course_id = ?");
    $stmt->bind_param("i", $selected_course_id);
    $stmt->execute();
    $dept_result = $stmt->get_result();
    $dept_row = $dept_result->fetch_assoc();
    $csv_dept_id = $dept_row['department_id'] ?? 0;
    $stmt->close();

    // Fetch students for CSV export using conditioned-pass filters too
    $csv_students = get_conditioned_students_map(
        $conn,
        intval($selected_department_id ?: $csv_dept_id),
        (string)$selected_year,
        intval($selected_semester ?: ($info['semester'] ?? 0))
    );
    // filter for selected course failures as well
    foreach ($csv_students as $sid => $stu) {
        if ($selected_student_id && (int)$sid !== (int)$selected_student_id) {
            unset($csv_students[$sid]);
            continue;
        }

        // Get previous course ID to check if failed in previous year
        $prev_course_id = 0;
        $prev_year = get_previous_academic_year($selected_year ?: ($info['year'] ?? ''));
        if ($prev_year) {
            $stmt = $conn->prepare("SELECT course_id FROM courses WHERE department_id = ? AND semester = ? AND year = ? AND course_name = ?");
            $stmt->bind_param("iiss", $csv_dept_id, $info['semester'], $prev_year, $info['course_name']);
            $stmt->execute();
            $prev_res = $stmt->get_result()->fetch_assoc();
            $prev_course_id = $prev_res['course_id'] ?? 0;
            $stmt->close();
        }
        $failed_prev = false;
        if ($prev_course_id) {
            $failed_prev = student_failed_specific_course($conn, $sid, $prev_course_id);
        }

        if (!student_failed_specific_course($conn, $sid, $selected_course_id) && !student_has_attempt_grade_record($conn, $sid, $selected_course_id) && !$failed_prev) {
            if (!($selected_student_id && (int)$sid === (int)$selected_student_id)) {
                unset($csv_students[$sid]);
            }
        }
    }

    $csv_students = array_values($csv_students);

    // Fetch grades for CSV export
    $csv_grades = [];
    if (!empty($csv_students)) {
        $student_ids = array_column($csv_students, 'student_id');
        $placeholders = implode(',', array_fill(0, count($student_ids), '?'));
        $stmt = $conn->prepare("SELECT g.student_id, g.category_id, g.grade, g.absent_1st, g.absent_2nd, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ? AND g.student_id IN ($placeholders)");
        $types = 'i' . str_repeat('i', count($student_ids));
        $params = array_merge([$selected_course_id], $student_ids);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $cat_name_lower = strtolower(trim($row['category_name']));
            if (stripos($cat_name_lower, 'midterm') !== false) {
                $csv_grades[$row['student_id']]['midterm'] = $row['grade'];
            } elseif (stripos($cat_name_lower, 'daily') !== false) {
                $csv_grades[$row['student_id']]['daily activities'] = $row['grade'];
            } elseif (is_final_fourth_attempt_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['attempt'] = $row['grade'];
                $csv_grades[$row['student_id']]['absent_2nd'] = $row['absent_2nd'];
            } elseif (is_final_third_attempt_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['final'] = $row['grade'];
                $csv_grades[$row['student_id']]['absent_1st'] = $row['absent_1st'];
            }
        }
        $stmt->close();
    }

    $filename = sprintf(
        "%s-Year%s-Sem%s-%s.csv",
        preg_replace('/[^a-z0-9]+/i', '_', $info['department_name']),
        $info['year'],
        $info['semester'],
        preg_replace('/[^a-z0-9]+/i', '_', $info['course_name'])
    );

    header('Content-Type: text/csv');
    header("Content-Disposition: attachment; filename=\"$filename\"");

    $out = fopen('php://output', 'w');
    fputcsv($out, ['S.No', 'Student Name', 'Midterm', 'Daily Activities2', 'Prefinal', 'Final', '2nd Attempt', 'Total']);

    foreach ($csv_students as $index => $student) {
        $mid = $csv_grades[$student['student_id']]['midterm'] ?? 0;
        $daily = $csv_grades[$student['student_id']]['daily activities'] ?? 0;
        $fin = $csv_grades[$student['student_id']]['final'] ?? 0;
        $att = $csv_grades[$student['student_id']]['attempt'] ?? 0;
        $absent_1st = $csv_grades[$student['student_id']]['absent_1st'] ?? 0;
        $absent_2nd = $csv_grades[$student['student_id']]['absent_2nd'] ?? 0;
        $pre = $mid + $daily;
        $normalized_attempt = normalize_fourth_attempt_for_display($mid, $daily, $fin, $att, $absent_1st, $absent_2nd);
        $att_display = $normalized_attempt['attempt'];
        $total = $normalized_attempt['total'];

        fputcsv($out, [
            $index + 1,
            $student['full_name'],
            $mid,
            $daily,
            $pre,
            $absent_1st ? 'Absent' : $fin,
            $att_display === '' ? '' : $att_display,
            $total
        ]);
    }

    fclose($out);
    exit();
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
        padding: 2rem 1.5rem;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border-radius: 16px;
        color: white;
        box-shadow: 0 10px 30px rgba(102, 126, 234, 0.3);
    }

    .page-header h1 {
        font-size: 2.25rem;
        font-weight: 700;
        color: #ffffff;
        margin-bottom: 0.5rem;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .page-header .subtitle {
        font-size: 1rem;
        color: rgba(255, 255, 255, 0.9);
        font-weight: 300;
    }

    .filter-card {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        margin-bottom: 2rem;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }

    .filter-card .form-label {
        font-weight: 600;
        color: #2c3e50;
        margin-bottom: 0.5rem;
        font-size: 0.95rem;
    }
    
    .filter-card .form-label .text-danger {
        color: #dc3545;
        margin-left: 2px;
    }
    
    .filter-card .form-select:invalid,
    .filter-card .form-control:invalid {
        border-color: #dc3545;
    }

    .filter-card .form-select,
    .filter-card .form-control {
        border: 2px solid #e0e0e0;
        border-radius: 8px;
        padding: 0.75rem 1rem;
        font-size: 0.95rem;
        transition: all 0.3s ease;
    }

    .filter-card .form-select:focus,
    .filter-card .form-control:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .btn-primary {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        border: none;
        border-radius: 8px;
        padding: 0.75rem 2rem;
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
    }

    .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 16px rgba(102, 126, 234, 0.4);
    }

    .btn-outline-primary {
        border: 2px solid #667eea;
        color: #667eea;
        border-radius: 8px;
        padding: 0.75rem 1.5rem;
        font-weight: 600;
        transition: all 0.3s ease;
        background: white;
    }

    .btn-outline-primary:hover {
        background: #667eea;
        color: white;
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(102, 126, 234, 0.3);
    }

    .btn-success {
        background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
        border: none;
        border-radius: 8px;
        padding: 0.75rem 2rem;
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 12px rgba(67, 233, 123, 0.3);
        color: #2c3e50;
    }

    .btn-success:hover {
        transform: translateY(-2px);
        box-shadow: 0 6px 16px rgba(67, 233, 123, 0.4);
        color: #2c3e50;
    }

    .alert-success {
        background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);
        border: none;
        border-radius: 8px;
        padding: 1rem 1.5rem;
        color: #2c3e50;
        font-weight: 600;
        margin-bottom: 1.5rem;
        box-shadow: 0 4px 12px rgba(67, 233, 123, 0.3);
    }

    .grades-table-container {
        background: #ffffff;
        border-radius: 16px;
        padding: 2rem;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
        border: 1px solid rgba(0, 0, 0, 0.05);
    }
    
    .grades-table-container .table-responsive {
        overflow-x: auto;
        overflow-y: visible;
        -webkit-overflow-scrolling: touch;
    }
    
    .grades-table-container .table-responsive::-webkit-scrollbar {
        height: 8px;
    }
    
    .grades-table-container .table-responsive::-webkit-scrollbar-track {
        background: #f1f1f1;
        border-radius: 4px;
    }
    
    .grades-table-container .table-responsive::-webkit-scrollbar-thumb {
        background: #888;
        border-radius: 4px;
    }
    
    .grades-table-container .table-responsive::-webkit-scrollbar-thumb:hover {
        background: #555;
    }

    .table {
        width: 100%;
        border-collapse: separate;
        border-spacing: 0;
        margin: 0;
    }

    .table thead {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }

    .table thead th {
        padding: 1rem;
        font-weight: 600;
        text-align: center;
        border: none;
        font-size: 0.9rem;
        white-space: nowrap;
    }

    .table thead th:first-child {
        border-top-left-radius: 12px;
        text-align: left;
    }

    .table thead th:last-child {
        border-top-right-radius: 12px;
    }

    .table tbody tr {
        transition: all 0.2s ease;
        border-top: 1px solid #e0e0e0;
        border-bottom: 1px solid #e0e0e0;
    }

    .table tbody tr:hover {
        background-color: #f8f9fa;
    }

    .table tbody tr.warning-row {
        background-color: #fff3cd;
    }

    .table tbody tr.warning-row:hover {
        background-color: #ffe69c;
    }

    .table tbody td {
        padding: 1rem;
        text-align: center;
        vertical-align: middle;
        border-left: 1px solid #e0e0e0;
        border-right: 1px solid #e0e0e0;
        font-size: 0.9rem;
    }

    .table tbody td:first-child {
        text-align: left;
        font-weight: 600;
        color: #2c3e50;
    }

    .table tbody td b {
        color: #667eea;
        font-size: 1rem;
        font-weight: 700;
    }

    .table tbody td input[type="number"] {
        width: 100px;
        padding: 0.5rem;
        border: 2px solid #e0e0e0;
        border-radius: 6px;
        text-align: center;
        font-size: 0.9rem;
        transition: all 0.3s ease;
        margin: 0 auto;
        display: block;
    }

    .table tbody td input[type="number"]:focus {
        border-color: #667eea;
        box-shadow: 0 0 0 0.2rem rgba(102, 126, 234, 0.25);
        outline: none;
    }

    .table tbody td input[type="number"]:disabled {
        background-color: #f5f5f5;
        cursor: not-allowed;
        opacity: 0.6;
    }

    .action-buttons {
        display: flex;
        gap: 1rem;
        margin-top: 1.5rem;
        flex-wrap: wrap;
    }

    /* Responsive Design */
    @media (max-width: 1200px) {
        .page-header h1 {
            font-size: 2rem;
        }

        .grades-table-container {
            padding: 1.5rem;
        }
    }

    @media (max-width: 992px) {
        .page-container {
            padding: 1.5rem 0.75rem;
        }

        .filter-card {
            padding: 1.5rem;
        }

        .filter-card .row > div {
            margin-bottom: 1rem;
        }

        .table thead th,
        .table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.85rem;
        }

        .table tbody td input[type="number"] {
            max-width: 80px;
            padding: 0.4rem;
            font-size: 0.85rem;
            width: 80px;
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
            font-size: 0.9rem;
        }

        .filter-card {
            padding: 1.25rem;
            border-radius: 12px;
        }

        .grades-table-container {
            padding: 1rem;
            border-radius: 12px;
            overflow-x: auto;
        }

        .table {
            min-width: 800px;
        }

        .table thead th {
            padding: 0.75rem 0.5rem;
            font-size: 0.8rem;
        }

        .table tbody td {
            padding: 0.75rem 0.5rem;
            font-size: 0.8rem;
        }

        .table tbody td:first-child {
            min-width: 150px;
            position: sticky;
            left: 0;
            background: inherit;
            z-index: 1;
        }

        .table tbody tr.warning-row td:first-child {
            background-color: #fff3cd;
        }

        .table tbody tr:hover td:first-child {
            background-color: #f8f9fa;
        }

        .table tbody tr.warning-row:hover td:first-child {
            background-color: #ffe69c;
        }

        .action-buttons {
            flex-direction: column;
        }

        .action-buttons .btn {
            width: 100%;
        }
    }

    @media (max-width: 576px) {
        .page-container {
            padding: 1rem 0.5rem;
        }

        .page-header {
            margin-bottom: 1.5rem;
            padding: 1.25rem 0.75rem;
        }

        .page-header h1 {
            font-size: 1.5rem;
        }

        .filter-card {
            padding: 1rem;
        }

        .filter-card .form-label {
            font-size: 0.85rem;
        }

        .filter-card .form-select,
        .filter-card .form-control {
            padding: 0.65rem 0.85rem;
            font-size: 0.85rem;
        }

        .btn-primary,
        .btn-outline-primary,
        .btn-success {
            padding: 0.65rem 1.25rem;
            font-size: 0.9rem;
        }

        .grades-table-container {
            padding: 0.75rem;
        }

        .table {
            min-width: 700px;
        }

        .table thead th {
            padding: 0.6rem 0.4rem;
            font-size: 0.75rem;
        }

        .table tbody td {
            padding: 0.6rem 0.4rem;
            font-size: 0.75rem;
        }

        .table tbody td input[type="number"] {
            max-width: 70px;
            padding: 0.35rem;
            font-size: 0.75rem;
            width: 70px;
        }

        .table tbody td b {
            font-size: 0.85rem;
        }
    }

    @media (max-width: 400px) {
        .page-header h1 {
            font-size: 1.25rem;
        }

        .table {
            min-width: 650px;
        }

        .table thead th {
            font-size: 0.7rem;
            padding: 0.5rem 0.3rem;
        }

        .table tbody td {
            font-size: 0.7rem;
            padding: 0.5rem 0.3rem;
        }

        .table tbody td input[type="number"] {
            max-width: 60px;
            padding: 0.3rem;
            font-size: 0.7rem;
            width: 60px;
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

        .filter-card,
        .action-buttons {
            display: none;
        }

        .grades-table-container {
            box-shadow: none;
            border: 1px solid #ddd;
        }

        .table tbody tr {
            break-inside: avoid;
        }
    }

    .grade-cell {
        display: flex;
        align-items: center;
    }

    .absent-label {
        margin-left: 5px;
        font-size: 0.8em;
    }

    /* Loading state */
    .loading-overlay {
        display: none;
        position: fixed;
        top: 0;
        left: 0;
        width: 100%;
        height: 100%;
        background: rgba(255, 255, 255, 0.9);
        z-index: 9999;
        justify-content: center;
        align-items: center;
    }

    .loading-overlay.active {
        display: flex;
    }

    .spinner {
        border: 4px solid #f3f3f3;
        border-top: 4px solid #667eea;
        border-radius: 50%;
        width: 50px;
        height: 50px;
        animation: spin 1s linear infinite;
    }

    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
</style>

<div class="page-container">

    <div class="page-header">
        <h1>Review & Edit Grades</h1>
        <p class="subtitle">Manage Student Grades and Second Attempt Scores</p>
    </div>

    <div style="margin-bottom: 1.5rem;">
        <a type="button" class="btn btn-outline-primary" href="conditioned_pass.php" style="min-width: 120px;">
            ← Back
</a>
    </div>

    <?php if (isset($_GET['success']) && $_GET['success'] == 1): ?>
        <div class="alert alert-success">
            <strong>Success!</strong> Grades updated successfully!
        </div>
    <?php endif; ?>

    <div class="filter-card">
        <form method="GET" id="filterForm">
            <?php if ($selected_student_id): ?>
                <input type="hidden" name="student_id" value="<?= (int)$selected_student_id ?>">
            <?php endif; ?>
            <div class="row g-3">
                <div class="col-12 col-md-6 col-lg-3">
                    <label for="department_id" class="form-label">Select Department <span class="text-danger">*</span></label>
                    <select class="form-select" id="department_id" name="department_id" required>
                        <option value="" disabled selected>Select a department</option>
                        <?php
                        $res = $conn->query("SELECT * FROM department ORDER BY department_name ASC");
                        while ($d = $res->fetch_assoc()):
                        ?>
                            <option value="<?= $d['department_id']; ?>" <?= ($selected_department_id == $d['department_id']) ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($d['department_name']); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="year" class="form-label">Academic Year <span class="text-danger">*</span></label>
                    <select class="form-select" name="year" id="year" required>
                        <option value="" disabled <?= !$selected_year ? 'selected' : ''; ?>>Select Year</option>
                        <option value="2024-2025" <?= ($selected_year == '2024-2025') ? 'selected' : ''; ?>>2024-2025</option>
                        <option value="2025-2026" <?= ($selected_year == '2025-2026') ? 'selected' : ''; ?>>2025-2026</option>
                        <option value="2026-2027" <?= ($selected_year == '2026-2027') ? 'selected' : ''; ?>>2026-2027</option>
                        <option value="2027-2028" <?= ($selected_year == '2027-2028') ? 'selected' : ''; ?>>2027-2028</option>
                        <option value="2028-2029" <?= ($selected_year == '2028-2029') ? 'selected' : ''; ?>>2028-2029</option>
                        <option value="2029-2030" <?= ($selected_year == '2029-2030') ? 'selected' : ''; ?>>2029-2030</option>
                    </select>
                </div>


                <div class="col-12 col-md-6 col-lg-2">
                    <label for="semester" class="form-label">Semester <span class="text-danger">*</span></label>
                    <select class="form-select" name="semester" id="semester" required>
                        <option value="" disabled <?= !$selected_semester ? 'selected' : ''; ?>>Select Semester</option>
                        <?php for ($i = 1; $i <= 4; $i++): ?>
                            <option value="<?= $i; ?>" <?= ($selected_semester == $i) ? 'selected' : ''; ?>><?= $i; ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-2">
                    <label for="course_id" class="form-label">Select Course <span class="text-danger">*</span></label>
                    <select class="form-select" id="course_id" name="course_id" <?= ($selected_department_id && $selected_year && $selected_semester) ? 'required' : ''; ?> <?= !($selected_department_id && $selected_year && $selected_semester) ? 'disabled' : ''; ?>>
                        <option value="" disabled <?= !$selected_course_id ? 'selected' : ''; ?>>Select a course</option>
                        <?php foreach ($available_courses_for_filter as $c): ?>
                            <option value="<?= (int)$c['course_id']; ?>" <?= ((int)$selected_course_id === (int)$c['course_id']) ? 'selected' : ''; ?>>
                                <?= htmlspecialchars($c['course_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12 col-md-6 col-lg-1 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100" id="generateBtn">
                        <span class="d-none d-md-inline">🔍 </span>Generate
                    </button>
                </div>
            </div>
        </form>
    </div>

    <?php if ($selected_course_id): ?>
        <?php if (empty($students)): ?>
            <div class="alert alert-warning" style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem;">
                <strong>No students found!</strong> No students found for the selected course with the selected filters.
            </div>
        <?php else: ?>
        <div class="action-buttons">
            <a href="conditional_pass_degree.php?department_id=<?= $selected_department_id ?>&year=<?= urlencode($selected_year) ?>&semester=<?= $selected_semester ?>&course_id=<?= $selected_course_id ?><?= $selected_student_id ? '&student_id=' . (int)$selected_student_id : '' ?>&download_csv=1" class="btn btn-outline-primary">
                ⬇️ Download CSV
            </a>
        </div>

        <div class="grades-table-container">
            <form method="POST" id="gradesForm">
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Student Name</th>
                                <th>Midterm<br><small>(Max: 20)</small></th>
                                <th>Daily Activities2<br><small>(Max: 30)</small></th>
                                <th>Prefinal</th>
                                <th>Final 3rd Attempt<br><small>(Max: 50)</small></th>
                                <th>Final 4th Attempt<br><small>(Max: 50)</small></th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $index => $student): ?>
                                <?php
                                    $midterm = $grades[$student['student_id']]['midterm'] ?? 0;
                                    $daily = $grades[$student['student_id']]['daily activities'] ?? 0;
                                    $final = $grades[$student['student_id']]['final'] ?? 0;
                                    $attempt = $grades[$student['student_id']]['attempt'] ?? '';
                                    $absent_1st = $grades[$student['student_id']]['absent_1st'] ?? 0;
                                    $absent_2nd = $grades[$student['student_id']]['absent_2nd'] ?? 0;
                                    $prefinal = $midterm + $daily;
                                    $normalized_attempt = normalize_fourth_attempt_for_display($midterm, $daily, $final, $attempt, $absent_1st, $absent_2nd);
                                    $attempt = $normalized_attempt['attempt'];
                                    $absent_2nd = $normalized_attempt['absent_2nd'];
                                    $total = $normalized_attempt['total'];
                                    $attempt_disabled = $normalized_attempt['attempt_disabled'] ? 'disabled' : '';
                                    $highlight_class = $total < 50 ? 'warning-row' : '';
                                ?>
                                <tr class="<?= $highlight_class ?>">
                                    <td><?php echo $index + 1; ?></td>
                                    <td><?= htmlspecialchars($student['full_name']); ?></td>
                                    <td>
                                        <input max="20" min="0" type="number" 
                                               class="form-control grade-input" 
                                               name="grades[<?= $student['student_id']; ?>][midterm]" 
                                               value="<?= round($midterm) ?>" 
                                               step="1"
                                               data-student="<?= $student['student_id'] ?>"
                                               data-type="midterm">
                                    </td>
                                    <td>
                                        <input max="30" min="0" type="number" 
                                               class="form-control grade-input" 
                                               name="grades[<?= $student['student_id']; ?>][daily activities]" 
                                               value="<?= round($daily) ?>" 
                                               step="1"
                                               data-student="<?= $student['student_id'] ?>"
                                               data-type="daily">
                                    </td>
                                    <td><b id="prefinal-<?= $student['student_id'] ?>"><?= number_format($prefinal, 2) ?></b></td>
                                    <td>
                                        <div class="grade-cell">
                                            <input max="50" min="-1" type="number" 
                                                   class="form-control grade-input" 
                                                   name="grades[<?= $student['student_id']; ?>][final]" 
                                                   value="<?= $absent_1st ? '' : round($final) ?>" 
                                                   step="1"
                                                   data-student="<?= $student['student_id'] ?>"
                                                   data-type="final"
                                                   <?= $absent_1st ? 'disabled' : '' ?>>
                                            <label class="absent-label"><input type="checkbox" class="absent-checkbox" name="absent[<?= $student['student_id']; ?>][final]" data-student="<?= $student['student_id'] ?>" data-type="final" <?= $absent_1st ? 'checked' : '' ?>> Absent</label>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="grade-cell">
                                            <input max="50" min="-1" type="number" 
                                                   class="form-control grade-input" 
                                                   name="grades[<?= $student['student_id']; ?>][attempt]" 
                                                   value="<?= $absent_2nd ? '' : ($attempt ? round($attempt) : '') ?>" 
                                                   step="1"
                                                   data-student="<?= $student['student_id'] ?>"
                                                   data-type="attempt"
                                                   <?= ($absent_2nd || $attempt_disabled) ? 'disabled' : '' ?>>
                                            <label class="absent-label"><input type="checkbox" class="absent-checkbox" name="absent[<?= $student['student_id']; ?>][attempt]" data-student="<?= $student['student_id'] ?>" data-type="attempt" <?= $absent_2nd ? 'checked' : '' ?>> Absent</label>
                                        </div>
                                    </td>
                                    <td><b id="total-<?= $student['student_id'] ?>"><?= number_format($total, 2) ?></b></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="action-buttons">
                    <button type="submit" class="btn btn-success">
                        💾 Save Grades
                    </button>
                </div>
            </form>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner"></div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const dept = document.getElementById('department_id');
    const year = document.getElementById('year');
    const semester = document.getElementById('semester');
    const course = document.getElementById('course_id');
    const loadingOverlay = document.getElementById('loadingOverlay');
    const selectedStudentId = "<?= (int)$selected_student_id ?>";

    function updateSemesters() {
        semester.disabled = false;
    }

    function fetchCourses() {
        const deptVal = dept.value;
        const yearVal = year.value;
        const semVal = semester.value;

        if (deptVal && yearVal && semVal) {
            course.innerHTML = '<option disabled selected>Loading...</option>';
            course.disabled = true;
            course.removeAttribute('required');

            // UPDATED FETCH URL
            const studentQuery = selectedStudentId ? `&student_id=${selectedStudentId}` : '';
            fetch(`conditional_pass_degree.php?ajax=fetch_courses&department_id=${deptVal}&year=${yearVal}&semester=${semVal}${studentQuery}`)
                .then(response => response.json())
                .then(data => {
                    course.innerHTML = '<option value="" disabled selected>Select a course</option>';
                    if (data.length > 0) {
                    data.forEach(c => {
                        const opt = document.createElement('option');
                        opt.value = c.course_id;
                        opt.textContent = c.course_name;
                        course.appendChild(opt);
                    });
                    course.disabled = false;
                        course.setAttribute('required', 'required');
                    } else {
                        course.innerHTML = `<option value="" disabled selected>${selectedStudentId ? 'No failed courses found for this student' : 'No courses available'}</option>`;
                        course.disabled = true;
                        course.removeAttribute('required');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    course.innerHTML = '<option value="" disabled selected>Error loading courses</option>';
                    course.disabled = true;
                    course.removeAttribute('required');
                });
        } else {
            course.innerHTML = '<option value="" disabled selected>Select a course</option>';
            course.disabled = true;
            course.removeAttribute('required');
        }
    }

    // Calculate totals dynamically
    function calculateTotals() {
        document.querySelectorAll('.grade-input').forEach(input => {
            const studentId = input.dataset.student;
            const type = input.dataset.type;

            const midtermInput = document.querySelector(`input[data-student="${studentId}"][data-type="midterm"]`);
            const dailyInput = document.querySelector(`input[data-student="${studentId}"][data-type="daily"]`);
            const finalInput = document.querySelector(`input[data-student="${studentId}"][data-type="final"]`);
            const attemptInput = document.querySelector(`input[data-student="${studentId}"][data-type="attempt"]`);

            if (!midtermInput || !dailyInput || !finalInput || !attemptInput) {
                return;
            }

            const midterm = parseFloat(midtermInput.value) || 0;
            const daily = parseFloat(dailyInput.value) || 0;
            let final = parseFloat(finalInput.value) || 0;

            const attemptVal = (attemptInput && attemptInput.value !== '' && !attemptInput.disabled) ? parseFloat(attemptInput.value) : NaN;

            const prefinal = midterm + daily;
            const total = prefinal + (!isNaN(attemptVal) ? attemptVal : final);

            const prefinalEl = document.getElementById(`prefinal-${studentId}`);
            const totalEl = document.getElementById(`total-${studentId}`);
            
            if (prefinalEl) prefinalEl.textContent = prefinal.toFixed(2);
            if (totalEl) totalEl.textContent = total.toFixed(2);

            let finalVal = parseFloat(finalInput.value) || 0;
            const shouldEnableAttempt = prefinal + finalVal < 50;

            // Update row highlighting and attempt input
            const row = input.closest('tr');
            if (!row) return;
            
            const attemptCheckbox = document.querySelector(`input[name="absent[${studentId}][attempt]"]`);
            if (attemptCheckbox && attemptCheckbox.checked) {
                // If absent is checked, keep disabled
                attemptInput.disabled = true;
                // Optionally, don't highlight if absent
                row.classList.remove('warning-row');
            } else if (shouldEnableAttempt) {
                row.classList.add('warning-row');
                attemptInput.disabled = false;
            } else {
                row.classList.remove('warning-row');
                // Keep existing 4th-attempt value editable; only disable when truly empty.
                attemptInput.disabled = isNaN(attemptVal);
            }
        });
    }

    function resetThirdAndFourthAttempt(studentId, options = {}) {
        const resetFinal = options.resetFinal !== false;
        const resetAttempt = options.resetAttempt !== false;
        const finalInput = document.querySelector(`input[data-student="${studentId}"][data-type="final"]`);
        const attemptInput = document.querySelector(`input[data-student="${studentId}"][data-type="attempt"]`);
        const finalAbsentCheckbox = document.querySelector(`input[name="absent[${studentId}][final]"]`);
        const attemptAbsentCheckbox = document.querySelector(`input[name="absent[${studentId}][attempt]"]`);

        if (resetFinal && finalAbsentCheckbox) finalAbsentCheckbox.checked = false;
        if (resetAttempt && attemptAbsentCheckbox) attemptAbsentCheckbox.checked = false;

        if (resetFinal && finalInput) {
            finalInput.disabled = false;
            finalInput.value = 0;
        }

        if (resetAttempt && attemptInput) {
            attemptInput.disabled = false;
            attemptInput.value = '';
        }
    }

    // Prevent form submission on dropdown changes
    const filterForm = document.getElementById('filterForm');
    const generateBtn = document.getElementById('generateBtn');
    
    // Form validation on Generate button click
    filterForm.addEventListener('submit', function(e) {
        // Validate all required fields
        if (!dept.value) {
            e.preventDefault();
            alert('Please select a department');
            dept.focus();
            return false;
        }
        
        if (!year.value) {
            e.preventDefault();
            alert('Please enter a year');
            year.focus();
            return false;
        }
        
        if (!semester.value) {
            e.preventDefault();
            alert('Please select a semester');
            semester.focus();
            return false;
        }
        
        // Validate course field - it must be enabled and have a value
        if (course.disabled) {
            e.preventDefault();
            alert('Please select department, year, and semester first to load courses');
            return false;
        }
        
        if (!course.value || course.value === '' || course.value === null) {
            e.preventDefault();
            alert('Please select a course');
            course.focus();
            // Highlight the field to show it's required
            course.style.borderColor = '#dc3545';
            setTimeout(() => {
                course.style.borderColor = '';
            }, 3000);
            return false;
        }
        
        // If all validations pass, allow form submission
        return true;
    });
    
    // Prevent form submission when Enter is pressed in inputs/selects
    filterForm.addEventListener('keypress', function(e) {
        if (e.key === 'Enter') {
            const target = e.target;
            // Only allow Enter to submit if it's pressed on the Generate button
            if (target.tagName !== 'BUTTON' || target.id !== 'generateBtn') {
                e.preventDefault();
                return false;
            }
        }
    });
    
    // Event listeners - dropdown changes should NOT submit the form
    
    dept.addEventListener('change', function(e) {
        fetchCourses();
    });
    
    year.addEventListener('change', function(e) {
        fetchCourses();
    });
    
    semester.addEventListener('change', function(e) {
        fetchCourses();
    });
    
    course.addEventListener('change', function(e) {
        // Don't submit on course change either
        // User must click Generate button to load students
        // Course field is already set as required when enabled in fetchCourses
    });
    
    // Ensure course field is properly set as required on page load if it has a value
    if (course.value && !course.disabled) {
        course.setAttribute('required', 'required');
    }
    
    // Always keep semester active (conditioned filters)
    updateSemesters();

    // Immediate calculation for page load
    calculateTotals();

    // Calculate totals when grades change and ensure integer values
    document.querySelectorAll('.grade-input').forEach(input => {
        // Force step to 1 and ensure integer values
        input.setAttribute('step', '1');
        input.setAttribute('type', 'number');
        
        // Round any existing decimal values on page load
        if (input.value !== '') {
            let currentValue = parseFloat(input.value);
            if (!isNaN(currentValue)) {
                input.value = Math.round(currentValue);
            }
        }
        
        // Store original value to detect changes
        let lastValue = parseInt(input.value) || 0;
        
        // Intercept mouse wheel events to prevent decimal increments
        input.addEventListener('wheel', function(e) {
            if (document.activeElement === this) {
                e.preventDefault();
                let currentValue = parseInt(this.value) || 0;
                let min = parseInt(this.getAttribute('min')) || 0;
                let max = parseInt(this.getAttribute('max')) || 100;
                
                if (e.deltaY < 0) {
                    // Scroll up - increment
                    if (currentValue < max) {
                        this.value = currentValue + 1;
                        calculateTotals();
                    }
                } else {
                    // Scroll down - decrement
                    if (currentValue > min) {
                        this.value = currentValue - 1;
                        calculateTotals();
                    }
                }
                return false;
            }
        }, { passive: false });
        
        // Store the current value before any change
        let valueBeforeChange = parseInt(input.value) || 0;
        
        // Monitor value changes with a small delay to catch browser's native spinner behavior
        let checkInterval = null;
        function startValueCheck() {
            if (checkInterval) clearInterval(checkInterval);
            checkInterval = setInterval(function() {
                let currentValue = parseFloat(input.value);
                if (!isNaN(currentValue)) {
                    let intValue = Math.round(currentValue);
                    if (Math.abs(currentValue - intValue) > 0.001) {
                        input.value = intValue;
                        calculateTotals();
                    }
                }
            }, 50);
        }
        
        function stopValueCheck() {
            if (checkInterval) {
                clearInterval(checkInterval);
                checkInterval = null;
            }
        }
        
        // Handle input changes - ensure integer immediately
        input.addEventListener('input', function(e) {
            let value = parseFloat(this.value); 
            const changedType = this.dataset.type;
            const studentId = this.dataset.student;

            if (changedType === 'midterm' || changedType === 'daily') {
                resetThirdAndFourthAttempt(studentId);
            } else if (changedType === 'final') {
                resetThirdAndFourthAttempt(studentId, { resetFinal: false, resetAttempt: true });
            }

            if (!isNaN(value) && this.value !== '') {
                // Immediately round to integer
                let intValue = Math.round(value);
                // Cap at max if defined
                let max = parseInt(this.getAttribute('max')) || 100;
                if (intValue > max) intValue = "";
                if (Math.abs(value - intValue) > 0.001) {
                    this.value = intValue;
                }
                lastValue = intValue;
            }
            calculateTotals();
            startValueCheck();
        });
        
        // Handle change event (fires after spinner clicks)
        input.addEventListener('change', function(e) {
            let value = parseFloat(this.value);
            const changedType = this.dataset.type;
            const studentId = this.dataset.student;

            if (changedType === 'midterm' || changedType === 'daily') {
                resetThirdAndFourthAttempt(studentId);
            } else if (changedType === 'final') {
                resetThirdAndFourthAttempt(studentId, { resetFinal: false, resetAttempt: true });
            }

            if (!isNaN(value) && this.value !== '') {
                let intValue = Math.round(value);
                // Cap at max if defined
                let max = parseInt(this.getAttribute('max')) || 100;
                if (intValue > max) intValue = max;
                if (Math.abs(value - intValue) > 0.001) {
                    this.value = intValue;
                }
                lastValue = intValue;
            }
            calculateTotals();
            stopValueCheck();
        });
        
        // Intercept mousedown to handle spinner button clicks
        input.addEventListener('mousedown', function(e) {
            valueBeforeChange = parseInt(this.value) || 0;
            let rect = this.getBoundingClientRect();
            let clickX = e.clientX - rect.left;
            let clickY = e.clientY - rect.top;
            let width = rect.width;
            let height = rect.height;
            
            // Check if click is likely on spinner buttons (right side of input)
            // Spinner buttons are typically on the right, about 20-30px wide
            if (clickX > width - 30) {
                if (clickY < height / 2) {
                    // Upper spinner (increment)
                    e.preventDefault();
                    e.stopPropagation();
                    let currentValue = parseInt(this.value) || 0;
                    let max = parseInt(this.getAttribute('max')) || 100;
                    if (currentValue < max) {
                        this.value = currentValue + 1;
                        this.dispatchEvent(new Event('input', { bubbles: true }));
                        this.dispatchEvent(new Event('change', { bubbles: true }));
                        calculateTotals();
                    }
                    return false;
                } else {
                    // Lower spinner (decrement)
                    e.preventDefault();
                    e.stopPropagation();
                    let currentValue = parseInt(this.value) || 0;
                    let min = parseInt(this.getAttribute('min')) || 0;
                    if (currentValue > min) {
                        this.value = currentValue - 1;
                        this.dispatchEvent(new Event('input', { bubbles: true }));
                        this.dispatchEvent(new Event('change', { bubbles: true }));
                        calculateTotals();
                    }
                    return false;
                }
            }
        });
    });

    // Calculate totals on page load to reflect any rounded values
    calculateTotals();

    // Handle absent checkboxes
    document.querySelectorAll('.absent-checkbox').forEach(checkbox => {
        checkbox.addEventListener('change', function() {
            const studentId = this.dataset.student;
            const type = this.dataset.type;
            const input = document.querySelector(`input[data-student="${studentId}"][data-type="${type}"]`);
            if (this.checked) {
                input.value = 0;
                input.disabled = true;
            } else {
                input.disabled = false;
                if (input.value == -1) {
                    input.value = 0;
                }
            }
            calculateTotals();
        });
    });

    // Form submission
    document.getElementById('gradesForm')?.addEventListener('submit', function(e) {
        document.querySelectorAll('#gradesForm .grade-input:disabled').forEach(input => {
            input.disabled = false;
        });
        loadingOverlay.classList.add('active');
    });

    // Tab navigation within columns
    document.querySelectorAll('.grade-input').forEach(input => {
        input.addEventListener('keydown', function(e) {
            if (e.key === 'Tab') {
                e.preventDefault();
                const type = this.dataset.type;
                const allInputs = Array.from(document.querySelectorAll(`.grade-input[data-type="${type}"]`));
                const currentIndex = allInputs.indexOf(this);
                let nextIndex;
                if (e.shiftKey) {
                    nextIndex = currentIndex - 1;
                } else {
                    nextIndex = currentIndex + 1;
                }
                if (nextIndex >= 0 && nextIndex < allInputs.length) {
                    allInputs[nextIndex].focus();
                    allInputs[nextIndex].select();
                }
            }
        });
    });

    // Global input change listener for all grade inputs
    document.addEventListener('change', function(e) {
        if (e.target && e.target.classList.contains('grade-input')) {
            calculateTotals();
        }
    }, true);
    
    document.addEventListener('input', function(e) {
        if (e.target && e.target.classList.contains('grade-input')) {
            calculateTotals();
        }
    }, true);
});
</script>

<?php include 'footer.php'; ?>
