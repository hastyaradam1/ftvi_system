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

// Fetch the admin's name using the logged-in user ID
$admin_name = "Admin"; // Default fallback
$user_id = $_SESSION['user_id'];

include 'header.php';
include 'navbar.php'; 
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Administrative Dashboard</title>
    
    <!-- Font Awesome for Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Google Fonts - Professional -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">
    
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', 'Roboto', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            background: #f5f7fa;
            min-height: 100vh;
            color: #1a202c;
            padding: 0;
            line-height: 1.6;
        }

        .dashboard-wrapper {
            max-width: 1600px;
            margin: 0 auto;
            padding: 40px 30px;
        }

        .welcome-header {
            border-bottom: 2px solid #e2e8f0;
            padding-bottom: 25px;
            margin-bottom: 40px;
        }

        .welcome-header h1 {
            font-size: 2rem;
            font-weight: 600;
            color: #1a202c;
            margin-bottom: 8px;
            letter-spacing: -0.02em;
        }

        .welcome-header .subtitle {
            font-size: 0.95rem;
            color: #64748b;
            font-weight: 400;
        }

        .dashboard-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
            gap: 20px;
            margin-top: 30px;
        }

        .dashboard-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 24px;
            transition: all 0.2s ease;
            cursor: pointer;
            position: relative;
            display: flex;
            flex-direction: column;
        }

        .dashboard-card:hover {
            border-color: #cbd5e1;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
            transform: translateY(-2px);
        }

        .card-header {
            display: flex;
            align-items: center;
            margin-bottom: 16px;
            gap: 12px;
        }

        .card-icon {
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            color: #475569;
            background: #f1f5f9;
            border-radius: 4px;
            flex-shrink: 0;
        }

        .card-title {
            font-size: 1.125rem;
            font-weight: 600;
            color: #1e293b;
            margin: 0;
            letter-spacing: -0.01em;
        }

        .card-text {
            font-size: 0.875rem;
            color: #64748b;
            line-height: 1.5;
            margin-bottom: 20px;
            flex-grow: 1;
        }

        .card-button {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 10px 16px;
            background: #1e293b;
            color: #ffffff;
            text-decoration: none;
            border-radius: 4px;
            font-weight: 500;
            font-size: 0.875rem;
            transition: background 0.2s ease;
            border: none;
            width: fit-content;
        }

        .card-button:hover {
            background: #334155;
            color: #ffffff;
        }

        .card-button i {
            font-size: 0.75rem;
        }


        /* Subtle icon color variations */
        .card-icon.icon-users { background: #eff6ff; color: #3b82f6; }
        .card-icon.icon-students { background: #f0fdf4; color: #22c55e; }
        .card-icon.icon-documents { background: #fef3c7; color: #f59e0b; }
        .card-icon.icon-attendance { background: #f3e8ff; color: #a855f7; }
        .card-icon.icon-reports { background: #e0f2fe; color: #06b6d4; }
        .card-icon.icon-groups { background: #fce7f3; color: #ec4899; }
        .card-icon.icon-teachers { background: #f0f9ff; color: #0ea5e9; }
        .card-icon.icon-violation { background: #fee2e2; color: #ef4444; }
        .card-icon.icon-department { background: #f1f5f9; color: #64748b; }
        .card-icon.icon-edit { background: #fef3c7; color: #d97706; }
        .card-icon.icon-stage { background: #e0e7ff; color: #6366f1; }
        .card-icon.icon-trophy { background: #fef9c3; color: #ca8a04; }

        /* Responsive Design */
        @media (max-width: 1024px) {
            .dashboard-grid {
                grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            }
        }

        @media (max-width: 768px) {
            .dashboard-wrapper {
                padding: 30px 20px;
            }

            .welcome-header h1 {
                font-size: 1.75rem;
            }

            .dashboard-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }

            .dashboard-card {
                padding: 20px;
            }
        }

        /* Section divider */
        .section-divider {
            height: 1px;
            background: #e2e8f0;
            margin: 40px 0;
            border: none;
        }

        /* Utility classes */
        .text-muted {
            color: #64748b;
        }

        .mt-4 {
            margin-top: 24px;
        }
    </style>
</head>
<body>
    <div class="dashboard-wrapper">
        <div class="welcome-header">
            <h1>Administrative Dashboard</h1>
            <p class="subtitle">System Control Panel | <?php echo htmlspecialchars($admin_name); ?></p>
        </div>

        <div class="dashboard-grid">
            <!-- Manage Users Card -->
            <div class="dashboard-card" data-href="manage_users.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-users">
                        <i class="fas fa-users-cog"></i>
                    </div>
                    <h5 class="card-title">Manage Users</h5>
                </div>
                <p class="card-text">Add, edit, or remove users from the system.</p>
                <a href="manage_users.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Board Grades Card -->
            <div class="dashboard-card" data-href="board_grades.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-reports">
                        <i class="fas fa-table"></i>
                    </div>
                    <h5 class="card-title">Board Grades</h5>
                </div>
                <p class="card-text">View board grades, ECTS, and statistics for all departments.</p>
                <a href="board_grades.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Conditioned Pass Card -->
            <div class="dashboard-card" data-href="conditioned_pass.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-reports">
                        <i class="fas fa-file-medical-alt"></i>
                    </div>
                    <h5 class="card-title">Conditioned Pass</h5>
                </div>
                <p class="card-text">Manage and review conditioned pass cases and reports.</p>
                <a href="conditioned_pass.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Passing Rates Report Card -->
            <div class="dashboard-card" data-href="passing_rates_report.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-reports">
                        <i class="fas fa-chart-pie"></i>
                    </div>
                    <h5 class="card-title">Passing Rates Report</h5>
                </div>
                <p class="card-text">Overview of passing rates across courses and stages.</p>
                <a href="passing_rates_report.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Passing Rates by Department Card -->
            <div class="dashboard-card" data-href="passing_rates_report_by_department.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-department">
                        <i class="fas fa-building"></i>
                    </div>
                    <h5 class="card-title">Passing Rates by Department</h5>
                </div>
                <p class="card-text">Compare passing rates between departments and stages.</p>
                <a href="passing_rates_report_by_department.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Passed All 4 Semesters Card -->
            <div class="dashboard-card" data-href="passed_students_all_semesters.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-trophy">
                        <i class="fas fa-trophy"></i>
                    </div>
                    <h5 class="card-title">Passed All 4 Semesters</h5>
                </div>
                <p class="card-text">View and export reports for students who passed all semesters (Internal & Ministry lists).</p>
                <a href="passed_students_all_semesters.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

             <!-- Manage Students Card -->
             <div class="dashboard-card" data-href="manage_students.php" onclick="window.location.href=this.getAttribute('data-href')">
                 <div class="card-header">
                     <div class="card-icon icon-students">
                         <i class="fas fa-user-graduate"></i>
                     </div>
                     <h5 class="card-title">Manage Students</h5>
                 </div>
                 <p class="card-text">View and manage student records.</p>
                 <a href="manage_students.php" class="card-button" onclick="event.stopPropagation()">
                     Access <i class="fas fa-chevron-right"></i>
                 </a>
             </div>

             <!-- Update Student Stage Card -->
             <div class="dashboard-card" data-href="update_stage.php" onclick="window.location.href=this.getAttribute('data-href')">
                 <div class="card-header">
                     <div class="card-icon icon-stage">
                         <i class="fas fa-graduation-cap"></i>
                     </div>
                     <h5 class="card-title">Update Student Stage</h5>
                 </div>
                 <p class="card-text">Update student stages by department and filter by current stage.</p>
                 <a href="update_stage.php" class="card-button" onclick="event.stopPropagation()">
                     Access <i class="fas fa-chevron-right"></i>
                 </a>
             </div>

             <!-- Manage Department Heads Card -->
             <div class="dashboard-card" data-href="manage_department_heads.php" onclick="window.location.href=this.getAttribute('data-href')">
                 <div class="card-header">
                     <div class="card-icon icon-department">
                         <i class="fas fa-user-tie"></i>
                     </div>
                     <h5 class="card-title">Manage Department Heads</h5>
                 </div>
                 <p class="card-text">View and manage department head assignments.</p>
                 <a href="manage_department_heads.php" class="card-button" onclick="event.stopPropagation()">
                     Access <i class="fas fa-chevron-right"></i>
                 </a>
             </div>

            <!-- Manage Documents Card -->
            <div class="dashboard-card" data-href="manage_documents.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-documents">
                        <i class="fas fa-file-alt"></i>
                    </div>
                    <h5 class="card-title">Manage Documents</h5>
                </div>
                <p class="card-text">Review and manage student document uploads.</p>
                <a href="manage_documents.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Manage Notifications Card -->
            <div class="dashboard-card" data-href="manage_notifications.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-reports">
                        <i class="fas fa-bell"></i>
                    </div>
                    <h5 class="card-title">Manage Notifications</h5>
                </div>
                <p class="card-text">Create and manage system notifications.</p>
                <a href="manage_notifications.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Attendance Report Card -->
            <div class="dashboard-card" data-href="attendance_report.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-attendance">
                        <i class="fas fa-clipboard-check"></i>
                    </div>
                    <h5 class="card-title">Attendance Report</h5>
                </div>
                <p class="card-text">Review and manage attendance reports.</p>
                <a href="attendance_report.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- AVG Attendance Report Card -->
            <div class="dashboard-card" data-href="average_attendance_report.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-reports">
                        <i class="fas fa-chart-line"></i>
                    </div>
                    <h5 class="card-title">AVG Attendance Report</h5>
                </div>
                <p class="card-text">Review and manage attendance reports in average.</p>
                <a href="average_attendance_report.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Daily Attendance Report Card -->
            <div class="dashboard-card" data-href="daily_attendance_report.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-attendance">
                        <i class="fas fa-calendar-day"></i>
                    </div>
                    <h5 class="card-title">Daily Attendance Report</h5>
                </div>
                <p class="card-text">Review and manage daily attendance reports.</p>
                <a href="daily_attendance_report.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Take Attendance Card -->
            <div class="dashboard-card" data-href="admin_take_attendance.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-attendance">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h5 class="card-title">Take Attendance</h5>
                </div>
                <p class="card-text">Take Attendance for all the courses.</p>
                <a href="admin_take_attendance.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Theoretical Groups Card -->
            <div class="dashboard-card" data-href="theory_group.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-groups">
                        <i class="fas fa-book-reader"></i>
                    </div>
                    <h5 class="card-title">Theoretical Groups</h5>
                </div>
                <p class="card-text">Separate Theoretical Groups.</p>
                <a href="theory_group.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Practical Groups Card -->
            <div class="dashboard-card" data-href="practice_group.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-groups">
                        <i class="fas fa-flask"></i>
                    </div>
                    <h5 class="card-title">Practical Groups</h5>
                </div>
                <p class="card-text">Separate Practical Groups.</p>
                <a href="practice_group.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Teachers Attendance Card -->
            <div class="dashboard-card" data-href="teacher_attendance.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-teachers">
                        <i class="fas fa-chalkboard-teacher"></i>
                    </div>
                    <h5 class="card-title">Teachers Attendance</h5>
                </div>
                <p class="card-text">Check teachers attendance.</p>
                <a href="teacher_attendance.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Attendance Violation Report Card -->
            <div class="dashboard-card" data-href="attendance_violation_report.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-violation">
                        <i class="fas fa-exclamation-triangle"></i>
                    </div>
                    <h5 class="card-title">Attendance Violation Report</h5>
                </div>
                <p class="card-text">Get violation reports.</p>
                <a href="attendance_violation_report.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- AVR by Department Card -->
            <div class="dashboard-card" data-href="attendance_violation_by_department.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-department">
                        <i class="fas fa-building"></i>
                    </div>
                    <h5 class="card-title">AVR by Department</h5>
                </div>
                <p class="card-text">Get violation reports.</p>
                <a href="attendance_violation_by_department.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Edit Attendance Card -->
            <div class="dashboard-card" data-href="attendance_edit.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-edit">
                        <i class="fas fa-edit"></i>
                    </div>
                    <h5 class="card-title">Edit Attendance</h5>
                </div>
                <p class="card-text">Modify attendance records.</p>
                <a href="attendance_edit.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>
            
            <!-- Uploaded Lectures Card -->
            <div class="dashboard-card" data-href="view_uploaded_lectures.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-teachers">
                        <i class="fas fa-chalkboard-teacher"></i>
                    </div>
                    <h5 class="card-title">Uploaded Lectures</h5>
                </div>
                <p class="card-text">Browse lectures uploaded by instructors and see who uploaded each file.</p>
                <a href="view_uploaded_lectures.php" class="card-button" onclick="event.stopPropagation()">
                    Visit <i class="fas fa-chevron-right"></i>
                </a>
            </div>
            <!-- Transcript Generator Card -->
            <div class="dashboard-card" data-href="transcript_generator.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-documents">
                        <i class="fas fa-file-signature"></i>
                    </div>
                    <h5 class="card-title">Transcript Generator</h5>
                </div>
                <p class="card-text">Generate official student transcripts and PDF certificates.</p>
                <a href="transcript_generator.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>

            <!-- Certificate Requests Card -->
            <div class="dashboard-card" data-href="registrant_certificate_requests.php" onclick="window.location.href=this.getAttribute('data-href')">
                <div class="card-header">
                    <div class="card-icon icon-documents" style="background: rgba(2, 132, 199, 0.1); color: #0284c7;">
                        <i class="fas fa-graduation-cap"></i>
                    </div>
                    <h5 class="card-title">Certificate Requests</h5>
                </div>
                <p class="card-text">Review and manage student certificate requests, status, and notes.</p>
                <a href="registrant_certificate_requests.php" class="card-button" onclick="event.stopPropagation()">
                    Access <i class="fas fa-chevron-right"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <?php include 'footer.php'; ?>
</body>
</html>
