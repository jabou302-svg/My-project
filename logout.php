<?php
session_start();

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";

// Log logout activity if user was logged in
if (isset($_SESSION['user_id'])) {
    try {
        $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        $log_stmt = $conn->prepare(
            "INSERT INTO activity_logs (user_id, action, details) 
             VALUES (?, 'User logout', ?)"
        );
        
        $user_name = $_SESSION['full_name'] ?? 'Unknown User';
        $user_role = $_SESSION['role'] ?? 'unknown';
        $user_ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown IP';
        
        $details = "User {$user_name} (Role: {$user_role}) logged out from IP: {$user_ip}";
        $log_stmt->execute([$_SESSION['user_id'], $details]);
        
    } catch(PDOException $e) {
        // Silently fail - don't prevent logout
        error_log("Logout logging error: " . $e->getMessage());
    }
}

// Store user info for message
$user_name = $_SESSION['full_name'] ?? 'User';

// Clear all session variables
$_SESSION = array();

// Delete session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], 
        $params["domain"],
        $params["secure"], 
        $params["httponly"]
    );
}

// Destroy session
session_destroy();

// Start new session for logout message
session_start();
$_SESSION['success'] = "Goodbye, {$user_name}! You have been successfully logged out.";

// Security headers
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// Redirect to login page
header("Location: login.php");
exit();
?>