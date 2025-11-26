<?php
session_start();

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Strict-Transport-Security: max-age=31536000; includeSubDomains");

// Include database connection
require_once 'db_connection.php';

// Initialize database connection
$database = new Database();
$conn = $database->getConnection();

// MAINTENANCE MODE CHECK
function isMaintenanceModeEnabled($conn) {
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
        $stmt->execute();
        $maintenance_mode = $stmt->fetchColumn();
        
        return ($maintenance_mode && $maintenance_mode == '1');
        
    } catch(PDOException $e) {
        error_log("Maintenance mode check error: " . $e->getMessage());
        return false;
    }
}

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

function isUserAllowedDuringMaintenance($conn) {
    // Check if user is logged in as admin
    if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
        return true;
    }
    
    // Check if user's IP is in allowed list
    try {
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'allowed_ips'");
        $stmt->execute();
        $allowed_ips = $stmt->fetchColumn();
        $allowed_ips_array = $allowed_ips ? array_map('trim', explode(',', $allowed_ips)) : [];
        
        $user_ip = getClientIP();
        
        if (in_array($user_ip, $allowed_ips_array)) {
            return true;
        }
    } catch(PDOException $e) {
        error_log("Allowed IPs check error: " . $e->getMessage());
    }
    
    return false;
}

// Check maintenance mode and redirect if necessary
if (isMaintenanceModeEnabled($conn) && !isUserAllowedDuringMaintenance($conn)) {
    // Set temporary session variables for maintenance page
    if (isset($_SESSION['user_id'])) {
        $_SESSION['maintenance_redirect'] = true;
        $_SESSION['temp_user_id'] = $_SESSION['user_id'];
        $_SESSION['temp_full_name'] = $_SESSION['full_name'] ?? 'Officer';
        $_SESSION['temp_email'] = $_SESSION['email'] ?? '';
        $_SESSION['temp_role'] = $_SESSION['role'] ?? 'officer';
    }
    header("Location: maintenance.php");
    exit();
}

// Check if user is logged in and is officer with proper validation
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'officer') {
    header("Location: login.php");
    exit();
}

// Validate session integrity
if (!isset($_SESSION['login_time']) || !isset($_SESSION['user_agent']) || !isset($_SESSION['ip_address'])) {
    session_destroy();
    header("Location: login.php");
    exit();
}

// Check session timeout (30 minutes)
if (time() - $_SESSION['login_time'] > 1800) {
    session_destroy();
    header("Location: login.php?timeout=1");
    exit();
}

// Validate session fingerprint
if ($_SESSION['user_agent'] !== $_SERVER['HTTP_USER_AGENT'] || $_SESSION['ip_address'] !== $_SERVER['REMOTE_ADDR']) {
    session_destroy();
    header("Location: login.php?security=1");
    exit();
}

// Initialize variables
$logo_path = "";
$officer_info = [];
$crime_types = [
    'Assault', 'Burglary', 'Theft', 'Robbery', 'Sexual Assault', 
    'Homicide', 'Traffic Violation', 'Drug Offense', 'Fraud', 'Vandalism',
    'Domestic Violence', 'Kidnapping', 'Arson', 'Cybercrime', 'Other'
];

// Input validation functions
function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function validateDecimal($value) {
    return filter_var($value, FILTER_VALIDATE_FLOAT) !== false;
}

function validateDate($date) {
    $d = DateTime::createFromFormat('Y-m-d\TH:i', $date);
    return $d && $d->format('Y-m-d\TH:i') === $date;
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

$csrf_token = generateCSRFToken();

try {
    // Verify officer account is still active and verified
    $verify_officer = $conn->prepare("
        SELECT id, is_active, approval_status 
        FROM users 
        WHERE id = ? AND role = 'officer' AND is_active = 1 AND approval_status = 'Verified'
    ");
    $verify_officer->execute([$_SESSION['user_id']]);
    
    if ($verify_officer->rowCount() === 0) {
        session_destroy();
        header("Location: login.php?access=denied");
        exit();
    }
    
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Get officer's information
    $officer_stmt = $conn->prepare("
        SELECT u.*, r.name as region_name
        FROM users u
        LEFT JOIN regions r ON u.region_id = r.id
        WHERE u.id = ? AND u.role = 'officer' AND u.is_active = 1 AND u.approval_status = 'Verified'
    ");
    $officer_stmt->execute([$_SESSION['user_id']]);
    $officer_info = $officer_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if (empty($officer_info)) {
        session_destroy();
        header("Location: login.php?access=denied");
        exit();
    }

} catch(PDOException $exception) {
    error_log("Database connection failed: " . $exception->getMessage());
    die("System temporarily unavailable. Please try again later.");
}

// Handle form submissions with security validation
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Validate CSRF token for all POST requests
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: officer_crime_report.php");
        exit();
    }
    
    // Process crime report submission
    if (isset($_POST['submit_report'])) {
        // Sanitize and validate inputs
        $crime_type = sanitizeInput($_POST['crime_type']);
        $description = sanitizeInput($_POST['description']);
        $reporter_name = sanitizeInput($_POST['reporter_name']);
        $reporter_contact = sanitizeInput($_POST['reporter_contact']);
        $reporter_type = sanitizeInput($_POST['reporter_type']);
        $location = sanitizeInput($_POST['location']);
        $latitude = sanitizeInput($_POST['latitude']);
        $longitude = sanitizeInput($_POST['longitude']);
        $incident_date = sanitizeInput($_POST['incident_date']);
        $severity = sanitizeInput($_POST['severity']);
        
        // Validate required fields
        if (empty($crime_type) || empty($description) || empty($reporter_name) || 
            empty($reporter_contact) || empty($reporter_type) || empty($location) || 
            empty($incident_date) || empty($severity)) {
            $_SESSION['error'] = "All required fields must be filled out.";
        } elseif (!in_array($crime_type, $crime_types)) {
            $_SESSION['error'] = "Invalid crime type selected.";
        } elseif (!in_array($reporter_type, ['Victim', 'Witness', 'Other'])) {
            $_SESSION['error'] = "Invalid reporter type selected.";
        } elseif (!in_array($severity, ['low', 'medium', 'high'])) {
            $_SESSION['error'] = "Invalid severity level selected.";
        } elseif (!empty($latitude) && !validateDecimal($latitude)) {
            $_SESSION['error'] = "Invalid latitude value.";
        } elseif (!empty($longitude) && !validateDecimal($longitude)) {
            $_SESSION['error'] = "Invalid longitude value.";
        } elseif (!validateDate($incident_date)) {
            $_SESSION['error'] = "Invalid incident date/time format.";
        } else {
            try {
                // Generate unique report number
                $report_number = 'CR-' . date('Ymd') . '-' . rand(1000, 9999);
                
                // Insert the crime report
                $stmt = $conn->prepare("
                    INSERT INTO crime_reports (
                        report_number, created_by, crime_type, description, 
                        reporter_name, reporter_contact, reporter_type, 
                        location, latitude, longitude, incident_date, severity
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                
                $stmt->execute([
                    $report_number, 
                    $_SESSION['user_id'], 
                    $crime_type, 
                    $description, 
                    $reporter_name, 
                    $reporter_contact, 
                    $reporter_type, 
                    $location, 
                    $latitude ?: null, 
                    $longitude ?: null, 
                    $incident_date, 
                    $severity
                ]);
                
                // Log the activity using the function from db_connection.php
                logActivity($conn, $_SESSION['user_id'], 'Report created', "Crime report {$report_number} was created by officer");
                
                $_SESSION['success'] = "Crime report submitted successfully! Report Number: {$report_number}";
                header("Location: officer_dashboard.php");
                exit();
                
            } catch (PDOException $e) {
                error_log("Crime report creation error: " . $e->getMessage());
                $_SESSION['error'] = "System error. Please try again.";
            }
        }
        header("Location: officer_crime_report.php");
        exit();
    }
}

// Regenerate CSRF token after form processing
$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Crime Report - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root {
            --primary: #6366f1;
            --primary-dark: #4f46e5;
            --secondary: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --info: #06b6d4;
            --dark: #1f2937;
            --light: #f8fafc;
            --sidebar: #1e293b;
            --sidebar-hover: #334155;
        }

        body {
            background-color: #f1f5f9;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: #334155;
            overflow-x: hidden;
        }

        .sidebar {
            background: var(--sidebar);
            color: white;
            height: 100vh;
            position: fixed;
            padding: 0;
            box-shadow: 3px 0 15px rgba(0,0,0,0.1);
            transition: all 0.3s;
            z-index: 1000;
            display: flex;
            flex-direction: column;
            width: 280px;
        }

        .sidebar-header {
            padding: 20px;
            border-bottom: 1px solid #374151;
            text-align: center;
            flex-shrink: 0;
        }

        .sidebar-logo {
            max-height: 100px;
            max-width: 100px;
            margin-bottom: 10px;
            border-radius:50%;
        }

        .sidebar-content {
            flex: 1;
            overflow-y: auto;
            padding: 10px 0;
            max-height: calc(100vh - 180px);
        }

        .sidebar-content::-webkit-scrollbar {
            width: 8px;
        }

        .sidebar-content::-webkit-scrollbar-track {
            background: #1a2332;
            border-radius: 4px;
        }

        .sidebar-content::-webkit-scrollbar-thumb {
            background: var(--primary);
            border-radius: 4px;
        }

        .sidebar-content::-webkit-scrollbar-thumb:hover {
            background: var(--primary-dark);
        }

        .sidebar .nav-link {
            color: #cbd5e1;
            padding: 12px 20px;
            margin: 2px 10px;
            border-radius: 8px;
            transition: all 0.3s;
            font-weight: 500;
            display: flex;
            align-items: center;
            white-space: nowrap;
        }

        .sidebar .nav-link:hover, .sidebar .nav-link.active {
            background: var(--primary);
            color: white;
            transform: translateX(5px);
        }

        .sidebar .nav-link i {
            margin-right: 12px;
            font-size: 1.1rem;
            width: 20px;
            text-align: center;
            flex-shrink: 0;
        }

        .sidebar-footer {
            padding: 15px 20px;
            border-top: 1px solid #374151;
            flex-shrink: 0;
            background: rgba(0,0,0,0.1);
        }

        .main-content {
            margin-left: 280px;
            padding: 20px;
            transition: all 0.3s;
            min-height: 100vh;
        }

        .navbar-custom {
            background: white;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            padding: 15px 0;
            border-radius: 12px;
            margin-bottom: 20px;
        }

        .card {
            border: none;
            border-radius: 12px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-bottom: 20px;
            transition: all 0.3s;
        }

        .card:hover {
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .card-header {
            background: white;
            border-bottom: 1px solid #e2e8f0;
            padding: 15px 20px;
            font-weight: 600;
            border-radius: 12px 12px 0 0 !important;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
        }

        .btn-primary {
            background: var(--primary);
            border: none;
            padding: 10px 20px;
            border-radius: 8px;
            font-weight: 500;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
        }

        .form-label {
            font-weight: 500;
            margin-bottom: 5px;
        }

        .form-control, .form-select {
            border-radius: 8px;
            border: 1px solid #d1d5db;
            padding: 10px 15px;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 0.2rem rgba(99, 102, 241, 0.25);
        }

        .form-check-input:checked {
            background-color: var(--primary);
            border-color: var(--primary);
        }

        .severity-low {
            color: var(--secondary);
        }

        .severity-medium {
            color: var(--warning);
        }

        .severity-high {
            color: var(--danger);
        }

        .required:after {
            content: " *";
            color: var(--danger);
        }

        /* Typeahead dropdown styles */
        .typeahead-container {
            position: relative;
            display: block;
        }

        #location-suggestions {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid #dee2e6;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            background: white;
            z-index: 1060;
            display: none;
            margin-top: 2px;
            border-radius: 8px;
        }

        #location-suggestions .dropdown-item {
            padding: 10px 15px;
            border-bottom: 1px solid #f8f9fa;
            cursor: pointer;
            transition: background-color 0.2s;
            text-decoration: none;
            display: block;
            color: #333;
        }

        #location-suggestions .dropdown-item:hover, 
        #location-suggestions .dropdown-item.active {
            background-color: #6366f1;
            color: white;
        }

        #location-suggestions .dropdown-item:last-child {
            border-bottom: none;
        }

        #location-suggestions .dropdown-item strong {
            font-size: 0.95rem;
            display: block;
        }

        #location-suggestions .dropdown-item small {
            font-size: 0.8rem;
            opacity: 0.8;
        }

        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
        }

        /* Security warning for sensitive operations */
        .security-warning {
            border-left: 4px solid #dc3545;
            background: #f8d7da;
            padding: 10px 15px;
            margin: 10px 0;
            border-radius: 4px;
            font-size: 0.9rem;
        }
    </style>
</head>
<body>
    <!-- Sidebar -->
    <div class="sidebar col-md-3 col-lg-2 d-md-block">
        <div class="sidebar-header">
            <?php if (!empty($logo_path)): ?>
                <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="sidebar-logo">
            <?php else: ?>
                <div class="text-center text-white">
                    <i class="bi bi-shield-check" style="font-size: 2rem;"></i>
                    <h5 class="mt-2 mb-0">Crime Management</h5>
                    <small>Officer Dashboard</small>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="sidebar-content">
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link" href="officer_dashboard.php">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="officer_crime_report.php">
                        <i class="bi bi-file-earmark-text"></i> Crime Reports
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="my_cases.php">
                        <i class="bi bi-folder"></i> My Cases
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="evidence.php">
                        <i class="bi bi-file-earmark-arrow-up"></i> Evidence
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="reports.php">
                        <i class="bi bi-bar-chart"></i> Reports
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="profile.php">
                        <i class="bi bi-person"></i> Profile
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="help.php">
                        <i class="bi bi-question-circle"></i> Help & Support
                    </a>
                </li>
            </ul>
        </div>
        
        <div class="sidebar-footer">
            <div class="d-flex align-items-center">
                <div class="user-avatar me-2">
                    <?php echo strtoupper(substr(htmlspecialchars($_SESSION['full_name']), 0, 1)); ?>
                </div>
                <div class="flex-grow-1">
                    <div class="text-white small"><?php echo htmlspecialchars($_SESSION['full_name']); ?></div>
                    <div class="text-muted small">Officer - <?php echo htmlspecialchars($officer_info['region_name'] ?? 'N/A'); ?></div>
                </div>
            </div>
            <div class="mt-2">
                <a class="nav-link text-danger p-0" href="logout.php">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0">Create Crime Report</h4>
                </div>
                <div class="d-flex align-items-center">
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr(htmlspecialchars($_SESSION['full_name']), 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                            <small class="text-muted d-block">Officer - <?php echo htmlspecialchars($officer_info['badge_number'] ?? 'N/A'); ?></small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="my_cases.php"><i class="bi bi-folder me-2"></i>My Cases</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                        </ul>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Alerts -->
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($_SESSION['success']); unset($_SESSION['success']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php echo htmlspecialchars($_SESSION['error']); unset($_SESSION['error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Crime Report Form -->
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">New Crime Report</h5>
            </div>
            <div class="card-body">
                <div class="security-warning">
                    <i class="bi bi-exclamation-triangle"></i>
                    All crime reports are logged and monitored. Please provide accurate information.
                </div>
                
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <label class="form-label required">Crime Type</label>
                            <select class="form-select" name="crime_type" required>
                                <option value="">Select Crime Type</option>
                                <?php foreach($crime_types as $type): ?>
                                    <option value="<?php echo htmlspecialchars($type); ?>"><?php echo htmlspecialchars($type); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label required">Severity Level</label>
                            <div>
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="radio" name="severity" id="severity-low" value="low" required>
                                    <label class="form-check-label severity-low" for="severity-low">Low</label>
                                </div>
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="radio" name="severity" id="severity-medium" value="medium" checked>
                                    <label class="form-check-label severity-medium" for="severity-medium">Medium</label>
                                </div>
                                <div class="form-check form-check-inline">
                                    <input class="form-check-input" type="radio" name="severity" id="severity-high" value="high">
                                    <label class="form-check-label severity-high" for="severity-high">High</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="form-label required">Description of Crime</label>
                        <textarea class="form-control" name="description" rows="4" required placeholder="Provide detailed description of the crime incident..."></textarea>
                    </div>
                    
                    <h5 class="mb-3">Reporter Information</h5>
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <label class="form-label required">Reporter Name</label>
                            <input type="text" class="form-control" name="reporter_name" required placeholder="Full name of reporter">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label required">Contact Information</label>
                            <input type="text" class="form-control" name="reporter_contact" required placeholder="Phone number or email">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label required">Reporter Type</label>
                            <select class="form-select" name="reporter_type" required>
                                <option value="">Select Type</option>
                                <option value="Victim">Victim</option>
                                <option value="Witness">Witness</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                    </div>
                    
                    <h5 class="mb-3">Location Information</h5>
                    <div class="row mb-4">
                        <div class="col-md-8">
                            <label class="form-label required">Location (Region, District, Town/Village)</label>
                            <div class="typeahead-container">
                                <input type="text" class="form-control" name="location" id="location" required 
                                       placeholder="Start typing location (e.g., Banjul, Bakau, Serrekunda, etc.)"
                                       autocomplete="off">
                                <div id="location-suggestions" class="dropdown-menu"></div>
                            </div>
                            <small class="text-muted">Start typing to see suggestions from our database</small>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Latitude</label>
                            <input type="text" class="form-control" name="latitude" id="latitude" placeholder="e.g. 13.4564">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Longitude</label>
                            <input type="text" class="form-control" name="longitude" id="longitude" placeholder="e.g. -16.5784">
                        </div>
                    </div>
                    
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <label class="form-label required">Date & Time of Incident</label>
                            <input type="datetime-local" class="form-control" name="incident_date" required>
                        </div>
                    </div>
                    
                    <div class="d-flex justify-content-between">
                        <a href="officer_dashboard.php" class="btn btn-secondary">Cancel</a>
                        <button type="submit" name="submit_report" class="btn btn-primary">Submit Report</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <!-- Typeahead JavaScript -->
    <script>
    // Typeahead functionality for location field
    document.addEventListener('DOMContentLoaded', function() {
        const locationInput = document.getElementById('location');
        const suggestionsContainer = document.getElementById('location-suggestions');
        const latitudeInput = document.getElementById('latitude');
        const longitudeInput = document.getElementById('longitude');
        const typeaheadContainer = document.querySelector('.typeahead-container');
        
        let debounceTimer;
        let currentSuggestions = [];
        let activeSuggestionIndex = -1;
        
        // Debounce function to limit API calls
        function debounce(func, delay) {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(func, delay);
        }
        
        // Fetch location suggestions
        function fetchSuggestions(query) {
            if (query.length < 2) {
                hideSuggestions();
                return;
            }
            
            fetch(`get_location_suggestions.php?query=${encodeURIComponent(query)}`)
                .then(response => {
                    if (!response.ok) {
                        throw new Error('Network response was not ok');
                    }
                    return response.json();
                })
                .then(data => {
                    if (data.error) {
                        console.error('Server error:', data.error);
                        hideSuggestions();
                        return;
                    }
                    currentSuggestions = data;
                    displaySuggestions(data);
                })
                .catch(error => {
                    console.error('Error fetching suggestions:', error);
                    hideSuggestions();
                });
        }
        
        // Display suggestions in dropdown
        function displaySuggestions(suggestions) {
            if (!suggestions || suggestions.length === 0) {
                hideSuggestions();
                return;
            }
            
            const suggestionsHTML = suggestions.map((suggestion, index) => `
                <a class="dropdown-item location-suggestion ${index === 0 ? 'active' : ''}" href="#" 
                   data-location="${suggestion.location.replace(/"/g, '&quot;')}"
                   data-latitude="${suggestion.latitude || ''}"
                   data-longitude="${suggestion.longitude || ''}"
                   data-type="${suggestion.type}">
                    <div>
                        <strong>${suggestion.location}</strong>
                        <small class="text-muted">${suggestion.type.charAt(0).toUpperCase() + suggestion.type.slice(1)}</small>
                    </div>
                </a>
            `).join('');
            
            suggestionsContainer.innerHTML = suggestionsHTML;
            showSuggestions();
            activeSuggestionIndex = 0;
            
            // Add click event listeners to suggestions
            document.querySelectorAll('.location-suggestion').forEach((item, index) => {
                item.addEventListener('click', function(e) {
                    e.preventDefault();
                    selectSuggestion(this);
                });
            });
        }
        
        // Select a suggestion
        function selectSuggestion(element) {
            const location = element.getAttribute('data-location');
            const latitude = element.getAttribute('data-latitude');
            const longitude = element.getAttribute('data-longitude');
            
            locationInput.value = location;
            if (latitude && latitude !== 'null' && latitude !== '') {
                latitudeInput.value = latitude;
            }
            if (longitude && longitude !== 'null' && longitude !== '') {
                longitudeInput.value = longitude;
            }
            
            hideSuggestions();
            locationInput.focus();
        }
        
        // Show suggestions dropdown
        function showSuggestions() {
            suggestionsContainer.style.display = 'block';
        }
        
        // Hide suggestions dropdown
        function hideSuggestions() {
            suggestionsContainer.style.display = 'none';
            currentSuggestions = [];
            activeSuggestionIndex = -1;
        }
        
        // Update active suggestion
        function updateActiveSuggestion() {
            document.querySelectorAll('.location-suggestion').forEach((item, index) => {
                if (index === activeSuggestionIndex) {
                    item.classList.add('active');
                    item.scrollIntoView({ block: 'nearest' });
                } else {
                    item.classList.remove('active');
                }
            });
        }
        
        // Event listeners
        locationInput.addEventListener('input', function() {
            const query = this.value.trim();
            debounce(() => {
                fetchSuggestions(query);
            }, 300);
        });
        
        locationInput.addEventListener('focus', function() {
            const query = this.value.trim();
            if (query.length >= 2) {
                fetchSuggestions(query);
            }
        });
        
        // Hide suggestions when clicking outside
        document.addEventListener('click', function(e) {
            if (!typeaheadContainer.contains(e.target)) {
                hideSuggestions();
            }
        });
        
        // Keyboard navigation
        locationInput.addEventListener('keydown', function(e) {
            const suggestions = suggestionsContainer.querySelectorAll('.location-suggestion');
            
            if (suggestions.length === 0) return;
            
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                activeSuggestionIndex = (activeSuggestionIndex + 1) % suggestions.length;
                updateActiveSuggestion();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                activeSuggestionIndex = (activeSuggestionIndex - 1 + suggestions.length) % suggestions.length;
                updateActiveSuggestion();
            } else if (e.key === 'Enter') {
                if (activeSuggestionIndex >= 0 && suggestions[activeSuggestionIndex]) {
                    e.preventDefault();
                    selectSuggestion(suggestions[activeSuggestionIndex]);
                }
            } else if (e.key === 'Escape') {
                hideSuggestions();
            }
        });
    });
    </script>
</body>
</html>