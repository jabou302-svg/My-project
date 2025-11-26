<?php
// test_maintenance.php
session_start();
require_once 'maintenance_check.php';
enforceMaintenanceMode();

echo "<h1>If you see this, maintenance mode is not active or you have access.</h1>";
echo "<p>Your role: " . (isset($_SESSION['role']) ? $_SESSION['role'] : 'Not logged in') . "</p>";
echo "<p>Your IP: " . $_SERVER['REMOTE_ADDR'] . "</p>";
?>