<?php

// Start session
session_start();

// Check if the user is logged in and is a student
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 2) {
    header("Location: index.php");
    exit();
}

// Include database connection
include 'db_connection.php';

// Enable error reporting for debugging
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    // Fetch student details
    $user_id = $_SESSION['user_id'];

    // Use JOIN to get email from Users table and check profile acceptance status
    $stmt = $conn->prepare("
        SELECT students.full_name, users.email, students.date_of_birth, students.gender, students.address, 
               students.phone_number, students.last_graduated_place, students.last_graduated_years, students.grade, 
               department.department_name, students.profile_accepted
        FROM students
        INNER JOIN users ON students.user_id = users.user_id
        LEFT JOIN department ON students.department_id = department.department_id
        WHERE students.user_id = ?
    ");

    if (!$stmt) {
        throw new Exception("SQL Error: " . $conn->error);
    }

    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($full_name, $email, $date_of_birth, $gender, $address, $phone_number, $last_graduated_place, $last_graduated_years, $grade, $department_name, $profile_accepted);
    $stmt->fetch();
    $stmt->close();

    // Handle profile acceptance
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accept_profile'])) {
        $stmt = $conn->prepare("UPDATE students SET profile_accepted = 1 WHERE user_id = ?");
        if (!$stmt) {
            throw new Exception("SQL Error: " . $conn->error);
        }
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $stmt->close();

        // Update profile acceptance status
        $profile_accepted = 1;
        
        // Redirect to prevent form resubmission
        header("Location: view_profile.php");
        exit();
    }

} catch (Exception $e) {
    // Handle errors gracefully
    die("Error fetching profile details: " . $e->getMessage());
}

// Include header and navbar with error checking
if (file_exists('header.php')) {
    include 'header.php';
} else {
    echo "<!-- header.php not found -->";
}

if (file_exists('navbar.php')) {
    include 'navbar.php';
} else {
    echo "<!-- navbar.php not found -->";
} 

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Student Profile - Academic Information System</title>
    <!-- Font Awesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body>

<style>
    * {
        box-sizing: border-box;
        margin: 0;
        padding: 0;
    }

    :root {
        --primary: #2563eb;
        --primary-light: #3b82f6;
        --primary-dark: #1e40af;
        --secondary: #64748b;
        --success: #10b981;
        --warning: #f59e0b;
        --danger: #ef4444;
        --info: #06b6d4;
        --purple: #7c3aed;
        --gray-50: #f8fafc;
        --gray-100: #f1f5f9;
        --gray-200: #e2e8f0;
        --gray-300: #cbd5e1;
        --gray-400: #94a3b8;
        --gray-500: #64748b;
        --gray-600: #475569;
        --gray-700: #334155;
        --gray-800: #1e293b;
        --gray-900: #0f172a;
        --white: #ffffff;
        --border: #e2e8f0;
        --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
        --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
        --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
    }

    body {
        font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', 'Roboto', 'Oxygen', 'Ubuntu', 'Cantarell', sans-serif;
        background: linear-gradient(135deg, #f5f7fa 0%, #e8ecf1 100%);
        min-height: 100vh;
        color: var(--gray-900);
        line-height: 1.6;
    }

    .profile-container {
        max-width: 1200px;
        margin: 0 auto;
        padding: 40px 30px;
        min-height: calc(100vh - 200px);
    }

    /* Header Section */
    .profile-header {
        background: linear-gradient(135deg, var(--purple) 0%, var(--primary) 100%);
        border-radius: 20px;
        padding: 48px 40px;
        margin-bottom: 32px;
        box-shadow: var(--shadow-xl);
        color: var(--white);
        position: relative;
        overflow: hidden;
        animation: fadeInDown 0.6s ease-out;
    }

    .profile-header::before {
        content: '';
        position: absolute;
        top: -50%;
        right: -50%;
        width: 200%;
        height: 200%;
        background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
        animation: pulse 15s ease-in-out infinite;
    }

    @keyframes pulse {
        0%, 100% { transform: scale(1); opacity: 0.5; }
        50% { transform: scale(1.1); opacity: 0.3; }
    }

    @keyframes fadeInDown {
        from {
            opacity: 0;
            transform: translateY(-20px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .profile-header-content {
        position: relative;
        z-index: 1;
        display: flex;
        align-items: center;
        gap: 24px;
        flex-wrap: wrap;
    }

    .profile-avatar {
        width: 120px;
        height: 120px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.2);
        backdrop-filter: blur(10px);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 48px;
        border: 4px solid rgba(255, 255, 255, 0.3);
        flex-shrink: 0;
        box-shadow: var(--shadow-lg);
    }

    .profile-header-info {
        flex: 1;
        min-width: 250px;
    }

    .profile-header h1 {
        font-size: 2.5rem;
        font-weight: 800;
        margin-bottom: 8px;
        letter-spacing: -0.025em;
        text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    .profile-header .subtitle {
        font-size: 1.125rem;
        opacity: 0.95;
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }

    .profile-header .subtitle i {
        font-size: 1rem;
    }

    /* Status Badge */
    .status-badge {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 8px 16px;
        border-radius: 50px;
        font-size: 0.875rem;
        font-weight: 600;
        background: rgba(255, 255, 255, 0.2);
        backdrop-filter: blur(10px);
        margin-top: 12px;
        border: 1px solid rgba(255, 255, 255, 0.3);
    }

    .status-badge.accepted {
        background: rgba(16, 185, 129, 0.2);
        border-color: rgba(16, 185, 129, 0.4);
    }

    .status-badge.pending {
        background: rgba(245, 158, 11, 0.2);
        border-color: rgba(245, 158, 11, 0.4);
    }

    /* Cards Grid */
    .profile-cards-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(350px, 1fr));
        gap: 24px;
        margin-bottom: 32px;
    }

    .profile-card {
        background: var(--white);
        border-radius: 16px;
        padding: 32px;
        box-shadow: var(--shadow-md);
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        border: 1px solid var(--border);
        animation: fadeInUp 0.6s ease-out backwards;
        position: relative;
        overflow: hidden;
    }

    .profile-card::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        height: 4px;
        background: linear-gradient(90deg, var(--purple) 0%, var(--primary) 100%);
    }

    @keyframes fadeInUp {
        from {
            opacity: 0;
            transform: translateY(20px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .profile-card:nth-child(1) { animation-delay: 0.1s; }
    .profile-card:nth-child(2) { animation-delay: 0.2s; }
    .profile-card:nth-child(3) { animation-delay: 0.3s; }

    .profile-card:hover {
        transform: translateY(-4px);
        box-shadow: var(--shadow-xl);
    }

    .card-header {
        display: flex;
        align-items: center;
        gap: 16px;
        margin-bottom: 24px;
        padding-bottom: 16px;
        border-bottom: 2px solid var(--gray-100);
    }

    .card-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 20px;
        color: var(--white);
        background: linear-gradient(135deg, var(--purple) 0%, var(--primary) 100%);
        flex-shrink: 0;
        box-shadow: var(--shadow-md);
    }

    .card-header h2 {
        font-size: 1.5rem;
        font-weight: 700;
        color: var(--gray-900);
        margin: 0;
        letter-spacing: -0.025em;
    }

    /* Data Fields */
    .data-field {
        display: flex;
        flex-direction: column;
        margin-bottom: 20px;
        padding: 16px;
        background: var(--gray-50);
        border-radius: 12px;
        transition: all 0.2s ease;
        border-left: 3px solid transparent;
    }

    .data-field:hover {
        background: var(--gray-100);
        border-left-color: var(--primary);
        transform: translateX(4px);
    }

    .data-field:last-child {
        margin-bottom: 0;
    }

    .data-label {
        font-size: 0.75rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--gray-500);
        margin-bottom: 6px;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    .data-label i {
        font-size: 0.875rem;
        color: var(--primary);
    }

    .data-value {
        font-size: 1rem;
        font-weight: 500;
        color: var(--gray-900);
        word-break: break-word;
    }

    .data-value.empty {
        color: var(--gray-400);
        font-style: italic;
    }

    /* Action Section */
    .action-section {
        background: var(--white);
        border-radius: 16px;
        padding: 32px;
        box-shadow: var(--shadow-md);
        margin-bottom: 32px;
        text-align: center;
        animation: fadeInUp 0.6s ease-out 0.4s backwards;
    }

    .alert {
        padding: 20px 24px;
        border-radius: 12px;
        margin-bottom: 24px;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 12px;
        font-weight: 500;
        animation: slideIn 0.4s ease-out;
    }

    @keyframes slideIn {
        from {
            opacity: 0;
            transform: translateY(-10px);
        }
        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .alert-success {
        background: linear-gradient(135deg, #d1fae5 0%, #a7f3d0 100%);
        color: #065f46;
        border: 2px solid var(--success);
    }

    .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        padding: 14px 28px;
        font-size: 1rem;
        font-weight: 600;
        border: none;
        border-radius: 12px;
        cursor: pointer;
        transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        text-decoration: none;
        line-height: 1.5;
        box-shadow: var(--shadow-md);
    }

    .btn-primary {
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-light) 100%);
        color: var(--white);
    }

    .btn-primary:hover {
        background: linear-gradient(135deg, var(--primary-dark) 0%, var(--primary) 100%);
        transform: translateY(-2px);
        box-shadow: var(--shadow-lg);
    }

    .btn-primary:active {
        transform: translateY(0);
    }

    .btn-success {
        background: linear-gradient(135deg, var(--success) 0%, #059669 100%);
        color: var(--white);
    }

    .btn-success:hover {
        background: linear-gradient(135deg, #059669 0%, #047857 100%);
        transform: translateY(-2px);
        box-shadow: var(--shadow-lg);
    }

    .btn-success:active {
        transform: translateY(0);
    }

    .btn-group {
        display: flex;
        gap: 16px;
        justify-content: center;
        flex-wrap: wrap;
    }

    /* Responsive Design */
    @media (max-width: 1024px) {
        .profile-container {
            padding: 30px 20px;
        }

        .profile-cards-grid {
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
        }
    }

    @media (max-width: 768px) {
        .profile-container {
            padding: 20px 15px;
        }

        .profile-header {
            padding: 32px 24px;
        }

        .profile-header-content {
            flex-direction: column;
            text-align: center;
        }

        .profile-avatar {
            width: 100px;
            height: 100px;
            font-size: 40px;
        }

        .profile-header h1 {
            font-size: 1.875rem;
        }

        .profile-header .subtitle {
            font-size: 0.9375rem;
            justify-content: center;
        }

        .profile-cards-grid {
            grid-template-columns: 1fr;
            gap: 16px;
        }

        .profile-card {
            padding: 24px;
        }

        .card-header h2 {
            font-size: 1.25rem;
        }

        .action-section {
            padding: 24px 20px;
        }

        .btn-group {
            flex-direction: column;
            width: 100%;
        }

        .btn {
            width: 100%;
        }
    }

    @media (max-width: 480px) {
        .profile-header h1 {
            font-size: 1.5rem;
        }

        .profile-avatar {
            width: 80px;
            height: 80px;
            font-size: 32px;
        }

        .card-header {
            flex-direction: column;
            align-items: flex-start;
        }

        .data-field {
            padding: 12px;
        }

        .data-value {
            font-size: 0.9375rem;
        }
    }

    @media (min-width: 1400px) {
        .profile-container {
            padding: 50px 40px;
        }
    }

    /* Print Styles */
    @media print {
        body {
            background: white;
        }

        .profile-header {
            background: linear-gradient(135deg, var(--purple) 0%, var(--primary) 100%);
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .btn-group {
            display: none;
        }

        .profile-card {
            break-inside: avoid;
            page-break-inside: avoid;
        }
    }
</style>

<div class="profile-container">
    <!-- Profile Header -->
    <div class="profile-header">
        <div class="profile-header-content">
            <div class="profile-avatar">
                <i class="fas fa-user-graduate"></i>
            </div>
            <div class="profile-header-info">
                <h1><?php echo htmlspecialchars($full_name ?? 'Student'); ?></h1>
                <div class="subtitle">
                    <span><i class="fas fa-envelope"></i> <?php echo htmlspecialchars($email ?? 'N/A'); ?></span>
                    <?php if (!empty($department_name)): ?>
                        <span><i class="fas fa-building"></i> <?php echo htmlspecialchars($department_name); ?></span>
                    <?php endif; ?>
                </div>
                <div class="status-badge <?php echo $profile_accepted ? 'accepted' : 'pending'; ?>">
                    <i class="fas fa-<?php echo $profile_accepted ? 'check-circle' : 'clock'; ?>"></i>
                    <span><?php echo $profile_accepted ? 'Profile Accepted' : 'Profile Pending'; ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Profile Cards Grid -->
    <div class="profile-cards-grid">
        <!-- Personal Details Card -->
        <div class="profile-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-user"></i>
                </div>
                <h2>Personal Information</h2>
            </div>
            
            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-id-card"></i>
                    Full Name
                </div>
                <div class="data-value"><?php echo htmlspecialchars($full_name ?? 'N/A'); ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-calendar-alt"></i>
                    Date of Birth
                </div>
                <div class="data-value"><?php echo !empty($date_of_birth) ? htmlspecialchars($date_of_birth) : '<span class="empty">Not provided</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-venus-mars"></i>
                    Gender
                </div>
                <div class="data-value"><?php echo !empty($gender) ? htmlspecialchars($gender) : '<span class="empty">Not provided</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-map-marker-alt"></i>
                    Address
                </div>
                <div class="data-value"><?php echo !empty($address) ? htmlspecialchars($address) : '<span class="empty">Not provided</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-phone"></i>
                    Phone Number
                </div>
                <div class="data-value"><?php echo !empty($phone_number) ? htmlspecialchars($phone_number) : '<span class="empty">Not provided</span>'; ?></div>
            </div>
        </div>

        <!-- Academic Details Card -->
        <div class="profile-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-graduation-cap"></i>
                </div>
                <h2>Academic Information</h2>
            </div>
            
            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-university"></i>
                    Department
                </div>
                <div class="data-value"><?php echo !empty($department_name) ? htmlspecialchars($department_name) : '<span class="empty">Not assigned</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-star"></i>
                    Grade
                </div>
                <div class="data-value"><?php echo !empty($grade) ? htmlspecialchars($grade) : '<span class="empty">Not available</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-school"></i>
                    Last Graduated Place
                </div>
                <div class="data-value"><?php echo !empty($last_graduated_place) ? htmlspecialchars($last_graduated_place) : '<span class="empty">Not provided</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-calendar-check"></i>
                    Graduation Year
                </div>
                <div class="data-value"><?php echo !empty($last_graduated_years) ? htmlspecialchars($last_graduated_years) : '<span class="empty">Not provided</span>'; ?></div>
            </div>
        </div>

        <!-- Contact Information Card -->
        <div class="profile-card">
            <div class="card-header">
                <div class="card-icon">
                    <i class="fas fa-address-book"></i>
                </div>
                <h2>Contact Details</h2>
            </div>
            
            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-envelope"></i>
                    Email Address
                </div>
                <div class="data-value"><?php echo htmlspecialchars($email ?? 'N/A'); ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-phone-alt"></i>
                    Phone Number
                </div>
                <div class="data-value"><?php echo !empty($phone_number) ? htmlspecialchars($phone_number) : '<span class="empty">Not provided</span>'; ?></div>
            </div>

            <div class="data-field">
                <div class="data-label">
                    <i class="fas fa-map-marked-alt"></i>
                    Physical Address
                </div>
                <div class="data-value"><?php echo !empty($address) ? htmlspecialchars($address) : '<span class="empty">Not provided</span>'; ?></div>
            </div>
        </div>
    </div>

    <!-- Action Section -->
    <div class="action-section">
        <?php if ($profile_accepted): ?>
            <div class="alert alert-success">
                <i class="fas fa-check-circle"></i>
                <span>Your profile has been accepted and verified by the administration.</span>
            </div>
        <?php else: ?>
            <form method="POST" style="display: inline-block;">
                <button type="submit" name="accept_profile" class="btn btn-success">
                    <i class="fas fa-check"></i>
                    Accept Profile
                </button>
            </form>
        <?php endif; ?>

        <div class="btn-group" style="margin-top: 24px;">
            <a href="student_dashboard.php" class="btn btn-primary">
                <i class="fas fa-arrow-left"></i>
                Back to Dashboard
            </a>
        </div>
    </div>
</div>

<?php 
if (file_exists('footer.php')) {
    include 'footer.php';
} else {
    echo "<!-- footer.php not found -->";
}
?>

</body>
</html>

