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
        $sql = "SELECT student_id, full_name, practice_group FROM students WHERE status = 'active'";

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
        header('Content-Disposition: attachment; filename="practice_groups_' . $department_name . $stage_suffix . '_' . date('Y-m-d') . '.csv"');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Expires: 0');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

        $headers = ['Student ID', 'Student Name', 'Practice Group'];
        fputcsv($output, $headers);

        if ($result && $result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                fputcsv($output, [
                    $row['student_id'],
                    $row['full_name'],
                    $row['practice_group'] ?? ''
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

// Handle Practice Group Assignment
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_groups'])) {
    $post_dept_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : 0;
    if (!$is_admin && !in_array($post_dept_id, $departments_headed)) {
        $error = "You do not have permission to update groups for this department.";
    } elseif (isset($_POST['student_groups']) && is_array($_POST['student_groups'])) {
        foreach ($_POST['student_groups'] as $student_id => $group) {
            $student_id = intval($student_id);
            $group = in_array($group, ['A', 'B', 'C', 'D']) ? $group : NULL;

            $update_stmt = $conn->prepare("UPDATE students SET practice_group = ? WHERE student_id = ?");
            $update_stmt->bind_param("si", $group, $student_id);
            $update_stmt->execute();
            $update_stmt->close();
        }
        $success = "Practice groups updated successfully!";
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
        $student_stmt = $conn->prepare("
            SELECT student_id, full_name, COALESCE(practice_group, '') AS practice_group
            FROM students
            WHERE department_id = ? AND stage = ? AND status = 'active'
            ORDER BY full_name ASC
        ");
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
    <h1 class="text-center mb-4">Assign Practice Groups</h1>

    <?php if (!empty($success)): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if (!empty($error)): ?>
        <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- Department and Stage Selection Form -->
    <form method="POST" class="mb-4">
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <label for="department_id" class="form-label">Select Department</label>
                <select class="form-select" name="department_id" id="department_id" required>
                    <option value="" disabled <?php echo empty($selected_department_id) ? 'selected' : ''; ?>>Select a Department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo (int)$department['department_id']; ?>" <?php echo ($selected_department_id == $department['department_id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($department['department_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <label for="stage" class="form-label">Select Stage</label>
                <select class="form-select" name="stage" id="stage" required>
                    <option value="" disabled <?php echo empty($selected_stage) ? 'selected' : ''; ?>>Select a Stage</option>
                    <option value="1" <?php echo ($selected_stage == 1) ? 'selected' : ''; ?>>Stage 1</option>
                    <option value="2" <?php echo ($selected_stage == 2) ? 'selected' : ''; ?>>Stage 2</option>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">Load Students</button>
            </div>
        </div>
    </form>

    <?php if (!empty($students)): ?>
        <!-- Students Table -->
        <form method="POST" id="groupsForm">
            <input type="hidden" name="department_id" value="<?php echo (int)$selected_department_id; ?>">
            <input type="hidden" name="stage" value="<?php echo (int)$selected_stage; ?>">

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
                                    <option value="">All Practice Groups</option>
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
                <table id="studentsTable" class="table table-striped table-bordered align-middle" style="width:100%;">
                    <thead class="table-light">
                        <tr>
                            <th style="width:36px;">
                                <input type="checkbox" id="selectAllCheckbox">
                            </th>
                            <th style="width:50px;" class="text-center">#</th>
                            <th>Student Name</th>
                            <th style="min-width:180px;">Practice Group</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $s_no = 1; foreach ($students as $student): ?>
                            <tr>
                                <td class="text-center">
                                    <input type="checkbox" class="row-select" value="<?php echo (int)$student['student_id']; ?>">
                                </td>
                                <td class="text-center text-muted fw-semibold"><?php echo $s_no++; ?></td>
                                <td><?php echo htmlspecialchars($student['full_name']); ?></td>
                                <td>
                                    <select
                                        class="form-select practice-select"
                                        name="student_groups[<?php echo (int)$student['student_id']; ?>]"
                                    >
                                        <option value="" <?php echo ($student['practice_group'] === '' ? 'selected' : ''); ?>>Not Assigned</option>
                                        <option value="A" <?php echo ($student['practice_group'] === 'A' ? 'selected' : ''); ?>>A</option>
                                        <option value="B" <?php echo ($student['practice_group'] === 'B' ? 'selected' : ''); ?>>B</option>
                                        <option value="C" <?php echo ($student['practice_group'] === 'C' ? 'selected' : ''); ?>>C</option>
                                        <option value="D" <?php echo ($student['practice_group'] === 'D' ? 'selected' : ''); ?>>D</option>
                                    </select>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <th></th>
                            <th class="text-center">#</th>
                            <th>Student Name</th>
                            <th>Practice Group</th>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div class="d-flex justify-content-end mt-3">
                <button type="submit" name="update_groups" class="btn btn-success">Save Groups</button>
                <a href="?export_excel=1&department_id=<?php echo htmlspecialchars($selected_department_id); ?>&stage=<?php echo htmlspecialchars($selected_stage); ?>" class="btn btn-outline-secondary ms-2">Download Excel</a>
            </div>
        </form>
    <?php endif; ?>
</div>

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/fixedheader/3.4.0/css/fixedHeader.bootstrap5.min.css">

<!-- jQuery + DataTables JS -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>

<!-- DataTables Buttons (no PDF; we keep Print only) -->
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.colVis.min.js"></script>

<!-- Responsive + FixedHeader -->
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/fixedheader/3.4.0/js/dataTables.fixedHeader.min.js"></script>
<!-- SweetAlert2 -->
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
(function () {
  let dt;

  // Export/print only these columns (skip checkbox col 0 and series col 1)
  const exportOpts = {
    columns: [2, 3],
    orthogonal: 'export'
  };

  function initDT() {
    dt = $('#studentsTable').DataTable({
      responsive: true,
      fixedHeader: true,
      order: [[2, 'asc']],
      pageLength: 25,
      lengthMenu: [[10,25,50,100,-1],[10,25,50,100,'All']],
      dom: "<'row'<'col-md-6'l><'col-md-6 text-md-end'B>>" +
           "<'row'<'col-12'tr>>" +
           "<'row'<'col-md-5'i><'col-md-7'p>>",
      buttons: [
        {
          text: '<i class="bi bi-eye-fill me-1"></i> Show All',
          className: 'btn btn-primary',
          action: function (e, dt, node, config) {
            dt.page.len(-1).draw();
          }
        },
        { extend: 'excelHtml5',className: 'btn btn-outline-secondary', exportOptions: exportOpts },
        {
          extend: 'print',
          className: 'btn btn-primary',
          exportOptions: exportOpts,
          title: function () {
            const deptName = $('#department_id option:selected').text() || 'Registrant';
            return deptName;
          },
          customize: function (win) {
            // 1) Modern and Professional Print CSS
            const css = `
              @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap');
              
              body { 
                font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif !important;
                -webkit-print-color-adjust: exact; 
                print-color-adjust: exact; 
                color: #2c3e50;
                padding: 30px;
              }
              
              .print-header {
                display: flex;
                justify-content: space-between;
                align-items: flex-end;
                border-bottom: 3px solid #1a73e8;
                padding-bottom: 15px;
                margin-bottom: 10px;
              }
              
              .header-left h1 { 
                font-size: 26px; 
                margin: 0;
                color: #1a73e8;
                font-weight: 700;
                letter-spacing: -0.02em;
              }
              
              .header-info { 
                font-size: 13px; 
                line-height: 1.6; 
                color: #5f6368; 
              }
              
              .group-section {
                margin-top: 35px;
                page-break-inside: auto;
              }

              .group-title {
                font-size: 18px;
                font-weight: 700;
                color: #1a73e8;
                background: #f8faff;
                padding: 10px 15px;
                border-left: 5px solid #1a73e8;
                margin-bottom: 15px;
                page-break-after: avoid;
              }

              table.dataTable { 
                border-collapse: collapse !important; 
                width: 100% !important; 
                margin-top: 0 !important;
                border: none !important;
              }
              
              table.dataTable thead th { 
                background-color: #ffffff !important; 
                color: #5f6368 !important;
                border-bottom: 2px solid #e8eaed !important;
                padding: 10px 12px !important;
                font-weight: 600;
                text-transform: uppercase;
                font-size: 11px;
                letter-spacing: 0.05em;
                text-align: left;
              }
              
              table.dataTable tbody td { 
                padding: 10px 12px !important; 
                border-bottom: 1px solid #f1f3f4 !important;
                font-size: 14px;
                color: #3c4043;
              }
              
              table.dataTable tbody tr:nth-child(even) { background-color: #fafafa !important; }
              
              .group-badge {
                display: inline-block;
                width: 28px;
                height: 28px;
                line-height: 28px;
                text-align: center;
                border-radius: 4px;
                background: #e8f0fe;
                color: #1a73e8;
                font-weight: 700;
                font-size: 14px;
              }
              
              .not-assigned-text { color: #9aa0a6; font-style: italic; font-size: 13px; }
              
              .footer-stamp {
                margin-top: 40px;
                text-align: right;
                font-size: 11px;
                color: #9aa0a6;
                border-top: 1px solid #f1f3f4;
                padding-top: 10px;
              }

              .dt-buttons, .dataTables_length, .dataTables_filter, .dataTables_info, .dataTables_paginate { display:none !important; }
            `;
            $(win.document.head).append('<style>' + css + '</style>');

            // 2) Prepare Data and Grouping
            const dept = $('#department_id option:selected').text() || 'All Departments';
            const stage = $('#stage option:selected').text() || 'N/A';
            const now = new Date().toLocaleString('en-GB', { 
              day: '2-digit', month: 'short', year: 'numeric', 
              hour: '2-digit', minute: '2-digit' 
            });
            const count = dt.rows({search:'applied'}).count();

            const $originalTable = $(win.document.body).find('table');
            const $rows = $originalTable.find('tbody tr');
            const groups = {};

            $rows.each(function() {
              const group = $(this).find('td:last-child').text().trim() || 'Not Assigned';
              if (!groups[group]) groups[group] = [];
              groups[group].push($(this).find('td:first-child').text().trim());
            });

            // 3) Construct Header
            $(win.document.body).find('h1').hide(); 
            $originalTable.hide();

            $(win.document.body).prepend(`
              <div class="print-header">
                <div class="header-left">
                  <h1>Practice Group Distribution</h1>
                  <div class="header-info">
                    <strong>Department:</strong> ${dept} &nbsp; | &nbsp; 
                    <strong>Level:</strong> ${stage}
                  </div>
                </div>
                <div class="header-info" style="text-align:right;">
                  <strong>Generated:</strong> ${now}<br>
                  <strong>Total Students:</strong> ${count}
                </div>
              </div>
            `);

            // 4) Create separate sections for each group
            const sortedGroups = Object.keys(groups).sort();
            const naIndex = sortedGroups.indexOf('Not Assigned');
            if (naIndex > -1) {
              sortedGroups.splice(naIndex, 1);
              sortedGroups.push('Not Assigned');
            }

            sortedGroups.forEach(groupName => {
              const displayTitle = groupName === 'Not Assigned' ? 'Students Not Assigned' : 'Practice Group ' + groupName;
              const students = groups[groupName];
              
              let rowsHtml = '';
              students.forEach(studentName => {
                rowsHtml += `
                  <tr>
                    <td style="width: 80%;">${studentName}</td>
                    <td style="width: 20%; text-align: center;">
                      ${groupName !== 'Not Assigned' ? `<div class="group-badge">${groupName}</div>` : '<span class="not-assigned-text">N/A</span>'}
                    </td>
                  </tr>
                `;
              });

              $(win.document.body).append(`
                <div class="group-section">
                  <div class="group-title">${displayTitle} (${students.length})</div>
                  <table class="dataTable">
                    <thead>
                      <tr>
                        <th>Student Name</th>
                        <th style="text-align: center;">Group</th>
                      </tr>
                    </thead>
                    <tbody>
                      ${rowsHtml}
                    </tbody>
                  </table>
                </div>
              `);
            });

            // 5) Add Footer
            $(win.document.body).append(`
              <div class="footer-stamp">
                This is an official document generated from the Student Management System.
              </div>
            `);
          }
        }
      ],
      columnDefs: [
        { orderable: false, targets: [0, 1] },
        { searchable: false, targets: [0, 1] },
        // ensure export path uses selected text even without print customize
        {
          targets: 3,
          render: function (data, type, row, meta) {
            if (type === 'export' || type === 'print' || type === 'sort' || type === 'filter') {
              // Get the actual DOM cell to find the current select value
              const cell = meta.settings.aoData[meta.row].anCells ? meta.settings.aoData[meta.row].anCells[meta.col] : null;
              if (cell) {
                const $sel = $(cell).find('select.practice-select');
                if ($sel.length) {
                  return $sel.find('option:selected').text().trim() || 'Not Assigned';
                }
              }
              // Fallback
              if (typeof data === 'string') {
                const match = data.match(/<option[^>]*selected[^>]*>([^<]+)<\/option>/i);
                if (match) return match[1].trim();
                return 'Not Assigned'; 
              }
            }
            return data;
          }
        }
      ]
    });

    // Dynamically update series numbers on draw/sort/filter
    dt.on('draw.dt order.dt search.dt', function () {
      dt.column(1, { search: 'applied', order: 'applied' }).nodes().each(function (cell, i) {
        cell.innerHTML = i + 1;
      });
    });
  }

  // Live search by name (Column 2)
  $(document).on('input', '#searchName', function() {
    if (dt) {
      dt.column(2).search(this.value).draw();
    }
  });

  // Filter by group (Column 3)
  $(document).on('change', '#filterGroup', function() {
    if (dt) {
      const val = $(this).val();
      if (val) {
        dt.column(3).search('^' + $.fn.dataTable.util.escapeRegex(val) + '$', true, false).draw();
      } else {
        dt.column(3).search('').draw();
      }
    }
  });

  // Reset filters
  $(document).on('click', '#resetFilters', function() {
    $('#searchName').val('');
    $('#filterGroup').val('');
    if (dt) {
      dt.column(2).search('').column(3).search('').draw();
    }
  });

  $(document).on('change', '#selectAllCheckbox', function() {
    const checked = this.checked;
    $('#studentsTable tbody tr:visible input.row-select').prop('checked', checked).trigger('change');
  });

  // Re-sort/filter when a group is changed manually
  $(document).on('change', '.practice-select', function() {
    if (dt) {
      const row = $(this).closest('tr');
      dt.row(row).invalidate().draw(false);
    }
  });

  // Bulk Group Assignment Logic
  $(document).on('click', '#applyBulkGroup', function() {
    const selectedGroup = $('#bulkGroupSelect').val();
    const checkedRows = $('#studentsTable tbody input.row-select:checked');
    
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
            const select = row.find('select.practice-select');
            select.val(selectedGroup).trigger('change');
        });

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

  // Update selection count text
  $(document).on('change', '.row-select, #selectAllCheckbox', function() {
    const count = $('#studentsTable tbody input.row-select:checked').length;
    $('#selectedCountText').text(count + ' student' + (count === 1 ? '' : 's') + ' selected');
  });

  $(document).ready(initDT);
})();
</script>

<?php include 'footer.php'; ?>
