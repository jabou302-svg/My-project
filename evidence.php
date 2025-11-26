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
    
} catch(PDOException $exception) {
    error_log("Database connection failed: " . $exception->getMessage());
    die("System temporarily unavailable. Please try again later.");
}

// Handle evidence upload
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['upload_evidence'])) {
    
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: evidence.php");
        exit();
    }
    
    $report_id = sanitizeInput($_POST['report_id']);
    $evidence_description = sanitizeInput($_POST['evidence_description']);
    
    // Validate inputs
    if (!validateInteger($report_id)) {
        $_SESSION['error'] = "Invalid case identifier.";
    } elseif (empty($evidence_description)) {
        $_SESSION['error'] = "Evidence description is required.";
    } else {
        try {
            // Validate that the officer owns this case
            $validate_stmt = $conn->prepare("SELECT id FROM crime_reports WHERE id = ? AND created_by = ?");
            $validate_stmt->execute([$report_id, $_SESSION['user_id']]);
            
            if (!$validate_stmt->fetch()) {
                $_SESSION['error'] = "You can only upload evidence for cases you reported.";
                header("Location: evidence.php");
                exit();
            }
            
            // Validate file upload
            if (isset($_FILES['evidence_file']) && $_FILES['evidence_file']['error'] == UPLOAD_ERR_OK) {
                $uploadDir = 'uploads/evidence/';
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }
                
                // Validate file type and size
                $allowed_types = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'mp4', 'avi', 'mov'];
                $max_file_size = 10 * 1024 * 1024; // 10MB
                
                $file_name = $_FILES['evidence_file']['name'];
                $file_size = $_FILES['evidence_file']['size'];
                $file_tmp = $_FILES['evidence_file']['tmp_name'];
                $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
                
                if (!in_array($file_ext, $allowed_types)) {
                    $_SESSION['error'] = "File type not allowed. Allowed types: " . implode(', ', $allowed_types);
                } elseif ($file_size > $max_file_size) {
                    $_SESSION['error'] = "File size too large. Maximum size is 10MB.";
                } else {
                    // Generate secure filename
                    $new_file_name = uniqid('evidence_', true) . '_' . bin2hex(random_bytes(8)) . '.' . $file_ext;
                    $targetFilePath = $uploadDir . $new_file_name;
                    
                    if (move_uploaded_file($file_tmp, $targetFilePath)) {
                        $stmt = $conn->prepare("INSERT INTO evidence (report_id, uploaded_by, file_path, description) VALUES (?, ?, ?, ?)");
                        if ($stmt->execute([$report_id, $_SESSION['user_id'], $targetFilePath, $evidence_description])) {
                            // Log the activity using the function from db_connection.php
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
                }
            } else {
                $_SESSION['error'] = "Please select a valid evidence file.";
            }
        } catch(PDOException $e) {
            error_log("Evidence upload error: " . $e->getMessage());
            $_SESSION['error'] = "System error. Please try again.";
        }
    }
    header("Location: evidence.php");
    exit();
}

// Handle evidence deletion
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_evidence'])) {
    
    // Validate CSRF token
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: evidence.php");
        exit();
    }
    
    $evidence_id = sanitizeInput($_POST['evidence_id']);
    
    if (!validateInteger($evidence_id)) {
        $_SESSION['error'] = "Invalid evidence identifier.";
        header("Location: evidence.php");
        exit();
    }
    
    try {
        // Get file path before deletion - with ownership validation
        $stmt = $conn->prepare("SELECT e.file_path, e.report_id 
                               FROM evidence e 
                               JOIN crime_reports cr ON e.report_id = cr.id 
                               WHERE e.id = ? AND cr.created_by = ?");
        $stmt->execute([$evidence_id, $_SESSION['user_id']]);
        $evidence = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($evidence) {
            // Delete the file from server
            if (file_exists($evidence['file_path'])) {
                unlink($evidence['file_path']);
            }
            
            // Delete record from database
            $delete_stmt = $conn->prepare("DELETE FROM evidence WHERE id = ?");
            if ($delete_stmt->execute([$evidence_id])) {
                // Log the activity using the function from db_connection.php
                logActivity($conn, $_SESSION['user_id'], 'Evidence deleted', "Deleted evidence ID: {$evidence_id}");
                
                $_SESSION['success'] = "Evidence deleted successfully!";
            } else {
                $_SESSION['error'] = "Failed to delete evidence record.";
            }
        } else {
            $_SESSION['error'] = "Evidence not found or you don't have permission to delete it.";
        }
    } catch(PDOException $e) {
        error_log("Evidence deletion error: " . $e->getMessage());
        $_SESSION['error'] = "System error. Please try again.";
    }
    header("Location: evidence.php");
    exit();
}

// Handle search and filter
$search = $_GET['search'] ?? '';
$case_filter = $_GET['case_filter'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

try {
    // Fetch officer's OWN cases for dropdown (only cases they created)
    $cases_stmt = $conn->prepare("
        SELECT cr.id, cr.report_number, cr.crime_type 
        FROM crime_reports cr 
        WHERE cr.created_by = ? 
        ORDER BY cr.report_date DESC
    ");
    $cases_stmt->execute([$_SESSION['user_id']]);
    $my_cases = $cases_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Build query for evidence - only show evidence for cases the officer created
    $query = "
        SELECT e.*, cr.report_number, cr.crime_type, u.full_name as officer_name
        FROM evidence e
        LEFT JOIN crime_reports cr ON e.report_id = cr.id
        LEFT JOIN users u ON e.uploaded_by = u.id
        WHERE cr.created_by = ?
    ";

    $params = [$_SESSION['user_id']];

    // Add search and filter conditions
    if (!empty($search)) {
        $query .= " AND (e.description LIKE ? OR cr.report_number LIKE ? OR cr.crime_type LIKE ?)";
        $search_term = "%$search%";
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
    }

    if (!empty($case_filter)) {
        $query .= " AND e.report_id = ?";
        $params[] = $case_filter;
    }

    if (!empty($date_from)) {
        $query .= " AND DATE(e.uploaded_at) >= ?";
        $params[] = $date_from;
    }

    if (!empty($date_to)) {
        $query .= " AND DATE(e.uploaded_at) <= ?";
        $params[] = $date_to;
    }

    $query .= " ORDER BY e.uploaded_at DESC";

    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Fetch evidence with filters - only for officer's own cases
    $evidence_stmt = $conn->prepare($query);
    $evidence_stmt->execute($params);
    $evidence_list = $evidence_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get evidence statistics - only for officer's own cases
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_evidence,
            COUNT(DISTINCT e.report_id) as cases_with_evidence
        FROM evidence e
        JOIN crime_reports cr ON e.report_id = cr.id
        WHERE cr.created_by = ?
    ");
    $stats_stmt->execute([$_SESSION['user_id']]);
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // Get file type statistics (determined from file extensions) - only for officer's own cases
    $file_types_stmt = $conn->prepare("
        SELECT 
            CASE 
                WHEN e.file_path LIKE '%.jpg%' OR e.file_path LIKE '%.jpeg%' OR e.file_path LIKE '%.png%' OR e.file_path LIKE '%.gif%' THEN 'Image'
                WHEN e.file_path LIKE '%.pdf%' THEN 'PDF'
                WHEN e.file_path LIKE '%.doc%' OR e.file_path LIKE '%.docx%' THEN 'Document'
                WHEN e.file_path LIKE '%.mp4%' OR e.file_path LIKE '%.avi%' OR e.file_path LIKE '%.mov%' THEN 'Video'
                WHEN e.file_path LIKE '%.mp3%' OR e.file_path LIKE '%.wav%' THEN 'Audio'
                ELSE 'Other'
            END as file_type,
            COUNT(*) as count
        FROM evidence e
        JOIN crime_reports cr ON e.report_id = cr.id
        WHERE cr.created_by = ?
        GROUP BY file_type
    ");
    $file_types_stmt->execute([$_SESSION['user_id']]);
    $file_type_stats = $file_types_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get officer's region information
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
    error_log("Evidence data fetch error: " . $e->getMessage());
    die("System temporarily unavailable. Please try again later.");
}

// Regenerate CSRF token
$csrf_token = generateCSRFToken();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Evidence Management - Crime Management System</title>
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

        .evidence-item {
            border-left: 4px solid var(--primary);
            padding: 15px;
            margin-bottom: 10px;
            background: white;
            border-radius: 8px;
            transition: all 0.3s;
        }

        .evidence-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }

        .filter-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        .file-preview {
            max-width: 100%;
            max-height: 200px;
            border-radius: 8px;
            margin: 10px 0;
        }

        .file-type-badge {
            font-size: 0.75rem;
            padding: 4px 8px;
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
                    <a class="nav-link active" href="evidence.php">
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
                    <h4 class="mb-0">Evidence Management</h4>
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
            <div class="col-md-6">
                <div class="stat-card">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['total_evidence'] ?? 0); ?></div>
                    <div class="stat-label">Total Evidence Items</div>
                    <i class="bi bi-file-earmark-arrow-up stat-icon"></i>
                </div>
            </div>
            <div class="col-md-6">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['cases_with_evidence'] ?? 0); ?></div>
                    <div class="stat-label">My Cases with Evidence</div>
                    <i class="bi bi-folder stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- File Type Distribution -->
        <?php if (!empty($file_type_stats)): ?>
        <div class="row mb-4">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">File Type Distribution</div>
                    <div class="card-body">
                        <div class="row">
                            <?php foreach($file_type_stats as $file_stat): ?>
                                <div class="col-md-2 col-6 mb-3">
                                    <div class="text-center">
                                        <div class="fw-bold text-primary"><?php echo htmlspecialchars($file_stat['count']); ?></div>
                                        <small class="text-muted"><?php echo htmlspecialchars($file_stat['file_type']); ?></small>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Upload Evidence Section -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-cloud-upload me-2"></i>Upload New Evidence</h5>
            </div>
            <div class="card-body">
                <?php if (empty($my_cases)): ?>
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-2"></i>
                        You need to create a crime report first before you can upload evidence. 
                        <a href="officer_crime_report.php" class="alert-link">Create a crime report here</a>.
                    </div>
                <?php else: ?>
                    <form method="POST" enctype="multipart/form-data" id="uploadForm">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <div class="row">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label class="form-label">Select Your Case</label>
                                    <select class="form-select" name="report_id" required>
                                        <option value="">Choose your case...</option>
                                        <?php foreach($my_cases as $case): ?>
                                            <option value="<?php echo htmlspecialchars($case['id']); ?>">
                                                #<?php echo htmlspecialchars($case['report_number']); ?> - <?php echo htmlspecialchars($case['crime_type']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="form-text">You can only upload evidence for cases you reported.</div>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Evidence Description</label>
                            <textarea class="form-control" name="evidence_description" rows="3" required placeholder="Describe the evidence in detail..."></textarea>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Evidence File</label>
                            <input type="file" class="form-control" name="evidence_file" id="evidence_file" required accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx,.mp4,.avi,.mov,.mp3,.wav">
                            <div class="form-text">
                                Supported formats: Images (JPG, PNG, GIF), Documents (PDF, DOC, DOCX), Videos (MP4, AVI, MOV), Audio (MP3, WAV). Max file size: 10MB
                            </div>
                        </div>
                        
                        <div class="d-flex justify-content-between align-items-center">
                            <div id="fileInfo" class="text-muted small"></div>
                            <button type="submit" name="upload_evidence" class="btn btn-primary">
                                <i class="bi bi-upload me-1"></i> Upload Evidence
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h5 class="mb-3"><i class="bi bi-funnel me-2"></i>Filter Evidence</h5>
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Search</label>
                    <input type="text" class="form-control" name="search" placeholder="Search evidence..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Case</label>
                    <select class="form-select" name="case_filter">
                        <option value="">All My Cases</option>
                        <?php foreach($my_cases as $case): ?>
                            <option value="<?php echo htmlspecialchars($case['id']); ?>" <?php echo $case_filter == $case['id'] ? 'selected' : ''; ?>>
                                #<?php echo htmlspecialchars($case['report_number']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">From Date</label>
                    <input type="date" class="form-control" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">To Date</label>
                    <input type="date" class="form-control" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-filter"></i> Filter
                    </button>
                </div>
            </form>
            <?php if (!empty($search) || !empty($case_filter) || !empty($date_from) || !empty($date_to)): ?>
                <div class="mt-3">
                    <a href="evidence.php" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-x-circle me-1"></i> Clear Filters
                    </a>
                    <small class="text-muted ms-2">
                        Showing <?php echo count($evidence_list); ?> evidence item(s) matching your filters
                    </small>
                </div>
            <?php endif; ?>
        </div>

        <!-- Evidence List -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>My Evidence Items (<?php echo count($evidence_list); ?>)</span>
                <div class="btn-group">
                    <button class="btn btn-sm btn-outline-primary" onclick="printEvidence()">
                        <i class="bi bi-printer me-1"></i> Print
                    </button>
                    <button class="btn btn-sm btn-outline-success" onclick="exportEvidence()">
                        <i class="bi bi-download me-1"></i> Export
                    </button>
                </div>
            </div>
            <div class="card-body">
                <?php if (empty($evidence_list)): ?>
                    <div class="text-center py-5">
                        <i class="bi bi-file-earmark-x" style="font-size: 3rem; color: #6c757d;"></i>
                        <h5 class="mt-3">No Evidence Found</h5>
                        <p class="text-muted">You haven't uploaded any evidence for your cases yet.</p>
                        <?php if (!empty($my_cases)): ?>
                            <a href="#uploadForm" class="btn btn-primary">
                                <i class="bi bi-cloud-upload me-1"></i> Upload Your First Evidence
                            </a>
                        <?php else: ?>
                            <a href="officer_crime_report.php" class="btn btn-primary">
                                <i class="bi bi-plus-circle me-1"></i> Create Your First Case
                            </a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Case ID</th>
                                    <th>Description</th>
                                    <th>File Type</th>
                                    <th>File</th>
                                    <th>Uploaded</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($evidence_list as $evidence): 
                                    $file_ext = pathinfo($evidence['file_path'], PATHINFO_EXTENSION);
                                    $file_name = basename($evidence['file_path']);
                                    $short_name = strlen($file_name) > 20 ? substr($file_name, 0, 20) . '...' . $file_ext : $file_name;
                                    
                                    // Determine file type for badge color
                                    $file_type = '';
                                    $badge_class = 'bg-secondary';
                                    if (in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif'])) {
                                        $file_type = 'Image';
                                        $badge_class = 'bg-warning';
                                    } elseif (in_array($file_ext, ['pdf'])) {
                                        $file_type = 'PDF';
                                        $badge_class = 'bg-danger';
                                    } elseif (in_array($file_ext, ['doc', 'docx'])) {
                                        $file_type = 'Document';
                                        $badge_class = 'bg-info';
                                    } elseif (in_array($file_ext, ['mp4', 'avi', 'mov'])) {
                                        $file_type = 'Video';
                                        $badge_class = 'bg-primary';
                                    } elseif (in_array($file_ext, ['mp3', 'wav'])) {
                                        $file_type = 'Audio';
                                        $badge_class = 'bg-success';
                                    } else {
                                        $file_type = 'Other';
                                        $badge_class = 'bg-dark';
                                    }
                                ?>
                                <tr>
                                    <td>
                                        <strong>#<?php echo htmlspecialchars($evidence['report_number']); ?></strong>
                                        <br>
                                        <small class="text-muted"><?php echo htmlspecialchars($evidence['crime_type']); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($evidence['description']); ?></td>
                                    <td>
                                        <span class="badge file-type-badge <?php echo $badge_class; ?>">
                                            <?php echo $file_type; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <small><?php echo htmlspecialchars($short_name); ?></small>
                                        <br>
                                        <small class="text-muted"><?php echo strtoupper($file_ext); ?> file</small>
                                    </td>
                                    <td>
                                        <?php echo date('M j, Y', strtotime($evidence['uploaded_at'])); ?>
                                        <br>
                                        <small class="text-muted"><?php echo date('g:i A', strtotime($evidence['uploaded_at'])); ?></small>
                                    </td>
                                    <td>
                                        <div class="btn-group">
                                            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#viewEvidenceModal<?php echo $evidence['id']; ?>">
                                                View
                                            </button>
                                            <a href="<?php echo htmlspecialchars($evidence['file_path']); ?>" class="btn btn-sm btn-outline-success" download>
                                                Download
                                            </a>
                                            <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteEvidenceModal<?php echo $evidence['id']; ?>">
                                                Delete
                                            </button>
                                        </div>

                                        <!-- View Evidence Modal -->
                                        <div class="modal fade" id="viewEvidenceModal<?php echo $evidence['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog modal-lg">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Evidence Details - #<?php echo htmlspecialchars($evidence['report_number']); ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <div class="row">
                                                            <div class="col-md-6">
                                                                <h6>Evidence Information</h6>
                                                                <p><strong>Case:</strong> #<?php echo htmlspecialchars($evidence['report_number']); ?> - <?php echo htmlspecialchars($evidence['crime_type']); ?></p>
                                                                <p><strong>File Type:</strong> <?php echo $file_type; ?></p>
                                                                <p><strong>Uploaded By:</strong> <?php echo htmlspecialchars($evidence['officer_name']); ?></p>
                                                                <p><strong>Upload Date:</strong> <?php echo date('M j, Y g:i A', strtotime($evidence['uploaded_at'])); ?></p>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <h6>File Information</h6>
                                                                <p><strong>File Name:</strong> <?php echo htmlspecialchars(basename($evidence['file_path'])); ?></p>
                                                                <p><strong>File Type:</strong> <?php echo strtoupper($file_ext); ?></p>
                                                                <p><strong>File Path:</strong> <?php echo htmlspecialchars($evidence['file_path']); ?></p>
                                                            </div>
                                                        </div>
                                                        <div class="row mt-3">
                                                            <div class="col-12">
                                                                <h6>Evidence Description</h6>
                                                                <div class="border rounded p-3 bg-light">
                                                                    <?php echo nl2br(htmlspecialchars($evidence['description'])); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="row mt-3">
                                                            <div class="col-12">
                                                                <h6>File Preview</h6>
                                                                <?php if (in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif'])): ?>
                                                                    <img src="<?php echo htmlspecialchars($evidence['file_path']); ?>" class="file-preview img-fluid" alt="Evidence Image">
                                                                <?php elseif ($file_ext == 'pdf'): ?>
                                                                    <div class="alert alert-info text-center">
                                                                        <i class="bi bi-file-earmark-pdf" style="font-size: 3rem;"></i>
                                                                        <p class="mt-2">PDF Document</p>
                                                                        <a href="<?php echo htmlspecialchars($evidence['file_path']); ?>" class="btn btn-primary" target="_blank">
                                                                            <i class="bi bi-eye me-1"></i> View PDF
                                                                        </a>
                                                                    </div>
                                                                <?php else: ?>
                                                                    <div class="alert alert-secondary text-center">
                                                                        <i class="bi bi-file-earmark" style="font-size: 3rem;"></i>
                                                                        <p class="mt-2">File: <?php echo htmlspecialchars(basename($evidence['file_path'])); ?></p>
                                                                        <a href="<?php echo htmlspecialchars($evidence['file_path']); ?>" class="btn btn-primary" download>
                                                                            <i class="bi bi-download me-1"></i> Download File
                                                                        </a>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <a href="<?php echo htmlspecialchars($evidence['file_path']); ?>" class="btn btn-success" download>
                                                            <i class="bi bi-download me-1"></i> Download
                                                        </a>
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Delete Evidence Modal -->
                                        <div class="modal fade" id="deleteEvidenceModal<?php echo $evidence['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title text-danger">Delete Evidence</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <p>Are you sure you want to delete this evidence?</p>
                                                        <div class="alert alert-warning">
                                                            <i class="bi bi-exclamation-triangle me-2"></i>
                                                            This action cannot be undone. The evidence file will be permanently deleted from the server.
                                                        </div>
                                                        <p><strong>Evidence:</strong> <?php echo htmlspecialchars($evidence['description']); ?></p>
                                                        <p><strong>File:</strong> <?php echo htmlspecialchars(basename($evidence['file_path'])); ?></p>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                        <form method="POST" style="display: inline;">
                                                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                                            <input type="hidden" name="evidence_id" value="<?php echo $evidence['id']; ?>">
                                                            <button type="submit" name="delete_evidence" class="btn btn-danger">
                                                                <i class="bi bi-trash me-1"></i> Delete Evidence
                                                            </button>
                                                        </form>
                                                    </div>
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

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // File upload info display
        document.getElementById('evidence_file').addEventListener('change', function(e) {
            const file = e.target.files[0];
            const fileInfo = document.getElementById('fileInfo');
            
            if (file) {
                const fileSize = (file.size / (1024 * 1024)).toFixed(2);
                fileInfo.innerHTML = `
                    <div>
                        <strong>Selected file:</strong> ${file.name}<br>
                        <strong>Size:</strong> ${fileSize} MB<br>
                        <strong>Type:</strong> ${file.type || 'Unknown'}
                    </div>
                `;
            } else {
                fileInfo.innerHTML = '';
            }
        });

        // Print evidence list
        function printEvidence() {
            window.print();
        }

        // Export evidence list (basic CSV export)
        function exportEvidence() {
            let csv = 'Case ID,Description,File Type,File Name,Uploaded Date\n';
            
            <?php foreach($evidence_list as $evidence): 
                $file_ext = pathinfo($evidence['file_path'], PATHINFO_EXTENSION);
                $file_name = basename($evidence['file_path']);
                // Determine file type
                $file_type = '';
                if (in_array($file_ext, ['jpg', 'jpeg', 'png', 'gif'])) {
                    $file_type = 'Image';
                } elseif (in_array($file_ext, ['pdf'])) {
                    $file_type = 'PDF';
                } elseif (in_array($file_ext, ['doc', 'docx'])) {
                    $file_type = 'Document';
                } elseif (in_array($file_ext, ['mp4', 'avi', 'mov'])) {
                    $file_type = 'Video';
                } elseif (in_array($file_ext, ['mp3', 'wav'])) {
                    $file_type = 'Audio';
                } else {
                    $file_type = 'Other';
                }
            ?>
                csv += `"#<?php echo $evidence['report_number']; ?>","<?php echo addslashes($evidence['description']); ?>","<?php echo $file_type; ?>","<?php echo $file_name; ?>","<?php echo $evidence['uploaded_at']; ?>"\n`;
            <?php endforeach; ?>
            
            const blob = new Blob([csv], { type: 'text/csv' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.setAttribute('hidden', '');
            a.setAttribute('href', url);
            a.setAttribute('download', 'evidence_export_<?php echo date('Y-m-d'); ?>.csv');
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        }

        // Form validation for file size
        document.getElementById('uploadForm').addEventListener('submit', function(e) {
            const fileInput = document.getElementById('evidence_file');
            const maxSize = 10 * 1024 * 1024; // 10MB
            
            if (fileInput.files.length > 0) {
                const fileSize = fileInput.files[0].size;
                if (fileSize > maxSize) {
                    e.preventDefault();
                    alert('File size exceeds 10MB limit. Please choose a smaller file.');
                    return false;
                }
            }
        });

        // Auto-refresh page every 5 minutes
        setInterval(function() {
            window.location.reload();
        }, 300000);
    </script>
</body>
</html>