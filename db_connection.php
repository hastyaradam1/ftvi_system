<?php
$servername = "localhost"; // Database server (use localhost for XAMPP)
$username = "root";        // Your MySQL username (default is "root")
$password = "";            // Your MySQL password (default is empty)
$dbname = "ftvi_management-313834856c";     // The name of your database

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);

$conn->set_charset("utf8mb4");

// Check connection
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
