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

// Handle report generation requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Validate CSRF token for all POST requests
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: officer_report.php");
        exit();
    }
    
    if (isset($_POST['generate_report'])) {
        $report_type = sanitizeInput($_POST['report_type']);
        $date_range = sanitizeInput($_POST['date_range']);
        $format = sanitizeInput($_POST['format']);
        
        // Validate inputs
        if (!in_array($report_type, ['case_summary', 'evidence_summary', 'performance', 'monthly_activity'])) {
            $_SESSION['error'] = "Invalid report type.";
            header("Location: officer_report.php");
            exit();
        }
        
        if (!in_array($format, ['html', 'pdf', 'excel'])) {
            $_SESSION['error'] = "Invalid format.";
            header("Location: officer_report.php");
            exit();
        }
        
        // Parse date range
        $date_from = '';
        $date_to = '';
        if ($date_range === 'custom') {
            $date_from = sanitizeInput($_POST['date_from']);
            $date_to = sanitizeInput($_POST['date_to']);
        } else {
            // Calculate dates based on range
            switch ($date_range) {
                case 'today':
                    $date_from = date('Y-m-d');
                    $date_to = date('Y-m-d');
                    break;
                case 'yesterday':
                    $date_from = date('Y-m-d', strtotime('-1 day'));
                    $date_to = date('Y-m-d', strtotime('-1 day'));
                    break;
                case 'this_week':
                    $date_from = date('Y-m-d', strtotime('monday this week'));
                    $date_to = date('Y-m-d');
                    break;
                case 'last_week':
                    $date_from = date('Y-m-d', strtotime('monday last week'));
                    $date_to = date('Y-m-d', strtotime('sunday last week'));
                    break;
                case 'this_month':
                    $date_from = date('Y-m-d', strtotime('first day of this month'));
                    $date_to = date('Y-m-d');
                    break;
                case 'last_month':
                    $date_from = date('Y-m-d', strtotime('first day of last month'));
                    $date_to = date('Y-m-d', strtotime('last day of last month'));
                    break;
                case 'this_year':
                    $date_from = date('Y-01-01');
                    $date_to = date('Y-m-d');
                    break;
                default:
                    $date_from = '2020-01-01'; // All time
                    $date_to = date('Y-m-d');
                    break;
            }
        }
        
        // Store report parameters in session for generation
        $_SESSION['report_params'] = [
            'type' => $report_type,
            'date_from' => $date_from,
            'date_to' => $date_to,
            'format' => $format,
            'officer_id' => $_SESSION['user_id']
        ];
        
        // Redirect to report generator
        header("Location: generate_officer_report.php");
        exit();
    }
}

// Get filter parameters
$date_filter = $_GET['date_filter'] ?? 'this_month';
$chart_type = $_GET['chart_type'] ?? 'status';

// Calculate date range for statistics
$date_from = '';
$date_to = date('Y-m-d');

switch ($date_filter) {
    case 'today':
        $date_from = date('Y-m-d');
        break;
    case 'yesterday':
        $date_from = date('Y-m-d', strtotime('-1 day'));
        $date_to = date('Y-m-d', strtotime('-1 day'));
        break;
    case 'this_week':
        $date_from = date('Y-m-d', strtotime('monday this week'));
        break;
    case 'last_week':
        $date_from = date('Y-m-d', strtotime('monday last week'));
        $date_to = date('Y-m-d', strtotime('sunday last week'));
        break;
    case 'this_month':
        $date_from = date('Y-m-d', strtotime('first day of this month'));
        break;
    case 'last_month':
        $date_from = date('Y-m-d', strtotime('first day of last month'));
        $date_to = date('Y-m-d', strtotime('last day of last month'));
        break;
    case 'this_year':
        $date_from = date('Y-01-01');
        break;
    default:
        $date_from = '2020-01-01'; // All time
        break;
}

try {
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Get officer's basic statistics
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_cases,
            COALESCE(SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END), 0) as solved_cases,
            COALESCE(SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END), 0) as investigation_cases,
            COALESCE(SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END), 0) as closed_cases,
            COALESCE(SUM(CASE WHEN status = 'Dismissed' THEN 1 ELSE 0 END), 0) as dismissed_cases,
            COALESCE(AVG(TIMESTAMPDIFF(HOUR, report_date, 
                CASE WHEN status = 'Solved' THEN solved_date ELSE NOW() END)), 0) as avg_resolution_hours
        FROM crime_reports 
        WHERE created_by = ? AND DATE(report_date) BETWEEN ? AND ?
    ");
    $stats_stmt->execute([$_SESSION['user_id'], $date_from, $date_to]);
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // Get evidence statistics
    $evidence_stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_evidence,
            COUNT(DISTINCT report_id) as cases_with_evidence,
            COALESCE(AVG(evidence_count), 0) as avg_evidence_per_case
        FROM (
            SELECT report_id, COUNT(*) as evidence_count
            FROM evidence e
            JOIN crime_reports cr ON e.report_id = cr.id
            WHERE cr.created_by = ? AND DATE(e.uploaded_at) BETWEEN ? AND ?
            GROUP BY report_id
        ) as evidence_counts
    ");
    $evidence_stats_stmt->execute([$_SESSION['user_id'], $date_from, $date_to]);
    $evidence_stats = $evidence_stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // Get cases by status for chart
    $status_chart_stmt = $conn->prepare("
        SELECT status, COUNT(*) as count
        FROM crime_reports
        WHERE created_by = ? AND DATE(report_date) BETWEEN ? AND ?
        GROUP BY status
        ORDER BY count DESC
    ");
    $status_chart_stmt->execute([$_SESSION['user_id'], $date_from, $date_to]);
    $status_data = $status_chart_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get cases by crime type for chart
    $crime_type_stmt = $conn->prepare("
        SELECT crime_type, COUNT(*) as count
        FROM crime_reports
        WHERE created_by = ? AND DATE(report_date) BETWEEN ? AND ?
        GROUP BY crime_type
        ORDER BY count DESC
        LIMIT 10
    ");
    $crime_type_stmt->execute([$_SESSION['user_id'], $date_from, $date_to]);
    $crime_type_data = $crime_type_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get monthly case trends
    $monthly_trends_stmt = $conn->prepare("
        SELECT 
            DATE_FORMAT(report_date, '%Y-%m') as month,
            COUNT(*) as case_count,
            COALESCE(SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END), 0) as solved_count
        FROM crime_reports
        WHERE created_by = ? AND report_date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
        GROUP BY DATE_FORMAT(report_date, '%Y-%m')
        ORDER BY month ASC
    ");
    $monthly_trends_stmt->execute([$_SESSION['user_id']]);
    $monthly_trends = $monthly_trends_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get recent activity
    $recent_activity_stmt = $conn->prepare("
        SELECT action, details, timestamp
        FROM activity_logs
        WHERE user_id = ?
        ORDER BY timestamp DESC
        LIMIT 10
    ");
    $recent_activity_stmt->execute([$_SESSION['user_id']]);
    $recent_activity = $recent_activity_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get performance metrics
    $performance_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_cases_all_time,
            COALESCE(SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END), 0) as solved_cases_all_time,
            COALESCE(MIN(report_date), NOW()) as first_case_date,
            COALESCE(MAX(report_date), NOW()) as last_case_date
        FROM crime_reports
        WHERE created_by = ?
    ");
    $performance_stmt->execute([$_SESSION['user_id']]);
    $performance = $performance_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    // Calculate performance metrics
    if ($performance) {
        $success_rate = $performance['total_cases_all_time'] > 0 
            ? round(($performance['solved_cases_all_time'] / $performance['total_cases_all_time']) * 100, 1) 
            : 0;
        
        $days_active = max(1, round((time() - strtotime($performance['first_case_date'])) / (60 * 60 * 24)));
        $cases_per_day = round($performance['total_cases_all_time'] / $days_active, 2);
    } else {
        $success_rate = 0;
        $cases_per_day = 0;
    }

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
    error_log("Reports data fetch error: " . $e->getMessage());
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
    <title>Officer Reports - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }

        .filter-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        .report-section {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .activity-item {
            border-left: 4px solid var(--primary);
            padding: 10px 15px;
            margin-bottom: 10px;
            background: white;
            border-radius: 8px;
            transition: all 0.3s;
        }

        .activity-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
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

        /* Print styles */
        @media print {
            .sidebar, .navbar-custom, .filter-section, .report-section, .btn {
                display: none !important;
            }
            .main-content {
                margin-left: 0 !important;
                padding: 0 !important;
            }
            .card {
                box-shadow: none !important;
                border: 1px solid #dee2e6 !important;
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
                    <a class="nav-link" href="evidence.php">
                        <i class="bi bi-file-earmark-arrow-up"></i> Evidence
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="officer_report.php">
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
                    <h4 class="mb-0">Officer Reports & Analytics</h4>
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

        <!-- Report Generation Section -->
        <div class="report-section">
            <h5 class="mb-3"><i class="bi bi-download me-2"></i>Generate Custom Report</h5>
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <div class="col-md-3">
                    <label class="form-label">Report Type</label>
                    <select class="form-select" name="report_type" required>
                        <option value="case_summary">Case Summary</option>
                        <option value="evidence_summary">Evidence Summary</option>
                        <option value="performance">Performance Report</option>
                        <option value="monthly_activity">Monthly Activity</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Date Range</label>
                    <select class="form-select" name="date_range" id="dateRange" required>
                        <option value="today">Today</option>
                        <option value="yesterday">Yesterday</option>
                        <option value="this_week">This Week</option>
                        <option value="last_week">Last Week</option>
                        <option value="this_month" selected>This Month</option>
                        <option value="last_month">Last Month</option>
                        <option value="this_year">This Year</option>
                        <option value="custom">Custom Range</option>
                    </select>
                </div>
                <div class="col-md-3" id="customDateRange" style="display: none;">
                    <div class="row g-2">
                        <div class="col-6">
                            <label class="form-label">From Date</label>
                            <input type="date" class="form-control" name="date_from">
                        </div>
                        <div class="col-6">
                            <label class="form-label">To Date</label>
                            <input type="date" class="form-control" name="date_to">
                        </div>
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Format</label>
                    <select class="form-select" name="format" required>
                        <option value="html">HTML</option>
                        <option value="pdf">PDF</option>
                        <option value="excel">Excel</option>
                    </select>
                </div>
                <div class="col-md-1 d-flex align-items-end">
                    <button type="submit" name="generate_report" class="btn btn-primary w-100">
                        <i class="bi bi-download me-1"></i> Generate
                    </button>
                </div>
            </form>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h5 class="mb-3"><i class="bi bi-funnel me-2"></i>Filter Statistics</h5>
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Date Range</label>
                    <select class="form-select" name="date_filter" onchange="this.form.submit()">
                        <option value="today" <?php echo $date_filter == 'today' ? 'selected' : ''; ?>>Today</option>
                        <option value="yesterday" <?php echo $date_filter == 'yesterday' ? 'selected' : ''; ?>>Yesterday</option>
                        <option value="this_week" <?php echo $date_filter == 'this_week' ? 'selected' : ''; ?>>This Week</option>
                        <option value="last_week" <?php echo $date_filter == 'last_week' ? 'selected' : ''; ?>>Last Week</option>
                        <option value="this_month" <?php echo $date_filter == 'this_month' ? 'selected' : ''; ?>>This Month</option>
                        <option value="last_month" <?php echo $date_filter == 'last_month' ? 'selected' : ''; ?>>Last Month</option>
                        <option value="this_year" <?php echo $date_filter == 'this_year' ? 'selected' : ''; ?>>This Year</option>
                        <option value="all_time" <?php echo $date_filter == 'all_time' ? 'selected' : ''; ?>>All Time</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Chart Type</label>
                    <select class="form-select" name="chart_type" onchange="this.form.submit()">
                        <option value="status" <?php echo $chart_type == 'status' ? 'selected' : ''; ?>>Case Status</option>
                        <option value="crime_type" <?php echo $chart_type == 'crime_type' ? 'selected' : ''; ?>>Crime Types</option>
                        <option value="monthly" <?php echo $chart_type == 'monthly' ? 'selected' : ''; ?>>Monthly Trends</option>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <a href="officer_report.php" class="btn btn-outline-secondary w-100">
                        <i class="bi bi-arrow-clockwise me-1"></i> Reset Filters
                    </a>
                </div>
            </form>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo htmlspecialchars($stats['total_cases'] ?? 0); ?></div>
                    <div class="stat-label">Total Cases</div>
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

        <!-- Second Row Statistics -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo htmlspecialchars($evidence_stats['total_evidence'] ?? 0); ?></div>
                    <div class="stat-label">Evidence Items</div>
                    <i class="bi bi-file-earmark-arrow-up stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo htmlspecialchars($evidence_stats['cases_with_evidence'] ?? 0); ?></div>
                    <div class="stat-label">Cases with Evidence</div>
                    <i class="bi bi-folder-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo round($evidence_stats['avg_evidence_per_case'] ?? 0, 1); ?></div>
                    <div class="stat-label">Avg Evidence per Case</div>
                    <i class="bi bi-calculator stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo round($stats['avg_resolution_hours'] ?? 0 / 24, 1); ?></div>
                    <div class="stat-label">Avg Resolution (Days)</div>
                    <i class="bi bi-speedometer2 stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Charts Section -->
        <div class="row mb-4">
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-bar-chart me-2"></i>
                        <?php 
                        if ($chart_type == 'status') echo 'Case Status Distribution';
                        elseif ($chart_type == 'crime_type') echo 'Top Crime Types';
                        else echo 'Monthly Case Trends';
                        ?>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="analyticsChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-graph-up me-2"></i>Performance Overview
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <strong>Total Cases (All Time):</strong> 
                            <span class="float-end"><?php echo htmlspecialchars($performance['total_cases_all_time'] ?? 0); ?></span>
                        </div>
                        <div class="mb-3">
                            <strong>Solved Cases (All Time):</strong> 
                            <span class="float-end"><?php echo htmlspecialchars($performance['solved_cases_all_time'] ?? 0); ?></span>
                        </div>
                        <div class="mb-3">
                            <strong>Overall Success Rate:</strong> 
                            <span class="float-end text-success"><?php echo htmlspecialchars($success_rate); ?>%</span>
                        </div>
                        <div class="mb-3">
                            <strong>Average Cases per Day:</strong> 
                            <span class="float-end"><?php echo htmlspecialchars($cases_per_day); ?></span>
                        </div>
                        <div class="mb-3">
                            <strong>First Case Date:</strong> 
                            <span class="float-end"><?php echo $performance['first_case_date'] ? date('M j, Y', strtotime($performance['first_case_date'])) : 'N/A'; ?></span>
                        </div>
                        <div class="mb-3">
                            <strong>Last Case Date:</strong> 
                            <span class="float-end"><?php echo $performance['last_case_date'] ? date('M j, Y', strtotime($performance['last_case_date'])) : 'N/A'; ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="row">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-clock-history me-2"></i>Recent Activity
                    </div>
                    <div class="card-body">
                        <?php if (empty($recent_activity)): ?>
                            <div class="text-center py-4">
                                <i class="bi bi-inbox" style="font-size: 3rem; color: #6c757d;"></i>
                                <p class="mt-3 text-muted">No recent activity found.</p>
                            </div>
                        <?php else: ?>
                            <div class="activity-list">
                                <?php foreach($recent_activity as $activity): ?>
                                    <div class="activity-item">
                                        <div class="d-flex justify-content-between align-items-start">
                                            <div>
                                                <strong><?php echo htmlspecialchars($activity['action']); ?></strong>
                                                <p class="mb-1 text-muted"><?php echo htmlspecialchars($activity['details']); ?></p>
                                            </div>
                                            <small class="text-muted"><?php echo date('M j, g:i A', strtotime($activity['timestamp'])); ?></small>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Date range toggle
        document.getElementById('dateRange').addEventListener('change', function() {
            const customRange = document.getElementById('customDateRange');
            customRange.style.display = this.value === 'custom' ? 'block' : 'none';
        });

        // Initialize Chart.js
        const ctx = document.getElementById('analyticsChart').getContext('2d');
        
        <?php if ($chart_type == 'status' && !empty($status_data)): ?>
            const statusChart = new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: [<?php echo implode(',', array_map(function($item) { return "'" . htmlspecialchars($item['status']) . "'"; }, $status_data)); ?>],
                    datasets: [{
                        data: [<?php echo implode(',', array_map(function($item) { return $item['count']; }, $status_data)); ?>],
                        backgroundColor: [
                            '#10b981', // Solved - green
                            '#f59e0b', // Under Investigation - yellow
                            '#6b7280', // Closed - gray
                            '#ef4444', // Dismissed - red
                            '#6366f1', // Other - blue
                        ],
                        borderWidth: 2,
                        borderColor: '#fff'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                        },
                        title: {
                            display: true,
                            text: 'Case Status Distribution'
                        }
                    }
                }
            });
        <?php elseif ($chart_type == 'crime_type' && !empty($crime_type_data)): ?>
            const crimeTypeChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: [<?php echo implode(',', array_map(function($item) { return "'" . htmlspecialchars($item['crime_type']) . "'"; }, $crime_type_data)); ?>],
                    datasets: [{
                        label: 'Number of Cases',
                        data: [<?php echo implode(',', array_map(function($item) { return $item['count']; }, $crime_type_data)); ?>],
                        backgroundColor: '#6366f1',
                        borderColor: '#4f46e5',
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: {
                                stepSize: 1
                            }
                        }
                    },
                    plugins: {
                        title: {
                            display: true,
                            text: 'Top Crime Types'
                        }
                    }
                }
            });
        <?php elseif ($chart_type == 'monthly' && !empty($monthly_trends)): ?>
            const monthlyChart = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: [<?php echo implode(',', array_map(function($item) { return "'" . htmlspecialchars($item['month']) . "'"; }, $monthly_trends)); ?>],
                    datasets: [
                        {
                            label: 'Total Cases',
                            data: [<?php echo implode(',', array_map(function($item) { return $item['case_count']; }, $monthly_trends)); ?>],
                            borderColor: '#6366f1',
                            backgroundColor: 'rgba(99, 102, 241, 0.1)',
                            tension: 0.4,
                            fill: true
                        },
                        {
                            label: 'Solved Cases',
                            data: [<?php echo implode(',', array_map(function($item) { return $item['solved_count']; }, $monthly_trends)); ?>],
                            borderColor: '#10b981',
                            backgroundColor: 'rgba(16, 185, 129, 0.1)',
                            tension: 0.4,
                            fill: true
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true
                        }
                    },
                    plugins: {
                        title: {
                            display: true,
                            text: 'Monthly Case Trends (Last 12 Months)'
                        }
                    }
                }
            });
        <?php else: ?>
            // Default empty chart
            const emptyChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: ['No Data'],
                    datasets: [{
                        label: 'No Data Available',
                        data: [1],
                        backgroundColor: '#6b7280'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true
                        }
                    }
                }
            });
        <?php endif; ?>

        // Auto-refresh page every 10 minutes
        setInterval(function() {
            window.location.reload();
        }, 600000);

        // Print functionality
        function printReport() {
            window.print();
        }

        // Export current view as PDF
        function exportCurrentView() {
            alert('Export feature would be implemented here. This would generate a PDF of the current dashboard view.');
        }
    </script>
</body>
</html>