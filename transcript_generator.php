<?php
// Enable error reporting
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 1) {
    header("Location: index.php");
    exit();
}

include 'db_connection.php';

// Auto-create transcript_documents table if it doesn't exist (e.g. on production / other database environments)
$conn->query("
    CREATE TABLE IF NOT EXISTS transcript_documents (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        doc_number VARCHAR(100) NOT NULL,
        degree_type VARCHAR(50) NOT NULL DEFAULT 'technical',
        generated_by INT NOT NULL,
        generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (student_id) REFERENCES students(student_id),
        FOREIGN KEY (generated_by) REFERENCES users(user_id)
    )
");

$col_check = $conn->query("SHOW COLUMNS FROM transcript_documents LIKE 'degree_type'");
if ($col_check && $col_check->num_rows == 0) {
    $conn->query("ALTER TABLE transcript_documents ADD COLUMN degree_type VARCHAR(50) NOT NULL DEFAULT 'technical' AFTER doc_number");
}

// Handle AJAX check for duplicate document number
if (isset($_GET['check_doc_number'])) {
    $check_ref = trim($_GET['check_doc_number']);
    $stmt = $conn->prepare("
        SELECT td.student_id, s.full_name 
        FROM transcript_documents td
        JOIN students s ON td.student_id = s.student_id
        WHERE td.doc_number = ?
        LIMIT 1
    ");
    $response = ['exists' => false];
    if ($stmt) {
        $stmt->bind_param("s", $check_ref);
        $stmt->execute();
        $stmt->bind_result($std_id, $std_name);
        if ($stmt->fetch()) {
            $response = [
                'exists' => true,
                'student_id' => $std_id,
                'student_name' => $std_name
            ];
        }
        $stmt->close();
    }
    header('Content-Type: application/json');
    echo json_encode($response);
    exit();
}

// Handle log deletion
if (isset($_GET['delete_log_id'])) {
    $delete_id = intval($_GET['delete_log_id']);
    $delete_stmt = $conn->prepare("DELETE FROM transcript_documents WHERE id = ?");
    if ($delete_stmt) {
        $delete_stmt->bind_param("i", $delete_id);
        $delete_stmt->execute();
        $delete_stmt->close();
        $_SESSION['delete_success'] = "Log entry deleted successfully!";
    } else {
        $_SESSION['delete_error'] = "Failed to delete log entry.";
    }
    header("Location: transcript_generator.php");
    exit();
}

$delete_success = $_SESSION['delete_success'] ?? '';
$delete_error = $_SESSION['delete_error'] ?? '';
unset($_SESSION['delete_success'], $_SESSION['delete_error']);

$students = [];
$result = $conn->query("SELECT student_id, full_name, user_id FROM students WHERE status = 'graduated' ORDER BY full_name ASC");
while ($row = $result->fetch_assoc()) {
    $students[] = $row;
}

// Fetch the next reference number (last max + 1)
$next_ref = 1; // default starting suggestion
$ref_result = $conn->query("SELECT MAX(CAST(doc_number AS UNSIGNED)) AS max_ref FROM transcript_documents");
if ($ref_result) {
    $row = $ref_result->fetch_assoc();
    if ($row['max_ref'] !== null) {
        $next_ref = intval($row['max_ref']) + 1;
    }
}

// Fetch generated transcript history
$history = [];
$history_result = $conn->query("
    SELECT td.*, s.full_name, u.username
    FROM transcript_documents td
    JOIN students s ON td.student_id = s.student_id
    JOIN users u ON td.generated_by = u.user_id
    ORDER BY td.generated_at DESC
");
if ($history_result) {
    while ($row = $history_result->fetch_assoc()) {
        $history[] = $row;
    }
}

include 'header.php';
include 'navbar.php';
?>

<!-- Font Awesome for modern premium icons -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

<div class="container mt-5 mb-5">
    <?php if ($delete_success): ?>
        <div class="alert alert-success alert-dismissible fade show rounded-3 mb-4 shadow-sm" role="alert">
            <div class="d-flex align-items-center">
                <i class="fas fa-check-circle me-2 fs-5"></i>
                <div><?php echo htmlspecialchars($delete_success); ?></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
    <?php if ($delete_error): ?>
        <div class="alert alert-danger alert-dismissible fade show rounded-3 mb-4 shadow-sm" role="alert">
            <div class="d-flex align-items-center">
                <i class="fas fa-exclamation-circle me-2 fs-5"></i>
                <div><?php echo htmlspecialchars($delete_error); ?></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Generator Form Card -->
        <div class="col-lg-4 col-md-5">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="card-header bg-gradient bg-primary text-white py-3">
                    <h4 class="mb-0 d-flex align-items-center text-white">
                        <i class="fas fa-file-invoice me-2 text-white"></i> Generate Transcript
                    </h4>
                </div>
                <div class="card-body p-4">
                    <p class="text-muted small">Select a graduated student to generate their official transcript PDF certificate.</p>
                    
                    <form id="transcriptForm" action="generate_transcript_pdf.php" method="GET" target="_blank">
                        <div class="mb-4">
                            <label for="student_id" class="form-label fw-semibold text-dark">
                                <i class="fas fa-user-graduate me-1 text-primary"></i> Select Student:
                            </label>
                            <select name="student_id" id="student_id" class="form-select border-2 py-2" required>
                                <option value="">-- Choose Student --</option>
                                <?php foreach($students as $s): ?>
                                    <option value="<?php echo htmlspecialchars($s['student_id']); ?>">
                                        <?php echo htmlspecialchars($s['full_name']); ?> (ID: <?php echo htmlspecialchars($s['student_id']); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <button type="button" id="btnSubmitTrigger" class="btn btn-success w-100 py-2 fw-semibold rounded-3 shadow-sm d-flex align-items-center justify-content-center">
                            <i class="fas fa-file-pdf me-2"></i> Generate Transcript PDF
                        </button>

                        <!-- Modal inside form -->
                        <div class="modal fade" id="docNumberModal" tabindex="-1" aria-labelledby="docNumberModalLabel" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <div class="modal-content shadow-lg border-0 rounded-4">
                                    <div class="modal-header bg-gradient bg-primary text-white border-0 py-3">
                                        <h5 class="modal-title d-flex align-items-center text-white" id="docNumberModalLabel">
                                            <i class="fas fa-file-signature me-2 text-white"></i> Document Reference Number
                                        </h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body p-4 text-start">
                                        <p class="text-muted small mb-4">Please enter the official Document Reference Number (Ref. No.) and select the degree type for this student's transcript.</p>
                                        <div class="form-floating mb-1">
                                            <input type="number" name="doc_number" id="doc_number" class="form-control border-2" placeholder="e.g. 1207" required min="1" step="1" value="<?php echo $next_ref; ?>">
                                            <label for="doc_number">Document Reference Number (Ref. No.)</label>
                                        </div>
                                        <div id="doc_number_warning" class="text-danger small fw-semibold mb-3 ms-1" style="display: none; font-size: 0.82rem;"></div>

                                        <div class="mb-2 mt-3">
                                            <label class="form-label fw-bold text-dark small mb-2 d-block">
                                                <i class="fas fa-graduation-cap text-primary me-1"></i> Select Degree Type:
                                            </label>
                                            <div class="d-flex flex-column gap-2">
                                                <div class="form-check border rounded-3 p-3 bg-light">
                                                    <input class="form-check-input ms-0 me-2" type="radio" name="degree_type" id="degree_vocational" value="vocational">
                                                    <label class="form-check-label fw-semibold text-dark cursor-pointer" for="degree_vocational">
                                                        Vocational Diploma Degree
                                                    </label>
                                                </div>
                                                <div class="form-check border rounded-3 p-3 bg-light">
                                                    <input class="form-check-input ms-0 me-2" type="radio" name="degree_type" id="degree_technical" value="technical" checked>
                                                    <label class="form-check-label fw-semibold text-dark cursor-pointer" for="degree_technical">
                                                        Technical Diploma Degree
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="modal-footer bg-light border-0 py-3 rounded-bottom-4">
                                        <button type="button" class="btn btn-secondary px-4 rounded-3" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" id="btnConfirmGenerate" class="btn btn-success px-4 rounded-3 d-flex align-items-center">
                                            <i class="fas fa-print me-2"></i> Confirm & Generate
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- History Table Card -->
        <div class="col-lg-8 col-md-7">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="card-header bg-gradient bg-dark text-white py-3 d-flex justify-content-between align-items-center">
                    <h4 class="mb-0 d-flex align-items-center text-white">
                        <i class="fas fa-history me-2 text-warning"></i> Generated Transcript Logs
                    </h4>
                    <span class="badge bg-secondary px-3 py-2 rounded-pill font-monospace"><?php echo count($history); ?> Entries</span>
                </div>
                <div class="card-body p-4">
                    <!-- Search Input -->
                    <?php if (!empty($history)): ?>
                        <div class="mb-4 position-relative">
                            <span class="position-absolute top-50 start-0 translate-middle-y ps-3 text-muted">
                                <i class="fas fa-search"></i>
                            </span>
                            <input type="text" id="logSearchInput" class="form-control ps-5 border-2 rounded-3 py-2" placeholder="Search logs by student name, ID, or Ref. No....">
                        </div>
                    <?php endif; ?>

                    <?php if (empty($history)): ?>
                        <div class="text-center py-5">
                            <div class="text-muted mb-3"><i class="fas fa-folder-open fa-3x"></i></div>
                            <h5 class="text-secondary fw-semibold">No Transcripts Generated Yet</h5>
                            <p class="text-muted small mb-0">Use the form on the left to start generating student transcripts.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive" style="max-height: 500px; overflow-y: auto;">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light sticky-top" style="z-index: 1;">
                                    <tr>
                                        <th>Ref. No.</th>
                                        <th>Student Name</th>
                                        <th>Generated By</th>
                                        <th>Generated Date</th>
                                        <th class="text-center">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="logsTableBody">
                                    <?php foreach ($history as $item): ?>
                                        <tr>
                                            <td>
                                                <span class="badge bg-info text-dark font-monospace fw-semibold px-2.5 py-1.5 border border-info border-opacity-25 rounded-2">
                                                    <?php echo htmlspecialchars($item['doc_number']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-dark"><?php echo htmlspecialchars($item['full_name']); ?></div>
                                                <div class="text-muted small">ID: <?php echo htmlspecialchars($item['student_id']); ?></div>
                                            </td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <span class="text-secondary small fw-medium"><?php echo htmlspecialchars($item['username']); ?></span>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="text-muted small">
                                                    <?php echo date('M d, Y - H:i', strtotime($item['generated_at'])); ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <div class="d-inline-flex gap-2">
                                                    <a href="generate_transcript_pdf.php?student_id=<?php echo $item['student_id']; ?>&doc_number=<?php echo urlencode($item['doc_number']); ?>&degree_type=<?php echo urlencode($item['degree_type'] ?? 'technical'); ?>" 
                                                       target="_blank" 
                                                       class="btn btn-sm btn-outline-primary px-3 rounded-pill fw-semibold d-flex align-items-center">
                                                        <i class="fas fa-file-pdf me-1.5"></i> Re-View
                                                    </a>
                                                    <a href="transcript_generator.php?delete_log_id=<?php echo $item['id']; ?>" 
                                                       class="btn btn-sm btn-outline-danger rounded-circle"
                                                       onclick="return confirm('Are you sure you want to delete this log entry?');"
                                                       title="Delete Log"
                                                       style="width: 31px; height: 31px; padding: 0; display: inline-flex; align-items: center; justify-content: center;">
                                                        <i class="fas fa-trash-alt"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Select2 CSS and JS for searchable dropdown -->
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script>
$(document).ready(function() {
    $('#student_id').select2({
        theme: 'bootstrap-5',
        placeholder: "-- Choose Student --",
        allowClear: true,
        width: '100%'
    });

    function checkDocNumber() {
        var docNumber = $('#doc_number').val().trim();
        if (!docNumber) {
            $('#doc_number_warning').hide().text('');
            $('#doc_number').removeClass('is-invalid');
            return;
        }
        
        $.ajax({
            url: 'transcript_generator.php',
            type: 'GET',
            data: { check_doc_number: docNumber },
            dataType: 'json',
            success: function(response) {
                if (response.exists) {
                    $('#doc_number_warning')
                        .html('<i class="fas fa-exclamation-triangle me-1"></i> Warning: This Ref. No. is already used for ' + response.student_name + ' (ID: ' + response.student_id + ')')
                        .show();
                    $('#doc_number').addClass('is-invalid');
                } else {
                    $('#doc_number_warning').hide().text('');
                    $('#doc_number').removeClass('is-invalid');
                }
            }
        });
    }

    // Bind real-time change events to input
    $('#doc_number').on('input change', function() {
        checkDocNumber();
    });

    $('#btnSubmitTrigger').on('click', function() {
        var studentId = $('#student_id').val();
        if (!studentId) {
            alert('Please select a student first.');
            return;
        }
        
        // Auto-focus the input when modal opens
        $('#docNumberModal').modal('show');
        setTimeout(function() {
            $('#doc_number').focus();
            checkDocNumber(); // initial check
        }, 500);
    });

    // Automatically hide the modal and reload the history after a small delay
    $('#transcriptForm').on('submit', function() {
        setTimeout(function() {
            $('#docNumberModal').modal('hide');
            var enteredDoc = $('#doc_number').val();
            $('#doc_number').val('');
            // Reload page after generation to update the history table
            setTimeout(function() {
                location.reload();
            }, 1000);
        }, 500);
    });

    // Real-time local search/filtering of the log entries
    $('#logSearchInput').on('keyup', function() {
        var value = $(this).val().toLowerCase();
        $('#logsTableBody tr').filter(function() {
            $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1)
        });
    });
});
</script>

<?php include 'footer.php'; ?>
