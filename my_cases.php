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

// Handle case status updates
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Validate CSRF token for all POST requests
    if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
        $_SESSION['error'] = "Security validation failed. Please try again.";
        header("Location: my_cases.php");
        exit();
    }
    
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
                        
                        // Log the activity using the function from db_connection.php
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
        header("Location: my_cases.php");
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
            $allowed_types = ['jpg', 'jpeg', 'png', 'pdf', 'doc', 'docx'];
            $max_size = 10485760; // 10MB
            
            $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (!in_array($file_extension, $allowed_types) || $file['size'] > $max_size) {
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
                        $fileName = uniqid('evidence_', true) . '_' . bin2hex(random_bytes(8)) . '.' . $file_extension;
                        $targetFilePath = $uploadDir . $fileName;
                        
                        if (move_uploaded_file($file['tmp_name'], $targetFilePath)) {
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
                    } else {
                        $_SESSION['error'] = "Case not found or access denied.";
                    }
                } catch (PDOException $e) {
                    error_log("Evidence upload error: " . $e->getMessage());
                    $_SESSION['error'] = "System error. Please try again.";
                }
            }
        }
        header("Location: my_cases.php");
        exit();
    }
    
    // Handle export requests
    if (isset($_POST['export_type'])) {
        $export_type = sanitizeInput($_POST['export_type']);
        $selected_cases = $_POST['selected_cases'] ?? [];
        
        // Validate export type
        if (!in_array($export_type, ['excel', 'csv', 'print'])) {
            $_SESSION['error'] = "Invalid export type.";
            header("Location: my_cases.php");
            exit();
        }
        
        // Build query for selected cases or all cases
        $export_query = "
            SELECT cr.*, r.name as region_name, u.full_name as reporter_name,
                   creator.full_name as created_by_name
            FROM crime_reports cr
            LEFT JOIN regions r ON cr.region_id = r.id
            LEFT JOIN users u ON cr.created_by = u.id
            LEFT JOIN users creator ON cr.created_by = creator.id
            WHERE cr.created_by = ?
        ";
        
        $export_params = [$_SESSION['user_id']];
        
        // If specific cases are selected, filter by them
        if (!empty($selected_cases)) {
            $placeholders = str_repeat('?,', count($selected_cases) - 1) . '?';
            $export_query .= " AND cr.id IN ($placeholders)";
            $export_params = array_merge($export_params, $selected_cases);
        }
        
        $export_query .= " ORDER BY cr.report_date DESC";
        
        try {
            $export_stmt = $conn->prepare($export_query);
            $export_stmt->execute($export_params);
            $export_cases = $export_stmt->fetchAll(PDO::FETCH_ASSOC);
            
            if (empty($export_cases)) {
                $_SESSION['error'] = "No cases found to export.";
                header("Location: my_cases.php");
                exit();
            }
            
            // Handle different export types
            switch ($export_type) {
                case 'excel':
                    exportToExcel($export_cases);
                    break;
                case 'csv':
                    exportToCSV($export_cases);
                    break;
                case 'print':
                    // Store cases in session for print view
                    $_SESSION['print_cases'] = $export_cases;
                    $_SESSION['print_officer'] = $_SESSION['full_name'];
                    header("Location: print_cases.php");
                    exit();
                    break;
            }
            
        } catch (PDOException $e) {
            error_log("Export error: " . $e->getMessage());
            $_SESSION['error'] = "Error generating export.";
            header("Location: my_cases.php");
            exit();
        }
    }
}

// Export to Excel function
function exportToExcel($cases) {
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment;filename="my_cases_' . date('Y-m-d') . '.xls"');
    header('Cache-Control: max-age=0');
    
    echo "<table border='1'>";
    echo "<tr>
            <th>Case ID</th>
            <th>Crime Type</th>
            <th>Location</th>
            <th>Region</th>
            <th>Status</th>
            <th>Report Date</th>
            <th>Reporter Name</th>
            <th>Reporter Contact</th>
            <th>Description</th>
        </tr>";
    
    foreach ($cases as $case) {
        echo "<tr>";
        echo "<td>" . htmlspecialchars($case['report_number']) . "</td>";
        echo "<td>" . htmlspecialchars($case['crime_type']) . "</td>";
        echo "<td>" . htmlspecialchars($case['location']) . "</td>";
        echo "<td>" . htmlspecialchars($case['region_name']) . "</td>";
        echo "<td>" . htmlspecialchars($case['status']) . "</td>";
        echo "<td>" . date('Y-m-d H:i', strtotime($case['report_date'])) . "</td>";
        echo "<td>" . htmlspecialchars($case['reporter_name']) . "</td>";
        echo "<td>" . htmlspecialchars($case['reporter_contact'] ?? 'N/A') . "</td>";
        echo "<td>" . htmlspecialchars(substr($case['description'], 0, 100)) . "...</td>";
        echo "</tr>";
    }
    echo "</table>";
    exit();
}

// Export to CSV function
function exportToCSV($cases) {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment;filename="my_cases_' . date('Y-m-d') . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Add BOM for UTF-8
    fputs($output, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
    
    fputcsv($output, [
        'Case ID', 'Crime Type', 'Location', 'Region', 'Status', 
        'Report Date', 'Reporter Name', 'Reporter Contact', 'Description'
    ]);
    
    foreach ($cases as $case) {
        fputcsv($output, [
            $case['report_number'],
            $case['crime_type'],
            $case['location'],
            $case['region_name'],
            $case['status'],
            date('Y-m-d H:i', strtotime($case['report_date'])),
            $case['reporter_name'],
            $case['reporter_contact'] ?? 'N/A',
            substr($case['description'], 0, 100) . "..."
        ]);
    }
    
    fclose($output);
    exit();
}

// Handle search and filter
$search = $_GET['search'] ?? '';
$status_filter = $_GET['status'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';

// Build query for cases
$query = "
    SELECT cr.*, r.name as region_name, u.full_name as reporter_name,
           creator.full_name as created_by_name
    FROM crime_reports cr
    LEFT JOIN regions r ON cr.region_id = r.id
    LEFT JOIN users u ON cr.created_by = u.id
    LEFT JOIN users creator ON cr.created_by = creator.id
    WHERE cr.created_by = ?
";

$params = [$_SESSION['user_id']];

// Add search and filter conditions
if (!empty($search)) {
    $query .= " AND (cr.report_number LIKE ? OR cr.crime_type LIKE ? OR cr.location LIKE ?)";
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if (!empty($status_filter)) {
    $query .= " AND cr.status = ?";
    $params[] = $status_filter;
}

if (!empty($date_from)) {
    $query .= " AND DATE(cr.report_date) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $query .= " AND DATE(cr.report_date) <= ?";
    $params[] = $date_to;
}

$query .= " ORDER BY cr.report_date DESC";

try {
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Fetch cases with filters
    $cases_stmt = $conn->prepare($query);
    $cases_stmt->execute($params);
    $cases = $cases_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get case statistics
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_cases,
            COALESCE(SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END), 0) as solved_cases,
            COALESCE(SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END), 0) as investigation_cases,
            COALESCE(SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END), 0) as closed_cases,
            COALESCE(SUM(CASE WHEN status = 'Dismissed' THEN 1 ELSE 0 END), 0) as dismissed_cases
        FROM crime_reports 
        WHERE created_by = ?
    ");
    $stats_stmt->execute([$_SESSION['user_id']]);
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC) ?: [];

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
    error_log("Cases data fetch error: " . $e->getMessage());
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
    <title>My Cases - Crime Management System</title>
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

        .filter-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        .case-details {
            background: #f8fafc;
            border-radius: 8px;
            padding: 15px;
            margin-top: 10px;
            border-left: 4px solid var(--primary);
        }

        .export-section {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
        }

        .case-checkbox {
            width: 20px;
            height: 20px;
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
            .sidebar, .navbar-custom, .filter-section, .export-section, .btn {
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
                    <a class="nav-link active" href="my_cases.php">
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
                    <h4 class="mb-0">My Reported Cases</h4>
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

        <!-- Export Section -->
        <div class="export-section">
            <h5 class="mb-3"><i class="bi bi-download me-2"></i>Export Cases</h5>
            <form method="POST" id="exportForm" class="row g-3 align-items-center">
                <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                <div class="col-md-4">
                    <label class="form-label">Select Cases</label>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="selectAll">
                            <i class="bi bi-check-all me-1"></i> Select All
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="selectNone">
                            <i class="bi bi-x-circle me-1"></i> Select None
                        </button>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Export Format</label>
                    <select class="form-select" name="export_type" required>
                        <option value="">Choose format...</option>
                        <option value="excel">Excel (.xls)</option>
                        <option value="csv">CSV (.csv)</option>
                        <option value="print">Print</option>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-download me-1"></i> Export Selected
                    </button>
                </div>
            </form>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h5 class="mb-3"><i class="bi bi-funnel me-2"></i>Filter Cases</h5>
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Search</label>
                    <input type="text" class="form-control" name="search" placeholder="Search by case ID, crime type, or location..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label">Status</label>
                    <select class="form-select" name="status">
                        <option value="">All Statuses</option>
                        <option value="Under Investigation" <?php echo $status_filter == 'Under Investigation' ? 'selected' : ''; ?>>Under Investigation</option>
                        <option value="Solved" <?php echo $status_filter == 'Solved' ? 'selected' : ''; ?>>Solved</option>
                        <option value="Closed" <?php echo $status_filter == 'Closed' ? 'selected' : ''; ?>>Closed</option>
                        <option value="Dismissed" <?php echo $status_filter == 'Dismissed' ? 'selected' : ''; ?>>Dismissed</option>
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
            <?php if (!empty($search) || !empty($status_filter) || !empty($date_from) || !empty($date_to)): ?>
                <div class="mt-3">
                    <a href="my_cases.php" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-x-circle me-1"></i> Clear Filters
                    </a>
                    <small class="text-muted ms-2">
                        Showing <?php echo count($cases); ?> case(s) matching your filters
                    </small>
                </div>
            <?php endif; ?>
        </div>

        <!-- Cases Table -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>My Reported Cases (<?php echo count($cases); ?>)</span>
                <a href="officer_crime_report.php" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-circle me-1"></i> New Report
                </a>
            </div>
            <div class="card-body">
                <?php if (empty($cases)): ?>
                    <div class="text-center py-5">
                        <i class="bi bi-folder-x" style="font-size: 3rem; color: #6c757d;"></i>
                        <h5 class="mt-3">No Cases Found</h5>
                        <p class="text-muted">You haven't reported any cases yet.</p>
                        <a href="officer_crime_report.php" class="btn btn-primary">
                            <i class="bi bi-plus-circle me-1"></i> Create Your First Report
                        </a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th width="30">
                                        <input type="checkbox" id="selectAllCheckbox" class="form-check-input">
                                    </th>
                                    <th>Case ID</th>
                                    <th>Crime Type</th>
                                    <th>Location</th>
                                    <th>Region</th>
                                    <th>Status</th>
                                    <th>Report Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($cases as $case): ?>
                                <tr id="case-<?php echo $case['id']; ?>">
                                    <td>
                                        <input type="checkbox" name="selected_cases[]" value="<?php echo $case['id']; ?>" class="form-check-input case-checkbox">
                                    </td>
                                    <td>
                                        <strong>#<?php echo htmlspecialchars($case['report_number']); ?></strong>
                                    </td>
                                    <td><?php echo htmlspecialchars($case['crime_type']); ?></td>
                                    <td><?php echo htmlspecialchars($case['location']); ?></td>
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
                                            <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#detailsModal<?php echo $case['id']; ?>">
                                                Details
                                            </button>
                                        </div>

                                        <!-- Update Case Modal -->
                                        <div class="modal fade" id="updateCaseModal<?php echo $case['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Update Case Status - #<?php echo htmlspecialchars($case['report_number']); ?></h5>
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

                                        <!-- Evidence Upload Modal -->
                                        <div class="modal fade" id="evidenceModal<?php echo $case['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Upload Evidence - #<?php echo htmlspecialchars($case['report_number']); ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <form method="POST" enctype="multipart/form-data">
                                                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                                                        <div class="modal-body">
                                                            <input type="hidden" name="report_id" value="<?php echo $case['id']; ?>">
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

                                        <!-- Case Details Modal -->
                                        <div class="modal fade" id="detailsModal<?php echo $case['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog modal-lg">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Case Details - #<?php echo htmlspecialchars($case['report_number']); ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <div class="row">
                                                            <div class="col-md-6">
                                                                <h6>Case Information</h6>
                                                                <p><strong>Crime Type:</strong> <?php echo htmlspecialchars($case['crime_type']); ?></p>
                                                                <p><strong>Status:</strong> 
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
                                                                </p>
                                                                <p><strong>Report Date:</strong> <?php echo date('M j, Y g:i A', strtotime($case['report_date'])); ?></p>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <h6>Location Information</h6>
                                                                <p><strong>Region:</strong> <?php echo htmlspecialchars($case['region_name']); ?></p>
                                                                <p><strong>Location:</strong> <?php echo htmlspecialchars($case['location']); ?></p>
                                                                <?php if (!empty($case['latitude']) && !empty($case['longitude'])): ?>
                                                                    <p><strong>Coordinates:</strong> <?php echo htmlspecialchars($case['latitude']); ?>, <?php echo htmlspecialchars($case['longitude']); ?></p>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                        <div class="row mt-3">
                                                            <div class="col-12">
                                                                <h6>Incident Description</h6>
                                                                <div class="case-details">
                                                                    <?php echo nl2br(htmlspecialchars($case['description'])); ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="row mt-3">
                                                            <div class="col-md-6">
                                                                <h6>Reporter Information</h6>
                                                                <p><strong>Name:</strong> <?php echo htmlspecialchars($case['reporter_name']); ?></p>
                                                                <p><strong>Contact:</strong> <?php echo htmlspecialchars($case['reporter_contact'] ?? 'N/A'); ?></p>
                                                                <p><strong>Type:</strong> <?php echo htmlspecialchars($case['reporter_type'] ?? 'N/A'); ?></p>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <h6>Officer Information</h6>
                                                                <p><strong>Created By:</strong> <?php echo htmlspecialchars($case['created_by_name']); ?></p>
                                                                <p><strong>Reporting Officer:</strong> <?php echo htmlspecialchars($_SESSION['full_name']); ?></p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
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
        // Case selection functionality
        document.addEventListener('DOMContentLoaded', function() {
            const selectAllCheckbox = document.getElementById('selectAllCheckbox');
            const caseCheckboxes = document.querySelectorAll('.case-checkbox');
            const selectAllBtn = document.getElementById('selectAll');
            const selectNoneBtn = document.getElementById('selectNone');
            const exportForm = document.getElementById('exportForm');

            // Select all checkbox
            selectAllCheckbox.addEventListener('change', function() {
                caseCheckboxes.forEach(checkbox => {
                    checkbox.checked = this.checked;
                });
            });

            // Select all button
            selectAllBtn.addEventListener('click', function() {
                caseCheckboxes.forEach(checkbox => {
                    checkbox.checked = true;
                });
                selectAllCheckbox.checked = true;
            });

            // Select none button
            selectNoneBtn.addEventListener('click', function() {
                caseCheckboxes.forEach(checkbox => {
                    checkbox.checked = false;
                });
                selectAllCheckbox.checked = false;
            });

            // Update select all checkbox when individual checkboxes change
            caseCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    const allChecked = Array.from(caseCheckboxes).every(cb => cb.checked);
                    selectAllCheckbox.checked = allChecked;
                });
            });

            // Export form validation
            exportForm.addEventListener('submit', function(e) {
                const selectedCases = Array.from(caseCheckboxes).filter(cb => cb.checked);
                const exportType = this.querySelector('select[name="export_type"]').value;

                if (selectedCases.length === 0) {
                    e.preventDefault();
                    alert('Please select at least one case to export.');
                    return;
                }

                if (!exportType) {
                    e.preventDefault();
                    alert('Please select an export format.');
                    return;
                }

                // Add selected cases to form
                selectedCases.forEach((checkbox, index) => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'selected_cases[]';
                    input.value = checkbox.value;
                    this.appendChild(input);
                });
            });

            // Auto-refresh page every 5 minutes
            setInterval(function() {
                window.location.reload();
            }, 300000);

            // Add confirmation for status changes
            const statusSelects = document.querySelectorAll('select[name="status"]');
            statusSelects.forEach(select => {
                select.addEventListener('change', function() {
                    if (this.value === 'Dismissed') {
                        if (!confirm('Are you sure you want to dismiss this case? This action cannot be undone.')) {
                            this.value = 'Under Investigation';
                        }
                    }
                });
            });
        });
    </script>
</body>
</html>