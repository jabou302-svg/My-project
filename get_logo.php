<?php
// Database configuration
 $host = "localhost";
 $db_name = "crime_management_system";
 $username = "root";
 $password = "novirus123";

// Create connection
 $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
 $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Get logo path
 $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
 $stmt->execute();
 $result = $stmt->fetch(PDO::FETCH_ASSOC);

 $logoPath = '';
if ($result && !empty($result['setting_value']) && file_exists($result['setting_value'])) {
    $logoPath = $result['setting_value'];
}
?>