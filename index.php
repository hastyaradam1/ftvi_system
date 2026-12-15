<?php
// Error reporting settings
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Configure secure session cookie params
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

// Include database connection
include 'db_connection.php';

// Google reCAPTCHA keys
// $recaptcha_site_key = '6LeExuIrAAAAAAPHI2uibW7x8yYP-XqztGirZy4x';
// $recaptcha_secret_key = '6LeExuIrAAAAAIRR_mkStjq4VaxhL3Cdn-0UcvJV';

// Initialize error message
$error = "";

// Handle form submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    // $recaptcha_response = $_POST['g-recaptcha-response'];

    // Verify reCAPTCHA
    // $recaptcha_url = 'https://www.google.com/recaptcha/api/siteverify';
    // $recaptcha_data = [
    //     'secret' => $recaptcha_secret_key,
    //     'response' => $recaptcha_response
    // ];
    // $recaptcha_options = [
    //     'http' => [
    //         'method' => 'POST',
    //         'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
    //         'content' => http_build_query($recaptcha_data)
    //     ]
    // ];
    // $recaptcha_context = stream_context_create($recaptcha_options);
    // $recaptcha_verify = file_get_contents($recaptcha_url, false, $recaptcha_context);
    // $recaptcha_success = json_decode($recaptcha_verify)->success;

    // if ($recaptcha_success) {
        // Validate input
        if (!empty($username) && !empty($password)) {
            // Prepare SQL statement to check user credentials
            $stmt = $conn->prepare("SELECT user_id, password_hash, role_id, is_login_locked FROM users WHERE username = ?");
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $stmt->store_result();

            if ($stmt->num_rows > 0) {
                $stmt->bind_result($user_id, $password_hash, $role_id, $is_login_locked);
                $stmt->fetch();

                if ((int)$is_login_locked === 1) {
                    $error = "Your account is locked. Please contact the administrator.";
                } elseif (password_verify($password, $password_hash)) {
                    // Prevent session fixation by generating a new session ID
                    session_regenerate_id(true);

                    // Fetch the role name based on role_id
                    $role_stmt = $conn->prepare("SELECT role_name FROM roles WHERE role_id = ?");
                    $role_stmt->bind_param("i", $role_id);
                    $role_stmt->execute();
                    $role_stmt->bind_result($role_name);
                    $role_stmt->fetch();
                    $role_stmt->close();

                    // Set session variables
                    $_SESSION['user_id'] = $user_id;
                    $_SESSION['role_id'] = $role_id;

                    // Redirect based on role name
                    switch ($role_id) { // Trim to remove any leading/trailing spaces
                        case '1':
                            header("Location: admin_dashboard.php");
                            exit();
                        case '2':
                            header("Location: student_dashboard.php");
                            exit();
                        case '3':
                            header("Location: teacher_dashboard.php");
                            exit();
                        case '4':
                            header("Location: supervisor_dashboard.php");
                            exit();
                        case '5':
                            header("Location: finance_dashboard.php");
                            exit();
                        case '6':
                            header("Location: grades_admin_dashboard.php");
                            exit();
                        case '7':
                            header("Location: quality_assurance.php");
                            exit();
                        case '8':
                            header("Location: administration.php");
                            exit();
                        case '10':
                            header("Location: administration.php");
                            exit();
                        default:
                            $error = "Unexpected role configuration: " . htmlspecialchars($role_name);
                    }
                } else {
                    $error = "Invalid username or password.";
                }
            } else {
                $error = "Invalid username or password.";
            }

            $stmt->close();
        } else {
            $error = "Please fill in all fields.";
        }
    // } else {
    //     $error = "reCAPTCHA verification failed. Please try again.";
    // }
}
?>



<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- <script src="https://www.google.com/recaptcha/api.js" async defer></script> -->
    <style>
        .logo {
            display: block;
            margin: 0 auto;
            max-width: 150px;
        }
    </style>
        <link rel="icon" type="image/png" href="assets/favicon.png">

</head>
<body class="bg-light">
    <div class="container d-flex justify-content-center align-items-center vh-100">
        <div class="card shadow-sm p-4 text-center" style="width: 100%; max-width: 400px;">
            <!-- Logo -->
            <img src="https://re.ftvi.edu.iq/assets/FAM.png" alt="FAM Logo" class="logo mb-4">
            <h2 class="text-center mb-4">Login</h2>
            <?php if (!empty($error)): ?>
                <div class="alert alert-danger" role="alert">
                    <?php echo $error; ?>
                </div>
            <?php endif; ?>
            <form method="POST" action="">
                <div class="mb-3">
                    <label for="username" class="form-label">Username</label>
                    <input type="text" class="form-control" id="username" name="username" required>
                </div>
                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control" id="password" name="password" required>
                </div>
                <!-- <div class="mb-3">
                    <div class="g-recaptcha" data-sitekey="<?php echo $recaptcha_site_key; ?>"></div>
                </div> -->
                <button type="submit" class="btn btn-primary w-100">Login</button>
            </form>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
