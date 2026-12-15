<?php

// Start session
session_start();

// Include database connection
require_once 'db_connection.php';

// Check if the user is logged in and is a QA Manager (role_id = 7)
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

// AJAX handler to fetch student feedback
if (isset($_GET['action']) && $_GET['action'] === 'get_feedback') {
    $teacher_id = isset($_GET['teacher_id']) ? intval($_GET['teacher_id']) : 0;
    $year = isset($_GET['year']) ? trim($_GET['year']) : '';
    
    $avg_rating = 0.00;
    if ($teacher_id > 0 && !empty($year)) {
        $stmt = $conn->prepare("
            SELECT COALESCE(ROUND(AVG(f.average_rating), 2), 0.00) AS avg_rating 
            FROM feedback f
            JOIN courses c ON c.course_id = f.course_id
            WHERE f.teacher_id = ? AND c.year = ?
        ");
        if ($stmt) {
            $stmt->bind_param("is", $teacher_id, $year);
            $stmt->execute();
            $stmt->bind_result($avg_rating);
            $stmt->fetch();
            $stmt->close();
        }
    }
    
    header('Content-Type: application/json');
    echo json_encode(['average_rating' => floatval($avg_rating)]);
    exit();
}

// Fetch all teachers who have an academic title (naznawi_zansti = 1)
$teachers_query = $conn->query("
    SELECT teacher_id, full_name, academic_title 
    FROM teachers 
    WHERE naznawi_zansti = 1 
    ORDER BY full_name ASC
");
$academic_teachers = [];
while ($row = $teachers_query->fetch_assoc()) {
    $academic_teachers[] = $row;
}

// Fetch all departments
$departments_query = $conn->query("
    SELECT department_id, department_name 
    FROM department 
    ORDER BY department_name ASC
");
$departments = [];
while ($row = $departments_query->fetch_assoc()) {
    $departments[] = $row;
}

include 'header.php';
include 'navbar.php';
?>

<!-- Font Awesome & Bootstrap Icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">

<!-- Select2 CSS -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" />

<style>
    :root {
        --primary-gradient: linear-gradient(135deg, #10b981 0%, #059669 100%);
        --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --card-shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
    }

    body {
        background: linear-gradient(to bottom, #f8fafc 0%, #f1f5f9 100%);
        min-height: 100vh;
        display: flex;
        flex-direction: column;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }

    .page-header {
        background: var(--primary-gradient);
        border-radius: 16px;
        padding: 2.5rem;
        margin-bottom: 2rem;
        box-shadow: var(--card-shadow-lg);
        color: white;
        position: relative;
        overflow: hidden;
    }

    .page-header::after {
        content: '';
        position: absolute;
        right: -10%;
        top: -30%;
        width: 300px;
        height: 300px;
        background: radial-gradient(circle, rgba(255, 255, 255, 0.1) 0%, transparent 70%);
        border-radius: 50%;
    }

    .card {
        border: none;
        border-radius: 16px;
        box-shadow: var(--card-shadow);
        background: #ffffff;
        overflow: hidden;
    }

    .select2-container--bootstrap-5 .select2-selection {
        border-radius: 10px;
        height: calc(3.5rem + 2px) !important;
        display: flex !important;
        align-items: center !important;
        font-size: 1.05rem;
        padding-left: 0.75rem;
        padding-right: 2rem;
    }

    .btn-emerald {
        background-color: #059669;
        color: white;
        border-radius: 10px;
        font-weight: 600;
        transition: all 0.2s ease;
    }

    .btn-emerald:hover {
        background-color: #047857;
        color: white;
        transform: translateY(-1px);
    }
</style>

<div class="flex-grow-1">
    <div class="container py-4">
        <!-- Header -->
        <div class="page-header d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h2 mb-2"><i class="fas fa-certificate me-2"></i> Generate QA Certificate</h1>
                <p class="mb-0">Select teachers with academic titles to generate certificates.</p>
            </div>
            <a href="quality_assurance.php" class="btn btn-light btn-lg rounded-pill"><i class="fas fa-arrow-left me-2"></i>Dashboard</a>
        </div>

        <!-- Dropdown Selector Card -->
        <div class="card mb-4">
            <div class="card-body p-4">
                <h5 class="card-title mb-3"><i class="fas fa-user-tie me-2 text-emerald"></i> Select Academic Teacher</h5>
                <div class="row align-items-center g-3">
                    <div class="col-md-9">
                        <select id="teacherSelect" class="form-select select2">
                            <option value="">-- Choose a teacher with academic title --</option>
                            <?php foreach ($academic_teachers as $t): ?>
                                <option value="<?= $t['teacher_id'] ?>" data-title="<?= htmlspecialchars($t['academic_title'] ?? '') ?>">
                                    <?= htmlspecialchars($t['full_name']) ?> (<?= htmlspecialchars($t['academic_title'] ?? 'No Title') ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button type="button" id="btnOpenModal" class="btn btn-emerald w-100 py-3 text-white" disabled>
                            <i class="fas fa-magic me-2"></i>Generate
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Beautiful Bootstrap Modal -->
<div class="modal fade" id="generateModal" tabindex="-1" aria-labelledby="generateModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 16px;">
            <div class="modal-header text-white" style="background: var(--primary-gradient); border-top-left-radius: 16px; border-top-right-radius: 16px;">
                <h5 class="modal-title" id="generateModalLabel" style="font-weight: 700;"><i class="fas fa-cog fa-spin me-2"></i>Configure Generation</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-4">
                    <label class="form-label text-muted uppercase small fw-bold">Selected Teacher</label>
                    <div class="p-3 bg-light rounded-3 border">
                        <h5 class="mb-0 fw-bold text-dark" id="modalTeacherName">-</h5>
                    </div>
                </div>
                <div class="mb-3">
                    <label for="modalDepartmentSelect" class="form-label text-muted uppercase small fw-bold">Department</label>
                    <select id="modalDepartmentSelect" class="form-select select2">
                        <option value="">-- Select department --</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['department_id'] ?>">
                                <?= htmlspecialchars($d['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label for="modalYearSelect" class="form-label text-muted uppercase small fw-bold">Academic Year</label>
                    <select id="modalYearSelect" class="form-select select2">
                        <option value="">-- Select academic year --</option>
                        <option value="2024-2025">2024-2025</option>
                        <option value="2025-2026">2025-2026</option>
                        <option value="2026-2027">2026-2027</option>
                        <option value="2027-2028">2027-2028</option>
                        <option value="2028-2029">2028-2029</option>
                        <option value="2029-2030">2029-2030</option>
                    </select>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label for="modalStudentFeedback" class="form-label text-muted uppercase small fw-bold">Student Feedback</label>
                        <input type="number" id="modalStudentFeedback" step="any" min="0" class="form-control" placeholder="0.00" required>
                    </div>
                    <div class="col-md-4">
                        <label for="modalTeacherPortfolio" class="form-label text-muted uppercase small fw-bold">Teacher Portfolio</label>
                        <input type="number" id="modalTeacherPortfolio" step="any" min="0" class="form-control" placeholder="0.00" required>
                    </div>
                    <div class="col-md-4">
                        <label for="modalCad" class="form-label text-muted uppercase small fw-bold">CAD</label>
                        <input type="number" id="modalCad" step="any" min="0" class="form-control" placeholder="0.00" required>
                    </div>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="modalIsOfficial" value="1">
                    <label class="form-check-label text-muted uppercase small fw-bold" for="modalIsOfficial">
                        This certification is official
                    </label>
                </div>
            </div>
            <div class="modal-footer p-3 bg-light" style="border-bottom-left-radius: 16px; border-bottom-right-radius: 16px;">
                <button type="button" class="btn btn-secondary rounded-pill px-4" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="btnSubmitGenerate" class="btn btn-emerald rounded-pill px-4" disabled>
                    <i class="fas fa-file-pdf me-2"></i>Generate PDF
                </button>
            </div>
        </div>
    </div>
</div>

<!-- JQuery & Select2 JS -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
    $(document).ready(function() {
        // Initialize parent page teacher select
        $('#teacherSelect').select2({
            theme: 'bootstrap-5',
            placeholder: '-- Choose a teacher with academic title --',
            allowClear: true
        });

        // Autofocus Select2 search input whenever a dropdown is opened
        $(document).on('select2:open', function(e) {
            window.setTimeout(function () {
                var searchField = document.querySelector('.select2-container--open .select2-search__field');
                if (searchField) {
                    searchField.focus();
                }
            }, 50);
        });

        // Autofocus and open the teacher select box on page load
        window.setTimeout(function () {
            $('#teacherSelect').select2('open');
        }, 100);

        // Initialize modal department select
        $('#modalDepartmentSelect').select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#generateModal'),
            placeholder: '-- Select department --',
            allowClear: true
        });

        // Initialize modal academic year select
        $('#modalYearSelect').select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#generateModal'),
            placeholder: '-- Select academic year --',
            allowClear: true
        });

        // Enable/Disable "Generate" button based on teacher selection
        $('#teacherSelect').on('change', function() {
            var val = $(this).val();
            if (val && val !== '') {
                $('#btnOpenModal').prop('disabled', false);
            } else {
                $('#btnOpenModal').prop('disabled', true);
            }
        });

        // Validation helper for all modal inputs
        function checkModalValidity() {
            var year = $('#modalYearSelect').val();
            var feedback = $('#modalStudentFeedback').val();
            var portfolio = $('#modalTeacherPortfolio').val();
            var cad = $('#modalCad').val();
            var departmentId = $('#modalDepartmentSelect').val();
            
            if (year && feedback !== '' && portfolio !== '' && cad !== '' && departmentId) {
                $('#btnSubmitGenerate').prop('disabled', false);
            } else {
                $('#btnSubmitGenerate').prop('disabled', true);
            }
        }

        // Trigger AJAX fetch of student feedback when academic year changes
        $('#modalYearSelect').on('change', function() {
            var year = $(this).val();
            var teacherId = $('#teacherSelect').val();
            
            if (teacherId && year && year !== '') {
                $('#modalStudentFeedback').val('').attr('placeholder', 'Fetching...');
                
                $.ajax({
                    url: 'generate_qa_certificate.php',
                    type: 'GET',
                    data: {
                        action: 'get_feedback',
                        teacher_id: teacherId,
                        year: year
                    },
                    dataType: 'json',
                    success: function(response) {
                        $('#modalStudentFeedback').val(response.average_rating.toFixed(2));
                        $('#modalStudentFeedback').attr('placeholder', '0.00');
                        checkModalValidity();
                    },
                    error: function() {
                        $('#modalStudentFeedback').val('0.00');
                        $('#modalStudentFeedback').attr('placeholder', '0.00');
                        checkModalValidity();
                    }
                });
            } else {
                $('#modalStudentFeedback').val('').attr('placeholder', '0.00');
                checkModalValidity();
            }
        });

        $('#modalStudentFeedback, #modalTeacherPortfolio, #modalCad').on('input change', checkModalValidity);
        $('#modalDepartmentSelect').on('change', checkModalValidity);

        // Open Modal handler
        $('#btnOpenModal').on('click', function() {
            var teacherId = $('#teacherSelect').val();
            var teacherName = $('#teacherSelect').find('option:selected').text().trim();
            
            if (teacherId) {
                $('#modalTeacherName').text(teacherName);
                $('#modalDepartmentSelect').val('').trigger('change');
                $('#modalYearSelect').val('').trigger('change');
                $('#modalStudentFeedback').val('');
                $('#modalTeacherPortfolio').val('');
                $('#modalCad').val('');
                $('#modalIsOfficial').prop('checked', false);
                $('#btnSubmitGenerate').prop('disabled', true);
                var myModal = new bootstrap.Modal(document.getElementById('generateModal'));
                myModal.show();
            }
        });

        // Submit Generation handler
        $('#btnSubmitGenerate').on('click', function() {
            var teacherId = $('#teacherSelect').val();
            var year = $('#modalYearSelect').val();
            var feedback = $('#modalStudentFeedback').val();
            var portfolio = $('#modalTeacherPortfolio').val();
            var cad = $('#modalCad').val();
            var departmentId = $('#modalDepartmentSelect').val();
            var isOfficial = $('#modalIsOfficial').is(':checked') ? 1 : 0;
            
            if (teacherId && year && feedback !== '' && portfolio !== '' && cad !== '' && departmentId) {
                var url = 'generate_qa_process_certificate.php?teacher_id=' + encodeURIComponent(teacherId) + 
                          '&year=' + encodeURIComponent(year) +
                          '&student_feedback=' + encodeURIComponent(feedback) +
                          '&teacher_portfolio=' + encodeURIComponent(portfolio) +
                          '&cad=' + encodeURIComponent(cad) +
                          '&department_id=' + encodeURIComponent(departmentId) +
                          '&is_official=' + isOfficial;
                window.open(url, '_blank');
                // Hide modal
                var modalEl = document.getElementById('generateModal');
                var modalInstance = bootstrap.Modal.getInstance(modalEl);
                if (modalInstance) {
                    modalInstance.hide();
                }
            }
        });
    });
</script>

<?php include 'footer.php'; ?>
