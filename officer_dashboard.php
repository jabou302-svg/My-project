<?php

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Strict-Transport-Security: max-age=31536000; includeSubDomains");

// Include database connection
require_once 'db_connection.php';

// MAINTENANCE MODE CHECK - ADDED AT THE TOP
function isMaintenanceModeEnabled() {
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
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

function isUserAllowedDuringMaintenance() {
    // Check if user is logged in as admin
    if (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
        return true;
    }
    
    // Check if user's IP is in allowed list
    try {
        $database = new Database();
        $conn = $database->getConnection();
        
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'allowed_ips'");
        $stmt->execute();
        $allowed_ips = $stmt->fetchColumn();
        $allowed_ips_array = $allowed_ips ? array_map('trim', explode(',', $allowed_ips)) : [];
        
        $user_ip = getClientIP();
        $conn = null;
        
        if (in_array($user_ip, $allowed_ips_array)) {
            return true;
        }
    } catch(PDOException $e) {
        error_log("Allowed IPs check error: " . $e->getMessage());
    }
    
    return false;
}

// Check maintenance mode and redirect if necessary
if (isMaintenanceModeEnabled() && !isUserAllowedDuringMaintenance()) {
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
 $session = checkAuth('officer');

// Initialize variables
 $logo_path = "";
 $stats = [];
 $recent_cases = [];
 $attention_cases = [];
 $recent_activity = [];
 $officer_info = [];

// Input validation functions
function sanitizeInput($data) {
    if (is_array($data)) {
        return array_map('sanitizeInput', $data);
    }
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function validateInteger($value) {
    return filter_var($value, FILTER_VALIDATE_INT) !== false;
}

function validateFileType($filename, $allowed_types = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx']) {
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($extension, $allowed_types);
}

function validateFileSize($file_size, $max_size = 10485760) { // 10MB default
    return $file_size <= $max_size;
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

// Initialize database connection
 $database = new Database();
 $conn = $database->getConnection();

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
    
} catch(PDOException $exception) {
    error_log("Database connection failed: " . $exception->getMessage());
    die("System temporarily unavailable. Please try again later.");
}

// Handle form submissions with security validation
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Validate CSRF token for all POST requests
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: officer_dashboard.php");
        exit();
    }
    
    // Case status updates
    if (isset($_POST['update_case_status'])) {
        $report_id = sanitizeInput($_POST['report_id']);
        $new_status = sanitizeInput($_POST['status']);
        $update_notes = sanitizeInput($_POST['update_notes'] ?? '');
        
        // Validate inputs
        if (!validateInteger($report_id)) {
            $_SESSION['error'] = "Invalid case identifier.";
        } elseif (!in_array($new_status, ['Under Investigation', 'Solved', 'Closed', 'Dismissed'])) {
            $_SESSION['error'] = "Invalid case status.";
        } else {
            try {
                // Verify the case belongs to this officer (created by them)
                $verify_case = $conn->prepare("
                    SELECT id FROM crime_reports 
                    WHERE id = ? AND created_by = ?
                ");
                $verify_case->execute([$report_id, $_SESSION['user_id']]);
                
                if ($verify_case->rowCount() > 0) {
                    // Update the case status
                    $stmt = $conn->prepare("UPDATE crime_reports SET status = ? WHERE id = ? AND created_by = ?");
                    if ($stmt->execute([$new_status, $report_id, $_SESSION['user_id']])) {
                        // Log the update in crime_updates table
                        if (!empty($update_notes)) {
                            $update_stmt = $conn->prepare("INSERT INTO crime_updates (report_id, updated_by, update_text) VALUES (?, ?, ?)");
                            $update_stmt->execute([$report_id, $_SESSION['user_id'], $update_notes]);
                        }
                        
                        // Log the activity using the new function
                        logActivity($conn, $_SESSION['user_id'], 'Case status updated', "Updated case #{$report_id} status to {$new_status}");
                        
                        $_SESSION['success'] = "Case status updated successfully!";
                    } else {
                        $_SESSION['error'] = "Failed to update case status.";
                    }
                } else {
                    $_SESSION['error'] = "Case not found or access denied.";
                }
            } catch (PDOException $e) {
                error_log("Case update error: " . $e->getMessage());
                $_SESSION['error'] = "System error. Please try again.";
            }
        }
        header("Location: officer_dashboard.php");
        exit();
    }
    
    // Handle evidence upload
    if (isset($_POST['upload_evidence'])) {
        $report_id = sanitizeInput($_POST['report_id']);
        $evidence_description = sanitizeInput($_POST['evidence_description']);
        
        if (!validateInteger($report_id) || empty($evidence_description)) {
            $_SESSION['error'] = "Invalid evidence data.";
        } elseif (!isset($_FILES['evidence_file']) || $_FILES['evidence_file']['error'] != UPLOAD_ERR_OK) {
            $_SESSION['error'] = "Please select a valid evidence file.";
        } else {
            $file = $_FILES['evidence_file'];
            
            // Validate file
            if (!validateFileType($file['name']) || !validateFileSize($file['size'])) {
                $_SESSION['error'] = "Invalid file type or size. Allowed: JPG, PNG, PDF, DOC (Max: 10MB)";
            } else {
                try {
                    // Verify the case belongs to this officer (created by them)
                    $verify_case = $conn->prepare("
                        SELECT id FROM crime_reports 
                        WHERE id = ? AND created_by = ?
                    ");
                    $verify_case->execute([$report_id, $_SESSION['user_id']]);
                    
                    if ($verify_case->rowCount() > 0) {
                        $uploadDir = 'uploads/evidence/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0755, true);
                        }
                        
                        // Generate secure filename
                        $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        $fileName = uniqid('evidence_', true) . '_' . bin2hex(random_bytes(8)) . '.' . $fileExtension;
                        $targetFilePath = $uploadDir . $fileName;
                        
                        if (move_uploaded_file($file['tmp_name'], $targetFilePath)) {
                            $stmt = $conn->prepare("INSERT INTO evidence (report_id, uploaded_by, file_path, description) VALUES (?, ?, ?, ?)");
                            if ($stmt->execute([$report_id, $_SESSION['user_id'], $targetFilePath, $evidence_description])) {
                                // Log the activity using the new function
                                logActivity($conn, $_SESSION['user_id'], 'Evidence uploaded', "Uploaded evidence for case #{$report_id}");
                                
                                $_SESSION['success'] = "Evidence uploaded successfully!";
                            } else {
                                // Clean up file if database insert fails
                                if (file_exists($targetFilePath)) {
                                    unlink($targetFilePath);
                                }
                                $_SESSION['error'] = "Failed to save evidence record.";
                            }
                        } else {
                            $_SESSION['error'] = "Failed to upload evidence file.";
                        }
                    } else {
                        $_SESSION['error'] = "Case not found or access denied.";
                    }
                } catch (PDOException $e) {
                    error_log("Evidence upload error: " . $e->getMessage());
                    $_SESSION['error'] = "System error. Please try again.";
                }
            }
        }
        header("Location: officer_dashboard.php");
        exit();
    }
}

// Fetch dashboard data with proper error handling
try {
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Officer statistics - FIXED: Using created_by instead of officer_in_charge
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_cases,
            COALESCE(SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END), 0) as solved_cases,
            COALESCE(SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END), 0) as investigation_cases,
            COALESCE(SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END), 0) as closed_cases
        FROM crime_reports 
        WHERE created_by = ?
    ");
    $stats_stmt->execute([$_SESSION['user_id']]);
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // Recent cases created by the officer - FIXED: Using created_by
    $cases_stmt = $conn->prepare("
        SELECT cr.*, r.name as region_name, u.full_name as reporter_name,
               creator.full_name as created_by_name
        FROM crime_reports cr
        LEFT JOIN regions r ON cr.region_id = r.id
        LEFT JOIN users u ON cr.created_by = u.id
        LEFT JOIN users creator ON cr.created_by = creator.id
        WHERE cr.created_by = ?
        ORDER BY cr.report_date DESC
        LIMIT 10
    ");
    $cases_stmt->execute([$_SESSION['user_id']]);
    $recent_cases = $cases_stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Cases needing attention (Under Investigation) - FIXED: Using created_by
    $attention_stmt = $conn->prepare("
        SELECT cr.*, r.name as region_name
        FROM crime_reports cr
        LEFT JOIN regions r ON cr.region_id = r.id
        WHERE cr.created_by = ? AND cr.status = 'Under Investigation'
        ORDER BY cr.report_date ASC
        LIMIT 5
    ");
    $attention_stmt->execute([$_SESSION['user_id']]);
    $attention_cases = $attention_stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Recent activity for the officer
    $activity_stmt = $conn->prepare("
        SELECT al.*, u.full_name
        FROM activity_logs al
        LEFT JOIN users u ON al.user_id = u.id
        WHERE al.user_id = ?
        ORDER BY al.timestamp DESC
        LIMIT 10
    ");
    $activity_stmt->execute([$_SESSION['user_id']]);
    $recent_activity = $activity_stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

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

} catch(PDOException $e) {
    error_log("Dashboard data fetch error: " . $e->getMessage());
    // Don't expose database errors to users
    die("System temporarily unavailable. Please try again later.");
}

// Regenerate CSRF token after form processing
 $csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Officer Dashboard - Crime Management System</title>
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

        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            border: none;
            position: relative;
            overflow: hidden;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--primary);
        }

        .stat-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .stat-card.danger::before { background: var(--danger); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.success::before { background: var(--secondary); }
        .stat-card.info::before { background: var(--info); }

        .stat-number {
            font-size: 2.2rem;
            font-weight: 700;
            margin-bottom: 5px;
            color: var(--dark);
        }

        .stat-label {
            color: #64748b;
            font-size: 0.9rem;
            font-weight: 500;
        }

        .stat-icon {
            position: absolute;
            top: 20px;
            right: 20px;
            font-size: 1.8rem;
            opacity: 0.2;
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

        .badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 500;
        }

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .case-item {
            border-left: 4px solid var(--primary);
            padding: 15px;
            margin-bottom: 10px;
            background: white;
            border-radius: 8px;
            transition: all 0.3s;
        }

        .case-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }

        .case-item.warning {
            border-left-color: var(--warning);
            background: #fffbeb;
        }

        .case-item.danger {
            border-left-color: var(--danger);
            background: #fef2f2;
        }

        .case-item.success {
            border-left-color: var(--secondary);
            background: #f0fdf4;
        }

        .activity-item {
            padding: 10px 15px;
            border-bottom: 1px solid #e9ecef;
            transition: background-color 0.2s;
        }

        .activity-item:hover {
            background-color: #f8f9fa;
        }

        .activity-item:last-child {
            border-bottom: none;
        }

        .activity-time {
            font-size: 0.75rem;
            color: #6c757d;
        }

        .quick-action {
            text-align: center;
            padding: 20px;
            border: 2px dashed #e2e8f0;
            border-radius: 12px;
            transition: all 0.3s;
            background: white;
        }

        .quick-action:hover {
            border-color: var(--primary);
            background: #f8fafc;
        }

        .action-icon {
            font-size: 2rem;
            margin-bottom: 10px;
            color: var(--primary);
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
                    <a class="nav-link active" href="#">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="officer_crime_report.php">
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
                    <h4 class="mb-0">Officer Dashboard</h4>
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

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['total_cases'] ?? 0); ?></div>
                    <div class="stat-label">Total Reported Cases</div>
                    <i class="bi bi-folder stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['solved_cases'] ?? 0); ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['investigation_cases'] ?? 0); ?></div>
                    <div class="stat-label">Under Investigation</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number">
                        <?php 
                        $total_cases = $stats['total_cases'] ?? 0;
                        $solved_cases = $stats['solved_cases'] ?? 0;
                        $success_rate = $total_cases > 0 
                            ? round(($solved_cases / $total_cases) * 100, 1) 
                            : 0;
                        echo htmlspecialchars($success_rate) . '%';
                        ?>
                    </div>
                    <div class="stat-label">Success Rate</div>
                    <i class="bi bi-graph-up stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">Quick Actions</div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-3">
                                <a href="officer_crime_report.php" class="text-decoration-none">
                                    <div class="quick-action">
                                        <i class="bi bi-plus-circle action-icon"></i>
                                        <h6>New Report</h6>
                                        <small class="text-muted">Create new crime report</small>
                                    </div>
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="my_cases.php" class="text-decoration-none">
                                    <div class="quick-action">
                                        <i class="bi bi-folder action-icon"></i>
                                        <h6>My Cases</h6>
                                        <small class="text-muted">View all my reported cases</small>
                                    </div>
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="evidence.php" class="text-decoration-none">
                                    <div class="quick-action">
                                        <i class="bi bi-file-earmark-arrow-up action-icon"></i>
                                        <h6>Upload Evidence</h6>
                                        <small class="text-muted">Add evidence to cases</small>
                                    </div>
                                </a>
                            </div>
                            <div class="col-md-3">
                                <a href="reports.php" class="text-decoration-none">
                                    <div class="quick-action">
                                        <i class="bi bi-bar-chart action-icon"></i>
                                        <h6>Generate Report</h6>
                                        <small class="text-muted">Create case reports</small>
                                    </div>
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main Content Row -->
        <div class="row">
            <!-- Recent Cases -->
            <div class="col-lg-8">
                <!-- Cases Needing Attention -->
                <?php if (!empty($attention_cases)): ?>
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Cases Needing Attention</span>
                        <span class="badge bg-warning"><?php echo count($attention_cases); ?> urgent</span>
                    </div>
                    <div class="card-body">
                        <?php foreach($attention_cases as $case): ?>
                        <div class="case-item warning">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <h6 class="mb-1"><?php echo htmlspecialchars($case['crime_type']); ?></h6>
                                    <p class="mb-1 text-muted">Case #<?php echo htmlspecialchars($case['report_number']); ?></p>
                                    <small class="text-muted">
                                        <i class="bi bi-geo-alt"></i> <?php echo htmlspecialchars($case['region_name']); ?> • 
                                        <i class="bi bi-clock"></i> <?php echo date('M j, Y', strtotime($case['report_date'])); ?>
                                    </small>
                                </div>
                                <div class="text-end">
                                    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#updateCaseModal<?php echo $case['id']; ?>">
                                        Update Status
                                    </button>
                                </div>
                            </div>
                        </div>

                        <!-- Update Case Modal -->
                        <div class="modal fade" id="updateCaseModal<?php echo $case['id']; ?>" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">Update Case Status</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <form method="POST">
                                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                        <div class="modal-body">
                                            <input type="hidden" name="report_id" value="<?php echo $case['id']; ?>">
                                            <div class="mb-3">
                                                <label class="form-label">Case Status</label>
                                                <select class="form-select" name="status" required>
                                                    <option value="Under Investigation" <?php echo $case['status'] == 'Under Investigation' ? 'selected' : ''; ?>>Under Investigation</option>
                                                    <option value="Solved" <?php echo $case['status'] == 'Solved' ? 'selected' : ''; ?>>Solved</option>
                                                    <option value="Closed" <?php echo $case['status'] == 'Closed' ? 'selected' : ''; ?>>Closed</option>
                                                    <option value="Dismissed" <?php echo $case['status'] == 'Dismissed' ? 'selected' : ''; ?>>Dismissed</option>
                                                </select>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Update Notes</label>
                                                <textarea class="form-control" name="update_notes" rows="3" placeholder="Add notes about the case update..."></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" name="update_case_status" class="btn btn-primary">Update Status</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Recent Cases -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>My Recent Cases</span>
                        <a href="my_cases.php" class="btn btn-sm btn-primary">View All</a>
                    </div>
                    <div class="card-body">
                        <?php if (empty($recent_cases)): ?>
                            <div class="text-center text-muted py-4">
                                <i class="bi bi-folder-x" style="font-size: 3rem;"></i>
                                <h5 class="mt-3">No Cases Reported Yet</h5>
                                <p class="mb-3">You haven't reported any crime cases yet.</p>
                                <a href="officer_crime_report.php" class="btn btn-primary">
                                    <i class="bi bi-plus-circle me-1"></i> Create Your First Report
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Case ID</th>
                                            <th>Crime Type</th>
                                            <th>Region</th>
                                            <th>Status</th>
                                            <th>Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($recent_cases as $case): ?>
                                        <tr>
                                            <td>#<?php echo htmlspecialchars($case['report_number']); ?></td>
                                            <td><?php echo htmlspecialchars($case['crime_type']); ?></td>
                                            <td><?php echo htmlspecialchars($case['region_name']); ?></td>
                                            <td>
                                                <span class="badge 
                                                    <?php 
                                                    switch($case['status']) {
                                                        case 'Solved': echo 'bg-success'; break;
                                                        case 'Under Investigation': echo 'bg-warning'; break;
                                                        case 'Closed': echo 'bg-secondary'; break;
                                                        case 'Dismissed': echo 'bg-danger'; break;
                                                        default: echo 'bg-primary';
                                                    }
                                                    ?>">
                                                    <?php echo htmlspecialchars($case['status']); ?>
                                                </span>
                                            </td>
                                            <td><?php echo date('M j, Y', strtotime($case['report_date'])); ?></td>
                                            <td>
                                                <div class="btn-group">
                                                    <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#updateCaseModal<?php echo $case['id']; ?>">
                                                        Update
                                                    </button>
                                                    <button class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#evidenceModal<?php echo $case['id']; ?>">
                                                        Evidence
                                                    </button>
                                                </div>

                                                <!-- Evidence Upload Modal -->
                                                <div class="modal fade" id="evidenceModal<?php echo $case['id']; ?>" tabindex="-1">
                                                    <div class="modal-dialog">
                                                        <div class="modal-content">
                                                            <div class="modal-header">
                                                                <h5 class="modal-title">Upload Evidence</h5>
                                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                            </div>
                                                            <form method="POST" enctype="multipart/form-data">
                                                                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                                                <div class="modal-body">
                                                                    <input type="hidden" name="report_id" value="<?php echo $case['id']; ?>">
                                                                    <div class="security-warning">
                                                                        <i class="bi bi-exclamation-triangle"></i>
                                                                        Only upload relevant evidence files. All uploads are logged and monitored.
                                                                    </div>
                                                                    <div class="mb-3">
                                                                        <label class="form-label">Evidence Description</label>
                                                                        <textarea class="form-control" name="evidence_description" rows="3" required placeholder="Describe the evidence..."></textarea>
                                                                    </div>
                                                                    <div class="mb-3">
                                                                        <label class="form-label">Evidence File</label>
                                                                        <input type="file" class="form-control" name="evidence_file" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx" required>
                                                                        <div class="form-text">Supported formats: JPG, PNG, PDF, DOC (Max: 10MB)</div>
                                                                    </div>
                                                                </div>
                                                                <div class="modal-footer">
                                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                    <button type="submit" name="upload_evidence" class="btn btn-primary">Upload Evidence</button>
                                                                </div>
                                                            </form>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Sidebar -->
            <div class="col-lg-4">
                <!-- Recent Activity -->
                <div class="card mb-4">
                    <div class="card-header">Recent Activity</div>
                    <div class="card-body">
                        <?php if (empty($recent_activity)): ?>
                            <div class="text-center text-muted py-3">
                                <i class="bi bi-clock-history" style="font-size: 2rem;"></i>
                                <p class="mt-2 mb-0">No recent activity</p>
                            </div>
                        <?php else: ?>
                            <?php foreach($recent_activity as $activity): ?>
                            <div class="activity-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <p class="mb-1"><?php echo htmlspecialchars($activity['action']); ?></p>
                                        <small class="activity-time">
                                            <i class="bi bi-clock me-1"></i>
                                            <?php echo date('M j, g:i A', strtotime($activity['timestamp'])); ?>
                                        </small>
                                    </div>
                                </div>
                                <?php if (!empty($activity['details'])): ?>
                                    <small class="text-muted"><?php echo htmlspecialchars($activity['details']); ?></small>
                                <?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Officer Information -->
                <div class="card">
                    <div class="card-header">Officer Information</div>
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <div class="user-avatar me-3" style="width: 60px; height: 60px; font-size: 1.5rem;">
                                <?php echo strtoupper(substr(htmlspecialchars($_SESSION['full_name']), 0, 1)); ?>
                            </div>
                            <div>
                                <h6 class="mb-1"><?php echo htmlspecialchars($_SESSION['full_name']); ?></h6>
                                <p class="text-muted mb-1">Police Officer</p>
                                <small class="text-muted">Badge: <?php echo htmlspecialchars($officer_info['badge_number'] ?? 'N/A'); ?></small>
                            </div>
                        </div>
                        <div class="row text-center">
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold text-primary"><?php echo htmlspecialchars($stats['total_cases'] ?? 0); ?></div>
                                    <small class="text-muted">Total Cases</small>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="border rounded p-2">
                                    <div class="fw-bold text-success"><?php echo htmlspecialchars($stats['solved_cases'] ?? 0); ?></div>
                                    <small class="text-muted">Solved</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Auto-refresh dashboard every 5 minutes (reduced from 2 for better security)
        setInterval(function() {
            window.location.reload();
        }, 300000);

        // Session timeout warning
        let warningTime = 25 * 60 * 1000; // 25 minutes
        setTimeout(function() {
            let warning = document.createElement('div');
            warning.className = 'alert alert-warning alert-dismissible fade show position-fixed top-0 start-50 translate-middle-x mt-3';
            warning.style.zIndex = '9999';
            warning.innerHTML = `
                <strong>Session Warning:</strong> Your session will expire in 5 minutes. Please save your work.
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            `;
            document.body.appendChild(warning);
        }, warningTime);

        // Form submission protection
        document.addEventListener('DOMContentLoaded', function() {
            const forms = document.querySelectorAll('form');
            forms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    const submitBtn = this.querySelector('button[type="submit"]');
                    if (submitBtn) {
                        submitBtn.disabled = true;
                        submitBtn.innerHTML = '<i class="bi bi-arrow-repeat spinner"></i> Processing...';
                    }
                    
                    // Prevent multiple submissions
                    if (this.dataset.submitted) {
                        e.preventDefault();
                        return;
                    }
                    this.dataset.submitted = true;
                });
            });
        });

        // Add some interactivity to case items
        document.addEventListener('DOMContentLoaded', function() {
            const caseItems = document.querySelectorAll('.case-item');
            caseItems.forEach(item => {
                item.addEventListener('click', function() {
                    this.style.transform = 'translateX(0)';
                    setTimeout(() => {
                        this.style.transform = '';
                    }, 200);
                });
            });
        });
    </script>
</body>
</html>