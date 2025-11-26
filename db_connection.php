<?php
// db_connection.php

class Database {
    private $host = "localhost";
    private $db_name = "crime_management_system";
    private $username = "root";
    private $password = "novirus123";
    public $conn;

    public function getConnection() {
        $this->conn = null;
        try {
            $this->conn = new PDO("mysql:host=" . $this->host . ";dbname=" . $this->db_name, $this->username, $this->password);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        } catch(PDOException $exception) {
            die("Database connection failed: " . $exception->getMessage());
        }
        return $this->conn;
    }
}

// Function to check if user is logged in and has required role
function checkAuth($required_role = null) {
    session_start();
    
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit();
    }
    
    if ($required_role && $_SESSION['role'] !== $required_role) {
        header("Location: unauthorized.php");
        exit();
    }
    
    return $_SESSION;
}

// Function to log activity
function logActivity($conn, $user_id, $action, $details = null) {
    $stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
    $stmt->execute([$user_id, $action, $details]);
}
?>