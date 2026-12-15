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
include 'header.php';
include 'navbar.php'; 
?>



    <div class="container mt-5">
        <h2 class="text-center mb-4">Manage Documents</h2>
        <div class="list-group">
            <a href="check_all_doc.php" class="list-group-item list-group-item-action">Check All</a>
            <a href="check_certificates.php" class="list-group-item list-group-item-action"     onclick="return false;">Check Certificates</a>
            <a href="check_wena.php" class="list-group-item list-group-item-action"             onclick="return false;">Check Wena</a>
            <a href="check_eye_test.php" class="list-group-item list-group-item-action"         onclick="return false;">Check Eye Test</a>
            <a href="check_food_form.php" class="list-group-item list-group-item-action"        onclick="return false;">Check Food Form</a>
            <a href="check_nasname_front.php" class="list-group-item list-group-item-action"    onclick="return false;">Check Nasname Front</a>
            <a href="check_nasname_back.php" class="list-group-item list-group-item-action"     onclick="return false;">Check Nasname Back</a>
            <a href="check_id_card_front.php" class="list-group-item list-group-item-action"    onclick="return false;">Check ID Card Front</a>
            <a href="check_id_card_back.php" class="list-group-item list-group-item-action"     onclick="return false;">Check ID Card Back</a>
            <a href="check_payment_receipt.php" class="list-group-item list-group-item-action"  onclick="return false;">Check Payment Receipt</a>
            <a href="check_blood_group.php" class="list-group-item list-group-item-action"      >Check Blood Group</a>
            <a href="check_passport.php" class="list-group-item list-group-item-action"         onclick="return false;">Check Passport</a>
        </div>
        <a href="admin_dashboard.php" class="btn btn-secondary mt-4">Back to Dashboard</a>
    </div>

<?php include 'footer.php'; ?>
