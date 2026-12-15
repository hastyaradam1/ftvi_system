<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

session_start();

// Check if the user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

include 'db_connection.php';

// Check if department head
$user_id = $_SESSION['user_id'];
$departments_headed = [];
$head_check_stmt = $conn->prepare("SELECT department_id FROM department WHERE head_user_id = ?");
if ($head_check_stmt) {
    $head_check_stmt->bind_param("i", $user_id);
    if ($head_check_stmt->execute()) {
        $head_result = $head_check_stmt->get_result();
        while ($head_row = $head_result->fetch_assoc()) {
            $departments_headed[] = $head_row['department_id'];
        }
    }
    $head_check_stmt->close();
}
$is_department_head = count($departments_headed) > 0;

// Only allow admins / managers / department heads to view uploads
if (!$is_department_head && !in_array($_SESSION['role_id'], [1,7,6])) {
    header('Location: index.php');
    exit();
}
include 'header.php';
include 'navbar.php';

// Fetch department list for filter
$departments = [];
$dept_stmt = $conn->prepare("SELECT department_id, department_name FROM department ORDER BY department_name");
if ($dept_stmt) {
	$dept_stmt->execute();
	$dept_res = $dept_stmt->get_result();
	while ($d = $dept_res->fetch_assoc()) {
		$departments[] = $d;
	}
	$dept_stmt->close();
}

if ($is_department_head) {
    $departments = array_filter($departments, function($dept) use ($departments_headed) {
        return in_array($dept['department_id'], $departments_headed);
    });
}

// Selected department filter (via GET)
$selected_department = isset($_GET['department_id']) ? intval($_GET['department_id']) : 0;
$selected_year = isset($_GET['year']) ? intval($_GET['year']) : 0;
$selected_semester = isset($_GET['semester']) ? intval($_GET['semester']) : 0;

// Fetch lectures with uploader (user/teacher) info, optionally filtering by department, year, and semester
$where_clauses = [];
$params = [];
$types = '';
if ($selected_department > 0) {
    $where_clauses[] = "c.department_id = ?";
    $params[] = $selected_department;
    $types .= 'i';
}
if ($selected_year > 0) {
    $where_clauses[] = "c.year = ?";
    $params[] = $selected_year . '-' . ($selected_year + 1);
    $types .= 's';
}
if ($selected_semester > 0) {
    $where_clauses[] = "c.semester = ?";
    $params[] = $selected_semester;
    $types .= 'i';
}
$where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';
$sql = "
    SELECT l.id, l.title, l.description, l.file_name, l.file_path, l.file_size, l.upload_date, l.module_name, c.course_name,
           u.user_id, u.username, u.email,
           t.teacher_id, t.full_name AS teacher_name
    FROM lectures l
    LEFT JOIN courses c ON l.module_id = c.course_id
    LEFT JOIN users u ON l.uploaded_by = u.user_id
    LEFT JOIN teachers t ON u.user_id = t.user_id
    $where_sql
    ORDER BY l.upload_date DESC
";
if (!empty($params)) {
    $stmt = $conn->prepare($sql);
    if (!$stmt) { die('Prepare failed: ' . $conn->error); }
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();
} else {
    $result = $conn->query($sql);
    if (!$result) { die('Database query error: ' . $conn->error); }
}
?>

<div class="container-fluid px-3 px-md-4 mt-4">
	<style>
		body {
			background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
			min-height: 100vh;
			font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
		}
		
		/* Page Header Card */
		.page-card {
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: #fff;
			padding: 2rem 2.5rem;
			border-radius: 20px;
			box-shadow: 0 12px 35px rgba(102, 126, 234, 0.35);
			margin-bottom: 2rem;
			transition: all 0.3s ease;
		}
		.page-card:hover {
			transform: translateY(-3px);
			box-shadow: 0 15px 45px rgba(102, 126, 234, 0.45);
		}
		.page-card h2 {
			margin: 0;
			font-weight: 700;
			font-size: 1.85rem;
			display: flex;
			align-items: center;
			gap: 0.75rem;
			text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
		}
		.page-card .description {
			opacity: 0.95;
			margin-top: 0.75rem;
			font-size: 1.05rem;
			line-height: 1.5;
		}
		
		/* Filters */
		.filter-wrap {
			display: flex;
			gap: 1rem;
			align-items: center;
			flex-wrap: wrap;
		}
		.filter-wrap .form-select {
			min-width: 240px;
			border-radius: 10px;
			padding: 0.7rem 1.2rem;
			font-size: 0.95rem;
			border: 2px solid transparent;
			background: rgba(255, 255, 255, 0.98);
			color: #2c3e50;
			box-shadow: 0 3px 10px rgba(0, 0, 0, 0.1);
			transition: all 0.3s ease;
			font-weight: 500;
		}
		.filter-wrap .form-select:hover {
			background: #fff;
			box-shadow: 0 5px 15px rgba(0, 0, 0, 0.15);
		}
		.filter-wrap .form-select:focus {
			background: #fff;
			border-color: rgba(102, 126, 234, 0.5);
			box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
			outline: none;
		}
		.btn-light {
			background: rgba(255, 255, 255, 0.98);
			border: none;
			color: #667eea;
			font-weight: 600;
			border-radius: 10px;
			padding: 0.7rem 1.8rem;
			transition: all 0.3s ease;
			box-shadow: 0 3px 10px rgba(0, 0, 0, 0.1);
		}
		.btn-light:hover {
			background: #fff;
			color: #764ba2;
			transform: translateY(-2px);
			box-shadow: 0 5px 15px rgba(0, 0, 0, 0.18);
		}
		
		/* Table Container */
		.table-responsive {
			background: #fff;
			border-radius: 20px;
			padding: 1.75rem;
			box-shadow: 0 5px 25px rgba(0, 0, 0, 0.1);
			border: 1px solid rgba(0, 0, 0, 0.05);
			overflow-x: auto;
		}
		
		.uploads-table {
			margin-bottom: 0;
			width: 100%;
			border-collapse: separate;
			border-spacing: 0;
		}
		
		.uploads-table thead th {
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: #fff;
			font-weight: 600;
			padding: 1.1rem 0.85rem;
			border: none;
			text-align: center;
			white-space: nowrap;
			font-size: 0.95rem;
			text-transform: uppercase;
			letter-spacing: 0.5px;
		}
		
		.uploads-table thead th:first-child {
			border-top-left-radius: 12px;
		}
		
		.uploads-table thead th:last-child {
			border-top-right-radius: 12px;
		}
		
		.uploads-table tbody td {
			padding: 1rem 0.85rem;
			vertical-align: middle;
			border-bottom: 1px solid #e9ecef;
			text-align: center;
			color: #495057;
		}
		
		.uploads-table tbody tr {
			transition: all 0.2s ease;
		}
		
		.uploads-table tbody tr:hover {
			background: linear-gradient(135deg, #f8f9ff 0%, #f0f4ff 100%);
			transform: scale(1.01);
			box-shadow: 0 2px 10px rgba(102, 126, 234, 0.1);
		}
		
		.uploads-table tbody tr:last-child td:first-child {
			border-bottom-left-radius: 12px;
		}
		
		.uploads-table tbody tr:last-child td:last-child {
			border-bottom-right-radius: 12px;
		}
		
		.uploads-table tbody td:first-child {
			font-weight: 700;
			color: #667eea;
			font-size: 1.05rem;
		}
		
		.uploads-table thead th.sortable {
			cursor: pointer;
			user-select: none;
			transition: all 0.2s ease;
			position: relative;
		}
		
		.uploads-table thead th.sortable:hover {
			background: linear-gradient(135deg, #5a67d8 0%, #6b46c1 100%);
			color: #fff;
		}
		
		.uploads-table thead th.sortable::after {
			content: '';
			position: absolute;
			right: 8px;
			top: 50%;
			transform: translateY(-50%);
			width: 0;
			height: 0;
			border-left: 4px solid transparent;
			border-right: 4px solid transparent;
			border-bottom: 4px solid rgba(255, 255, 255, 0.5);
			transition: all 0.2s ease;
		}
		
		.uploads-table thead th.sortable.sort-asc::after {
			border-bottom: 4px solid #fff;
			border-top: none;
		}
		
		.uploads-table thead th.sortable.sort-desc::after {
			border-top: 4px solid #fff;
			border-bottom: none;
		}
		
		.uploads-table thead th.sortable.sort-none::after {
			border-bottom: 4px solid rgba(255, 255, 255, 0.5);
		}

		.description-cell {
			max-width: 360px;
		}

		.description-preview {
			display: flex;
			align-items: center;
			justify-content: center;
			gap: 0.65rem;
		}

		.description-text {
			max-width: 280px;
			white-space: nowrap;
			overflow: hidden;
			text-overflow: ellipsis;
		}

		.description-trigger {
			width: 38px;
			height: 38px;
			border: none;
			border-radius: 50%;
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: #fff;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			box-shadow: 0 6px 16px rgba(102, 126, 234, 0.25);
			transition: transform 0.2s ease, box-shadow 0.2s ease;
		}

		.description-trigger:hover {
			transform: translateY(-2px) scale(1.03);
			box-shadow: 0 10px 22px rgba(102, 126, 234, 0.35);
		}

		.description-trigger:focus {
			outline: none;
			box-shadow: 0 0 0 0.25rem rgba(102, 126, 234, 0.25);
		}

		.description-trigger svg {
			width: 18px;
			height: 18px;
			stroke: currentColor;
			fill: none;
			stroke-width: 2;
			stroke-linecap: round;
			stroke-linejoin: round;
		}

		.description-empty {
			color: #6c757d;
			font-style: italic;
		}

		.description-modal .modal-content {
			border: none;
			border-radius: 22px;
			overflow: hidden;
			box-shadow: 0 18px 50px rgba(0, 0, 0, 0.22);
		}

		.description-modal .modal-header {
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			color: #fff;
			padding: 1.25rem 1.5rem;
			border-bottom: none;
		}

		.description-modal .modal-title {
			font-weight: 700;
		}

		.description-modal .btn-close {
			filter: brightness(0) invert(1);
		}

		.description-modal .modal-body {
			padding: 1.5rem;
			background: linear-gradient(180deg, #f8f9ff 0%, #ffffff 100%);
		}

		.description-modal-label {
			font-size: 0.85rem;
			font-weight: 700;
			letter-spacing: 0.08em;
			text-transform: uppercase;
			color: #667eea;
			margin-bottom: 0.6rem;
		}

		.description-modal-text {
			background: #fff;
			border: 1px solid rgba(102, 126, 234, 0.12);
			border-radius: 16px;
			padding: 1rem 1.1rem;
			color: #2c3e50;
			line-height: 1.7;
			white-space: pre-wrap;
			word-break: break-word;
		}
		
		/* Action Buttons */
		.btn-sm {
			padding: 0.5rem 1.2rem;
			font-size: 0.875rem;
			border-radius: 8px;
			font-weight: 600;
			transition: all 0.3s ease;
			white-space: nowrap;
		}
		.btn-primary {
			background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
			border: none;
			color: #fff;
			margin-right: 0.4rem;
		}
		.btn-primary:hover {
			transform: translateY(-2px);
			box-shadow: 0 5px 15px rgba(102, 126, 234, 0.4);
		}
		.btn-success {
			background: linear-gradient(135deg, #28a745 0%, #20c997 100%);
			border: none;
			color: #fff;
		}
		.btn-success:hover {
			transform: translateY(-2px);
			box-shadow: 0 5px 15px rgba(40, 167, 69, 0.4);
		}
		
		/* Alert */
		.alert-info {
			background: linear-gradient(135deg, #d1ecf1 0%, #bee5eb 100%);
			border: 2px solid #17a2b8;
			border-radius: 16px;
			color: #0c5460;
			padding: 2rem;
			text-align: center;
			font-weight: 500;
			font-size: 1.1rem;
			box-shadow: 0 4px 15px rgba(23, 162, 184, 0.15);
		}
		
		/* Responsive Design */
		@media (max-width: 992px) {
			.page-card {
				padding: 1.75rem 2rem;
			}
			.page-card h2 {
				font-size: 1.5rem;
			}
		}
		
		@media (max-width: 768px) {
			.container-fluid {
				padding-left: 1rem !important;
				padding-right: 1rem !important;
			}
			.page-card {
				padding: 1.5rem;
				border-radius: 16px;
				flex-direction: column !important;
				align-items: flex-start !important;
			}
			.page-card h2 {
				font-size: 1.35rem;
			}
			.page-card .description {
				font-size: 0.95rem;
			}
			.filter-wrap {
				width: 100%;
				margin-top: 1rem;
				flex-direction: column;
				align-items: stretch;
			}
			.filter-wrap .form-select {
				min-width: auto;
				width: 100%;
			}
			.btn-light {
				width: 100%;
				text-align: center;
			}
			.lectures-grid {
				grid-template-columns: 1fr;
				gap: 1rem;
			}
			.lecture-card {
				border-radius: 12px;
			}
			.card-header {
				padding: 0.75rem 1rem;
			}
			.card-body {
				padding: 1rem;
			}
			.card-footer {
				padding: 0.75rem 1rem;
			}
			.btn-sm {
				padding: 0.4rem 0.8rem;
				font-size: 0.8rem;
			}
		}
		
		@media (max-width: 576px) {
			.page-card h2 {
				font-size: 1.2rem;
				gap: 0.5rem;
			}
			.page-card .description {
				font-size: 0.9rem;
			}
			.lectures-grid {
				gap: 0.75rem;
			}
			.lecture-card {
				border-radius: 10px;
			}
			.card-title {
				font-size: 1rem;
			}
			.info-item {
				font-size: 0.9rem;
			}
		}
	</style>

	<div class="page-card d-flex justify-content-between align-items-center">
		<div>
			<h2><i class="fas fa-chalkboard-teacher me-2"></i> Uploaded Lectures</h2>
			<div class="description">Browse and download lectures uploaded by instructors — filter by department, year, and semester.</div>
		</div>
		<div class="filter-wrap">
			<form method="GET" id="filterForm" class="d-flex align-items-center mb-0 gap-2">
				<select name="department_id" id="department_id" class="form-select form-select-sm" onchange="document.getElementById('filterForm').submit();">
					<option value="">All Departments</option>
					<?php foreach ($departments as $dept): ?>
						<option value="<?php echo $dept['department_id']; ?>" <?php echo ($selected_department == $dept['department_id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="year" id="year" class="form-select form-select-sm" onchange="document.getElementById('filterForm').submit();">
					<option value="">All Years</option>
					<?php for ($y = 2024; $y <= 2029; $y++): ?>
						<option value="<?php echo $y; ?>" <?php echo ($selected_year == $y) ? 'selected' : ''; ?>><?php echo $y . '-' . ($y + 1); ?></option>
					<?php endfor; ?>
				</select>
				<select name="semester" id="semester" class="form-select form-select-sm" onchange="document.getElementById('filterForm').submit();">
					<option value="">All Semesters</option>
					<?php for ($s = 1; $s <= 4; $s++): ?>
						<option value="<?php echo $s; ?>" <?php echo ($selected_semester == $s) ? 'selected' : ''; ?>>Semester <?php echo $s; ?></option>
					<?php endfor; ?>
				</select>
			</form>
			<a href="manage_teachers.php" class="btn btn-light btn-sm" style="white-space:nowrap"><i class="fas fa-arrow-left me-1"></i>Back</a>
		</div>
	</div>

	<?php if ($result->num_rows > 0): ?>
		<div class="table-responsive">
			<table id="uploadsTable" class="table table-striped uploads-table">
				<thead>
					<tr>
						<th>#</th>
						<th class="sortable" data-column="1">Title</th>
						<th class="sortable" data-column="2">Description</th>
						<th class="sortable" data-column="3">Course / Module</th>
						<th class="sortable" data-column="4">Uploader</th>
						<th class="sortable" data-column="5">Uploaded At</th>
						<th>Actions</th>
					</tr>
				</thead>
				<tbody>
					<?php $i = 1; while ($row = $result->fetch_assoc()): ?>
						<tr>
							<td><?php echo $i++; ?></td>
							<td style="max-width:320px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
								<?php echo htmlspecialchars($row['title'] ?: $row['file_name']); ?>
							</td>
							<td class="description-cell">
								<div class="description-preview">
									<span class="<?php echo !empty($row['description']) ? 'description-text' : 'description-empty'; ?>">
										<?php echo htmlspecialchars($row['description'] ?: 'No description'); ?>
									</span>
									<button
										type="button"
										class="description-trigger"
										data-bs-toggle="modal"
										data-bs-target="#descriptionModal"
										data-title="<?php echo htmlspecialchars($row['title'] ?: $row['file_name'], ENT_QUOTES); ?>"
										data-description="<?php echo htmlspecialchars($row['description'] ?: 'No description', ENT_QUOTES); ?>"
										aria-label="View full description"
									>
										<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
											<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"></path>
											<circle cx="12" cy="12" r="3"></circle>
										</svg>
									</button>
								</div>
							</td>
							<td><?php echo htmlspecialchars($row['course_name'] ?: $row['module_name']); ?></td>
							<td><?php echo htmlspecialchars($row['teacher_name'] ?: '—'); ?></td>
							<td><?php echo date('Y-m-d H:i', strtotime($row['upload_date'])); ?></td>
							<td>
								<?php if (!empty($row['file_path'])): ?>
									<a href="<?php echo htmlspecialchars($row['file_path']); ?>" target="_blank" class="btn btn-primary btn-sm">
										<i class="fas fa-eye"></i> View
									</a>
									<a href="<?php echo htmlspecialchars($row['file_path']); ?>" download class="btn btn-success btn-sm">
										<i class="fas fa-download"></i> Download
									</a>
								<?php else: ?>
									<span class="text-muted">No file</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endwhile; ?>
				</tbody>
			</table>
		</div>
	<?php else: ?>
		<div class="alert alert-info">No uploaded lectures/files found.</div>
	<?php endif; ?>
</div>

<div class="modal fade description-modal" id="descriptionModal" tabindex="-1" aria-labelledby="descriptionModalLabel" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered modal-lg">
		<div class="modal-content">
			<div class="modal-header">
				<h5 class="modal-title" id="descriptionModalLabel">Lecture Description</h5>
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
			</div>
			<div class="modal-body">
				<div class="description-modal-label">Lecture Title</div>
				<div class="description-modal-text mb-3" id="descriptionModalTitle">-</div>
				<div class="description-modal-label">Full Description</div>
				<div class="description-modal-text" id="descriptionModalText">-</div>
			</div>
		</div>
	</div>
</div>

<!-- Table Sorting JavaScript -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const table = document.querySelector('.uploads-table');
    if (!table) {
        return;
    }

    const headers = table.querySelectorAll('th.sortable');
    const descriptionModal = document.getElementById('descriptionModal');
    const descriptionModalTitle = document.getElementById('descriptionModalTitle');
    const descriptionModalText = document.getElementById('descriptionModalText');
    let currentSort = { column: -1, direction: 'none' };
    
    headers.forEach((header, index) => {
        header.addEventListener('click', function() {
            const column = parseInt(this.dataset.column);
            
            // Remove previous sort classes
            headers.forEach(h => {
                h.classList.remove('sort-asc', 'sort-desc');
                h.classList.add('sort-none');
            });
            
            // Determine new sort direction
            let direction = 'asc';
            if (currentSort.column === column) {
                if (currentSort.direction === 'asc') {
                    direction = 'desc';
                } else if (currentSort.direction === 'desc') {
                    direction = 'none';
                }
            }
            
            currentSort = { column, direction };
            
            // Update header classes
            if (direction === 'asc') {
                this.classList.remove('sort-none', 'sort-desc');
                this.classList.add('sort-asc');
            } else if (direction === 'desc') {
                this.classList.remove('sort-none', 'sort-asc');
                this.classList.add('sort-desc');
            } else {
                this.classList.remove('sort-asc', 'sort-desc');
                this.classList.add('sort-none');
            }
            
            sortTable(column, direction);
        });
    });
    
    function sortTable(column, direction) {
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        
        if (direction === 'none') {
            // Reset to original order (by row number)
            rows.sort((a, b) => {
                const aNum = parseInt(a.cells[0].textContent);
                const bNum = parseInt(b.cells[0].textContent);
                return aNum - bNum;
            });
        } else {
            rows.sort((a, b) => {
                let aVal = a.cells[column].textContent.trim();
                let bVal = b.cells[column].textContent.trim();
                
                // Special handling for date column
                if (column === 5) {
                    aVal = new Date(aVal);
                    bVal = new Date(bVal);
                } else {
                    // Case-insensitive string comparison
                    aVal = aVal.toLowerCase();
                    bVal = bVal.toLowerCase();
                }
                
                if (aVal < bVal) return direction === 'asc' ? -1 : 1;
                if (aVal > bVal) return direction === 'asc' ? 1 : -1;
                return 0;
            });
        }
        
        // Re-append rows in new order
        rows.forEach(row => tbody.appendChild(row));
        
        // Update row numbers
        rows.forEach((row, index) => {
            row.cells[0].textContent = index + 1;
        });
    }

    if (descriptionModal) {
        descriptionModal.addEventListener('show.bs.modal', function(event) {
            const trigger = event.relatedTarget;
            const title = trigger.getAttribute('data-title') || 'Lecture Description';
            const description = trigger.getAttribute('data-description') || 'No description';

            descriptionModalTitle.textContent = title;
            descriptionModalText.textContent = description;
        });
    }
});
</script>

<?php include 'footer.php'; ?>

