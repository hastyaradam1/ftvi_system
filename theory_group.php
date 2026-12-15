<?php
// Start session
session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

$user_id = (int)$_SESSION['user_id'];
$is_admin = (isset($_SESSION['role_id']) && $_SESSION['role_id'] == 1);

// Check if user is a department head
$departments_headed = [];
try {
    $head_stmt = $conn->prepare("SELECT department_id FROM department WHERE head_user_id = ?");
    if ($head_stmt) {
        $head_stmt->bind_param("i", $user_id);
        $head_stmt->execute();
        $head_res = $head_stmt->get_result();
        while ($hrow = $head_res->fetch_assoc()) {
            $departments_headed[] = (int)$hrow['department_id'];
        }
        $head_stmt->close();
    }
} catch (Exception $e) {
    // Continue
}
$is_department_head = !empty($departments_headed);

if (!$is_admin && !$is_department_head) {
    header("Location: index.php");
    exit();
}

// Fetch departments
$departments = [];
if ($is_admin) {
    $dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
    $dept_stmt->execute();
    $dept_result = $dept_stmt->get_result();
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
    }
    $dept_stmt->close();
} else {
    $in_clause = implode(',', array_fill(0, count($departments_headed), '?'));
    $types = str_repeat('i', count($departments_headed));
    $dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department WHERE department_id IN ($in_clause) ORDER BY department_name");
    $dept_stmt->bind_param($types, ...$departments_headed);
    $dept_stmt->execute();
    $dept_result = $dept_stmt->get_result();
    while ($row = $dept_result->fetch_assoc()) {
        $departments[] = $row;
    }
    $dept_stmt->close();
}

// Initialize variables
$selected_department_id = null;
$selected_stage = null;
$students = [];
$success = "";
$error = "";

// Export to CSV
if (isset($_GET['export_excel'])) {
    try {
        $selected_department = $_GET['department_id'] ?? 'all';
        $selected_stage = $_GET['stage'] ?? 'all';

        // Get department name for filename
        $department_name = 'All_Departments';
        if ($selected_department !== 'all' && is_numeric($selected_department)) {
            $dept_sql = "SELECT department_name FROM department WHERE department_id = ?";
            $stmt = $conn->prepare($dept_sql);
            $stmt->bind_param("i", $selected_department);
            $stmt->execute();
            $dept_result = $stmt->get_result();
            if ($dept_result->num_rows > 0) {
                $dept_row = $dept_result->fetch_assoc();
                $department_name = str_replace(' ', '_', $dept_row['department_name']);
            }
            $stmt->close();
        }

        // Add stage to filename if selected
        $stage_suffix = '';
        if ($selected_stage !== 'all' && is_numeric($selected_stage)) {
            $stage_suffix = '_Stage' . $selected_stage;
        }

        // Build SQL query
        $sql = "SELECT student_id, full_name, theory_group FROM students WHERE status = 'active'";

        $params = [];
        $types = "";

        if (!$is_admin) {
            if ($selected_department === 'all' || !in_array((int)$selected_department, $departments_headed)) {
                $in_clause = implode(',', array_fill(0, count($departments_headed), '?'));
                $sql .= " AND department_id IN ($in_clause)";
                foreach ($departments_headed as $dh_id) {
                    $params[] = $dh_id;
                    $types .= "i";
                }
            } else {
                $sql .= " AND department_id = ?";
                $params[] = (int)$selected_department;
                $types .= "i";
            }
        } else {
            if ($selected_department !== 'all' && is_numeric($selected_department)) {
                $sql .= " AND department_id = ?";
                $params[] = $selected_department;
                $types .= "i";
            }
        }

        if ($selected_stage !== 'all') {
            if ($selected_stage === '0' || $selected_stage === 0) {
                // Filter for NULL or 0 stage (Not Set)
                $sql .= " AND (stage IS NULL OR stage = 0)";
            } else if (is_numeric($selected_stage)) {
                $sql .= " AND stage = ?";
                $params[] = $selected_stage;
                $types .= "i";
            }
        }

        $sql .= " ORDER BY full_name";

        $stmt = $conn->prepare($sql);
        if ($stmt && !empty($params)) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
        } else if ($stmt) {
            $result = $conn->query($sql);
        } else {
            $result = $conn->query($sql);
        }

        // Set headers for CSV download
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="theory_groups_' . $department_name . $stage_suffix . '_' . date('Y-m-d') . '.csv"');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

        $headers = ['Student ID', 'Student Name', 'Theory Group'];
        fputcsv($output, $headers);

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                fputcsv($output, [
                    $row['student_id'],
                    $row['full_name'],
                    $row['theory_group'] ?? ''
                ]);
            }
        }

        fclose($output);
        if (isset($stmt)) $stmt->close();
        exit();

    } catch (Exception $e) {
        error_log("Export error: " . $e->getMessage());
        echo "Export failed: " . $e->getMessage();
        exit();
    }
}

// Handle Theory Group Assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_groups'])) {
    $post_dept_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : 0;
    if (!$is_admin && !in_array($post_dept_id, $departments_headed)) {
        $error = "You do not have permission to update groups for this department.";
    } elseif (isset($_POST['student_groups']) && is_array($_POST['student_groups'])) {
        foreach ($_POST['student_groups'] as $student_id => $group) {
            $group = in_array($group, ['A', 'B', 'C', 'D']) ? $group : NULL;

            $update_stmt = $conn->prepare("UPDATE students SET theory_group = ? WHERE student_id = ?");
            $update_stmt->bind_param("si", $group, $student_id);
            $update_stmt->execute();
            $update_stmt->close();
        }
        $success = "Theory groups updated successfully!";
    } else {
        $error = "No students selected for update.";
    }
}

// Handle department and stage selection
if (isset($_POST['department_id'])) {
    $selected_department_id = intval($_POST['department_id']);
} elseif (isset($_GET['department_id'])) {
    $selected_department_id = intval($_GET['department_id']);
}

if (isset($_POST['stage'])) {
    $selected_stage = intval($_POST['stage']);
} elseif (isset($_GET['stage'])) {
    $selected_stage = intval($_GET['stage']);
}

// If department head has only 1 department and none selected, auto-select it
if (!$is_admin && count($departments_headed) === 1 && empty($selected_department_id)) {
    $selected_department_id = $departments_headed[0];
}

// Fetch students
if (!empty($selected_department_id) && !empty($selected_stage)) {
    if (!$is_admin && !in_array($selected_department_id, $departments_headed)) {
        $error = "You do not have permission to view this department.";
    } else {
        $student_stmt = $conn->prepare("SELECT student_id, full_name, theory_group FROM students WHERE department_id = ? AND stage = ? AND status = 'active' ORDER BY full_name ASC");
        $student_stmt->bind_param("ii", $selected_department_id, $selected_stage);
        $student_stmt->execute();
        $student_result = $student_stmt->get_result();
        while ($row = $student_result->fetch_assoc()) {
            $students[] = $row;
        }
        $student_stmt->close();
    }
}
include 'header.php';
include 'navbar.php'; 
?>


    <div class="container mt-5">
        <h1 class="text-center mb-4">Assign Theory Groups</h1>

        <!-- Display Success or Error Messages -->
        <?php if (!empty($success)): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if (!empty($error)): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Department and Stage Selection Form -->
        <form method="POST" class="mb-4">
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label for="department_id" class="form-label">Select Department</label>
                    <select class="form-select" name="department_id" id="department_id" required>
                        <option value="" disabled selected>Select a Department</option>
                        <?php foreach ($departments as $department): ?>
                            <option value="<?php echo $department['department_id']; ?>" <?php echo ($selected_department_id == $department['department_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($department['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label for="stage" class="form-label">Select Stage</label>
                    <select class="form-select" name="stage" id="stage" required>
                        <option value="" disabled selected>Select a Stage</option>
                        <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                        <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Load Students</button>
        </form>

        <!-- Show Students if Department is Selected -->
        <?php if (!empty($students)): ?>
            <form method="POST">
                <input type="hidden" name="department_id" value="<?php echo htmlspecialchars($selected_department_id); ?>">
                <input type="hidden" name="stage" value="<?php echo htmlspecialchars($selected_stage); ?>">

                <!-- Bulk Action Section -->
                <div class="card mb-4 border-0 shadow-sm" style="background: #f8faff;">
                    <div class="card-body py-3">
                        <div class="row align-items-center g-3">
                            <div class="col-auto">
                                <i class="bi bi-person-check-fill text-primary me-2"></i>
                                <span class="fw-bold text-dark">Bulk Group Assignment:</span>
                            </div>
                            <div class="col-md-3">
                                <select id="bulkGroupSelect" class="form-select border-primary-subtle">
                                    <option value="" selected disabled>Choose a Group...</option>
                                    <option value="">Not Assigned</option>
                                    <option value="A">A</option>
                                    <option value="B">B</option>
                                    <option value="C">C</option>
                                    <option value="D">D</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <button type="button" id="applyBulkGroup" class="btn btn-primary px-4">
                                    Apply to Selected
                                </button>
                            </div>
                            <div class="col text-end">
                                <small class="text-muted" id="selectedCountText">0 students selected</small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filter and Search Section -->
                <div class="card mb-3 border-0 shadow-sm" style="background: #f8faff;">
                    <div class="card-body py-3">
                        <div class="row align-items-center g-3">
                            <div class="col-md-5">
                                <div class="input-group">
                                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
                                    <input type="text" id="searchName" class="form-control border-start-0" placeholder="Search student name...">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="input-group">
                                    <span class="input-group-text bg-white border-end-0"><i class="bi bi-funnel text-muted"></i></span>
                                    <select id="filterGroup" class="form-select border-start-0">
                                        <option value="">All Theory Groups</option>
                                        <option value="Not Assigned">Not Assigned</option>
                                        <option value="A">Group A</option>
                                        <option value="B">Group B</option>
                                        <option value="C">Group C</option>
                                        <option value="D">Group D</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-3 text-md-end">
                                <button type="button" id="resetFilters" class="btn btn-outline-secondary w-100">
                                    <i class="bi bi-arrow-counterclockwise me-1"></i> Reset Filters
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="table-responsive">
                    <table id="theoryStudentsTable" class="table table-bordered table-striped align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="width:36px;" class="text-center">
                                    <input type="checkbox" id="selectAllCheckbox">
                                </th>
                                <th style="width: 50px;" class="text-center">#</th>
                                <th>Student Name</th>
                                <th style="min-width:180px;">Theory Group</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php $s_no = 1; foreach ($students as $student): ?>
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" class="row-select" value="<?php echo (int)$student['student_id']; ?>">
                                    </td>
                                    <td class="text-center text-muted fw-semibold series-no"><?php echo $s_no++; ?></td>
                                    <td class="student-name"><?php echo htmlspecialchars($student['full_name']); ?></td>
                                    <td>
                                        <select name="student_groups[<?php echo $student['student_id']; ?>]" class="form-select theory-select">
                                            <option value="">Not Assigned</option>
                                            <option value="A" <?php echo ($student['theory_group'] == 'A') ? 'selected' : ''; ?>>A</option>
                                            <option value="B" <?php echo ($student['theory_group'] == 'B') ? 'selected' : ''; ?>>B</option>
                                            <option value="C" <?php echo ($student['theory_group'] == 'C') ? 'selected' : ''; ?>>C</option>
                                            <option value="D" <?php echo ($student['theory_group'] == 'D') ? 'selected' : ''; ?>>D</option>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex justify-content-end mt-3">
                    <button type="submit" name="update_groups" class="btn btn-success">Save Groups</button>
                    <a href="?export_excel=1&department_id=<?php echo htmlspecialchars($selected_department_id); ?>&stage=<?php echo htmlspecialchars($selected_stage); ?>" class="btn btn-outline-secondary ms-2">Download Excel</a>
                </div>
            </form>

            <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
            <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
            <script>
            (function() {
                const searchInput = document.getElementById('searchName');
                const filterGroup = document.getElementById('filterGroup');
                const resetBtn = document.getElementById('resetFilters');
                const tableBody = document.querySelector('#theoryStudentsTable tbody');

                function updateCount() {
                    const checkedCount = $('#theoryStudentsTable tbody tr:visible input.row-select:checked').length;
                    $('#selectedCountText').text(checkedCount + ' student' + (checkedCount === 1 ? '' : 's') + ' selected');
                }

                function applyFilter() {
                    if (!tableBody) return;
                    const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
                    const selectedGroup = filterGroup ? filterGroup.value : '';
                    let count = 1;

                    tableBody.querySelectorAll('tr').forEach(function(row) {
                        const nameEl = row.querySelector('.student-name');
                        const name = nameEl ? nameEl.textContent.toLowerCase() : '';
                        const selectEl = row.querySelector('.theory-select');
                        const groupVal = selectEl ? selectEl.value : '';

                        const matchName = !query || name.includes(query);
                        const matchGroup = !selectedGroup || (selectedGroup === 'Not Assigned' ? !groupVal : groupVal === selectedGroup);

                        if (matchName && matchGroup) {
                            row.style.display = '';
                            const seriesEl = row.querySelector('.series-no');
                            if (seriesEl) seriesEl.textContent = count++;
                        } else {
                            row.style.display = 'none';
                        }
                    });
                    updateCount();
                }

                if (searchInput) searchInput.addEventListener('input', applyFilter);
                if (filterGroup) filterGroup.addEventListener('change', applyFilter);
                if (tableBody) {
                    tableBody.addEventListener('change', function(e) {
                        if (e.target.classList.contains('theory-select')) {
                            applyFilter();
                        }
                    });
                }
                if (resetBtn) {
                    resetBtn.addEventListener('click', function() {
                        if (searchInput) searchInput.value = '';
                        if (filterGroup) filterGroup.value = '';
                        applyFilter();
                    });
                }

                $(document).on('change', '#selectAllCheckbox', function() {
                    const checked = this.checked;
                    $('#theoryStudentsTable tbody tr:visible input.row-select').prop('checked', checked);
                    updateCount();
                });

                $(document).on('change', '.row-select', function() {
                    updateCount();
                });

                // Bulk Group Assignment Logic
                $(document).on('click', '#applyBulkGroup', function() {
                    const selectedGroup = $('#bulkGroupSelect').val();
                    const checkedRows = $('#theoryStudentsTable tbody tr:visible input.row-select:checked');
                    
                    if (selectedGroup === null) {
                        Swal.fire({
                            icon: 'warning',
                            title: 'Choose a Group',
                            text: 'Please select a group from the dropdown first.',
                            confirmButtonColor: '#1a73e8'
                        });
                        return;
                    }

                    if (checkedRows.length === 0) {
                        Swal.fire({
                            icon: 'info',
                            title: 'No Selection',
                            text: 'Please check at least one student from the table.',
                            confirmButtonColor: '#1a73e8'
                        });
                        return;
                    }

                    Swal.fire({
                        title: 'Confirm Bulk Change',
                        text: `Move ${checkedRows.length} selected students to "${selectedGroup || 'Not Assigned'}"?`,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonColor: '#1a73e8',
                        cancelButtonColor: '#6e7881',
                        confirmButtonText: 'Yes, change them',
                        cancelButtonText: 'Cancel'
                    }).then((result) => {
                        if (result.isConfirmed) {
                            checkedRows.each(function() {
                                const row = $(this).closest('tr');
                                const select = row.find('select.theory-select');
                                select.val(selectedGroup);
                            });

                            applyFilter();

                            Swal.fire({
                                icon: 'success',
                                title: 'Success!',
                                text: `Moved ${checkedRows.length} students successfully.`,
                                showConfirmButton: false,
                                timer: 1500
                            });
                        }
                    });
                });
            })();
            </script>
        <?php endif; ?>
    </div>
<?php include 'footer.php'; ?>
