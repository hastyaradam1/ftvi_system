<?php
$conn = new mysqli('localhost', 'root', '', 'ftvi_sys');
if ($conn->connect_error) die('Connection failed: ' . $conn->connect_error);

// Check if column already exists
$check = $conn->query("SHOW COLUMNS FROM students LIKE 'status'");
if ($check && $check->num_rows > 0) {
    echo "Column 'status' already exists.\n";
    exit();
}

$sql = "ALTER TABLE students ADD COLUMN `status` enum('active','graduated','withdrawn') NOT NULL DEFAULT 'active' AFTER `stage`";
if ($conn->query($sql)) {
    echo "Column 'status' added successfully.\n";
} else {
    echo "Error: " . $conn->error . "\n";
}

$conn->close();
