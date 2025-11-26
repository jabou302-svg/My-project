<?php
// analytic.php

session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';

// Include DomPDF
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

// Create database connection
$database = new Database();
$conn = $database->getConnection();

// Get filter parameters from session or request FIRST
$report_type = $_SESSION['report_type'] ?? ($_GET['report_type'] ?? 'overview');
$region_id = $_SESSION['region_id'] ?? ($_GET['region_id'] ?? null);
$date_from = $_SESSION['date_from'] ?? ($_GET['date_from'] ?? null);
$date_to = $_SESSION['date_to'] ?? ($_GET['date_to'] ?? null);
$time_period = $_GET['time_period'] ?? 'all';

// Clear session filters after use
unset($_SESSION['report_type'], $_SESSION['region_id'], $_SESSION['date_from'], $_SESSION['date_to']);

// Build WHERE clause for filters FIRST
$where_conditions = [];
$params = [];

if (!empty($region_id) && $region_id !== 'all') {
    $where_conditions[] = "cr.region_id = ?";
    $params[] = $region_id;
}

if (!empty($date_from) && !empty($date_to)) {
    $where_conditions[] = "cr.report_date BETWEEN ? AND ?";
    $params[] = $date_from;
    $params[] = $date_to;
} else {
    // Apply time period filter
    switch ($time_period) {
        case '7days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
            break;
        case '30days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";
            break;
        case '90days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)";
            break;
        case 'custom':
            if (!empty($date_from) && !empty($date_to)) {
                $where_conditions[] = "cr.report_date BETWEEN ? AND ?";
                $params[] = $date_from;
                $params[] = $date_to;
            }
            break;
        // 'all' and default show all data
    }
}

$where_clause = "";
if (!empty($where_conditions)) {
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
}

// Handle form submissions for the modals - MOVED AFTER VARIABLE DEFINITIONS
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Handle logo upload
    if (isset($_FILES['logo'])) {
        $uploadDir = 'uploads/logos/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $fileName = uniqid() . '_' . basename($_FILES['logo']['name']);
        $targetFilePath = $uploadDir . $fileName;
        
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $targetFilePath)) {
            $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) 
                                   VALUES ('system_logo', ?) 
                                   ON DUPLICATE KEY UPDATE setting_value = ?");
            $stmt->execute([$targetFilePath, $targetFilePath]);
            $_SESSION['success'] = "Logo uploaded successfully!";
            header("Location: analytic.php");
            exit();
        } else {
            $_SESSION['error'] = "Failed to upload logo.";
        }
    }

    // Handle add admin or senior officer
    if (isset($_POST['add_admin'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $role = $_POST['role'];
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            if ($role === 'admin') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'admin', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Admin added successfully!";
                    logActivity($conn, $_SESSION['user_id'], "Admin added", "Added new admin: $full_name");
                } else {
                    $_SESSION['error'] = "Failed to add admin.";
                }
            } elseif ($role === 'senior officer') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'senior officer', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Senior Officer added successfully!";
                    logActivity($conn, $_SESSION['user_id'], "Senior officer added", "Added new senior officer: $full_name");
                } else {
                    $_SESSION['error'] = "Failed to add senior officer.";
                }
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: analytic.php");
        exit();
    }

    // Handle add senior officer (separate form)
    if (isset($_POST['add_senior_officer'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $police_station = trim($_POST['police_station']);
        $region_id = $_POST['region_id'] ?: null;
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, phone, password_hash, role, police_station, region_id, approval_status, is_active) 
                                         VALUES (?, ?, ?, ?, 'senior officer', ?, ?, 'Verified', 1)");
            if ($insert_stmt->execute([$full_name, $email, $phone, $password, $police_station, $region_id])) {
                $_SESSION['success'] = "Senior Officer added successfully!";
                logActivity($conn, $_SESSION['user_id'], "Senior officer added", "Added new senior officer: $full_name");
            } else {
                $_SESSION['error'] = "Failed to add senior officer.";
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: analytic.php");
        exit();
    }

    // Handle export requests
    if (isset($_POST['export_data'])) {
        $export_type = $_POST['export_type'];
        $export_format = $_POST['export_format'];
        
        switch($export_type) {
            case 'crime_reports':
                exportCrimeReports($conn, $export_format, $where_clause, $params);
                break;
            case 'regional_stats':
                exportRegionalStats($conn, $export_format, $where_clause, $params);
                break;
            case 'user_stats':
                exportUserStats($conn, $export_format);
                break;
            case 'full_report':
                exportFullReport($conn, $export_format, $where_clause, $params);
                break;
        }
        exit();
    }
}



// Export Functions - FIXED SQL QUERIES
function exportCrimeReports($conn, $format, $where_clause, $params) {
    // Use the actual columns from your crime_reports table
    $stmt = $conn->prepare("
        SELECT 
            cr.id as report_id,
            cr.crime_type,
            cr.location,
            cr.description,
            cr.status,
            cr.report_date,
            cr.created_at,
            r.name as region_name
        FROM crime_reports cr
        LEFT JOIN regions r ON cr.region_id = r.id
        $where_clause
        ORDER BY cr.created_at DESC
    ");
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $filename = "crime_reports_" . date('Y-m-d_H-i-s');
    exportData($data, $filename, $format, 'Crime Reports');
}

function exportRegionalStats($conn, $format, $where_clause, $params) {
    $stmt = $conn->prepare("
        SELECT 
            r.name as region_name,
            COUNT(cr.id) as total_reports,
            COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_reports,
            COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigating_reports,
            COUNT(CASE WHEN cr.status = 'Pending' THEN 1 END) as pending_reports,
            COUNT(CASE WHEN cr.status = 'Dismissed' THEN 1 END) as dismissed_reports,
            CASE 
                WHEN COUNT(cr.id) > 0 THEN 
                    (COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) * 100.0 / COUNT(cr.id))
                ELSE 0 
            END as solution_rate
        FROM regions r
        LEFT JOIN crime_reports cr ON r.id = cr.region_id
        " . (strpos($where_clause, 'cr.') !== false ? $where_clause : "") . "
        GROUP BY r.id, r.name
        ORDER BY total_reports DESC
    ");
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $filename = "regional_stats_" . date('Y-m-d_H-i-s');
    exportData($data, $filename, $format, 'Regional Statistics');
}

function exportUserStats($conn, $format) {
    $stmt = $conn->prepare("
        SELECT 
            role,
            COUNT(*) as user_count,
            COUNT(CASE WHEN approval_status = 'Verified' THEN 1 END) as verified_users,
            COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_users,
            COUNT(CASE WHEN approval_status = 'Pending' THEN 1 END) as pending_users,
            COUNT(CASE WHEN approval_status = 'Rejected' THEN 1 END) as rejected_users
        FROM users
        GROUP BY role
        ORDER BY user_count DESC
    ");
    $stmt->execute();
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $filename = "user_statistics_" . date('Y-m-d_H-i-s');
    exportData($data, $filename, $format, 'User Statistics');
}

function exportFullReport($conn, $format, $where_clause, $params) {
    // This would be a comprehensive report with multiple datasets
    // For simplicity, we'll export a summary
    $summary_data = [];
    
    // Get summary stats
    $stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_reports,
            COUNT(CASE WHEN status = 'Solved' THEN 1 END) as solved_reports,
            COUNT(CASE WHEN status = 'Under Investigation' THEN 1 END) as investigating_reports,
            COUNT(CASE WHEN status = 'Pending' THEN 1 END) as pending_reports
        FROM crime_reports cr
        $where_clause
    ");
    $stmt->execute($params);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $summary_data[] = [
        'Metric' => 'Total Reports',
        'Value' => $summary['total_reports']
    ];
    $summary_data[] = [
        'Metric' => 'Solved Reports',
        'Value' => $summary['solved_reports']
    ];
    $summary_data[] = [
        'Metric' => 'Under Investigation',
        'Value' => $summary['investigating_reports']
    ];
    $summary_data[] = [
        'Metric' => 'Pending Reports',
        'Value' => $summary['pending_reports']
    ];
    $summary_data[] = [
        'Metric' => 'Clearance Rate',
        'Value' => $summary['total_reports'] > 0 ? 
                  round(($summary['solved_reports'] / $summary['total_reports']) * 100, 2) . '%' : '0%'
    ];
    
    $filename = "full_analytics_report_" . date('Y-m-d_H-i-s');
    exportData($summary_data, $filename, $format, 'Analytics Summary Report');
}

function exportData($data, $filename, $format, $title = 'Export') {
    switch($format) {
        case 'csv':
            exportCSV($data, $filename, $title);
            break;
        case 'excel':
            exportExcel($data, $filename, $title);
            break;
        case 'pdf':
            exportPDF($data, $filename, $title);
            break;
        case 'json':
            exportJSON($data, $filename);
            break;
    }
}

function exportCSV($data, $filename, $title) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Add title
    fputcsv($output, [$title]);
    fputcsv($output, []); // Empty line
    
    // Add headers
    if (!empty($data)) {
        fputcsv($output, array_keys($data[0]));
        
        // Add data
        foreach ($data as $row) {
            fputcsv($output, $row);
        }
    }
    
    fclose($output);
    exit;
}

function exportExcel($data, $filename, $title) {
    header('Content-Type: application/vnd.ms-excel');
    header('Content-Disposition: attachment; filename="' . $filename . '.xls"');
    
    echo "<html><body>";
    echo "<table border='1'>";
    echo "<tr><th colspan='" . (empty($data) ? 1 : count($data[0])) . "' style='background:#f0f0f0;'><h3>$title</h3></th></tr>";
    
    if (!empty($data)) {
        // Headers
        echo "<tr>";
        foreach (array_keys($data[0]) as $header) {
            echo "<th style='background:#e0e0e0;'>" . htmlspecialchars($header) . "</th>";
        }
        echo "</tr>";
        
        // Data
        foreach ($data as $row) {
            echo "<tr>";
            foreach ($row as $cell) {
                echo "<td>" . htmlspecialchars($cell) . "</td>";
            }
            echo "</tr>";
        }
    }
    
    echo "</table>";
    echo "</body></html>";
    exit;
}

function exportPDF($data, $filename, $title) {
    // Configure DomPDF
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'Arial');
    
    $dompdf = new Dompdf($options);
    
    // Create HTML content for PDF
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>' . htmlspecialchars($title) . '</title>
        <style>
            body { font-family: Arial, sans-serif; margin: 20px; }
            h1 { color: #333; border-bottom: 2px solid #333; padding-bottom: 10px; }
            .info { color: #666; margin-bottom: 20px; }
            table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            th, td { border: 1px solid #ddd; padding: 12px; text-align: left; }
            th { background-color: #f5f5f5; font-weight: bold; }
            tr:nth-child(even) { background-color: #f9f9f9; }
            .footer { margin-top: 30px; color: #666; font-size: 12px; }
        </style>
    </head>
    <body>
        <h1>' . htmlspecialchars($title) . '</h1>
        <div class="info">
            <strong>Generated:</strong> ' . date('Y-m-d H:i:s') . '<br>
            <strong>Crime Management System</strong>
        </div>';
    
    if (!empty($data)) {
        $html .= '<table>';
        $html .= '<thead><tr>';
        foreach (array_keys($data[0]) as $header) {
            $html .= '<th>' . htmlspecialchars($header) . '</th>';
        }
        $html .= '</tr></thead>';
        $html .= '<tbody>';
        foreach ($data as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>' . htmlspecialchars($cell) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody>';
        $html .= '</table>';
    } else {
        $html .= '<p>No data available for export.</p>';
    }
    
    $html .= '
        <div class="footer">
            Generated by Crime Management System - ' . date('Y-m-d') . '
        </div>
    </body>
    </html>';
    
    // Load HTML and render PDF
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'landscape');
    $dompdf->render();
    
    // Output the PDF
    $dompdf->stream($filename . '.pdf', ['Attachment' => true]);
    exit;
}

function exportJSON($data, $filename) {
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="' . $filename . '.json"');
    
    echo json_encode($data, JSON_PRETTY_PRINT);
    exit;
}

// Get system logo
try {
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    if ($logo_stmt->execute()) {
        $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
        if ($logo_result && !empty($logo_result['setting_value'])) {
            $logo_path = $logo_result['setting_value'];
        }
    }
} catch (Exception $e) {
    // Continue without logo if there's an error
    $logo_path = "";
}

// Fetch analytics data - USING THE ALREADY DEFINED $where_clause and $params
$stats = [];
$crime_trends = [];
$region_comparison = [];
$crime_type_distribution = [];
$user_stats = [];

try {
    // Total statistics - using correct column names from your schema
    $stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_reports,
            COUNT(CASE WHEN status = 'Solved' THEN 1 END) as solved_reports,
            COUNT(CASE WHEN status = 'Under Investigation' THEN 1 END) as investigating_reports,
            COUNT(CASE WHEN status = 'Closed' THEN 1 END) as closed_reports,
            COUNT(CASE WHEN status = 'Pending' THEN 1 END) as pending_reports,
            COUNT(CASE WHEN status = 'Dismissed' THEN 1 END) as dismissed_reports
        FROM crime_reports cr
        $where_clause
    ");
    $stmt->execute($params);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    // Crime trends (monthly)
    $stmt = $conn->prepare("
        SELECT 
            DATE_FORMAT(created_at, '%Y-%m') as month,
            COUNT(*) as report_count,
            COUNT(CASE WHEN status = 'Solved' THEN 1 END) as solved_count
        FROM crime_reports cr
        $where_clause
        GROUP BY DATE_FORMAT(created_at, '%Y-%m')
        ORDER BY month DESC
        LIMIT 12
    ");
    $stmt->execute($params);
    $crime_trends = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Region comparison
    $stmt = $conn->prepare("
        SELECT 
            r.name as region_name,
            COUNT(cr.id) as total_reports,
            COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_reports,
            COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigating_reports,
            CASE 
                WHEN COUNT(cr.id) > 0 THEN 
                    (COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) * 100.0 / COUNT(cr.id))
                ELSE 0 
            END as solution_rate
        FROM regions r
        LEFT JOIN crime_reports cr ON r.id = cr.region_id
        " . (strpos($where_clause, 'cr.') !== false ? $where_clause : "") . "
        GROUP BY r.id, r.name
        ORDER BY total_reports DESC
    ");
    $stmt->execute($params);
    $region_comparison = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Crime type distribution
    $stmt = $conn->prepare("
        SELECT 
            crime_type,
            COUNT(*) as count,
            COUNT(CASE WHEN status = 'Solved' THEN 1 END) as solved_count
        FROM crime_reports cr
        $where_clause
        GROUP BY crime_type
        ORDER BY count DESC
        LIMIT 10
    ");
    $stmt->execute($params);
    $crime_type_distribution = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // User statistics
    $stmt = $conn->prepare("
        SELECT 
            role,
            COUNT(*) as user_count,
            COUNT(CASE WHEN approval_status = 'Verified' THEN 1 END) as verified_users,
            COUNT(CASE WHEN is_active = 1 THEN 1 END) as active_users
        FROM users
        GROUP BY role
        ORDER BY user_count DESC
    ");
    $stmt->execute();
    $user_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Recent activity
    $stmt = $conn->prepare("
        SELECT 
            action,
            details,
            created_at,
            u.full_name as user_name
        FROM activity_logs al
        LEFT JOIN users u ON al.user_id = u.id
        ORDER BY created_at DESC
        LIMIT 10
    ");
    $stmt->execute();
    $recent_activity = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get all regions for filter
    $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
    $regions_stmt->execute();
    $regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    error_log("Error fetching analytics data: " . $e->getMessage());
    // Initialize empty arrays to prevent errors
    $stats = ['total_reports' => 0, 'solved_reports' => 0, 'investigating_reports' => 0, 'closed_reports' => 0, 'pending_reports' => 0, 'dismissed_reports' => 0];
    $crime_trends = [];
    $region_comparison = [];
    $crime_type_distribution = [];
    $user_stats = [];
    $recent_activity = [];
    $regions = [];
}

// Get user info safely
$user_full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : 'User';
$user_role = isset($_SESSION['role']) ? $_SESSION['role'] : 'user';
$user_id_char = strtoupper(substr($user_full_name, 0, 1));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics - Crime Management System</title>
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

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-control {
            border-radius: 8px;
            padding: 10px 15px;
            border: 1px solid #e2e8f0;
            transition: all 0.3s;
        }

        .form-control:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }

        .filter-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }

        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }

        .analytics-header {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            border-radius: 12px;
            padding: 30px;
            margin-bottom: 20px;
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
            .stat-card {
                padding: 15px;
            }
            .stat-number {
                font-size: 1.8rem;
            }
        }

        /* Custom animations */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .fade-in {
            animation: fadeIn 0.5s ease-out;
        }

        .progress {
            height: 8px;
            border-radius: 4px;
        }

        .activity-item {
            padding: 10px 0;
            border-bottom: 1px solid #e2e8f0;
            transition: all 0.3s;
        }

        .activity-item:hover {
            background-color: #f8fafc;
        }

        .activity-item:last-child {
            border-bottom: none;
        }

        /* Export specific styles */
        .export-option-card {
            border: 2px solid #e2e8f0;
            border-radius: 8px;
            padding: 15px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
            margin-bottom: 10px;
        }

        .export-option-card:hover, .export-option-card.selected {
            border-color: var(--primary);
            background-color: #f0f9ff;
        }

        .export-option-card.selected {
            background-color: #e0f2fe;
        }

        .format-badge {
            font-size: 0.7rem;
            margin-left: 5px;
        }
    </style>
</head>
<body>
    <!-- Include Sidebar -->
    <?php include 'admin_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0">Crime Analytics Dashboard</h4>
                </div>
                <div class="d-flex align-items-center">
                    <!-- Export Dropdown -->
                    <div class="dropdown me-3">
                        <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown">
                            <i class="bi bi-download me-1"></i>Export Data
                        </button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#exportModal">
                                <i class="bi bi-file-bar-graph me-2"></i>Export Analytics
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="quickExport('crime_reports', 'csv')">
                                <i class="bi bi-file-text me-2"></i>Quick Export (CSV)
                            </a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="#" onclick="exportChartsAsImage()">
                                <i class="bi bi-image me-2"></i>Export Charts as Images
                            </a></li>
                        </ul>
                    </div>

                    <!-- Admin Actions Dropdown -->
                    <div class="dropdown me-3">
                        <button class="btn btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                            <i class="bi bi-gear me-1"></i> Admin Actions
                        </button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#addAdminModal">
                                <i class="bi bi-person-plus me-2"></i>Add Admin
                            </a></li>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#addSeniorOfficerModal">
                                <i class="bi bi-person-badge me-2"></i>Add Senior Officer
                            </a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#uploadLogoModal">
                                <i class="bi bi-upload me-2"></i>Upload Logo
                            </a></li>
                        </ul>
                    </div>
                    
                    <div class="user-avatar me-2">
                        <?php echo $user_id_char; ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($user_full_name); ?>
                            <small class="text-muted d-block">Administrator</small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="#"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="#"><i class="bi bi-gear me-2"></i>Settings</a></li>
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
                <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php echo $_SESSION['error']; unset($_SESSION['error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Analytics Header -->
        <div class="analytics-header fade-in">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h2 class="mb-2"><i class="bi bi-bar-chart me-2"></i>Crime Statistics & Analytics</h2>
                    <p class="mb-0 opacity-90">
                        <?php
                        $filter_description = "All Time";
                        if ($time_period === '7days') $filter_description = "Last 7 Days";
                        elseif ($time_period === '30days') $filter_description = "Last 30 Days";
                        elseif ($time_period === '90days') $filter_description = "Last 90 Days";
                        elseif (!empty($date_from) && !empty($date_to)) $filter_description = "Custom Range: " . date('M j, Y', strtotime($date_from)) . " - " . date('M j, Y', strtotime($date_to));
                        
                        if (!empty($region_id) && $region_id !== 'all') {
                            $region_name = "All Regions";
                            foreach ($regions as $region) {
                                if ($region['id'] == $region_id) {
                                    $region_name = $region['name'];
                                    break;
                                }
                            }
                            $filter_description .= " • " . $region_name . " Region";
                        }
                        echo $filter_description;
                        ?>
                    </p>
                </div>
                <div class="col-md-4 text-end">
                    <button class="btn btn-light me-2" data-bs-toggle="modal" data-bs-target="#filterModal">
                        <i class="bi bi-funnel me-1"></i>Filter Data
                    </button>
                    <button class="btn btn-light" onclick="window.print()">
                        <i class="bi bi-printer me-1"></i>Print Report
                    </button>
                </div>
            </div>
        </div>

        <!-- Filter Card -->
        <div class="filter-card fade-in">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">Time Period</label>
                    <select class="form-select" id="timePeriodFilter" onchange="updateFilters()">
                        <option value="all" <?php echo $time_period === 'all' ? 'selected' : ''; ?>>All Time</option>
                        <option value="7days" <?php echo $time_period === '7days' ? 'selected' : ''; ?>>Last 7 Days</option>
                        <option value="30days" <?php echo $time_period === '30days' ? 'selected' : ''; ?>>Last 30 Days</option>
                        <option value="90days" <?php echo $time_period === '90days' ? 'selected' : ''; ?>>Last 90 Days</option>
                        <option value="custom" <?php echo $time_period === 'custom' ? 'selected' : ''; ?>>Custom Range</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">Region</label>
                    <select class="form-select" id="regionFilter" onchange="updateFilters()">
                        <option value="all">All Regions</option>
                        <?php foreach($regions as $region): ?>
                            <option value="<?php echo $region['id']; ?>" <?php echo $region_id == $region['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($region['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3" id="customDateFrom" style="display: none;">
                    <label class="form-label">From Date</label>
                    <input type="date" class="form-control" id="dateFromFilter" value="<?php echo $date_from; ?>" onchange="updateFilters()">
                </div>
                <div class="col-md-3" id="customDateTo" style="display: none;">
                    <label class="form-label">To Date</label>
                    <input type="date" class="form-control" id="dateToFilter" value="<?php echo $date_to; ?>" onchange="updateFilters()">
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4 fade-in">
            <div class="col-xl-2 col-md-4">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['total_reports'] ?? 0; ?></div>
                    <div class="stat-label">Total Reports</div>
                    <i class="bi bi-file-text stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-2 col-md-4">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $stats['solved_reports'] ?? 0; ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-2 col-md-4">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['investigating_reports'] ?? 0; ?></div>
                    <div class="stat-label">Under Investigation</div>
                    <i class="bi bi-search stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-2 col-md-4">
                <div class="stat-card danger">
                    <div class="stat-number"><?php echo $stats['dismissed_reports'] ?? 0; ?></div>
                    <div class="stat-label">Dismissed Cases</div>
                    <i class="bi bi-x-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-2 col-md-4">
                <div class="stat-card info">
                    <div class="stat-number">
                        <?php 
                        $total = $stats['total_reports'] ?? 1;
                        $solved = $stats['solved_reports'] ?? 0;
                        echo $total > 0 ? round(($solved / $total) * 100) : 0;
                        ?>%
                    </div>
                    <div class="stat-label">Clearance Rate</div>
                    <i class="bi bi-graph-up stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-2 col-md-4">
                <div class="stat-card">
                    <div class="stat-number">
                        <?php 
                        $pending = $stats['pending_reports'] ?? 0;
                        echo $pending;
                        ?>
                    </div>
                    <div class="stat-label">Pending Cases</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Charts Row 1 -->
        <div class="row mb-4">
            <!-- Crime Trends -->
            <div class="col-lg-8">
                <div class="card fade-in">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Crime Trends Over Time</span>
                        <div class="btn-group btn-group-sm">
                            <button class="btn btn-outline-primary active" onclick="changeTrendChart('monthly')">Monthly</button>
                            <button class="btn btn-outline-primary" onclick="changeTrendChart('quarterly')">Quarterly</button>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="trendChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Crime Type Distribution -->
            <div class="col-lg-4">
                <div class="card fade-in">
                    <div class="card-header">Crime Type Distribution</div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="crimeTypeChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Charts Row 2 -->
        <div class="row mb-4">
            <!-- Regional Comparison -->
            <div class="col-lg-6">
                <div class="card fade-in">
                    <div class="card-header">Regional Crime Comparison</div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="regionChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <!-- User Statistics -->
            <div class="col-lg-6">
                <div class="card fade-in">
                    <div class="card-header">User Statistics</div>
                    <div class="card-body">
                        <div class="chart-container">
                            <canvas id="userChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Regional Details -->
        <div class="row mb-4">
            <div class="col-12">
                <div class="card fade-in">
                    <div class="card-header">Regional Crime Statistics</div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Region</th>
                                        <th>Total Reports</th>
                                        <th>Solved</th>
                                        <th>Under Investigation</th>
                                        <th>Solution Rate</th>
                                        <th>Trend</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($region_comparison as $region): ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo htmlspecialchars($region['region_name']); ?></strong>
                                        </td>
                                        <td><?php echo $region['total_reports']; ?></td>
                                        <td>
                                            <span class="text-success fw-bold"><?php echo $region['solved_reports']; ?></span>
                                        </td>
                                        <td>
                                            <span class="text-warning"><?php echo $region['investigating_reports']; ?></span>
                                        </td>
                                        <td>
                                            <span class="fw-bold <?php echo $region['solution_rate'] > 70 ? 'text-success' : ($region['solution_rate'] > 40 ? 'text-warning' : 'text-danger'); ?>">
                                                <?php echo round($region['solution_rate'], 1); ?>%
                                            </span>
                                        </td>
                                        <td>
                                            <?php 
                                            $trend_icon = 'bi-dash';
                                            $trend_color = 'text-muted';
                                            if ($region['solution_rate'] > 70) {
                                                $trend_icon = 'bi-arrow-up';
                                                $trend_color = 'text-success';
                                            } elseif ($region['solution_rate'] < 30) {
                                                $trend_icon = 'bi-arrow-down';
                                                $trend_color = 'text-danger';
                                            }
                                            ?>
                                            <i class="bi <?php echo $trend_icon; ?> <?php echo $trend_color; ?>"></i>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent Activity -->
        <div class="row">
            <div class="col-lg-6">
                <div class="card fade-in">
                    <div class="card-header">Recent System Activity</div>
                    <div class="card-body">
                        <div style="max-height: 400px; overflow-y: auto;">
                            <?php foreach($recent_activity as $activity): ?>
                            <div class="activity-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <p class="mb-1 fw-semibold"><?php echo htmlspecialchars($activity['action']); ?></p>
                                        <p class="mb-1 text-muted small"><?php echo htmlspecialchars($activity['details']); ?></p>
                                        <div class="d-flex justify-content-between align-items-center">
                                            <small class="text-muted">
                                                <i class="bi bi-person me-1"></i>
                                                <?php echo htmlspecialchars($activity['user_name'] ?? 'System'); ?>
                                            </small>
                                            <small class="text-muted">
                                                <?php echo date('M j, g:i A', strtotime($activity['created_at'])); ?>
                                            </small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                            <?php if (empty($recent_activity)): ?>
                                <div class="text-center text-muted py-4">
                                    <i class="bi bi-info-circle display-4 opacity-25"></i>
                                    <p class="mt-2">No recent activity</p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- User Statistics Table -->
            <div class="col-lg-6">
                <div class="card fade-in">
                    <div class="card-header">User Role Distribution</div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Role</th>
                                        <th>Total Users</th>
                                        <th>Verified</th>
                                        <th>Active</th>
                                        <th>Percentage</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $total_users = 0;
                                    foreach($user_stats as $stat) {
                                        $total_users += $stat['user_count'];
                                    }
                                    ?>
                                    <?php foreach($user_stats as $stat): ?>
                                    <tr>
                                        <td>
                                            <span class="badge 
                                                <?php 
                                                switch($stat['role']) {
                                                    case 'admin': echo 'bg-primary'; break;
                                                    case 'senior officer': echo 'bg-info'; break;
                                                    case 'officer': echo 'bg-success'; break;
                                                    default: echo 'bg-secondary';
                                                }
                                                ?>
                                            ">
                                                <?php echo ucfirst($stat['role']); ?>
                                            </span>
                                        </td>
                                        <td><?php echo $stat['user_count']; ?></td>
                                        <td><?php echo $stat['verified_users']; ?></td>
                                        <td><?php echo $stat['active_users']; ?></td>
                                        <td>
                                            <div class="progress" style="height: 8px;">
                                                <div class="progress-bar 
                                                    <?php 
                                                    switch($stat['role']) {
                                                        case 'admin': echo 'bg-primary'; break;
                                                        case 'senior officer': echo 'bg-info'; break;
                                                        case 'officer': echo 'bg-success'; break;
                                                        default: echo 'bg-secondary';
                                                    }
                                                    ?>" 
                                                    style="width: <?php echo $total_users > 0 ? round(($stat['user_count'] / $total_users) * 100) : 0; ?>%">
                                                </div>
                                            </div>
                                            <small class="text-muted">
                                                <?php echo $total_users > 0 ? round(($stat['user_count'] / $total_users) * 100) : 0; ?>%
                                            </small>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter Modal -->
    <div class="modal fade" id="filterModal" tabindex="-1" aria-labelledby="filterModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="filterModalLabel">Advanced Analytics Filters</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form id="advancedFilterForm">
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label class="form-label">Report Type</label>
                                <select class="form-select" name="report_type">
                                    <option value="overview" <?php echo $report_type === 'overview' ? 'selected' : ''; ?>>Overview Dashboard</option>
                                    <option value="regional" <?php echo $report_type === 'regional' ? 'selected' : ''; ?>>Regional Analysis</option>
                                    <option value="detailed" <?php echo $report_type === 'detailed' ? 'selected' : ''; ?>>Detailed Report</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Time Period</label>
                                <select class="form-select" name="time_period" id="modalTimePeriod">
                                    <option value="all" <?php echo $time_period === 'all' ? 'selected' : ''; ?>>All Time</option>
                                    <option value="7days" <?php echo $time_period === '7days' ? 'selected' : ''; ?>>Last 7 Days</option>
                                    <option value="30days" <?php echo $time_period === '30days' ? 'selected' : ''; ?>>Last 30 Days</option>
                                    <option value="90days" <?php echo $time_period === '90days' ? 'selected' : ''; ?>>Last 90 Days</option>
                                    <option value="custom" <?php echo $time_period === 'custom' ? 'selected' : ''; ?>>Custom Range</option>
                                </select>
                            </div>
                        </div>
                        <div class="row mb-3" id="modalCustomDates" style="display: none;">
                            <div class="col-md-6">
                                <label class="form-label">From Date</label>
                                <input type="date" class="form-control" name="date_from" value="<?php echo $date_from; ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">To Date</label>
                                <input type="date" class="form-control" name="date_to" value="<?php echo $date_to; ?>">
                            </div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-12">
                                <label class="form-label">Region Filter</label>
                                <select class="form-select" name="region_id">
                                    <option value="all">All Regions</option>
                                    <?php foreach($regions as $region): ?>
                                        <option value="<?php echo $region['id']; ?>" <?php echo $region_id == $region['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($region['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" onclick="applyAdvancedFilters()">Apply Filters</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Export Modal -->
    <div class="modal fade" id="exportModal" tabindex="-1" aria-labelledby="exportModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exportModalLabel">
                        <i class="bi bi-download me-2"></i>Export Analytics Data
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="exportForm">
                    <div class="modal-body">
                        <div class="row mb-4">
                            <div class="col-12">
                                <h6>Select Data to Export</h6>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="export-option-card" onclick="selectExportType('crime_reports')">
                                            <i class="bi bi-file-text text-primary" style="font-size: 2rem;"></i>
                                            <h6 class="mt-2">Crime Reports</h6>
                                            <small class="text-muted">Detailed crime report data</small>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="export-option-card" onclick="selectExportType('regional_stats')">
                                            <i class="bi bi-map text-success" style="font-size: 2rem;"></i>
                                            <h6 class="mt-2">Regional Statistics</h6>
                                            <small class="text-muted">Crime data by region</small>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="export-option-card" onclick="selectExportType('user_stats')">
                                            <i class="bi bi-people text-info" style="font-size: 2rem;"></i>
                                            <h6 class="mt-2">User Statistics</h6>
                                            <small class="text-muted">User and role distribution</small>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="export-option-card" onclick="selectExportType('full_report')">
                                            <i class="bi bi-bar-chart text-warning" style="font-size: 2rem;"></i>
                                            <h6 class="mt-2">Full Analytics Report</h6>
                                            <small class="text-muted">Comprehensive summary report</small>
                                        </div>
                                    </div>
                                </div>
                                <input type="hidden" name="export_type" id="export_type" value="crime_reports">
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Export Format</label>
                                    <select class="form-select" name="export_format" id="export_format">
                                        <option value="csv">CSV (Comma Separated Values)</option>
                                        <option value="excel">Excel Spreadsheet</option>
                                        <option value="pdf">PDF Document</option>
                                        <option value="json">JSON Data</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Date Range</label>
                                    <div class="form-text">
                                        Current filters applied:
                                        <br>
                                        <strong><?php 
                                            echo $time_period === 'all' ? 'All Time' : 
                                                  ($time_period === '7days' ? 'Last 7 Days' : 
                                                  ($time_period === '30days' ? 'Last 30 Days' : 
                                                  ($time_period === '90days' ? 'Last 90 Days' : 
                                                  'Custom Range')));
                                        ?></strong>
                                        <?php if (!empty($region_id) && $region_id !== 'all'): ?>
                                        <br>
                                        Region: <strong>
                                            <?php 
                                            $region_name = "All Regions";
                                            foreach ($regions as $region) {
                                                if ($region['id'] == $region_id) {
                                                    $region_name = $region['name'];
                                                    break;
                                                }
                                            }
                                            echo $region_name;
                                            ?>
                                        </strong>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            The exported data will include the current filter settings. Large datasets may take a few moments to process.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="export_data" class="btn btn-success">
                            <i class="bi bi-download me-1"></i> Export Data
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Admin Modal -->
    <div class="modal fade" id="addAdminModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Administrator</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Role</label>
                            <select class="form-select" name="role" required>
                                <option value="admin">Administrator</option>
                                <option value="senior officer">Senior Officer</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_admin" class="btn btn-primary">Add User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Senior Officer Modal -->
    <div class="modal fade" id="addSeniorOfficerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Senior Officer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Phone</label>
                            <input type="text" class="form-control" name="phone">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Police Station</label>
                            <input type="text" class="form-control" name="police_station">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Region</label>
                            <select class="form-select" name="region_id">
                                <option value="">Select Region</option>
                                <?php foreach($regions as $region): ?>
                                    <option value="<?php echo $region['id']; ?>">
                                        <?php echo htmlspecialchars($region['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_senior_officer" class="btn btn-primary">Add Senior Officer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Upload Logo Modal -->
    <div class="modal fade" id="uploadLogoModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Upload System Logo</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Select Logo Image</label>
                            <input type="file" class="form-control" name="logo" accept="image/*" required>
                            <div class="form-text">Recommended: Square image, PNG format with transparent background</div>
                        </div>
                        <?php 
                        // Get current logo for display
                        $current_logo = "";
                        try {
                            $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
                            $logo_stmt->execute();
                            $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
                            if ($logo_result && !empty($logo_result['setting_value'])) {
                                $current_logo = $logo_result['setting_value'];
                            }
                        } catch(PDOException $e) {
                            // Ignore error for display
                        }
                        ?>
                        <?php if (!empty($current_logo)): ?>
                        <div class="alert alert-info">
                            <strong>Current Logo:</strong><br>
                            <img src="<?php echo htmlspecialchars($current_logo); ?>" alt="Current Logo" style="max-height: 60px; margin-top: 10px;">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Upload Logo</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Initialize Charts
        let trendChart, crimeTypeChart, regionChart, userChart;

        // Colors for charts
        const chartColors = {
            primary: '#6366f1',
            secondary: '#10b981',
            danger: '#ef4444',
            warning: '#f59e0b',
            info: '#06b6d4',
            dark: '#1f2937',
            light: '#f8fafc'
        };

        // Initialize all charts
        function initializeCharts() {
            // Trend Chart (Monthly)
            const trendCtx = document.getElementById('trendChart').getContext('2d');
            const trendData = {
                labels: <?php echo json_encode(array_reverse(array_column($crime_trends, 'month'))); ?>,
                datasets: [{
                    label: 'Total Reports',
                    data: <?php echo json_encode(array_reverse(array_column($crime_trends, 'report_count'))); ?>,
                    borderColor: chartColors.primary,
                    backgroundColor: chartColors.primary + '20',
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4
                }, {
                    label: 'Solved Cases',
                    data: <?php echo json_encode(array_reverse(array_column($crime_trends, 'solved_count'))); ?>,
                    borderColor: chartColors.secondary,
                    backgroundColor: chartColors.secondary + '20',
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4
                }]
            };

            trendChart = new Chart(trendCtx, {
                type: 'line',
                data: trendData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                        },
                        tooltip: {
                            mode: 'index',
                            intersect: false
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: {
                                drawBorder: false
                            }
                        },
                        x: {
                            grid: {
                                display: false
                            }
                        }
                    }
                }
            });

            // Crime Type Chart
            const crimeTypeCtx = document.getElementById('crimeTypeChart').getContext('2d');
            const crimeTypeData = {
                labels: <?php echo json_encode(array_column($crime_type_distribution, 'crime_type')); ?>,
                datasets: [{
                    data: <?php echo json_encode(array_column($crime_type_distribution, 'count')); ?>,
                    backgroundColor: [
                        chartColors.primary,
                        chartColors.secondary,
                        chartColors.danger,
                        chartColors.warning,
                        chartColors.info,
                        '#8b5cf6',
                        '#f97316',
                        '#84cc16',
                        '#06b6d4',
                        '#ef4444'
                    ],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            };

            crimeTypeChart = new Chart(crimeTypeCtx, {
                type: 'doughnut',
                data: crimeTypeData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom',
                            labels: {
                                boxWidth: 12,
                                padding: 20
                            }
                        }
                    },
                    cutout: '60%'
                }
            });

            // Region Chart
            const regionCtx = document.getElementById('regionChart').getContext('2d');
            const regionData = {
                labels: <?php echo json_encode(array_column($region_comparison, 'region_name')); ?>,
                datasets: [{
                    label: 'Total Reports',
                    data: <?php echo json_encode(array_column($region_comparison, 'total_reports')); ?>,
                    backgroundColor: chartColors.primary,
                    borderColor: chartColors.primary,
                    borderWidth: 1
                }, {
                    label: 'Solved Reports',
                    data: <?php echo json_encode(array_column($region_comparison, 'solved_reports')); ?>,
                    backgroundColor: chartColors.secondary,
                    borderColor: chartColors.secondary,
                    borderWidth: 1
                }]
            };

            regionChart = new Chart(regionCtx, {
                type: 'bar',
                data: regionData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'top',
                        }
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            grid: {
                                drawBorder: false
                            }
                        },
                        x: {
                            grid: {
                                display: false
                            }
                        }
                    }
                }
            });

            // User Chart
            const userCtx = document.getElementById('userChart').getContext('2d');
            const userData = {
                labels: <?php echo json_encode(array_column($user_stats, 'role')); ?>,
                datasets: [{
                    data: <?php echo json_encode(array_column($user_stats, 'user_count')); ?>,
                    backgroundColor: [
                        chartColors.primary,
                        chartColors.info,
                        chartColors.success,
                        chartColors.warning
                    ],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            };

            userChart = new Chart(userCtx, {
                type: 'pie',
                data: userData,
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom'
                        }
                    }
                }
            });
        }

        // Filter Functions
        function updateFilters() {
            const timePeriod = document.getElementById('timePeriodFilter').value;
            const region = document.getElementById('regionFilter').value;
            const dateFrom = document.getElementById('dateFromFilter').value;
            const dateTo = document.getElementById('dateToFilter').value;

            // Show/hide custom date inputs
            const customDateFrom = document.getElementById('customDateFrom');
            const customDateTo = document.getElementById('customDateTo');
            
            if (timePeriod === 'custom') {
                customDateFrom.style.display = 'block';
                customDateTo.style.display = 'block';
            } else {
                customDateFrom.style.display = 'none';
                customDateTo.style.display = 'none';
            }

            // Build URL with filters
            let url = 'analytic.php?';
            url += 'time_period=' + timePeriod;
            url += '&region_id=' + region;
            
            if (timePeriod === 'custom' && dateFrom && dateTo) {
                url += '&date_from=' + dateFrom;
                url += '&date_to=' + dateTo;
            }

            window.location.href = url;
        }

        function applyAdvancedFilters() {
            const form = document.getElementById('advancedFilterForm');
            const formData = new FormData(form);
            
            let url = 'analytic.php?';
            for (const [key, value] of formData.entries()) {
                url += key + '=' + value + '&';
            }
            
            window.location.href = url.slice(0, -1); // Remove last '&'
        }

        function changeTrendChart(type) {
            // This would typically fetch new data from the server
            // For now, we'll just update the button states
            const buttons = document.querySelectorAll('.btn-group .btn');
            buttons.forEach(btn => {
                btn.classList.remove('active');
            });
            event.target.classList.add('active');
            
            // Show loading state
            // In a real implementation, you would fetch new data here
            console.log('Switching to ' + type + ' view');
        }

        // Export Functions
        function selectExportType(type) {
            // Remove selected class from all cards
            document.querySelectorAll('.export-option-card').forEach(card => {
                card.classList.remove('selected');
            });
            
            // Add selected class to clicked card
            event.currentTarget.classList.add('selected');
            
            // Set the hidden input value
            document.getElementById('export_type').value = type;
        }

        function quickExport(type, format) {
            // Create a temporary form for quick export
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = '';
            
            const typeInput = document.createElement('input');
            typeInput.type = 'hidden';
            typeInput.name = 'export_type';
            typeInput.value = type;
            
            const formatInput = document.createElement('input');
            formatInput.type = 'hidden';
            formatInput.name = 'export_format';
            formatInput.value = format;
            
            const submitInput = document.createElement('input');
            submitInput.type = 'hidden';
            submitInput.name = 'export_data';
            submitInput.value = '1';
            
            form.appendChild(typeInput);
            form.appendChild(formatInput);
            form.appendChild(submitInput);
            document.body.appendChild(form);
            form.submit();
        }

        function exportChartsAsImage() {
            const charts = [trendChart, crimeTypeChart, regionChart, userChart];
            const chartNames = ['crime_trends', 'crime_type_distribution', 'regional_comparison', 'user_statistics'];
            
            charts.forEach((chart, index) => {
                if (chart) {
                    const link = document.createElement('a');
                    link.download = `chart_${chartNames[index]}_${new Date().toISOString().slice(0,10)}.png`;
                    link.href = chart.toBase64Image();
                    link.click();
                }
            });
            
            // Show success message
            alert('Charts exported as PNG images successfully!');
        }

        // Modal event listeners
        document.getElementById('modalTimePeriod').addEventListener('change', function() {
            const customDates = document.getElementById('modalCustomDates');
            if (this.value === 'custom') {
                customDates.style.display = 'flex';
            } else {
                customDates.style.display = 'none';
            }
        });

        // Initialize on page load
        document.addEventListener('DOMContentLoaded', function() {
            initializeCharts();
            
            // Set initial state of custom date fields
            const timePeriod = document.getElementById('timePeriodFilter').value;
            if (timePeriod === 'custom') {
                document.getElementById('customDateFrom').style.display = 'block';
                document.getElementById('customDateTo').style.display = 'block';
            }

            // Set modal state
            const modalTimePeriod = document.getElementById('modalTimePeriod');
            if (modalTimePeriod.value === 'custom') {
                document.getElementById('modalCustomDates').style.display = 'flex';
            }

            // Set initial export type selection
            selectExportType('crime_reports');
        });

        // Auto-refresh data every 5 minutes
        setInterval(() => {
            // In a real implementation, this would refresh the charts with new data
            console.log('Refreshing analytics data...');
        }, 300000);
    </script>
</body>
</html>