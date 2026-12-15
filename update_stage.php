<?php
/**
 * Update Student Stage
 * Allows admin to update students' stage by department with checkboxes
 */

// Error handling (disable in production)
if (($_SERVER['SERVER_NAME'] ?? '') !== 'production') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
    error_reporting(E_ALL & ~E_DEPRECATED);
} else {
    ini_set('display_errors', 0);
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('log_errors', 1);
}

session_start();

// Check if the user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

$success_message = '';
$error_message = '';

// AJAX endpoint to fetch students by department and stage
if (isset($_GET['get_students']) && isset($_GET['department_id']) && isset($_GET['stage'])) {
    $department_id = intval($_GET['department_id']);
    $stage = intval($_GET['stage']);
    
    $students = [];
    $stmt = $conn->prepare("
        SELECT s.student_id, s.full_name, s.stage, s.status, s.withdrawal_reason 
        FROM students s 
        WHERE s.department_id = ? AND s.stage = ? AND s.status != 'graduated'
        ORDER BY s.full_name
    ");
    
    if ($stmt) {
        $stmt->bind_param("ii", $department_id, $stage);
        $stmt->execute();
        $result = $stmt->get_result();
        
        while ($row = $result->fetch_assoc()) {
            $students[] = [
                'student_id' => $row['student_id'],
                'full_name' => $row['full_name'],
                'stage' => $row['stage'] ?? null,
                'status' => $row['status'] ?? 'active',
                'withdrawal_reason' => $row['withdrawal_reason'] ?? ''
            ];
        }
        $stmt->close();
    }
    
    header('Content-Type: application/json');
    echo json_encode($students);
    exit();
}

// Handle form submission - bulk update stage
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['update_stage']) || isset($_POST['graduate']))) {
    $department_id = isset($_POST['department_id']) ? intval($_POST['department_id']) : 0;
    $is_graduation = isset($_POST['graduate']);
    $new_stage = isset($_POST['new_stage']) ? intval($_POST['new_stage']) : 0;
    $selected_students = isset($_POST['selected_students']) ? $_POST['selected_students'] : [];
    $current_stage = isset($_POST['current_stage']) ? intval($_POST['current_stage']) : 0;
    
    // Validate
    if ($department_id <= 0) {
        $error_message = 'Please select a department.';
    } elseif (!$is_graduation && $new_stage <= 0) {
        $error_message = 'Please select a stage.';
    } elseif (empty($selected_students)) {
        $error_message = 'Please select at least one student.';
    } else {
        try {
            $conn->begin_transaction();
            
            $updated_count = 0;
            $student_ids = array_map('intval', $selected_students);
            $placeholders = str_repeat('?,', count($student_ids) - 1) . '?';
            
            if ($is_graduation) {
                // Graduation path: set status = 'graduated', lock user login
                $update_stmt = $conn->prepare("UPDATE students SET status = 'graduated' WHERE student_id IN ($placeholders) AND department_id = ? AND stage = ?");
                $params = array_merge($student_ids, [$department_id, $current_stage]);
                $types = str_repeat('i', count($params));
                $update_stmt->bind_param($types, ...$params);
                $update_stmt->execute();
                $updated_count = $update_stmt->affected_rows;
                $update_stmt->close();
                
                // Lock user accounts for graduated students
                $lock_stmt = $conn->prepare("UPDATE users u JOIN students s ON u.user_id = s.user_id SET u.is_login_locked = 1 WHERE s.student_id IN ($placeholders)");
                $lock_params = $student_ids;
                $lock_types = str_repeat('i', count($lock_params));
                $lock_stmt->bind_param($lock_types, ...$lock_params);
                $lock_stmt->execute();
                $lock_stmt->close();
                
                $conn->commit();
                $success_message = "Successfully graduated $updated_count student(s) and locked their accounts!";
            } else {
                // Stage update path
                $update_stmt = $conn->prepare("UPDATE students SET stage = ? WHERE student_id IN ($placeholders) AND department_id = ?");
                $params = array_merge([$new_stage], $student_ids, [$department_id]);
                $types = str_repeat('i', count($params));
                $update_stmt->bind_param($types, ...$params);
                
                if ($update_stmt->execute()) {
                    $updated_count = $update_stmt->affected_rows;
                    $conn->commit();
                    $success_message = "Successfully updated stage to Stage $new_stage for $updated_count student(s)!";
                } else {
                    throw new Exception($update_stmt->error);
                }
                
                $update_stmt->close();
            }
            
        } catch (Exception $e) {
            $conn->rollback();
            $error_message = 'Failed to update stage: ' . $e->getMessage();
        }
    }
}

// Fetch all departments for dropdown
$departments = [];
$departments_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
if ($departments_stmt) {
    $departments_stmt->execute();
    $departments_result = $departments_stmt->get_result();
    while ($row = $departments_result->fetch_assoc()) {
        $departments[] = $row;
    }
    $departments_stmt->close();
}

include 'header.php';
include 'navbar.php';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Update Student Stage | Admin Panel</title>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" integrity="sha512-iecdLmaskl7CVkqkXNQ/ZH/XLlvWZOJyj7Yy7tcenmpD1ypASozpmT/E0iPtmFIB46ZmdtAc9eNBvH0H/ZpiBw==" crossorigin="anonymous" referrerpolicy="no-referrer">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    
    <style>
        body {
            background-color: #f5f5f5;
            padding: 20px;
        }
        
        .container {
            max-width: 1200px;
            background: white;
            padding: 30px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        
        h1 {
            margin-bottom: 30px;
            color: #333;
        }
        
        .form-section {
            background: #f9f9f9;
            padding: 20px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        
        .students-table {
            margin-top: 20px;
        }
        
        .students-table table {
            width: 100%;
        }
        
        .students-table th {
            background-color: #e9ecef;
            font-weight: 600;
        }
        
        .loading {
            text-align: center;
            padding: 40px;
            color: #666;
        }
        
        .no-students {
            text-align: center;
            padding: 40px;
            color: #999;
        }
        
        .select-all-container {
            margin-bottom: 15px;
            padding: 10px;
            background: #f0f0f0;
            border-radius: 5px;
        }
        
        .stage-badge {
            padding: 4px 10px;
            border-radius: 4px;
            font-weight: 600;
            font-size: 0.85rem;
        }
        
        .stage-1 { background-color: #d4edda; color: #155724; }
        .stage-2 { background-color: #cce5ff; color: #004085; }
        .stage-3 { background-color: #fff3cd; color: #856404; }
        .stage-4 { background-color: #f8d7da; color: #721c24; }
        .no-stage { background-color: #e9ecef; color: #6c757d; }
    </style>
</head>
<body>
    <div class="container">
        <h1><i class="fas fa-graduation-cap"></i> Update Student Stage</h1>
        
        <?php if ($success_message): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($success_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <?php if ($error_message): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error_message); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        
        <form method="POST" id="updateForm">
            <div class="form-section">
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label for="department_id" class="form-label">
                            <i class="fas fa-building me-2"></i>Select Department:
                        </label>
                        <select class="form-select" id="department_id" name="department_id" required>
                            <option value="">-- Select Department --</option>
                            <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['department_id']; ?>">
                                    <?php echo htmlspecialchars($dept['department_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-6 mb-3">
                        <label for="current_stage" class="form-label">
                            <i class="fas fa-filter me-2"></i>Select Current Stage (Filter):
                        </label>
                        <select class="form-select" id="current_stage" name="current_stage" required>
                            <option value="">-- Select Stage --</option>
                            <option value="1">Stage 1</option>
                            <option value="2">Stage 2</option>
                        </select>
                    </div>
                </div>
            </div>
            
            <div id="studentsContainer" style="display: none;">
                <div class="select-all-container">
                    <div class="row align-items-center">
                        <div class="col-md-6">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="selectAll">
                                <label class="form-check-label" for="selectAll">
                                    <strong>Select All Students</strong>
                                </label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="input-group">
                                <span class="input-group-text">
                                    <i class="fas fa-search"></i>
                                </span>
                                <input type="text" class="form-control" id="searchName" placeholder="Search by name...">
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="students-table">
                    <table class="table table-bordered table-hover">
                        <thead>
                            <tr>
                                <th width="50">
                                    <input type="checkbox" id="selectAllHeader">
                                </th>
                                <th>ID</th>
                                <th>Full Name</th>
                                <th>Current Stage</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody id="studentsTableBody">
                        </tbody>
                    </table>
                </div>
                
                <div class="mt-3">
                    <button type="button" id="updateBtn" class="btn btn-primary">
                        <i class="fas fa-save me-2"></i>Update Selected Students
                    </button>
                    <a href="manage_students.php" class="btn btn-secondary">
                        <i class="fas fa-arrow-left me-2"></i>Back to Students
                    </a>
                </div>
            </div>
            
            <!-- Hidden inputs -->
            <input type="hidden" id="new_stage" name="new_stage" value="">
            <input type="hidden" id="current_stage_hidden" name="current_stage" value="">
        </form>
    </div>
    
    <!-- Confirmation Modal -->
    <div class="modal fade" id="confirmModal" tabindex="-1" aria-labelledby="confirmModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="confirmModalLabel">
                        <i class="fas fa-exclamation-triangle me-2"></i>Confirm Stage Update
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info mb-3">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong id="selectedCountText">0</strong> student(s) will be updated.
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">
                            <i class="fas fa-layer-group me-2"></i><strong>Select Action:</strong>
                        </label>
                        <div class="mb-2">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="action_type" id="actionChangeStage" value="change_stage">
                                <label class="form-check-label" for="actionChangeStage">
                                    <strong>Change Stage</strong>
                                </label>
                            </div>
                            <div id="stageSelectorContainer" style="margin-left: 26px; margin-top: 8px;">
                                <select class="form-select form-select-sm" id="modal_new_stage" style="max-width: 250px;">
                                    <option value="">-- Select Stage --</option>
                                    <option value="1">Stage 1</option>
                                    <option value="2">Stage 2</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="action_type" id="actionGraduate" value="graduate">
                            <label class="form-check-label" for="actionGraduate">
                                <strong>Graduate Selected Students</strong>
                                <span class="text-muted" style="font-size: 0.85rem; display: block; margin-left: 0;">
                                    Mark as program completed (status: Graduated)
                                </span>
                            </label>
                        </div>
                    </div>
                    
                    <div class="alert alert-warning" id="confirmWarning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <strong>Warning:</strong> This action cannot be undone. Please confirm that you want to update the selected students.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Cancel
                    </button>
                    <button type="button" class="btn btn-primary" id="confirmUpdateBtn">
                        <i class="fas fa-check me-2"></i>Confirm Update
                    </button>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Bootstrap 5 JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" integrity="sha384-C6RzsynM9kWDrMNeT87bh95OGNyZPhcTNXj1NW7RuBCsyN/o0jlpcV8Qyq46cDfL" crossorigin="anonymous"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    
    <script>
        $(document).ready(function() {
            let currentStudents = [];
            
            // Function to fetch students
            function fetchStudents() {
                const departmentId = $('#department_id').val();
                const stage = $('#current_stage').val();
                
                if (!departmentId || !stage) {
                    $('#studentsContainer').hide();
                    return;
                }
                
                // Show loading
                $('#studentsTableBody').html('<tr><td colspan="5" class="loading"><i class="fas fa-spinner fa-spin me-2"></i>Loading students...</td></tr>');
                $('#studentsContainer').show();
                
                // Fetch students via AJAX
                $.ajax({
                    url: 'update_stage.php',
                    type: 'GET',
                    data: {
                        get_students: 1,
                        department_id: departmentId,
                        stage: stage
                    },
                    dataType: 'json',
                    success: function(students) {
                        currentStudents = students;
                        displayStudents(students);
                    },
                    error: function() {
                        $('#studentsTableBody').html('<tr><td colspan="5" class="no-students">Error loading students. Please try again.</td></tr>');
                    }
                });
            }
            
            // Fetch students when department or stage is selected
            $('#department_id, #current_stage').on('change', function() {
                fetchStudents();
            });
            
            // Display students in table
            function displayStudents(students) {
                if (students.length === 0) {
                    const stage = $('#current_stage option:selected').text();
                    $('#studentsTableBody').html('<tr><td colspan="5" class="no-students">No students found in this department with ' + stage + '.</td></tr>');
                    return;
                }
                
                let html = '';
                students.forEach(function(student) {
                    const stage = student.stage || null;
                    const status = student.status || 'active';
                    let stageBadge = '';
                    let statusBadge = '';
                    
                    if (stage) {
                        stageBadge = '<span class="stage-badge stage-' + stage + '">Stage ' + stage + '</span>';
                    } else {
                        stageBadge = '<span class="stage-badge no-stage">Not Set</span>';
                    }
                    
                    if (status === 'active') {
                        statusBadge = '<span class="stage-badge" style="background-color: #d4edda; color: #155724;">Active</span>';
                    } else if (status === 'graduated') {
                        statusBadge = '<span class="stage-badge stage-4">Graduated</span>';
                    } else if (status === 'withdrawn') {
                        const reasonText = student.withdrawal_reason ? $('<div>').text(student.withdrawal_reason).html() : 'No reason provided';
                        statusBadge = '<span class="stage-badge" style="background-color: #f8d7da; color: #721c24;" title="' + reasonText + '"><i class="fas fa-user-slash me-1"></i>Withdrawn</span>' +
                                      '<div class="text-danger small mt-1" style="font-size: 0.78rem; max-width: 260px; line-height: 1.2;"><i class="fas fa-info-circle me-1"></i><strong>Reason:</strong> ' + reasonText + '</div>';
                    }
                    
                    html += '<tr>' +
                        '<td><input type="checkbox" class="student-checkbox" name="selected_students[]" value="' + student.student_id + '"></td>' +
                        '<td>' + student.student_id + '</td>' +
                        '<td>' + student.full_name + '</td>' +
                        '<td>' + stageBadge + '</td>' +
                        '<td>' + statusBadge + '</td>' +
                        '</tr>';
                });
                
                $('#studentsTableBody').html(html);
                $('#searchName').val(''); // Clear search when new students load
                updateSelectAllState();
            }
            
            // Select all functionality - only select visible checkboxes
            $('#selectAll, #selectAllHeader').on('change', function() {
                const isChecked = $(this).is(':checked');
                $('.student-checkbox:visible').prop('checked', isChecked);
                $('#selectAll').prop('checked', isChecked);
                $('#selectAllHeader').prop('checked', isChecked);
            });
            
            // Update select all state when individual checkboxes change
            $(document).on('change', '.student-checkbox', function() {
                updateSelectAllState();
            });
            
            function updateSelectAllState() {
                const total = $('.student-checkbox:visible').length;
                const checked = $('.student-checkbox:visible:checked').length;
                $('#selectAll').prop('checked', total > 0 && total === checked);
                $('#selectAllHeader').prop('checked', total > 0 && total === checked);
            }
            
            // Search functionality
            $('#searchName').on('keyup', function() {
                const searchTerm = $(this).val().toLowerCase();
                
                $('tbody tr').each(function() {
                    const studentName = $(this).find('td:eq(2)').text().toLowerCase();
                    if (studentName.includes(searchTerm)) {
                        $(this).show();
                    } else {
                        $(this).hide();
                    }
                });
                
                // Update select all state after filtering
                updateSelectAllState();
                
                // Show message if no results
                const visibleRows = $('tbody tr:visible').length;
                if (visibleRows === 0 && searchTerm !== '') {
                    if ($('#noResultsMessage').length === 0) {
                        $('#studentsTableBody').append('<tr id="noResultsMessage"><td colspan="5" class="text-center text-muted py-3">No students found matching "' + $('#searchName').val() + '"</td></tr>');
                    }
                } else {
                    $('#noResultsMessage').remove();
                }
            });
            
            // Handle update button click - show modal
            $('#updateBtn').on('click', function(e) {
                e.preventDefault();
                
                const departmentId = $('#department_id').val();
                const currentStage = $('#current_stage').val();
                const selectedCount = $('.student-checkbox:checked').length; // Count all checked, even if hidden
                
                // Validation before showing modal
                if (!departmentId) {
                    alert('Please select a department.');
                    return false;
                }
                
                if (!currentStage) {
                    alert('Please select a current stage to filter students.');
                    return false;
                }
                
                if (selectedCount === 0) {
                    alert('Please select at least one student.');
                    return false;
                }
                
                // Update modal text
                $('#selectedCountText').text(selectedCount);
                
                // Reset modal
                $('#modal_new_stage').val('');
                $('input[name="action_type"]').prop('checked', false);
                $('#stageSelectorContainer').show();
                
                // Show/hide graduate option based on current stage
                if (currentStage == 2) {
                    $('#actionGraduate').closest('.form-check').show();
                } else {
                    $('#actionGraduate').closest('.form-check').hide();
                }
                
                // Show modal only after validation passes
                const confirmModal = new bootstrap.Modal(document.getElementById('confirmModal'));
                confirmModal.show();
            });
            
            // Handle confirm button in modal
            $('#confirmUpdateBtn').on('click', function() {
                const actionType = $('input[name="action_type"]:checked').val();
                const currentStage = $('#current_stage').val();
                
                if (!actionType) {
                    alert('Please select an action (Change Stage or Graduate).');
                    return false;
                }
                
                // Close modal
                $('#confirmModal').modal('hide');
                
                // Set hidden current_stage
                $('#current_stage_hidden').val(currentStage);
                
                const form = $('#updateForm')[0];
                
                if (actionType === 'graduate') {
                    // Validate: can only graduate Stage 2 students
                    if (currentStage != 2) {
                        alert('Only Stage 2 students can be graduated.');
                        return false;
                    }
                    
                    const graduateInput = document.createElement('input');
                    graduateInput.type = 'hidden';
                    graduateInput.name = 'graduate';
                    graduateInput.value = '1';
                    form.appendChild(graduateInput);
                } else {
                    // Change Stage
                    const newStage = $('#modal_new_stage').val();
                    
                    if (!newStage) {
                        alert('Please select a new stage.');
                        return false;
                    }
                    
                    // Set the hidden input value
                    $('#new_stage').val(newStage);
                    
                    const submitInput = document.createElement('input');
                    submitInput.type = 'hidden';
                    submitInput.name = 'update_stage';
                    submitInput.value = '1';
                    form.appendChild(submitInput);
                }
                
                form.submit();
            });
            
            // Show/hide stage selector based on action type
            $(document).on('change', 'input[name="action_type"]', function() {
                if ($(this).val() === 'change_stage') {
                    $('#stageSelectorContainer').show();
                } else {
                    $('#stageSelectorContainer').hide();
                }
            });
        });
    </script>
    
    <?php include 'footer.php'; ?>
</body>
</html>

<?php
// Close database connection
if (isset($conn)) {
    $conn->close();
}
?>
