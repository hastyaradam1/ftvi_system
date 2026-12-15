<?php

// Start session
session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Initialize variables
$error = "";
$success = "";
$academic_year = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get academic year from POST
    if (isset($_POST['academic_year']) && !empty($_POST['academic_year'])) {
        $academic_year = trim($_POST['academic_year']);
    } else {
        $error = "Please select an academic year.";
    }

    $file_ok = isset($_FILES['students_file']) && $_FILES['students_file']['error'] === UPLOAD_ERR_OK;

    if (!$file_ok && empty($error)) {
        $error = "No file uploaded or there was an error uploading the file.";
    }

    if ($file_ok && !empty($academic_year)) {
        $file_tmp = $_FILES['students_file']['tmp_name'];
        $file_name = $_FILES['students_file']['name'];
        $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

        if ($file_ext !== 'xlsx') {
            $error = "Invalid file format. Only XLSX files are allowed.";
        } else {
            $students = [];

            if (!class_exists('ZipArchive')) {
                $error = "The server's PHP does not have the ZIP extension enabled, so XLSX files cannot be read. Please contact the server administrator.";
            } else {
                $zip = new ZipArchive();

                if ($zip->open($file_tmp) !== TRUE) {
                $error = "Failed to open XLSX file. It may be corrupted or not a valid XLSX file.";
            } else {
                // Read shared strings (for cell values)
                $sharedStrings = [];
                if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                    $sharedStringsXML = $zip->getFromName('xl/sharedStrings.xml');
                    $sharedStringsDoc = simplexml_load_string($sharedStringsXML);
                    if ($sharedStringsDoc) {
                        foreach ($sharedStringsDoc->si as $si) {
                            $sharedStrings[] = (string)$si->t;
                        }
                    }
                }

                // Read worksheet data
                $worksheetXML = $zip->getFromName('xl/worksheets/sheet1.xml');
                $zip->close();

                $worksheet = $worksheetXML ? simplexml_load_string($worksheetXML) : false;

                if (!$worksheet) {
                    $error = "Failed to read worksheet data from XLSX file.";
                } else {
                    $sheetData = $worksheet->sheetData;
                    $rowIndex = 0;
                    $columnMap = [];

                    foreach ($sheetData->row as $row) {
                        $rowIndex++;
                        $cells = [];

                        foreach ($row->c as $cell) {
                            $cellValue = '';
                            $v = (string)$cell->v;

                            if (isset($cell['t']) && $cell['t'] == 's') {
                                $cellValue = isset($sharedStrings[(int)$v]) ? $sharedStrings[(int)$v] : '';
                            } elseif (isset($cell['t']) && $cell['t'] == 'inlineStr') {
                                $cellValue = (string)$cell->is->t;
                            } else {
                                $cellValue = $v;
                            }

                            // Get column index (A=0, B=1, etc.)
                            $col = (string)$cell['r'];
                            preg_match('/([A-Z]+)(\d+)/', $col, $matches);
                            $colIndex = 0;
                            if (isset($matches[1])) {
                                $colLetters = $matches[1];
                                for ($i = 0; $i < strlen($colLetters); $i++) {
                                    $colIndex = $colIndex * 26 + (ord($colLetters[$i]) - ord('A') + 1);
                                }
                                $colIndex--; // Make it 0-based
                            }

                            $cells[$colIndex] = $cellValue;
                        }

                        // Read header row to map columns
                        if ($rowIndex == 1) {
                            $headerCells = $cells;

                            foreach ($headerCells as $idx => $header) {
                                $header = strtolower(trim($header));
                                if (strpos($header, 'username') !== false && !isset($columnMap['username'])) $columnMap['username'] = $idx;
                                if (strpos($header, 'password') !== false && !isset($columnMap['password'])) $columnMap['password'] = $idx;
                                if (strpos($header, 'email') !== false && !isset($columnMap['email'])) $columnMap['email'] = $idx;
                                if ((strpos($header, 'date of birth') !== false || strpos($header, 'birth') !== false) && !isset($columnMap['date_of_birth'])) $columnMap['date_of_birth'] = $idx;
                                if (strpos($header, 'gender') !== false && !isset($columnMap['gender'])) $columnMap['gender'] = $idx;
                                if ((strpos($header, 'blood') !== false) && !isset($columnMap['blood_type'])) $columnMap['blood_type'] = $idx;
                                if (strpos($header, 'address') !== false && !isset($columnMap['address'])) $columnMap['address'] = $idx;
                                if (strpos($header, 'phone') !== false && !isset($columnMap['phone_number'])) $columnMap['phone_number'] = $idx;
                                if ((strpos($header, 'last graduated place') !== false || strpos($header, 'graduated place') !== false) && !isset($columnMap['last_graduated_place'])) $columnMap['last_graduated_place'] = $idx;
                                if ((strpos($header, 'last graduated year') !== false || strpos($header, 'graduated year') !== false) && !isset($columnMap['last_graduated_years'])) $columnMap['last_graduated_years'] = $idx;
                                if (strpos($header, 'grade') !== false && !isset($columnMap['grade'])) $columnMap['grade'] = $idx;
                                if (strpos($header, 'department') !== false && !isset($columnMap['department_name'])) $columnMap['department_name'] = $idx;
                                // Check for full name last to avoid conflict with username
                                if ((strpos($header, 'full name') !== false || (strpos($header, 'name') !== false && strpos($header, 'username') === false)) && !isset($columnMap['full_name'])) $columnMap['full_name'] = $idx;
                            }

                            // Set defaults for any unmapped columns based on position
                            if (!isset($columnMap['username'])) $columnMap['username'] = 0;
                            if (!isset($columnMap['password'])) $columnMap['password'] = 1;
                            if (!isset($columnMap['full_name'])) $columnMap['full_name'] = 2;
                            if (!isset($columnMap['email'])) $columnMap['email'] = 3;
                            if (!isset($columnMap['date_of_birth'])) $columnMap['date_of_birth'] = 4;
                            if (!isset($columnMap['gender'])) $columnMap['gender'] = 5;
                            if (!isset($columnMap['blood_type'])) $columnMap['blood_type'] = 6;
                            if (!isset($columnMap['address'])) $columnMap['address'] = 7;
                            if (!isset($columnMap['phone_number'])) $columnMap['phone_number'] = 8;
                            if (!isset($columnMap['last_graduated_place'])) $columnMap['last_graduated_place'] = 9;
                            if (!isset($columnMap['last_graduated_years'])) $columnMap['last_graduated_years'] = 10;
                            if (!isset($columnMap['grade'])) $columnMap['grade'] = 11;
                            if (!isset($columnMap['department_name'])) $columnMap['department_name'] = 12;
                            continue;
                        }

                        // Extract data from cells array using column mapping
                        $username = isset($columnMap['username']) && isset($cells[$columnMap['username']]) ? trim($cells[$columnMap['username']]) : '';
                        $password = isset($columnMap['password']) && isset($cells[$columnMap['password']]) ? trim($cells[$columnMap['password']]) : '';
                        $full_name = isset($columnMap['full_name']) && isset($cells[$columnMap['full_name']]) ? trim($cells[$columnMap['full_name']]) : '';
                        $email = isset($columnMap['email']) && isset($cells[$columnMap['email']]) ? trim($cells[$columnMap['email']]) : '';
                        $date_of_birth = isset($columnMap['date_of_birth']) && isset($cells[$columnMap['date_of_birth']]) ? trim($cells[$columnMap['date_of_birth']]) : '';
                        $gender = isset($columnMap['gender']) && isset($cells[$columnMap['gender']]) ? trim($cells[$columnMap['gender']]) : '';
                        $blood_type = isset($columnMap['blood_type']) && isset($cells[$columnMap['blood_type']]) ? trim($cells[$columnMap['blood_type']]) : '';
                        $address = isset($columnMap['address']) && isset($cells[$columnMap['address']]) ? trim($cells[$columnMap['address']]) : '';
                        $phone_number = isset($columnMap['phone_number']) && isset($cells[$columnMap['phone_number']]) ? trim($cells[$columnMap['phone_number']]) : '';
                        $last_graduated_place = isset($columnMap['last_graduated_place']) && isset($cells[$columnMap['last_graduated_place']]) ? trim($cells[$columnMap['last_graduated_place']]) : '';
                        $last_graduated_years = isset($columnMap['last_graduated_years']) && isset($cells[$columnMap['last_graduated_years']]) ? trim($cells[$columnMap['last_graduated_years']]) : '';
                        $grade = isset($columnMap['grade']) && isset($cells[$columnMap['grade']]) ? trim($cells[$columnMap['grade']]) : '';
                        $department_name = isset($columnMap['department_name']) && isset($cells[$columnMap['department_name']]) ? trim($cells[$columnMap['department_name']]) : '';

                        // Skip empty rows
                        if (empty($username) && empty($full_name)) {
                            continue;
                        }

                        // Normalize phone number: keep leading zero for standard Iraqi numbers (e.g. 750... -> 0750...)
                        if (!empty($phone_number)) {
                            $clean_phone = preg_replace('/[^\d+]/', '', $phone_number);
                            if (preg_match('/^7\d{9}$/', $clean_phone)) {
                                $phone_number = '0' . $clean_phone;
                            } else {
                                $phone_number = $clean_phone;
                            }
                        }

                        // Auto-generate username from full name if blank (or if it contains spaces): first.second (lowercase)
                        if (empty($username) && !empty($full_name)) {
                            $name_parts = preg_split('/\s+/', trim($full_name));
                            $first = isset($name_parts[0]) ? preg_replace('/[^a-zA-Z0-9]/', '', $name_parts[0]) : '';
                            $second = isset($name_parts[1]) ? preg_replace('/[^a-zA-Z0-9]/', '', $name_parts[1]) : '';
                            if ($first !== '') {
                                $username = strtolower($first . ($second !== '' ? '.' . $second : ''));
                            }
                        } else {
                            $username = strtolower($username);
                        }

                        // Normalize blood type
                        if (!empty($blood_type)) {
                            $blood_type = strtoupper(trim($blood_type));
                        }

                        // Convert Excel date serial number to Y-m-d format if numeric
                        if (!empty($date_of_birth) && is_numeric($date_of_birth)) {
                            $excelDate = (float)$date_of_birth;
                            // Excel epoch is 1900-01-01, but Excel incorrectly treats 1900 as a leap year
                            $unixTimestamp = ($excelDate - 25569) * 86400;
                            $date_of_birth = date('Y-m-d', $unixTimestamp);
                        }

                        // Convert grade to float if it's numeric
                        if (is_numeric($grade)) {
                            $grade = (float)$grade;
                        } else {
                            $grade = 0;
                        }

                        // Normalize department name - remove extra whitespace
                        $department_name = trim(preg_replace('/\s+/', ' ', $department_name));

                        $students[] = [
                            'row' => $rowIndex,
                            'username' => $username,
                            'password' => $password,
                            'full_name' => $full_name,
                            'email' => $email,
                            'date_of_birth' => $date_of_birth,
                            'gender' => $gender,
                            'blood_type' => $blood_type,
                            'address' => $address,
                            'phone_number' => $phone_number,
                            'last_graduated_place' => $last_graduated_place,
                            'last_graduated_years' => $last_graduated_years,
                            'grade' => $grade,
                            'department_name' => $department_name,
                        ];
                    }
                }
            }
            }

            // -----------------------------------------------------------------
            // Validation pass: nothing is inserted until every row is valid.
            // -----------------------------------------------------------------
            if (empty($error)) {
                if (empty($students)) {
                    $error = "The uploaded file does not contain any student rows.";
                } else {
                    $validation_errors = [];

                    // Load departments (case-insensitive, whitespace-normalized)
                    $department_map = [];
                    $department_names = [];
                    $dept_result = $conn->query("SELECT department_id, department_name FROM department ORDER BY department_name");
                    while ($dept_row = $dept_result->fetch_assoc()) {
                        $map_key = strtolower(trim(preg_replace('/\s+/', ' ', $dept_row['department_name'])));
                        $department_map[$map_key] = $dept_row['department_id'];
                        $department_names[] = $dept_row['department_name'];
                    }
                    $department_list_text = implode(', ', $department_names);

                    // Load existing usernames and emails once
                    $existing_usernames = [];
                    $existing_emails = [];
                    $users_result = $conn->query("SELECT username, email FROM users");
                    while ($user_row = $users_result->fetch_assoc()) {
                        $existing_usernames[strtolower(trim($user_row['username']))] = true;
                        if ($user_row['email'] !== null && trim($user_row['email']) !== '') {
                            $existing_emails[strtolower(trim($user_row['email']))] = true;
                        }
                    }

                    $seen_usernames = [];
                    $seen_emails = [];
                    $validated_students = [];

                    foreach ($students as $student) {
                        $row_errors = [];
                        $row_no = $student['row'];

                        $username = $student['username'];
                        $full_name = $student['full_name'];
                        $email = $student['email'];
                        $phone_number = $student['phone_number'];
                        $password = $student['password'];

                        if ($username === '') $row_errors[] = "Username is required.";
                        if ($full_name === '') $row_errors[] = "Full name is required.";
                        if ($student['gender'] === '') $row_errors[] = "Gender is required.";
                        if ($phone_number === '') $row_errors[] = "Phone number is required (the password is generated from it).";

                        // Email defaults to username@ftvi.edu.iq
                        if ($email === '' && $username !== '') {
                            $email = $username . '@ftvi.edu.iq';
                        }

                        // Password defaults to the last 6 digits of the phone number
                        if ($password === '') {
                            $phone_digits = preg_replace('/\D/', '', $phone_number);
                            if (strlen($phone_digits) >= 6) {
                                $password = substr($phone_digits, -6);
                            } elseif ($phone_number !== '') {
                                $row_errors[] = "Phone number must contain at least 6 digits so the password can be generated.";
                            }
                        }

                        // Date of birth format
                        if ($student['date_of_birth'] !== '' && !DateTime::createFromFormat('Y-m-d', $student['date_of_birth'])) {
                            $row_errors[] = "Invalid date of birth '" . htmlspecialchars($student['date_of_birth']) . "'. Expected format: YYYY-MM-DD.";
                        }

                        // Department lookup
                        $dept_key = strtolower(trim(preg_replace('/\s+/', ' ', $student['department_name'])));
                        $department_id = isset($department_map[$dept_key]) ? $department_map[$dept_key] : null;
                        if ($department_id === null) {
                            if ($student['department_name'] === '') {
                                $row_errors[] = "Department name is required.";
                            } else {
                                $row_errors[] = "Invalid department '" . htmlspecialchars($student['department_name']) . "'. Available departments: " . htmlspecialchars($department_list_text) . ".";
                            }
                        }

                        // Duplicate usernames inside the file and in the database
                        if ($username !== '') {
                            $username_key = strtolower($username);
                            if (isset($seen_usernames[$username_key])) {
                                $row_errors[] = "Username '" . htmlspecialchars($username) . "' is duplicated in the file (first used on row " . $seen_usernames[$username_key] . ").";
                            } else {
                                $seen_usernames[$username_key] = $row_no;
                            }
                            if (isset($existing_usernames[$username_key])) {
                                $row_errors[] = "Username '" . htmlspecialchars($username) . "' already exists in the system.";
                            }
                        }

                        // Duplicate emails inside the file and in the database
                        if ($email !== '') {
                            $email_key = strtolower($email);
                            if (isset($seen_emails[$email_key])) {
                                $row_errors[] = "Email '" . htmlspecialchars($email) . "' is duplicated in the file (first used on row " . $seen_emails[$email_key] . ").";
                            } else {
                                $seen_emails[$email_key] = $row_no;
                            }
                            if (isset($existing_emails[$email_key])) {
                                $row_errors[] = "Email '" . htmlspecialchars($email) . "' already exists in the system.";
                            }
                        }

                        foreach ($row_errors as $row_error) {
                            $validation_errors[] = "Row " . $row_no . ": " . $row_error;
                        }

                        if (empty($row_errors)) {
                            $student['username'] = $username;
                            $student['email'] = $email;
                            $student['password'] = $password;
                            $student['phone_number'] = $phone_number;
                            $student['department_id'] = $department_id;
                            $validated_students[] = $student;
                        }
                    }

                    if (!empty($validation_errors)) {
                        $error = "No students were uploaded. Please fix the following " . count($validation_errors) . " error(s) and try again:<ul class=\"mb-0 mt-2\">";
                        foreach ($validation_errors as $validation_error) {
                            $error .= "<li>" . $validation_error . "</li>";
                        }
                        $error .= "</ul>";
                    } else {
                        // Insert every row inside a single transaction
                        $conn->begin_transaction();
                        try {
                            $role_id = 2; // Student role
                            $insert_user_stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, role_id) VALUES (?, ?, ?, ?)");
                            if (!$insert_user_stmt) {
                                throw new Exception($conn->error);
                            }
                            $insert_student_stmt = $conn->prepare("
                                INSERT INTO students 
                                (user_id, full_name, date_of_birth, gender, blood_type, address, phone_number, 
                                last_graduated_place, last_graduated_years, grade, department_id, year) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            if (!$insert_student_stmt) {
                                throw new Exception($conn->error);
                            }

                            foreach ($validated_students as $student) {
                                $password_hash = password_hash($student['password'], PASSWORD_DEFAULT);
                                $insert_user_stmt->bind_param("sssi", $student['username'], $student['email'], $password_hash, $role_id);
                                if (!$insert_user_stmt->execute()) {
                                    throw new Exception("Failed to insert user '" . $student['username'] . "': " . $insert_user_stmt->error);
                                }
                                $user_id = $insert_user_stmt->insert_id;

                                $date_of_birth = $student['date_of_birth'] !== '' ? $student['date_of_birth'] : null;

                                $insert_student_stmt->bind_param(
                                    "isssssssddii",
                                    $user_id,
                                    $student['full_name'],
                                    $date_of_birth,
                                    $student['gender'],
                                    $student['blood_type'],
                                    $student['address'],
                                    $student['phone_number'],
                                    $student['last_graduated_place'],
                                    $student['last_graduated_years'],
                                    $student['grade'],
                                    $student['department_id'],
                                    $academic_year
                                );
                                if (!$insert_student_stmt->execute()) {
                                    throw new Exception("Failed to insert student '" . $student['full_name'] . "': " . $insert_student_stmt->error);
                                }
                            }

                            $insert_user_stmt->close();
                            $insert_student_stmt->close();
                            $conn->commit();

                            $success = count($validated_students) . " student(s) uploaded successfully.";
                        } catch (Throwable $e) {
                            $conn->rollback();
                            $error = "No students were uploaded because of a database error: " . htmlspecialchars($e->getMessage());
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
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
            <h1 class="mb-0">Upload Students</h1>
            <a href="download_student_template.php" class="btn btn-outline-success">
                Download Template (XLSX)
            </a>
        </div>

        <div class="alert alert-info" role="alert">
            <strong>XLSX Column Order:</strong> Username, Password, Full Name, Email, Date of Birth (YYYY-MM-DD or Excel date format), Gender (Male/Female/Other), Address, Phone Number, Last Graduated Place, Last Graduated Year, Grade, Department Name
            <hr class="my-2">
            <span>Use the download button above for a ready-to-fill template with dropdowns for Gender and Department. The password auto-generates from the last 6 digits of the phone number and the email auto-generates as username@ftvi.edu.iq (leave those columns empty). The whole file is checked first: if any row has an error, no students are uploaded until every error is fixed. Delete the example rows before uploading.</span>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <?php echo $success; ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger" role="alert">
                <?php echo $error; ?>
            </div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label for="academic_year" class="form-label">Academic Year</label>
                <select class="form-select" id="academic_year" name="academic_year" required>
                    <option value="">-- Select Academic Year --</option>
                    <?php 
                    $start = 2024;
                    $end = 2029;
                    for ($y = $start; $y <= $end; $y++) {
                        $display = $y . '-' . ($y+1);
                        $selected = ($academic_year === $display) ? ' selected' : '';
                        echo '<option value="' . $display . '"' . $selected . '>' . $display . '</option>';
                    }
                    ?>
                </select>
            </div>
            <div class="mb-3">
                <label for="students_file" class="form-label">Select XLSX File</label>
                <input type="file" class="form-control" id="students_file" name="students_file" accept=".xlsx" required>
            </div>
            <button type="submit" class="btn btn-primary">Upload</button>
        </form>
    </div>

<?php include 'footer.php'; ?>
