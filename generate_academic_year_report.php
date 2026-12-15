<?php
session_start();
require_once 'db_connection.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 7) {
    header("Location: index.php");
    exit();
}

include 'header.php';
include 'navbar.php';

// Get all academic years available
$years_result = $conn->query("SELECT DISTINCT academic_year FROM qa_activity_profiles ORDER BY academic_year DESC");
$academic_years = [];
while ($row = $years_result->fetch_assoc()) {
    $academic_years[] = $row['academic_year'];
}

$selected_year = $_GET['year'] ?? $academic_years[0] ?? null;
?>

<!-- DataTables CSS -->
<link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css">

<div class="container my-5">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h3 class="mb-0">Academic Year QA Report</h3>
        <form method="GET" class="d-flex align-items-center gap-2">
            <label class="form-label mb-0">Select Year:</label>
            <select name="year" class="form-select" onchange="this.form.submit()">
                <?php foreach ($academic_years as $year): ?>
                    <option value="<?= $year ?>" <?= $year === $selected_year ? 'selected' : '' ?>>
                        <?= $year ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>

    <?php if ($selected_year): ?>
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="academicYearTable">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>Teacher Name</th>
                        <th>Total Activities</th>
                        <th>Total Points</th>
                        <th>Certificate</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $stmt = $conn->prepare("
                        SELECT t.teacher_id, t.full_name, COUNT(qat.id) AS total_activities,
                               COALESCE(SUM(qat.point), 0) AS total_points
                        FROM teachers t
                        LEFT JOIN qa_activities_teachers qat ON t.teacher_id = qat.teacher_id
                        LEFT JOIN qa_activity_profiles qap ON qat.activity_profile_id = qap.activity_profile_id
                        WHERE qap.academic_year = ?
                        GROUP BY t.teacher_id
                        ORDER BY total_points DESC
                    ");
                    $stmt->bind_param("s", $selected_year);
                    $stmt->execute();
                    $result = $stmt->get_result();

                    $i = 1;
                    while ($row = $result->fetch_assoc()):
                        $teacher_id = $row['teacher_id'];
                        $teacher = htmlspecialchars($row['full_name']);
                        $activities = $row['total_activities'] ?: 0;
                        $points = $row['total_points'] ?: 0;
                    ?>
                        <tr>
                            <td><?= $i++ ?></td>
                            <td><?= $teacher ?></td>
                            <td><?= $activities ?></td>
                            <td><?= number_format($points, 1) ?></td>
                            <td>
                                <a href="generate_certificate.php?teacher_id=<?= $teacher_id ?>&year=<?= urlencode($selected_year) ?>"
                                   class="btn btn-sm btn-success" target="_blank">
                                    Download
                                </a>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    <?php $stmt->close(); ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="alert alert-warning">No academic year data found.</div>
    <?php endif; ?>
</div>

<!-- Required JS -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.colVis.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.36/vfs_fonts.js"></script>

<!-- Initialize DataTable -->
<script>
$(document).ready(function () {
    $('#academicYearTable').DataTable({
        responsive: true,
        dom: 'Bfrtip',
        buttons: ['copy', 'csv', 'excel', 'pdf', 'print', 'colvis'],
        pageLength: 10,
        lengthChange: false
    });
});
</script>

<?php include 'footer.php'; ?>
