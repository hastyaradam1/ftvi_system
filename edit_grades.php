<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

    // Configure and start session only when headers are still available
    if (session_status() === PHP_SESSION_NONE) {
        if (!headers_sent()) {
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'domain' => '.ftvi.edu.iq',
                'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            session_start();
        }
    }

    if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 6) {
        // For AJAX requests, return JSON error instead of redirecting
        if (isset($_GET['ajax'])) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode(['error' => 'Unauthorized', 'message' => 'Please log in']);
            exit();
        }
        if (!headers_sent()) {
            header("Location: index.php");
        } else {
            echo '<script>window.location.href="index.php";</script>';
        }
        exit();
    }

    include 'db_connection.php';

    // Handle AJAX request for fetching courses
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'fetch_courses') {
        header('Content-Type: application/json');
        
        $department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
        $year = isset($_GET['year']) ? $_GET['year'] : '';
        $semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;
        
        $courses = [];
        
        if ($department_id > 0 && !empty($year) && $semester > 0) {
            $stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE department_id = ? AND year = ? AND semester = ? ORDER BY course_name ASC");
            $stmt->bind_param("isi", $department_id, $year, $semester);
            $stmt->execute();
            $result = $stmt->get_result();
            
            while ($row = $result->fetch_assoc()) {
                $courses[] = [
                    'course_id' => $row['course_id'],
                    'course_name' => $row['course_name']
                ];
            }
            
            $stmt->close();
        }
        
        echo json_encode($courses);
        $conn->close();
        exit();
    }

    $selected_department_id = isset($_GET['department_id']) ? intval($_GET['department_id']) : '';
    $selected_year = isset($_GET['year']) ? $_GET['year'] : '2024-2025';
    $selected_stage = isset($_GET['stage']) ? intval($_GET['stage']) : '';
    $selected_semester = isset($_GET['semester']) ? intval($_GET['semester']) : '';
    $selected_course_id = isset($_GET['course_id']) ? intval($_GET['course_id']) : '';
    $show_graduated = isset($_GET['graduated']) && $_GET['graduated'] == '1';
    $student_status_filter = $show_graduated ? 'graduated' : 'active';

    $courses = [];
    $students = [];
    $grades = [];
    $category_ids = [];
    $upload_error = '';
    $is_100 = 0;

    function build_edit_grades_redirect_url($department_id, $year, $stage, $semester, $course_id, $extra = []) {
        $params = array_merge([
            'department_id' => $department_id,
            'year' => $year,
            'stage' => $stage,
            'semester' => $semester,
            'course_id' => $course_id
        ], $extra);

        return 'edit_grades.php?' . http_build_query($params);
    }

    function get_edit_grades_context_key($department_id, $year, $stage, $semester, $course_id) {
        return implode('|', [
            (string)$department_id,
            (string)$year,
            (string)$stage,
            (string)$semester,
            (string)$course_id
        ]);
    }

    function get_pending_final_uploads($department_id, $year, $stage, $semester, $course_id) {
        $context_key = get_edit_grades_context_key($department_id, $year, $stage, $semester, $course_id);
        return $_SESSION['edit_grades_pending_final_uploads'][$context_key] ?? [];
    }

    function set_pending_final_uploads($department_id, $year, $stage, $semester, $course_id, $data) {
        $context_key = get_edit_grades_context_key($department_id, $year, $stage, $semester, $course_id);
        if (!isset($_SESSION['edit_grades_pending_final_uploads'])) {
            $_SESSION['edit_grades_pending_final_uploads'] = [];
        }
        $_SESSION['edit_grades_pending_final_uploads'][$context_key] = $data;
    }

    function clear_pending_final_uploads($department_id, $year, $stage, $semester, $course_id) {
        $context_key = get_edit_grades_context_key($department_id, $year, $stage, $semester, $course_id);
        if (isset($_SESSION['edit_grades_pending_final_uploads'][$context_key])) {
            unset($_SESSION['edit_grades_pending_final_uploads'][$context_key]);
        }
    }

    function get_csv_students_for_course($conn, $course_id, $selected_stage, $selected_year, $status_filter = 'active') {
        $csv_students = [];

        $stmt = $conn->prepare("SELECT c.department_id FROM courses c WHERE c.course_id = ?");
        $stmt->bind_param("i", $course_id);
        $stmt->execute();
        $dept_result = $stmt->get_result();
        $dept_row = $dept_result->fetch_assoc();
        $csv_dept_id = $dept_row['department_id'] ?? 0;
        $stmt->close();

        if ($selected_stage && $csv_dept_id) {
            if (is_current_academic_year((string)$selected_year)) {
                $stmt = $conn->prepare("SELECT s.student_id, s.full_name FROM students s WHERE s.department_id = ? AND s.stage = ? AND s.status = ? ORDER BY s.full_name ASC");
                $stmt->bind_param("iis", $csv_dept_id, $selected_stage, $status_filter);
            } else {
                $stmt = $conn->prepare("SELECT s.student_id, s.full_name FROM students s WHERE s.department_id = ? AND s.stage = ? AND s.year = ? AND s.status = ? ORDER BY s.full_name ASC");
                $stmt->bind_param("iiss", $csv_dept_id, $selected_stage, $selected_year, $status_filter);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $csv_students[$row['student_id']] = $row;
            }
            $stmt->close();
        }

        return array_values($csv_students);
    }

    function get_csv_grades_for_students($conn, $course_id, $csv_students) {
        $csv_grades = [];

        if (empty($csv_students)) {
            return $csv_grades;
        }

        $student_ids = array_column($csv_students, 'student_id');
        $placeholders = implode(',', array_fill(0, count($student_ids), '?'));
        $stmt = $conn->prepare("SELECT g.student_id, g.category_id, g.grade, g.absent_1st, g.absent_2nd, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ? AND g.student_id IN ($placeholders)");
        $types = 'i' . str_repeat('i', count($student_ids));
        $params = array_merge([$course_id], $student_ids);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $cat_name_lower = strtolower(trim($row['category_name']));
            if (is_edit_grades_midterm_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['midterm'] = $row['grade'];
            } elseif (is_edit_grades_daily_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['daily activities'] = $row['grade'];
            } elseif (is_edit_grades_final_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['final'] = $row['grade'];
                $csv_grades[$row['student_id']]['absent_1st'] = $row['absent_1st'];
            } elseif (is_edit_grades_second_attempt_category($cat_name_lower)) {
                $csv_grades[$row['student_id']]['attempt'] = $row['grade'];
                $csv_grades[$row['student_id']]['absent_2nd'] = $row['absent_2nd'];
            }
        }

        $stmt->close();
        return $csv_grades;
    }

    function get_previous_academic_year($academic_year) {
        if (!preg_match('/^(\d{4})-(\d{4})$/', $academic_year, $matches)) {
            return '';
        }

        $start_year = intval($matches[1]);
        $prev_start = $start_year - 1;
        return $prev_start . '-' . $start_year;
    }

    function get_current_academic_year() {
        $current_month = intval(date('n'));
        $current_year = intval(date('Y'));

        if ($current_month >= 9) {
            return $current_year . '-' . ($current_year + 1);
        }

        return ($current_year - 1) . '-' . $current_year;
    }

    function is_current_academic_year($academic_year) {
        return $academic_year === get_current_academic_year();
    }

    function is_edit_grades_midterm_category($category_name) {
        $name = strtolower(trim($category_name));
        return strpos($name, 'midterm') !== false
            && strpos($name, 'midterm2') === false
            && strpos($name, '2nd') === false
            && strpos($name, 'second') === false
            && strpos($name, '3rd') === false
            && strpos($name, 'third') === false
            && strpos($name, '4th') === false
            && strpos($name, 'fourth') === false
            && strpos($name, 'attempt') === false;
    }

    function is_edit_grades_daily_category($category_name) {
        $name = strtolower(trim($category_name));
        return strpos($name, 'daily') !== false
            && strpos($name, 'daily activities2') === false
            && strpos($name, '2nd') === false
            && strpos($name, 'second') === false
            && strpos($name, '3rd') === false
            && strpos($name, 'third') === false
            && strpos($name, '4th') === false
            && strpos($name, 'fourth') === false
            && strpos($name, 'attempt') === false;
    }

    function is_edit_grades_final_category($category_name) {
        $name = strtolower(trim($category_name));
        return strpos($name, 'final') !== false
            && strpos($name, '2nd') === false
            && strpos($name, 'second') === false
            && strpos($name, '3rd') === false
            && strpos($name, 'third') === false
            && strpos($name, '4th') === false
            && strpos($name, 'fourth') === false
            && strpos($name, 'attempt') === false;
    }

    function is_edit_grades_second_attempt_category($category_name) {
        $name = strtolower(trim($category_name));
        return strpos($name, 'final') !== false
            && (strpos($name, '2nd') !== false || strpos($name, 'second') !== false)
            && strpos($name, '3rd') === false
            && strpos($name, 'third') === false
            && strpos($name, '4th') === false
            && strpos($name, 'fourth') === false;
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

    if ($selected_course_id) {
        // Fetch grade categories first for saving
        $stmt = $conn->prepare("SELECT category_id, category_name FROM grade_categories WHERE course_id = ?");
        $stmt->bind_param("i", $selected_course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $cat_name_lower = strtolower(trim($row['category_name']));
            
            if (is_edit_grades_midterm_category($cat_name_lower)) {
                $category_ids['midterm'] = $row['category_id'];
            } elseif (is_edit_grades_daily_category($cat_name_lower)) {
                $category_ids['daily activities'] = $row['category_id'];
            } elseif (is_edit_grades_final_category($cat_name_lower)) {
                $category_ids['final'] = $row['category_id'];
            } elseif (is_edit_grades_second_attempt_category($cat_name_lower)) {
                $category_ids['attempt'] = $row['category_id'];
            }
        }
        $stmt->close();
        
        // Auto-create missing categories if they don't exist
        $required_categories = [
            'midterm' => ['Midterm Exam', 20],
            'daily activities' => ['Daily Activities', 30],
            'final' => ['Final Exam', 50],
            'attempt' => ['Final Exam 2nd Attempt', 50]
        ];

        foreach ($required_categories as $key => $category) {
            $name = $category[0];
            $percentage = $category[1];
            if (!isset($category_ids[$key])) {
                // Create the missing category
                $insert_cat = $conn->prepare("INSERT INTO grade_categories (course_id, category_name, percentage, is_fixed) VALUES (?, ?, ?, 0)");
                $insert_cat->bind_param("isd", $selected_course_id, $name, $percentage);
                $insert_cat->execute();
                $new_id = $insert_cat->insert_id;
                $insert_cat->close();
                
                // Add to category_ids array
                $category_ids[$key] = $new_id;
            }
        }
    }

    if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['upload_final_template']) && $selected_course_id) {
        if (!isset($_FILES['final_grades_file']) || $_FILES['final_grades_file']['error'] !== UPLOAD_ERR_OK) {
            $upload_error = "Please choose a CSV file for final grades.";
        } else {
            $file_tmp = $_FILES['final_grades_file']['tmp_name'];
            $expected_headers = ['Student ID', 'Student Name', 'Midterm', 'Daily Activities', 'Prefinal', 'Final', 'Final Status'];

            if (($handle = fopen($file_tmp, "r")) === false) {
                $upload_error = "Failed to open the uploaded CSV file.";
            } else {
                $header = fgetcsv($handle);

                if ($header !== $expected_headers) {
                    $upload_error = "Invalid template format. Please use the downloaded Final Grades Template.";
                } else {
                    $valid_students = [];
                    foreach (get_csv_students_for_course($conn, $selected_course_id, $selected_stage, $selected_year, $student_status_filter) as $student) {
                        $valid_students[(int)$student['student_id']] = true;
                    }
                    $pending_uploads = [];
                    $line_number = 1;

                    while (($row = fgetcsv($handle)) !== false) {
                        $line_number++;

                        if (count($row) === 1 && trim((string)$row[0]) === '') {
                            continue;
                        }

                        if (count($row) !== count($expected_headers)) {
                            $upload_error = "Invalid column count on line {$line_number}.";
                            break;
                        }

                        $data = array_combine($expected_headers, $row);
                        $student_id = isset($data['Student ID']) ? (int)trim($data['Student ID']) : 0;
                        $final_raw = trim((string)($data['Final'] ?? ''));
                        $status_raw = strtolower(trim((string)($data['Final Status'] ?? '')));

                        if (!$student_id || !isset($valid_students[$student_id])) {
                            $upload_error = "Unknown student ID on line {$line_number}.";
                            break;
                        }

                        $is_absent = in_array($status_raw, ['absent', 'a', '1', 'yes'], true);
                        $is_present = $status_raw === '' || in_array($status_raw, ['present', 'p', '0', 'no'], true);

                        if (!$is_absent && !$is_present) {
                            $upload_error = "Invalid Final Status on line {$line_number}. Use Present or Absent.";
                            break;
                        }

                        if ($is_absent) {
                            $final_grade = '';
                        } else {
                            if ($final_raw === '' || !is_numeric($final_raw)) {
                                $upload_error = "Final grade is required and must be numeric on line {$line_number}.";
                                break;
                            }

                            $final_grade = (float)$final_raw;
                            if ($final_grade < 0 || $final_grade > 50) {
                                $upload_error = "Final grade must be between 0 and 50 on line {$line_number}.";
                                break;
                            }
                        }

                        $pending_uploads[$student_id] = [
                            'final' => $final_grade,
                            'absent_1st' => $is_absent ? 1 : 0
                        ];
                    }

                    if (!$upload_error) {
                        set_pending_final_uploads($selected_department_id, $selected_year, $selected_stage, $selected_semester, $selected_course_id, $pending_uploads);
                        fclose($handle);
                        header("Location: " . build_edit_grades_redirect_url($selected_department_id, $selected_year, $selected_stage, $selected_semester, $selected_course_id, ['final_upload' => 1] + ($show_graduated ? ['graduated' => 1] : [])));
                        exit();
                    }
                }

                fclose($handle);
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
                    // Determine if the form provided a grade value for this category (non-empty)
                    $has_grade_input = array_key_exists($category_name, $student_grades) && $student_grades[$category_name] !== '';

                    // Skip inserting/updating if no grade was provided and the student was not marked absent for this category
                    if (!$has_grade_input && !isset($student_absent[$category_name])) {
                        continue;
                    }

                    // Normalize grade value; if absent, grade will be set to 0 below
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
                    }

                    if (!isset($category_ids[$category_name])) {
                        continue;
                    }

                    $category_id = $category_ids[$category_name];

                    $check = $conn->prepare("SELECT COUNT(*) FROM grades WHERE student_id = ? AND category_id = ? AND course_id = ?");
                    $check->bind_param("iii", $student_id, $category_id, $selected_course_id);
                    $check->execute();
                    $check->bind_result($exists);
                    $check->fetch();
                    $check->close();

                    if ($exists > 0) {
                        $update = $conn->prepare("UPDATE grades SET grade = ?, absent_1st = ?, absent_2nd = ? WHERE student_id = ? AND category_id = ? AND course_id = ?");
                        $update->bind_param("diiiii", $grade, $absent_1st, $absent_2nd, $student_id, $category_id, $selected_course_id);
                        $update->execute();
                        $update->close();
                    } else {
                        $insert = $conn->prepare("INSERT INTO grades (student_id, category_id, course_id, grade, absent_1st, absent_2nd) VALUES (?, ?, ?, ?, ?, ?)");
                        $insert->bind_param("iiidii", $student_id, $category_id, $selected_course_id, $grade, $absent_1st, $absent_2nd);
                        $insert->execute();
                        $insert->close();
                    }
                }
        }

        // UPDATED REDIRECT URL
        clear_pending_final_uploads($selected_department_id, $selected_year, $selected_stage, $selected_semester, $selected_course_id);
        header("Location: " . build_edit_grades_redirect_url($selected_department_id, $selected_year, $selected_stage, $selected_semester, $selected_course_id, ['success' => 1] + ($show_graduated ? ['graduated' => 1] : [])));
        exit();
    }

    if ($selected_course_id) {
        
        $student_ids_with_grades = [];
        
        // Get students who already have grades for this course (covers historical data)
        $stmt = $conn->prepare("SELECT DISTINCT g.student_id FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ?");
        $stmt->bind_param("i", $selected_course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $student_ids_with_grades[] = $row['student_id'];
        }
        $stmt->close();
        
        // Get course info to determine department, year, semester, course name and grading mode
        $stmt = $conn->prepare("SELECT department_id, year, semester, course_name, is_100_grade FROM courses WHERE course_id = ?");
        $stmt->bind_param("i", $selected_course_id);
        $stmt->execute();
        $course_info_result = $stmt->get_result();
        $course_info = $course_info_result->fetch_assoc();
        $course_department_id = $course_info['department_id'] ?? 0;
        $course_year = $course_info['year'] ?? 0;
        $course_semester = $course_info['semester'] ?? 0;
        $course_name = $course_info['course_name'] ?? '';
        $is_100 = isset($course_info['is_100_grade']) ? (int)$course_info['is_100_grade'] : 0;
        $stmt->close();
        
        // Build query: Get students who have grades for this course, and merge with all students from department
        $students_with_grades = [];
        
        if (!empty($student_ids_with_grades)) {
            // Get students who have grades for this course (for historical viewing)
            // This allows viewing grades from previous years even if student's current stage changed
            $placeholders = implode(',', array_fill(0, count($student_ids_with_grades), '?'));
            $stmt = $conn->prepare("SELECT DISTINCT s.student_id, s.full_name FROM students s WHERE s.student_id IN ($placeholders) AND s.status = ? ORDER BY s.full_name ASC");
            $types = str_repeat('i', count($student_ids_with_grades)) . 's';
            $params = array_merge($student_ids_with_grades, [$student_status_filter]);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $students_with_grades[$row['student_id']] = $row;
            }
            $stmt->close();
        }
        
        // Only add students from department matching stage
        if ($selected_stage && $course_department_id) {
            if (is_current_academic_year((string)$selected_year)) {
                // For the current academic year, include students who do not have grade rows yet.
                $stmt = $conn->prepare("SELECT s.student_id, s.full_name FROM students s WHERE s.department_id = ? AND s.stage = ? AND s.status = ? ORDER BY s.full_name ASC");
                $stmt->bind_param("iis", $course_department_id, $selected_stage, $student_status_filter);
            } else {
                $stmt = $conn->prepare("SELECT s.student_id, s.full_name FROM students s WHERE s.department_id = ? AND s.stage = ? AND s.year = ? AND s.status = ? ORDER BY s.full_name ASC");
                $stmt->bind_param("iiss", $course_department_id, $selected_stage, $selected_year, $student_status_filter);
            }
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                // Add if not already in the list (merge with existing students from grades)
                if (!isset($students_with_grades[$row['student_id']])) {
                    $students_with_grades[$row['student_id']] = $row;
                }
            }
            $stmt->close();
        }

        // Note: do not include students who failed in previous academic years
        // (merge_failed_students_from_previous_year removed by request)
        
        $students = array_values($students_with_grades);
        usort($students, function ($a, $b) {
            return strcasecmp($a['full_name'], $b['full_name']);
        });

        // Fetch grades
        $stmt = $conn->prepare("SELECT g.student_id, g.category_id, g.grade, g.absent_1st, g.absent_2nd, gc.category_name FROM grades g JOIN grade_categories gc ON g.category_id = gc.category_id WHERE gc.course_id = ?");
        $stmt->bind_param("i", $selected_course_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $cat_name_lower = strtolower(trim($row['category_name']));
            if (is_edit_grades_midterm_category($cat_name_lower)) {
                $grades[$row['student_id']]['midterm'] = $row['grade'];
            } elseif (is_edit_grades_daily_category($cat_name_lower)) {
                $grades[$row['student_id']]['daily activities'] = $row['grade'];
            } elseif (is_edit_grades_final_category($cat_name_lower)) {
                $grades[$row['student_id']]['final'] = $row['grade'];
                $grades[$row['student_id']]['absent_1st'] = $row['absent_1st'];
            } elseif (is_edit_grades_second_attempt_category($cat_name_lower)) {
                $grades[$row['student_id']]['attempt'] = $row['grade'];
                $grades[$row['student_id']]['absent_2nd'] = $row['absent_2nd'];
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

        $pending_final_uploads = get_pending_final_uploads($selected_department_id, $selected_year, $selected_stage, $selected_semester, $selected_course_id);
        if (!empty($pending_final_uploads)) {
            foreach ($pending_final_uploads as $student_id => $pending_grade) {
                if (!isset($grades[$student_id])) {
                    $grades[$student_id] = [];
                }

                $grades[$student_id]['final'] = $pending_grade['final'];
                $grades[$student_id]['absent_1st'] = $pending_grade['absent_1st'];
            }
        }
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

        // Fetch students for CSV export: Always get students from department matching stage
        $csv_students = get_csv_students_for_course($conn, $selected_course_id, $selected_stage, $selected_year, $student_status_filter);
        $csv_grades = get_csv_grades_for_students($conn, $selected_course_id, $csv_students);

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
        fputcsv($out, ['S.No', 'Student Name', 'Midterm', 'Daily Activities', 'Prefinal', 'Final', '2nd Attempt', 'Total']);

        foreach ($csv_students as $index => $student) {
            $mid = $csv_grades[$student['student_id']]['midterm'] ?? 0;
            $daily = $csv_grades[$student['student_id']]['daily activities'] ?? 0;
            $fin = $csv_grades[$student['student_id']]['final'] ?? 0;
            $att = $csv_grades[$student['student_id']]['attempt'] ?? 0;
            $absent_1st = $csv_grades[$student['student_id']]['absent_1st'] ?? 0;
            $absent_2nd = $csv_grades[$student['student_id']]['absent_2nd'] ?? 0;
            $pre = $mid + $daily;

            $fin_eff = $absent_1st ? 0 : $fin;
            $att_eff = $absent_2nd ? 0 : $att;
            $total = $pre + ($att_eff > 0 ? $att_eff : $fin_eff);
            fputcsv($out, [$index + 1, $student['full_name'], $mid, $daily, $pre, $absent_1st ? 'Absent' : $fin, $absent_2nd ? 'Absent' : $att, $total]);
        }

        fclose($out);
        exit();
    }

    if (isset($_GET['download_final_template']) && $selected_course_id) {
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

        $csv_students = get_csv_students_for_course($conn, $selected_course_id, $selected_stage, $selected_year, $student_status_filter);
        $csv_grades = get_csv_grades_for_students($conn, $selected_course_id, $csv_students);

        $filename = sprintf(
            "%s-Year%s-Sem%s-%s-final-template.csv",
            preg_replace('/[^a-z0-9]+/i', '_', $info['department_name']),
            $info['year'],
            $info['semester'],
            preg_replace('/[^a-z0-9]+/i', '_', $info['course_name'])
        );

        header('Content-Type: text/csv');
        header("Content-Disposition: attachment; filename=\"$filename\"");

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Student ID', 'Student Name', 'Midterm', 'Daily Activities', 'Prefinal', 'Final', 'Final Status']);

        foreach ($csv_students as $student) {
            $mid = $csv_grades[$student['student_id']]['midterm'] ?? 0;
            $daily = $csv_grades[$student['student_id']]['daily activities'] ?? 0;
            $fin = $csv_grades[$student['student_id']]['final'] ?? '';
            $absent_1st = $csv_grades[$student['student_id']]['absent_1st'] ?? 0;
            $pre = $mid + $daily;

            fputcsv($out, [
                $student['student_id'],
                $student['full_name'],
                $mid,
                $daily,
                $pre,
                $absent_1st ? '' : $fin,
                $absent_1st ? 'Absent' : 'Present'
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

        .action-buttons .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-align: center;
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

        <?php if (isset($_GET['success']) && $_GET['success'] == 1): ?>
            <div class="alert alert-success">
                <strong>Success!</strong> Grades updated successfully!
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['final_upload']) && $_GET['final_upload'] == 1): ?>
            <div class="alert alert-success">
                <strong>Success!</strong> Final grades were loaded into the form. They will not be saved until you click Save Grades.
            </div>
        <?php endif; ?>

        <?php if ($upload_error): ?>
            <div class="alert alert-danger">
                <strong>Error!</strong> <?= htmlspecialchars($upload_error); ?>
            </div>
        <?php endif; ?>

        <div class="filter-card">
            <form method="GET" id="filterForm">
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
                        <label for="stage" class="form-label">Stage <span class="text-danger">*</span></label>
                        <select class="form-select" name="stage" id="stage" required>
                            <option value="" disabled <?= !$selected_stage ? 'selected' : ''; ?>>Select Stage</option>
                            <option value="1" <?= ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                            <option value="2" <?= ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                        </select>
                    </div>

                    <div class="col-12 col-md-6 col-lg-2">
                        <label for="semester" class="form-label">Semester <span class="text-danger">*</span></label>
                        <select class="form-select" name="semester" id="semester" required <?= (!$selected_stage ? 'disabled' : ''); ?>>
                            <option value="" disabled <?= !$selected_semester ? 'selected' : ''; ?>>Select Semester</option>
                            <?php
                            // Show semesters based on stage
                            if ($selected_stage == 1) {
                                // Stage 1: semesters 1, 2
                                for ($i = 1; $i <= 2; $i++):
                            ?>
                                <option value="<?= $i; ?>" <?= ($selected_semester == $i) ? 'selected' : ''; ?>><?= $i; ?></option>
                            <?php
                                endfor;
                            } elseif ($selected_stage == 2) {
                                // Stage 2: semesters 3, 4
                                for ($i = 3; $i <= 4; $i++):
                            ?>
                                <option value="<?= $i; ?>" <?= ($selected_semester == $i) ? 'selected' : ''; ?>><?= $i; ?></option>
                            <?php
                                endfor;
                            }
                            ?>
                        </select>
                    </div>

                    <div class="col-12 col-md-6 col-lg-2">
                        <label for="course_id" class="form-label">Select Course <span class="text-danger">*</span></label>
                        <select class="form-select" id="course_id" name="course_id" <?= ($selected_course_id ? 'required' : ''); ?> <?= (!$selected_course_id ? 'disabled' : ''); ?>>
                            <option value="" disabled selected>Select a course</option>
                            <?php if (!empty($selected_course_id)): ?>
                                <?php
                                $stmt = $conn->prepare("SELECT course_id, course_name FROM courses WHERE department_id = ? AND year = ? AND semester = ?");
                                $stmt->bind_param("isi", $selected_department_id, $selected_year, $selected_semester);
                                $stmt->execute();
                                $res = $stmt->get_result();
                                while ($c = $res->fetch_assoc()):
                                ?>
                                    <option value="<?= $c['course_id']; ?>" <?= ($selected_course_id == $c['course_id']) ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($c['course_name']); ?>
                                    </option>
                                <?php endwhile; $stmt->close(); ?>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="col-12 col-md-6 col-lg-1 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100" id="generateBtn">
                            <span class="d-none d-md-inline">🔍 </span>Generate
                        </button>
                    </div>

                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="showGraduated" name="graduated" value="1" style="margin-top: 0.15rem;" <?= $show_graduated ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="showGraduated">
                                Show graduated students instead of active students
                            </label>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <?php if ($selected_course_id): ?>
            <?php if (empty($students)): ?>
                <div class="alert alert-warning" style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 8px; padding: 1rem; margin-bottom: 1.5rem;">
                    <strong>No students found!</strong> No students found for the selected course<?= $selected_stage ? ' and stage (Stage ' . $selected_stage . ')' : '' ?> (<?= $show_graduated ? 'graduated' : 'active' ?> students only).
                </div>
            <?php else: ?>
            <div class="action-buttons">
                <a href="edit_grades.php?department_id=<?= $selected_department_id ?>&year=<?= urlencode($selected_year) ?>&stage=<?= $selected_stage ?>&semester=<?= $selected_semester ?>&course_id=<?= $selected_course_id ?><?= $show_graduated ? '&graduated=1' : ''; ?>&download_final_template=1" class="btn btn-outline-secondary">
                    Download Final Template
                </a>
                <a href="edit_grades.php?department_id=<?= $selected_department_id ?>&year=<?= $selected_year ?>&stage=<?= $selected_stage ?>&semester=<?= $selected_semester ?>&course_id=<?= $selected_course_id ?><?= $show_graduated ? '&graduated=1' : ''; ?>&download_csv=1" class="btn btn-outline-primary">
                    Download Full CSV
                </a>
            </div>

            <div class="filter-card" style="margin-bottom: 1.5rem;">
                <form method="POST" enctype="multipart/form-data" class="row g-3 align-items-end">
                    <input type="hidden" name="upload_final_template" value="1">
                    <div class="col-12 col-lg-8">
                        <label for="final_grades_file" class="form-label">Upload Final Grades Template</label>
                        <input type="file" class="form-control" id="final_grades_file" name="final_grades_file" accept=".csv" required>
                    </div>
                    <div class="col-12 col-lg-4">
                        <button type="submit" class="btn btn-primary w-100">Upload Final Grades</button>
                    </div>
                    <div class="col-12">
                        <small class="text-muted">Use the downloaded template and fill only the <strong>Final</strong> and <strong>Final Status</strong> columns. Accepted values for status are <strong>Present</strong> or <strong>Absent</strong>.</small>
                    </div>
                </form>
            </div>

            <div class="grades-table-container">
                <form method="POST" id="gradesForm">
                    <div class="table-responsive">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Student Name</th>
                                    <?php if ($is_100): ?>
                                        <th>Grade<br><small>(Max: 100)</small></th>
                                    <?php else: ?>
                                        <th>Midterm<br><small>(Max: 20)</small></th>
                                        <th>Daily Activities<br><small>(Max: 30)</small></th>
                                        <th>Prefinal</th>
                                        <th>Final 1st Attempt<br><small>(Max: 50)</small></th>
                                        <th>Final 2nd Attempt<br><small>(Max: 50)</small></th>
                                    <?php endif; ?>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($students as $index => $student): ?>
                                    <?php
                                        $midterm = $grades[$student['student_id']]['midterm'] ?? 0;
                                        $daily = $grades[$student['student_id']]['daily activities'] ?? 0;
                                        $final = array_key_exists('final', $grades[$student['student_id']] ?? []) ? $grades[$student['student_id']]['final'] : null;
                                        if ($final === '' || $final === null) {
                                            $final = null;
                                        }
                                        $attempt = array_key_exists('attempt', $grades[$student['student_id']] ?? []) ? $grades[$student['student_id']]['attempt'] : '';
                                        $absent_1st = $grades[$student['student_id']]['absent_1st'] ?? 0;
                                        $absent_2nd = $grades[$student['student_id']]['absent_2nd'] ?? 0;

                                        if ($is_100) {
                                            $effective_final = $absent_1st ? 0 : (is_numeric($final) ? (float)$final : 0);
                                            $total = $effective_final;
                                            $highlight_class = $total < 50 ? 'warning-row' : '';
                                        } else {
                                            $prefinal = $midterm + $daily;
                                            $effective_final = $absent_1st ? 0 : (is_numeric($final) ? $final : 0);
                                            $effective_attempt = $absent_2nd ? 0 : (is_numeric($attempt) ? $attempt : 0);
                                            $has_attempt = $attempt !== '' && $attempt !== null;
                                            $total = $prefinal + ($has_attempt ? $effective_attempt : ($final === null ? 0 : $effective_final));
                                            $attempt_disabled = ($prefinal + $effective_final) < 50 ? '' : 'disabled';
                                            $highlight_class = $total < 50 ? 'warning-row' : '';
                                        }
                                    ?>
                                    <tr class="<?= $highlight_class ?>">
                                        <td><?php echo $index + 1; ?></td>
                                        <td><?= htmlspecialchars($student['full_name']); ?></td>
                                        <?php if ($is_100): ?>
                                            <td>
                                                <div class="grade-cell">
                                                    <input max="100" min="0" type="number"
                                                        class="form-control grade-input"
                                                        name="grades[<?= $student['student_id']; ?>][final]"
                                                        value="<?= $absent_1st ? '' : ($final === null ? '' : round($final)) ?>"
                                                        step="1"
                                                        data-student="<?= $student['student_id'] ?>"
                                                        data-type="final"
                                                        <?= $absent_1st ? 'disabled' : '' ?>>
                                                    <label class="absent-label"><input type="checkbox" class="absent-checkbox" name="absent[<?= $student['student_id']; ?>][final]" data-student="<?= $student['student_id'] ?>" data-type="final" <?= $absent_1st ? 'checked' : '' ?>> Absent</label>
                                                </div>
                                            </td>
                                        <?php else: ?>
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
                                                        value="<?= $absent_1st ? '' : ($final === null ? '' : round($final)) ?>"
                                                        step="1"
                                                        data-student="<?= $student['student_id'] ?>"
                                                        data-type="final"
                                                        <?= $absent_1st ? 'disabled' : '' ?> >
                                                    <label class="absent-label"><input type="checkbox" class="absent-checkbox" name="absent[<?= $student['student_id']; ?>][final]" data-student="<?= $student['student_id'] ?>" data-type="final" <?= $absent_1st ? 'checked' : '' ?>> Absent</label>
                                                </div>
                                            </td>
                                            <td>
                                                <div class="grade-cell">
                                                    <input max="50" min="-1" type="number"
                                                        class="form-control grade-input"
                                                        name="grades[<?= $student['student_id']; ?>][attempt]"
                                                        value="<?= $absent_2nd ? '' : (($attempt !== '' && $attempt !== null) ? round($attempt) : '') ?>"
                                                        step="1"
                                                        data-student="<?= $student['student_id'] ?>"
                                                        data-type="attempt"
                                                        <?= ($absent_2nd || $attempt_disabled) ? 'disabled' : '' ?>>
                                                    <label class="absent-label"><input type="checkbox" class="absent-checkbox" name="absent[<?= $student['student_id']; ?>][attempt]" data-student="<?= $student['student_id'] ?>" data-type="attempt" <?= $absent_2nd ? 'checked' : '' ?>> Absent</label>
                                                </div>
                                            </td>
                                        <?php endif; ?>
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
        const stage = document.getElementById('stage');
        const semester = document.getElementById('semester');
        const course = document.getElementById('course_id');
        const loadingOverlay = document.getElementById('loadingOverlay');

        // Update semester options based on stage
        function updateSemesters() {
            const stageVal = stage.value;
            const currentSemester = semester.value; // Preserve current selection
            semester.innerHTML = '<option value="" disabled>Select Semester</option>';
            
            let validSemesters = [];
            if (stageVal == '1') {
                // Stage 1: semesters 1, 2
                validSemesters = [1, 2];
                for (let i = 1; i <= 2; i++) {
                    const opt = document.createElement('option');
                    opt.value = i;
                    opt.textContent = i;
                    if (currentSemester == i) {
                        opt.selected = true;
                    }
                    semester.appendChild(opt);
                }
                semester.disabled = false;
            } else if (stageVal == '2') {
                // Stage 2: semesters 3, 4
                validSemesters = [3, 4];
                for (let i = 3; i <= 4; i++) {
                    const opt = document.createElement('option');
                    opt.value = i;
                    opt.textContent = i;
                    if (currentSemester == i) {
                        opt.selected = true;
                    }
                    semester.appendChild(opt);
                }
                semester.disabled = false;
            } else {
                semester.disabled = true;
            }
            
            // If current semester is not valid for new stage, clear it
            if (currentSemester && !validSemesters.includes(parseInt(currentSemester))) {
                semester.value = '';
                course.innerHTML = '<option disabled selected>Select a course</option>';
                course.disabled = true;
            }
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
                fetch(`edit_grades.php?ajax=fetch_courses&department_id=${deptVal}&year=${yearVal}&semester=${semVal}`)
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
                            course.innerHTML = '<option value="" disabled selected>No courses available</option>';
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
        const is100Mode = <?= $is_100 ? 'true' : 'false' ?>;

        function calculateTotals() {
            document.querySelectorAll('.grade-input').forEach(input => {
                const studentId = input.dataset.student;

                const finalInput = document.querySelector(`input[data-student="${studentId}"][data-type="final"]`);
                if (!finalInput) return;

                const row = input.closest('tr');

                if (is100Mode) {
                    const finalVal = parseFloat(finalInput.value) || 0;
                    const totalEl = document.getElementById(`total-${studentId}`);
                    if (totalEl) totalEl.textContent = finalVal.toFixed(2);
                    row.classList.toggle('warning-row', finalVal < 50);
                    return;
                }

                const midtermInput = document.querySelector(`input[data-student="${studentId}"][data-type="midterm"]`);
                const dailyInput = document.querySelector(`input[data-student="${studentId}"][data-type="daily"]`);
                const attemptInput = document.querySelector(`input[data-student="${studentId}"][data-type="attempt"]`);

                const midterm = parseFloat(midtermInput?.value) || 0;
                const daily = parseFloat(dailyInput?.value) || 0;
                let final = parseFloat(finalInput.value) || 0;

                const attemptVal = (attemptInput && attemptInput.value !== '' && !attemptInput.disabled) ? parseFloat(attemptInput.value) : NaN;

                const prefinal = midterm + daily;
                const total = prefinal + (!isNaN(attemptVal) ? attemptVal : final);

                const prefinalEl = document.getElementById(`prefinal-${studentId}`);
                if (prefinalEl) prefinalEl.textContent = prefinal.toFixed(2);
                document.getElementById(`total-${studentId}`).textContent = total.toFixed(2);

                const shouldEnableAttempt = prefinal + final < 50;

                // Update row highlighting and attempt input
                const attemptCheckbox = document.querySelector(`input[name="absent[${studentId}][attempt]"]`);
                if (attemptCheckbox && attemptCheckbox.checked) {
                    if (attemptInput) attemptInput.disabled = true;
                    row.classList.remove('warning-row');
                } else if (shouldEnableAttempt) {
                    row.classList.add('warning-row');
                    if (attemptInput) attemptInput.disabled = false;
                } else {
                    row.classList.remove('warning-row');
                    if (attemptInput) {
                        attemptInput.disabled = true;
                        if (!isNaN(attemptVal)) attemptInput.value = '';
                    }
                }
            });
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
            
            if (!stage.value) {
                e.preventDefault();
                alert('Please select a stage');
                stage.focus();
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
                alert('Please select department, year, stage, and semester first to load courses');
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
        const graduatedCheckbox = document.getElementById('showGraduated');
        if (graduatedCheckbox) {
            graduatedCheckbox.addEventListener('change', function() {
                if (!course.disabled && course.value) {
                    filterForm.requestSubmit(generateBtn);
                }
            });
        }

        stage.addEventListener('change', function(e) {
            updateSemesters();
            // Always clear course selection when stage changes
            course.innerHTML = '<option value="" disabled selected>Select a course</option>';
            course.value = '';
            course.disabled = true;
            course.removeAttribute('required');
            // Don't submit form, just update UI
            fetchCourses();
        });
        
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
        
        // Initialize semesters on page load if stage is selected
        // The updateSemesters function will preserve the selected semester if it's valid for the stage
        if (stage.value) {
            // Don't call updateSemesters on page load since PHP already populated the correct options
            // Only enable/disable the semester field based on stage
            semester.disabled = !stage.value;
        }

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
    });
    </script>

    <?php include 'footer.php'; ?>
