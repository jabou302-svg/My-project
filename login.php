<?php
session_start();

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";
$conn = null;

// Enhanced Maintenance mode check function
function checkMaintenanceMode() {
    global $host, $db_name, $username, $password;
    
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
            
            // Get current user's IP with proper proxy handling
            $user_ip = getClientIP();
            
            // Check if user is allowed (admin only - senior officers NOT allowed during maintenance)
            $is_allowed = false;
            
            // Check if user is logged in as admin ONLY (not senior officer)
            if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
                $is_allowed = true;
            }
            
            // Check if user's IP is in allowed list
            if (in_array($user_ip, $allowed_ips_array)) {
                $is_allowed = true;
            }
            
            // If user is not allowed, redirect to maintenance page
            if (!$is_allowed) {
                // Only redirect if not already on maintenance page and not trying to login
                $current_page = basename($_SERVER['PHP_SELF']);
                if ($current_page !== 'maintenance.php' && $current_page !== 'login.php') {
                    header("Location: maintenance.php");
                    exit();
                }
            }
        }
        
        $conn = null;
        
    } catch(PDOException $e) {
        // If DB connection fails, log error but don't break the login page
        error_log("Maintenance check error: " . $e->getMessage());
    }
}

// Function to check if maintenance mode is enabled (without redirecting)
function isMaintenanceModeEnabled() {
    global $host, $db_name, $username, $password;
    
    try {
        $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
        $stmt->execute();
        $maintenance_mode = $stmt->fetchColumn();
        
        $conn = null;
        return ($maintenance_mode && $maintenance_mode == '1');
        
    } catch(PDOException $e) {
        error_log("Maintenance mode check error: " . $e->getMessage());
        return false;
    }
}

// Enhanced IP detection function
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

// Execute maintenance mode check
checkMaintenanceMode();

// Initialize error variables
$login_error = "";
$register_error = "";
$register_success = "";
$db_error = "";
$logo_path = "";

// Rate limiting for brute force protection
function checkRateLimit($identifier, $max_attempts = 10, $time_window = 900) {
    $key = "rate_limit_" . md5($identifier);
    
    if (!isset($_SESSION[$key])) {
        $_SESSION[$key] = [
            'attempts' => 0,
            'first_attempt' => time()
        ];
    }
    
    $rate_data = $_SESSION[$key];
    
    if (time() - $rate_data['first_attempt'] > $time_window) {
        $_SESSION[$key] = [
            'attempts' => 1,
            'first_attempt' => time()
        ];
        return true;
    }
    
    if ($rate_data['attempts'] >= $max_attempts) {
        return false;
    }
    
    $_SESSION[$key]['attempts']++;
    return true;
}

// CSRF Protection
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCSRFToken($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// Input validation
function sanitizeInput($data) {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function validatePasswordStrength($password) {
    return preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,}$/', $password);
}

try {
    $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    
    // Get system logo if exists
    $logo_query = "SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'";
    $logo_stmt = $conn->prepare($logo_query);
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($logo_result && !empty($logo_result['setting_value'])) {
        $logo_path = $logo_result['setting_value'];
    }
} catch(PDOException $exception) {
    $db_error = "Database connection failed. Please try again later.";
    error_log("Database connection error: " . $exception->getMessage());
}

// Generate CSRF token
$csrf_token = generateCSRFToken();

// Handle form submissions only if database connection is successful
if ($conn && $_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $login_error = $register_error = "Security validation failed. Please try again.";
    }
    
    if (isset($_POST['login']) && empty($login_error)) {
        // Login processing
        $email = sanitizeInput($_POST['email']);
        $password = $_POST['password'];
        
        // Rate limiting check
        if (!checkRateLimit($email . $_SERVER['REMOTE_ADDR'])) {
            $login_error = "Too many login attempts. Please try again in 15 minutes.";
        } elseif (!empty($email) && !empty($password)) {
            try {
                // Check if users table has the new columns, otherwise use fallback
                $table_columns = $conn->query("SHOW COLUMNS FROM users LIKE 'login_attempts'")->fetch();
                $has_new_columns = ($table_columns !== false);
                
                if ($has_new_columns) {
                    $query = "SELECT id, full_name, password_hash, role, approval_status, is_active, login_attempts, lock_until 
                             FROM users WHERE email = :email LIMIT 1";
                } else {
                    $query = "SELECT id, full_name, password_hash, role, approval_status, is_active 
                             FROM users WHERE email = :email LIMIT 1";
                }
                
                $stmt = $conn->prepare($query);
                $stmt->bindParam(':email', $email);
                $stmt->execute();
                
                if ($stmt->rowCount() > 0) {
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    // Check if account is locked (if column exists)
                    if ($has_new_columns && $user['lock_until'] && strtotime($user['lock_until']) > time()) {
                        $login_error = "Account temporarily locked due to too many failed attempts.";
                    } else {
                        // Verify password
                        if (password_verify($password, $user['password_hash'])) {
                            // Check if maintenance mode is enabled and user is not admin
                            // SENIOR OFFICERS ARE NOT ALLOWED DURING MAINTENANCE
                            if (isMaintenanceModeEnabled() && $user['role'] !== 'admin') {
                                // Maintenance mode is on and user is not admin - redirect to maintenance page
                                $_SESSION['maintenance_redirect'] = true;
                                $_SESSION['temp_user_id'] = $user['id'];
                                $_SESSION['temp_full_name'] = $user['full_name'];
                                $_SESSION['temp_email'] = $email;
                                $_SESSION['temp_role'] = $user['role'];
                                header("Location: maintenance.php");
                                exit();
                            }
                            
                            // Successful login - reset attempt counter if column exists
                            if ($has_new_columns) {
                                $update_query = "UPDATE users SET login_attempts = 0, lock_until = NULL, last_login = NOW() WHERE id = :id";
                            } else {
                                $update_query = "UPDATE users SET last_login = NOW() WHERE id = :id";
                            }
                            
                            $update_stmt = $conn->prepare($update_query);
                            $update_stmt->bindParam(':id', $user['id']);
                            $update_stmt->execute();
                            
                            // For admin and senior officer users, skip approval status check
                            if ($user['role'] === 'admin' || $user['role'] === 'senior officer' || $user['is_active'] == 1) {
                                if ($user['role'] === 'admin' || $user['role'] === 'senior officer' || $user['approval_status'] == 'Verified') {
                                    // Regenerate session ID to prevent session fixation
                                    session_regenerate_id(true);
                                    
                                    $_SESSION['user_id'] = $user['id'];
                                    $_SESSION['full_name'] = $user['full_name'];
                                    $_SESSION['email'] = $email;
                                    $_SESSION['role'] = $user['role'];
                                    $_SESSION['login_time'] = time();
                                    $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
                                    $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'];
                                    
                                    // Redirect based on role
                                    if ($user['role'] === 'admin') {
                                        header("Location: admin_dashboard.php");
                                        exit();
                                    } elseif ($user['role'] === 'senior officer') {
                                        header("Location: senior_officer_dashboard.php");
                                        exit();
                                    } else {
                                        header("Location: officer_dashboard.php");
                                        exit();
                                    }
                                } else {
                                    $login_error = "Account pending verification. Please wait for approval.";
                                }
                            } else {
                                $login_error = "Account has been deactivated.";
                            }
                        } else {
                            // Failed login - increment attempt counter if column exists
                            if ($has_new_columns) {
                                $new_attempts = $user['login_attempts'] + 1;
                                $lock_until = null;
                                
                                if ($new_attempts >= 5) {
                                    $lock_until = date('Y-m-d H:i:s', time() + 1800);
                                }
                                
                                $update_query = "UPDATE users SET login_attempts = :attempts, lock_until = :lock_until WHERE id = :id";
                                $update_stmt = $conn->prepare($update_query);
                                $update_stmt->bindParam(':attempts', $new_attempts);
                                $update_stmt->bindParam(':lock_until', $lock_until);
                                $update_stmt->bindParam(':id', $user['id']);
                                $update_stmt->execute();
                            }
                            
                            $login_error = "Invalid email or password.";
                        }
                    }
                } else {
                    $login_error = "Invalid email or password.";
                }
            } catch (PDOException $e) {
                error_log("Login error: " . $e->getMessage());
                $login_error = "System error. Please try again later.";
            }
        } else {
            $login_error = "Please fill in all fields.";
        }
    }
    
    if (isset($_POST['register']) && empty($register_error)) {
        // Registration processing
        $full_name = sanitizeInput($_POST['full_name']);
        $email = sanitizeInput($_POST['email']);
        $phone = sanitizeInput($_POST['phone']);
        $region_id = (int)$_POST['region_id'];
        $password = $_POST['password'];
        $confirm_password = $_POST['confirm_password'];
        
        // Enhanced validation
        $required_fields = ['full_name', 'email', 'phone', 'region_id', 'password', 'confirm_password'];
        $valid = true;
        
        foreach ($required_fields as $field) {
            if (empty($_POST[$field])) {
                $register_error = "Please fill in all required fields.";
                $valid = false;
                break;
            }
        }
        
        if ($valid && $password !== $confirm_password) {
            $register_error = "Passwords do not match.";
            $valid = false;
        }
        
        if ($valid && !validatePasswordStrength($password)) {
            $register_error = "Password must be at least 8 characters long and contain uppercase, lowercase letters and numbers.";
            $valid = false;
        }
        
        if ($valid && !validateEmail($email)) {
            $register_error = "Invalid email format.";
            $valid = false;
        }
        
        if ($valid && !preg_match('/^[0-9+\-\s()]+$/', $phone)) {
            $register_error = "Invalid phone number format.";
            $valid = false;
        }
        
        // Check for duplicates
        if ($valid) {
            try {
                // Check email
                $check_email = $conn->prepare("SELECT id FROM users WHERE email = ?");
                $check_email->execute([$email]);
                if ($check_email->rowCount() > 0) {
                    $register_error = "Email already registered.";
                    $valid = false;
                }
                
                // Check phone
                if ($valid) {
                    $check_phone = $conn->prepare("SELECT id FROM users WHERE phone = ?");
                    $check_phone->execute([$phone]);
                    if ($check_phone->rowCount() > 0) {
                        $register_error = "Phone number already registered.";
                        $valid = false;
                    }
                }
                
                // Insert user
                if ($valid) {
                    $password_hash = password_hash($password, PASSWORD_DEFAULT);
                    
                    // Generate a unique badge number automatically
                    $badge_number = 'OFF' . date('Ymd') . rand(1000, 9999);
                    
                    $insert_query = "INSERT INTO users (full_name, email, phone, password_hash, role, badge_number, 
                                   officer_rank, police_station, region_id, approval_status, is_active) 
                                   VALUES (?, ?, ?, ?, 'officer', ?, NULL, NULL, ?, 'Pending', 1)";
                    
                    $stmt = $conn->prepare($insert_query);
                    if ($stmt->execute([$full_name, $email, $phone, $password_hash, $badge_number, $region_id])) {
                        $register_success = "Registration successful! Your account is pending verification.";
                        
                        // Clear form and CSRF token
                        $_POST = array();
                        unset($_SESSION['csrf_token']);
                    } else {
                        $register_error = "Registration failed. Please try again.";
                    }
                }
            } catch (PDOException $e) {
                error_log("Registration error: " . $e->getMessage());
                $register_error = "Registration failed. Please try again.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body {
            background: #1f2937;
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
            color: #fff;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .form-box {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border-radius: 15px;
            padding: 30px;
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
            border: 1px solid rgba(255, 255, 255, 0.18);
            transition: transform 0.3s ease;
            position: relative;
            margin-top: 60px;
        }

        .form-box:hover {
            transform: translateY(-5px);
        }

        .logo-container {
            position: absolute;
            top: -10px;
            left: 50%;
            transform: translateX(-50%);
            width: 70px;
            height: 70px;
            border-radius: 50%;
            overflow: hidden;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.3);
            border: 3px solid rgba(255, 255, 255, 0.3);
            background: linear-gradient(135deg, #0d4d1a 0%, #0a8c2f 50%, #0d4d1a 100%);
            display: flex;
            align-items: left;
            justify-content: left;
            z-index: 10;
        }

        .logo-image {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .logo-placeholder {
            width: 100%;
            height: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            background: linear-gradient(135deg, #0d4d1a 0%, #0a8c2f 50%, #0d4d1a 100%);
            color: white;
            text-align: center;
            padding: 10px;
        }

        .gambia-flag {
            width: 60px;
            height: 40px;
            background: linear-gradient(to bottom, 
                #ce1126 0%, #ce1126 33.33%,
                #ffffff 33.33%, #ffffff 44.44%,
                #0c1c8c 44.44%, #0c1c8c 55.55%,
                #ffffff 55.55%, #ffffff 66.66%,
                #3a7728 66.66%, #3a7728 100%);
            border-radius: 3px;
            margin-bottom: 8px;
            border: 1px solid rgba(255,255,255,0.5);
        }

        .logo-text {
            font-size: 0.8rem;
            font-weight: bold;
            text-shadow: 1px 1px 2px rgba(0,0,0,0.5);
            line-height: 1.2;
        }

        .form-title {
            text-align: center;
            margin-bottom: 25px;
            font-size: 1.8rem;
            color: #fff;
            border-bottom: 2px solid rgba(255, 255, 255, 0.3);
            padding-bottom: 10px;
            margin-top: 30px;
        }

        .form-control {
            background: rgba(255, 255, 255, 0.15);
            border: none;
            color: #fff;
            border-radius: 8px;
            padding: 12px 15px;
            transition: all 0.3s ease;
        }

        .form-control:focus {
            background: rgba(255, 255, 255, 0.25);
            box-shadow: 0 0 0 2px rgba(255, 255, 255, 0.3);
            color: #fff;
            border: none;
        }

        .form-control::placeholder {
            color: rgba(255, 255, 255, 0.7);
        }

        /* Blue region dropdown styling */
        .region-select {
            background: linear-gradient(135deg, #1a73e8 0%, #0d62d9 100%) !important;
            color: white !important;
            border: 1px solid rgba(255, 255, 255, 0.3) !important;
        }

        .region-select option {
            background: #1a73e8 !important;
            color: white !important;
            padding: 10px !important;
        }

        .region-select:focus {
            background: linear-gradient(135deg, #0d62d9 0%, #0a52c2 100%) !important;
            box-shadow: 0 0 0 2px rgba(26, 115, 232, 0.5) !important;
        }

        .btn-custom {
            background: #1a73e8;
            border: none;
            color: white;
            padding: 12px;
            border-radius: 8px;
            font-weight: 600;
            transition: background 0.3s ease;
        }

        .btn-custom:hover {
            background: #0d62d9;
            color: white;
        }

        .alert {
            border-radius: 8px;
            border: none;
        }

        .alert-success {
            background: rgba(46, 204, 113, 0.3);
            border: 1px solid rgba(46, 204, 113, 0.5);
            color: #fff;
        }

        .alert-danger {
            background: rgba(231, 76, 60, 0.3);
            border: 1px solid rgba(231, 76, 60, 0.5);
            color: #fff;
        }

        .alert-warning {
            background: rgba(241, 196, 15, 0.3);
            border: 1px solid rgba(241, 196, 15, 0.5);
            color: #fff;
        }

        .form-switch button {
            background: none;
            border: none;
            color: #8ab4f8;
            cursor: pointer;
            text-decoration: underline;
        }

        .form-switch button:hover {
            color: #aecbfa;
        }

        .admin-login-note {
            text-align: center;
            margin-top: 15px;
            font-size: 0.9rem;
            color: #aecbfa;
            font-style: italic;
        }

        .demo-credentials {
            background: rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            padding: 15px;
            margin-top: 20px;
            font-size: 0.85rem;
        }

        .demo-credentials h4 {
            margin-bottom: 10px;
            color: #8ab4f8;
        }

        /* Custom Bootstrap overrides */
        .form-label {
            color: #fff;
            font-weight: 500;
        }

        .text-muted {
            color: rgba(255, 255, 255, 0.7) !important;
        }

        a {
            color: #8ab4f8;
            text-decoration: none;
        }

        a:hover {
            color: #aecbfa;
            text-decoration: underline;
        }

        /* Password Strength Indicator */
        .password-strength {
            margin-top: 8px;
        }

        .strength-bar {
            height: 5px;
            border-radius: 3px;
            margin-bottom: 5px;
            transition: all 0.3s ease;
        }

        .strength-text {
            font-size: 0.8rem;
            font-weight: 500;
        }

        .strength-weak {
            background: linear-gradient(90deg, #dc3545 0%, #dc3545 100%);
            width: 25%;
        }

        .strength-fair {
            background: linear-gradient(90deg, #fd7e14 0%, #fd7e14 100%);
            width: 50%;
        }

        .strength-good {
            background: linear-gradient(90deg, #ffc107 0%, #ffc107 100%);
            width: 75%;
        }

        .strength-strong {
            background: linear-gradient(90deg, #20c997 0%, #20c997 100%);
            width: 100%;
        }

        .requirement-list {
            font-size: 0.75rem;
            margin-top: 5px;
        }

        .requirement-met {
            color: #20c997;
        }

        .requirement-unmet {
            color: #dc3545;
        }

        .requirement-icon {
            width: 16px;
            display: inline-block;
            text-align: center;
        }

        /* Real-time validation effects */
        .is-valid {
            border-left: 4px solid #20c997 !important;
        }

        .is-invalid {
            border-left: 4px solid #dc3545 !important;
        }

        .validation-feedback {
            font-size: 0.8rem;
            margin-top: 5px;
        }

        /* Password toggle */
        .password-toggle {
            position: absolute;
            right: 15px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: rgba(255, 255, 255, 0.7);
            cursor: pointer;
        }

        .password-input-group {
            position: relative;
        }

        .registration-note {
            background: rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            padding: 15px;
            margin-top: 20px;
            font-size: 0.85rem;
            text-align: center;
        }

        .registration-note i {
            color: #8ab4f8;
            margin-bottom: 8px;
        }

        /* Form row spacing */
        .form-row-spacing {
            margin-bottom: 1rem;
        }

        /* Maintenance Mode Banner */
        .maintenance-banner {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            color: white;
            padding: 10px 20px;
            border-radius: 8px;
            margin-bottom: 20px;
            text-align: center;
            font-weight: 500;
            box-shadow: 0 4px 12px rgba(245, 158, 11, 0.3);
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .maintenance-banner i {
            margin-right: 8px;
        }

        /* Senior Officer Access Note */
        .senior-officer-note {
            background: rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            padding: 10px;
            margin-top: 10px;
            font-size: 0.8rem;
            text-align: center;
            border-left: 4px solid #0d62d9;
        }

        /* Maintenance Warning for Senior Officers */
        .maintenance-warning {
            background: rgba(245, 158, 11, 0.2);
            border: 1px solid rgba(245, 158, 11, 0.5);
            border-radius: 8px;
            padding: 10px;
            margin-top: 10px;
            font-size: 0.8rem;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="container">
       
        <!-- Database Connection Error -->
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger text-center mx-auto mb-4" style="max-width: 500px;">
                <strong>Database Error:</strong> <?php echo htmlspecialchars($db_error); ?>
            </div>
        <?php endif; ?>
        
        <div class="row justify-content-center">
            <!-- Login Form -->
            <div class="col-md-6 col-lg-5 mb-4" id="login-form">
                <div class="form-box">
                    <!-- Logo Container -->
                    <div class="logo-container">
                        <?php if (!empty($logo_path)): ?>
                            <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="logo-image">
                        <?php else: ?>
                            <div class="logo-placeholder">
                                <div class="gambia-flag"></div>
                                <div class="logo-text">GAMBIA<br>POLICE</div>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <h4 class="form-title">System Login</h4>
                    
                    <!-- Maintenance Mode Notice for Admins Only -->
                    <?php
                    // Check if maintenance mode is active and show notice
                    try {
                        $maintenance_check_conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
                        $stmt = $maintenance_check_conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
                        $stmt->execute();
                        $maintenance_mode = $stmt->fetchColumn();
                        
                        if ($maintenance_mode && $maintenance_mode == '1') {
                            echo '<div class="maintenance-banner">
                                    <i class="bi bi-tools"></i>
                                    Maintenance Mode Active - Admin Access Only
                                  </div>';
                            echo '<div class="maintenance-warning">
                                    <i class="bi bi-exclamation-triangle me-1"></i>
                                    <strong>Note:</strong> Senior officers cannot access the system during maintenance
                                  </div>';
                        }
                        $maintenance_check_conn = null;
                    } catch(PDOException $e) {
                        // Silently fail - don't show maintenance banner if DB check fails
                    }
                    ?>
                    
                    <?php if (!empty($login_error)): ?>
                        <div class="alert alert-danger"><?php echo htmlspecialchars($login_error); ?></div>
                    <?php endif; ?>
                    
                    <form method="POST" action="" id="loginForm">
                        <input type="hidden" name="login" value="1">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <div class="mb-3">
                            <label for="login-email" class="form-label">Email</label>
                            <input type="email" class="form-control" id="login-email" name="email" 
                                   placeholder="Enter your email" required 
                                   value="<?php echo isset($_POST['email']) && !isset($_POST['register']) ? htmlspecialchars($_POST['email']) : ''; ?>"
                                   autocomplete="email">
                        </div>
                        <div class="mb-3 password-input-group">
                            <label for="login-password" class="form-label">Password</label>
                            <input type="password" class="form-control" id="login-password" name="password" 
                                   placeholder="Enter your password" required autocomplete="current-password">
                            <button type="button" class="password-toggle" onclick="togglePassword('login-password')">
                                <i class="bi bi-eye"></i>
                            </button>
                            <div class="form-text text-light">
                                <small>Passwords are case-sensitive</small>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-custom w-100" id="loginBtn">
                            <i class="bi bi-box-arrow-in-right me-2"></i>Login
                        </button>
                    </form>
                    
                    <div class="admin-login-note">
                        <small>Admin access required during maintenance mode</small>
                    </div>

                    <div class="senior-officer-note">
                        <i class="bi bi-shield-check me-1"></i>
                        <strong>Senior Officers:</strong> Use your credentials to access the senior officer dashboard
                    </div>
                    
                    <div class="form-switch text-center mt-3">
                        <p class="text-muted">Don't have an account? <button type="button" onclick="showRegisterForm()">Register here</button></p>
                    </div>
                </div>
            </div>
            
            <!-- Registration Form -->
            <div class="col-md-8 col-lg-7 mb-4" id="register-form" style="display: none;">
                <div class="form-box">
                    <!-- Logo Container -->
                    <div class="logo-container">
                        <?php if (!empty($logo_path)): ?>
                            <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="logo-image">
                        <?php else: ?>
                            <div class="logo-placeholder">
                                <div class="gambia-flag"></div>
                                <div class="logo-text">GAMBIA<br>POLICE</div>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <h2 class="form-title">Officer Registration</h2>
                    
                    <!-- Maintenance Mode Notice -->
                    <?php
                    try {
                        $maintenance_check_conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
                        $stmt = $maintenance_check_conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
                        $stmt->execute();
                        $maintenance_mode = $stmt->fetchColumn();
                        
                        if ($maintenance_mode && $maintenance_mode == '1') {
                            echo '<div class="maintenance-banner">
                                    <i class="bi bi-tools"></i>
                                    Maintenance Mode Active - New Registrations May Be Delayed
                                  </div>';
                        }
                        $maintenance_check_conn = null;
                    } catch(PDOException $e) {
                        // Silently fail
                    }
                    ?>
                    
                    <?php if (!empty($register_success)): ?>
                        <div class="alert alert-success"><?php echo htmlspecialchars($register_success); ?></div>
                    <?php endif; ?>
                    
                    <?php if (!empty($register_error)): ?>
                        <div class="alert alert-danger"><?php echo htmlspecialchars($register_error); ?></div>
                    <?php endif; ?>
                    
                    <form method="POST" action="" id="registerForm">
                        <input type="hidden" name="register" value="1">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        
                        <!-- First Row: Full Name and Email -->
                        <div class="row form-row-spacing">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="reg-fullname" class="form-label">Full Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="reg-fullname" name="full_name" 
                                           placeholder="Enter your full name" required 
                                           value="<?php echo isset($_POST['full_name']) && isset($_POST['register']) ? htmlspecialchars($_POST['full_name']) : ''; ?>"
                                           autocomplete="name">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="reg-email" class="form-label">Email <span class="text-danger">*</span></label>
                                    <input type="email" class="form-control" id="reg-email" name="email" 
                                           placeholder="Enter your email" required 
                                           value="<?php echo isset($_POST['email']) && isset($_POST['register']) ? htmlspecialchars($_POST['email']) : ''; ?>"
                                           autocomplete="email">
                                </div>
                            </div>
                        </div>
                        
                        <!-- Second Row: Phone and Region -->
                        <div class="row form-row-spacing">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="reg-phone" class="form-label">Phone Number <span class="text-danger">*</span></label>
                                    <input type="tel" class="form-control" id="reg-phone" name="phone" 
                                           placeholder="Enter your phone number" required 
                                           value="<?php echo isset($_POST['phone']) && isset($_POST['register']) ? htmlspecialchars($_POST['phone']) : ''; ?>"
                                           autocomplete="tel">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="reg-region" class="form-label">Region <span class="text-danger">*</span></label>
                                    <select class="form-control region-select" id="reg-region" name="region_id" required>
                                        <option value="">Select Region</option>
                                        <option value="1" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '1' && isset($_POST['register'])) ? 'selected' : ''; ?>>Banjul</option>
                                        <option value="2" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '2' && isset($_POST['register'])) ? 'selected' : ''; ?>>Kanifing Municipal</option>
                                        <option value="3" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '3' && isset($_POST['register'])) ? 'selected' : ''; ?>>West Coast</option>
                                        <option value="4" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '4' && isset($_POST['register'])) ? 'selected' : ''; ?>>North Bank</option>
                                        <option value="5" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '5' && isset($_POST['register'])) ? 'selected' : ''; ?>>Lower River</option>
                                        <option value="6" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '6' && isset($_POST['register'])) ? 'selected' : ''; ?>>Central River</option>
                                        <option value="7" <?php echo (isset($_POST['region_id']) && $_POST['region_id'] == '7' && isset($_POST['register'])) ? 'selected' : ''; ?>>Upper River</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Third Row: Password -->
                        <div class="row form-row-spacing">
                            <div class="col-12">
                                <div class="mb-3 password-input-group">
                                    <label for="reg-password" class="form-label">Password <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" id="reg-password" name="password" 
                                           placeholder="Create a password (min. 8 characters)" required 
                                           autocomplete="new-password">
                                    <button type="button" class="password-toggle" onclick="togglePassword('reg-password')">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    
                                    <!-- Password Strength Indicator -->
                                    <div class="password-strength">
                                        <div class="strength-bar" id="password-strength-bar"></div>
                                        <div class="strength-text" id="password-strength-text"></div>
                                        <div class="requirement-list">
                                            <div class="requirement-item">
                                                <span class="requirement-icon" id="length-icon">❌</span>
                                                <span id="length-text">At least 8 characters</span>
                                            </div>
                                            <div class="requirement-item">
                                                <span class="requirement-icon" id="lowercase-icon">❌</span>
                                                <span id="lowercase-text">One lowercase letter</span>
                                            </div>
                                            <div class="requirement-item">
                                                <span class="requirement-icon" id="uppercase-icon">❌</span>
                                                <span id="uppercase-text">One uppercase letter</span>
                                            </div>
                                            <div class="requirement-item">
                                                <span class="requirement-icon" id="number-icon">❌</span>
                                                <span id="number-text">One number</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Fourth Row: Confirm Password -->
                        <div class="row form-row-spacing">
                            <div class="col-12">
                                <div class="mb-4 password-input-group">
                                    <label for="reg-confirm-password" class="form-label">Confirm Password <span class="text-danger">*</span></label>
                                    <input type="password" class="form-control" id="reg-confirm-password" name="confirm_password" 
                                           placeholder="Confirm your password" required autocomplete="new-password">
                                    <button type="button" class="password-toggle" onclick="togglePassword('reg-confirm-password')">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <div class="validation-feedback" id="confirm-password-feedback"></div>
                                </div>
                            </div>
                        </div>
                        
                        <button type="submit" class="btn btn-custom w-100 mt-3" id="registerBtn">
                            <i class="bi bi-person-plus me-2"></i>Register Account
                        </button>
                    </form>
                    
                    <div class="form-switch text-center mt-3">
                        <p class="text-muted">Already have an account? <button type="button" onclick="showLoginForm()">Login here</button></p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap 5 JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        // Form switching functionality
        function showRegisterForm() {
            document.getElementById('login-form').style.display = 'none';
            document.getElementById('register-form').style.display = 'block';
        }

        function showLoginForm() {
            document.getElementById('register-form').style.display = 'none';
            document.getElementById('login-form').style.display = 'block';
        }

        // Password visibility toggle
        function togglePassword(inputId) {
            const input = document.getElementById(inputId);
            const icon = input.parentNode.querySelector('.password-toggle i');
            
            if (input.type === 'password') {
                input.type = 'text';
                icon.classList.remove('bi-eye');
                icon.classList.add('bi-eye-slash');
            } else {
                input.type = 'password';
                icon.classList.remove('bi-eye-slash');
                icon.classList.add('bi-eye');
            }
        }

        // Password strength checker
        function checkPasswordStrength(password) {
            let strength = 0;
            let requirements = {
                length: false,
                lowercase: false,
                uppercase: false,
                number: false
            };

            // Check length
            if (password.length >= 8) {
                strength += 1;
                requirements.length = true;
            }

            // Check lowercase
            if (/[a-z]/.test(password)) {
                strength += 1;
                requirements.lowercase = true;
            }

            // Check uppercase
            if (/[A-Z]/.test(password)) {
                strength += 1;
                requirements.uppercase = true;
            }

            // Check numbers
            if (/[0-9]/.test(password)) {
                strength += 1;
                requirements.number = true;
            }

            return { strength, requirements };
        }

        // Update password strength indicator
        function updatePasswordStrength(password) {
            const { strength, requirements } = checkPasswordStrength(password);
            const strengthBar = document.getElementById('password-strength-bar');
            const strengthText = document.getElementById('password-strength-text');
            
            // Update requirements icons
            document.getElementById('length-icon').textContent = requirements.length ? '✅' : '❌';
            document.getElementById('lowercase-icon').textContent = requirements.lowercase ? '✅' : '❌';
            document.getElementById('uppercase-icon').textContent = requirements.uppercase ? '✅' : '❌';
            document.getElementById('number-icon').textContent = requirements.number ? '✅' : '❌';
            
            // Update requirement text colors
            document.getElementById('length-text').className = requirements.length ? 'requirement-met' : 'requirement-unmet';
            document.getElementById('lowercase-text').className = requirements.lowercase ? 'requirement-met' : 'requirement-unmet';
            document.getElementById('uppercase-text').className = requirements.uppercase ? 'requirement-met' : 'requirement-unmet';
            document.getElementById('number-text').className = requirements.number ? 'requirement-met' : 'requirement-unmet';

            // Update strength bar and text
            strengthBar.className = 'strength-bar';
            if (password.length === 0) {
                strengthBar.style.width = '0%';
                strengthBar.style.backgroundColor = 'transparent';
                strengthText.textContent = '';
            } else {
                switch(strength) {
                    case 0:
                    case 1:
                        strengthBar.classList.add('strength-weak');
                        strengthText.textContent = 'Very Weak';
                        strengthText.style.color = '#dc3545';
                        break;
                    case 2:
                        strengthBar.classList.add('strength-fair');
                        strengthText.textContent = 'Fair';
                        strengthText.style.color = '#fd7e14';
                        break;
                    case 3:
                        strengthBar.classList.add('strength-good');
                        strengthText.textContent = 'Good';
                        strengthText.style.color = '#ffc107';
                        break;
                    case 4:
                        strengthBar.classList.add('strength-strong');
                        strengthText.textContent = 'Strong';
                        strengthText.style.color = '#20c997';
                        break;
                }
            }
        }

        // Confirm password validation
        function validateConfirmPassword() {
            const password = document.getElementById('reg-password').value;
            const confirmPassword = document.getElementById('reg-confirm-password').value;
            const feedback = document.getElementById('confirm-password-feedback');
            const confirmInput = document.getElementById('reg-confirm-password');
            
            if (confirmPassword.length === 0) {
                feedback.textContent = '';
                confirmInput.classList.remove('is-valid', 'is-invalid');
            } else if (password === confirmPassword) {
                feedback.textContent = 'Passwords match!';
                feedback.style.color = '#20c997';
                confirmInput.classList.add('is-valid');
                confirmInput.classList.remove('is-invalid');
            } else {
                feedback.textContent = 'Passwords do not match!';
                feedback.style.color = '#dc3545';
                confirmInput.classList.add('is-invalid');
                confirmInput.classList.remove('is-valid');
            }
        }

        // Real-time email validation
        function validateEmail(email) {
            const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return emailRegex.test(email);
        }

        function updateEmailValidation() {
            const emailInput = document.getElementById('reg-email');
            const email = emailInput.value;
            
            if (email.length === 0) {
                emailInput.classList.remove('is-valid', 'is-invalid');
            } else if (validateEmail(email)) {
                emailInput.classList.add('is-valid');
                emailInput.classList.remove('is-invalid');
            } else {
                emailInput.classList.add('is-invalid');
                emailInput.classList.remove('is-valid');
            }
        }

        // Event listeners
        document.addEventListener('DOMContentLoaded', function() {
            const passwordInput = document.getElementById('reg-password');
            const confirmPasswordInput = document.getElementById('reg-confirm-password');
            const emailInput = document.getElementById('reg-email');
            
            if (passwordInput) {
                passwordInput.addEventListener('input', function() {
                    updatePasswordStrength(this.value);
                    validateConfirmPassword();
                });
            }
            
            if (confirmPasswordInput) {
                confirmPasswordInput.addEventListener('input', validateConfirmPassword);
            }
            
            if (emailInput) {
                emailInput.addEventListener('input', updateEmailValidation);
            }
        });

        // Form submission protection
        let forms = document.querySelectorAll('form');
        forms.forEach(form => {
            form.addEventListener('submit', function(e) {
                let buttons = this.querySelectorAll('button[type="submit"]');
                buttons.forEach(btn => {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="bi bi-arrow-repeat spinner"></i> Processing...';
                });
                
                // Prevent multiple submissions
                if (this.dataset.submitted) {
                    e.preventDefault();
                    return;
                }
                this.dataset.submitted = true;
            });
        });

        // Show registration form if there are registration errors or success messages
        <?php if (isset($_POST['register']) || !empty($register_success) || !empty($register_error)): ?>
            document.addEventListener('DOMContentLoaded', function() {
                showRegisterForm();
                // Trigger validation for existing values
                const password = document.getElementById('reg-password');
                if (password && password.value) {
                    updatePasswordStrength(password.value);
                    validateConfirmPassword();
                    updateEmailValidation();
                }
            });
        <?php endif; ?>
    </script>
</body>
</html>