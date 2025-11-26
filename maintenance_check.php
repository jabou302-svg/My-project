<?php
// Enhanced Maintenance check - include this file at the top of all pages (after session start)

// Skip maintenance check for these pages
$skip_maintenance_check = [
    'index.php',
    'login.php', 
    'logout.php',
    'maintenance.php',
    'maintenance-offline.php'
];

$current_page = basename($_SERVER['PHP_SELF']);

// Don't run maintenance check on excluded pages
if (in_array($current_page, $skip_maintenance_check)) {
    return;
}

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";
$conn = null;

$maintenance_mode = false;
$is_allowed = false;

try {
    $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Check if maintenance mode is enabled
    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
    $stmt->execute();
    $maintenance_mode = $stmt->fetchColumn();
    
    if ($maintenance_mode && $maintenance_mode == '1') {
        // Get allowed IPs
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'allowed_ips'");
        $stmt->execute();
        $allowed_ips = $stmt->fetchColumn();
        $allowed_ips_array = $allowed_ips ? array_map('trim', explode(',', $allowed_ips)) : [];
        
        // Get current user's IP with enhanced detection
        $user_ip = getClientIP();
        
        // Check if user is allowed (admin or whitelisted IP)
        $is_allowed = false;
        
        // Check if user is logged in as admin
        if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
            $is_allowed = true;
        }
        
        // Check if user's IP is in allowed list
        if (in_array($user_ip, $allowed_ips_array)) {
            $is_allowed = true;
        }
        
        // If user is not allowed, redirect to maintenance page
        if (!$is_allowed) {
            // Prevent redirect loop
            if ($current_page !== 'maintenance.php' && $current_page !== 'maintenance-offline.php') {
                header("Location: maintenance.php");
                exit();
            }
        }
    }
    
} catch(PDOException $e) {
    // If DB connection fails, log error and assume maintenance mode for safety
    error_log("Maintenance check error: " . $e->getMessage());
    
    // Create a simple offline maintenance page if database is completely down
    if (!file_exists('maintenance-offline.php')) {
        // Create emergency offline page
        file_put_contents('maintenance-offline.php', 
            '<?php 
            http_response_code(503);
            header("Retry-After: 3600"); // Retry after 1 hour
            ?>
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>System Offline - Crime Management System</title>
                <style>
                    body { 
                        font-family: Arial, sans-serif; 
                        text-align: center; 
                        padding: 50px; 
                        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
                        color: white;
                        min-height: 100vh;
                        display: flex;
                        flex-direction: column;
                        justify-content: center;
                        align-items: center;
                    }
                    .container {
                        background: rgba(255,255,255,0.1);
                        padding: 40px;
                        border-radius: 15px;
                        backdrop-filter: blur(10px);
                        max-width: 500px;
                    }
                    h1 { margin-bottom: 20px; }
                    p { margin-bottom: 10px; }
                    .icon { 
                        font-size: 4rem; 
                        margin-bottom: 20px;
                    }
                </style>
            </head>
            <body>
                <div class="container">
                    <div class="icon">🔧</div>
                    <h1>System Temporarily Unavailable</h1>
                    <p>Our system is currently undergoing maintenance or experiencing technical difficulties.</p>
                    <p>Please try again later. We apologize for any inconvenience.</p>
                    <p><small>Database connection unavailable - Emergency Maintenance Mode</small></p>
                </div>
            </body>
            </html>'
        );
    }
    
    // If we can\'t check maintenance status, assume maintenance mode for safety
    if ($current_page !== 'maintenance-offline.php') {
        header("Location: maintenance-offline.php");
        exit();
    }
}

/**
 * Enhanced client IP address detection
 */
function getClientIP() {
    $ip_keys = [
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'REMOTE_ADDR'
    ];
    
    foreach ($ip_keys as $key) {
        if (array_key_exists($key, $_SERVER) === true) {
            foreach (explode(',', $_SERVER[$key]) as $ip) {
                $ip = trim($ip);
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                    return $ip;
                }
            }
        }
    }
    
    return $_SERVER['REMOTE_ADDR'];
}
?>