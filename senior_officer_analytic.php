<?php
session_start();
require_once 'db_connection.php';

// Check if user is logged in and is a senior officer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'senior officer') {
    header('Location: login.php');
    exit();
}

// Create database connection
$database = new Database();
$pdo = $database->getConnection();

// Get user information
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Get date range filters
$start_date = isset($_GET['start_date']) ? $_GET['start_date'] : date('Y-m-01');
$end_date = isset($_GET['end_date']) ? $_GET['end_date'] : date('Y-m-t');
$region_filter = isset($_GET['region_filter']) ? $_GET['region_filter'] : '';
$crime_type_filter = isset($_GET['crime_type_filter']) ? $_GET['crime_type_filter'] : '';

// Handle report generation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['generate_report'])) {
    $report_type = $_POST['report_type'];
    $report_format = $_POST['report_format'];
    $custom_start_date = $_POST['custom_start_date'];
    $custom_end_date = $_POST['custom_end_date'];
    $custom_region = $_POST['custom_region'];
    
    generateAnalyticalReport($pdo, $report_type, $report_format, $custom_start_date, $custom_end_date, $custom_region, $user_id);
    exit();
}

// Get all regions for filters
$regions_sql = "SELECT * FROM regions ORDER BY name";
$regions_stmt = $pdo->prepare($regions_sql);
$regions_stmt->execute();
$all_regions = $regions_stmt->fetchAll();

// Get crime types for filters - using DISTINCT crime_type from crime_reports
$crime_types_sql = "SELECT DISTINCT crime_type FROM crime_reports WHERE crime_type IS NOT NULL AND crime_type != '' ORDER BY crime_type";
$crime_types_stmt = $pdo->prepare($crime_types_sql);
$crime_types_stmt->execute();
$crime_types = $crime_types_stmt->fetchAll();

// Get overall statistics - FIXED to match your schema
$stats_sql = "SELECT 
    COUNT(*) as total_reports,
    SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END) as solved_cases,
    SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END) as under_investigation,
    SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END) as closed_cases,
    SUM(CASE WHEN status = 'Dismissed' THEN 1 ELSE 0 END) as dismissed_cases,
    COUNT(DISTINCT created_by) as reporting_officers,
    COUNT(DISTINCT region_id) as regions_covered
    FROM crime_reports 
    WHERE DATE(created_at) BETWEEN ? AND ?";

$stats_params = [$start_date, $end_date];
if (!empty($region_filter)) {
    $stats_sql .= " AND region_id = ?";
    $stats_params[] = $region_filter;
}

$stats_stmt = $pdo->prepare($stats_sql);
$stats_stmt->execute($stats_params);
$overall_stats = $stats_stmt->fetch();

// Get crime distribution by type - FIXED
$crime_dist_sql = "SELECT crime_type, COUNT(*) as count 
                   FROM crime_reports 
                   WHERE DATE(created_at) BETWEEN ? AND ?";
$crime_dist_params = [$start_date, $end_date];

if (!empty($region_filter)) {
    $crime_dist_sql .= " AND region_id = ?";
    $crime_dist_params[] = $region_filter;
}

if (!empty($crime_type_filter)) {
    $crime_dist_sql .= " AND crime_type = ?";
    $crime_dist_params[] = $crime_type_filter;
}

$crime_dist_sql .= " GROUP BY crime_type ORDER BY count DESC";
$crime_dist_stmt = $pdo->prepare($crime_dist_sql);
$crime_dist_stmt->execute($crime_dist_params);
$crime_distribution = $crime_dist_stmt->fetchAll();

// Get status distribution - FIXED
$status_dist_sql = "SELECT status, COUNT(*) as count 
                    FROM crime_reports 
                    WHERE DATE(created_at) BETWEEN ? AND ?";
$status_dist_params = [$start_date, $end_date];

if (!empty($region_filter)) {
    $status_dist_sql .= " AND region_id = ?";
    $status_dist_params[] = $region_filter;
}

$status_dist_sql .= " GROUP BY status ORDER BY count DESC";
$status_dist_stmt = $pdo->prepare($status_dist_sql);
$status_dist_stmt->execute($status_dist_params);
$status_distribution = $status_dist_stmt->fetchAll();

// Get regional distribution - FIXED to match your schema
$regional_dist_sql = "SELECT r.name as region_name, COUNT(cr.id) as crime_count 
                      FROM crime_reports cr 
                      LEFT JOIN regions r ON cr.region_id = r.id 
                      WHERE DATE(cr.created_at) BETWEEN ? AND ?";
$regional_dist_params = [$start_date, $end_date];

if (!empty($region_filter)) {
    $regional_dist_sql .= " AND cr.region_id = ?";
    $regional_dist_params[] = $region_filter;
}

$regional_dist_sql .= " GROUP BY r.id, r.name ORDER BY crime_count DESC";
$regional_dist_stmt = $pdo->prepare($regional_dist_sql);
$regional_dist_stmt->execute($regional_dist_params);
$regional_distribution = $regional_dist_stmt->fetchAll();

// Get monthly trend data - FIXED to use created_at
$monthly_trend_sql = "SELECT 
    DATE_FORMAT(created_at, '%Y-%m') as month,
    COUNT(*) as crime_count
    FROM crime_reports 
    WHERE created_at BETWEEN DATE_SUB(?, INTERVAL 11 MONTH) AND ?
    GROUP BY DATE_FORMAT(created_at, '%Y-%m')
    ORDER BY month ASC LIMIT 12";

$monthly_trend_params = [$end_date . ' 23:59:59', $end_date . ' 23:59:59'];
$monthly_trend_stmt = $pdo->prepare($monthly_trend_sql);
$monthly_trend_stmt->execute($monthly_trend_params);
$monthly_trend = $monthly_trend_stmt->fetchAll();

// Get top districts with highest crime rates - FIXED
$top_districts_sql = "SELECT d.name as district_name, r.name as region_name, COUNT(cr.id) as crime_count 
                      FROM crime_reports cr 
                      LEFT JOIN districts d ON cr.district_id = d.id 
                      LEFT JOIN regions r ON cr.region_id = r.id 
                      WHERE DATE(cr.created_at) BETWEEN ? AND ? AND d.name IS NOT NULL";
$top_districts_params = [$start_date, $end_date];

if (!empty($region_filter)) {
    $top_districts_sql .= " AND cr.region_id = ?";
    $top_districts_params[] = $region_filter;
}

$top_districts_sql .= " GROUP BY d.id, d.name, r.name ORDER BY crime_count DESC LIMIT 10";
$top_districts_stmt = $pdo->prepare($top_districts_sql);
$top_districts_stmt->execute($top_districts_params);
$top_districts = $top_districts_stmt->fetchAll();

// Get officer performance - FIXED to match your user roles and relationships
$officer_performance_sql = "SELECT 
    u.full_name, 
    COUNT(cr.id) as cases_handled,
    SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) as solved_cases,
    CASE 
        WHEN COUNT(cr.id) > 0 THEN ROUND((SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) / COUNT(cr.id)) * 100, 2)
        ELSE 0 
    END as success_rate
    FROM crime_reports cr 
    LEFT JOIN users u ON cr.created_by = u.id 
    WHERE DATE(cr.created_at) BETWEEN ? AND ? AND u.role = 'officer'";
$officer_performance_params = [$start_date, $end_date];

if (!empty($region_filter)) {
    $officer_performance_sql .= " AND cr.region_id = ?";
    $officer_performance_params[] = $region_filter;
}

$officer_performance_sql .= " GROUP BY u.id, u.full_name HAVING cases_handled > 0 ORDER BY success_rate DESC LIMIT 10";
$officer_performance_stmt = $pdo->prepare($officer_performance_sql);
$officer_performance_stmt->execute($officer_performance_params);
$officer_performance = $officer_performance_stmt->fetchAll();

// Function to generate analytical reports - UPDATED with PDF support
function generateAnalyticalReport($pdo, $type, $format, $start_date, $end_date, $region_id, $user_id) {
    $sql = "SELECT 
        cr.report_number,
        cr.crime_type,
        cr.status,
        cr.severity,
        DATE(cr.created_at) as report_date,
        cr.incident_date,
        r.name as region_name,
        d.name as district_name,
        u.full_name as officer_name,
        cr.reporter_name,
        cr.description
        FROM crime_reports cr
        LEFT JOIN regions r ON cr.region_id = r.id
        LEFT JOIN districts d ON cr.district_id = d.id
        LEFT JOIN users u ON cr.created_by = u.id
        WHERE DATE(cr.created_at) BETWEEN ? AND ?";
    
    $params = [$start_date, $end_date];
    
    if (!empty($region_id)) {
        $sql .= " AND cr.region_id = ?";
        $params[] = $region_id;
    }
    
    if ($type === 'solved_cases') {
        $sql .= " AND cr.status = 'Solved'";
    } elseif ($type === 'pending_cases') {
        $sql .= " AND cr.status = 'Under Investigation'";
    } elseif ($type === 'high_severity') {
        $sql .= " AND cr.severity = 'high'";
    }
    
    $sql .= " ORDER BY cr.created_at DESC";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $report_data = $stmt->fetchAll();
    
    // Log the activity - function is in db_connection.php
    logActivity($pdo, $user_id, 'Analytical report generated', "Generated $type report for period $start_date to $end_date");
    
    if ($format === 'csv') {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="crime_analytics_' . $type . '_' . date('Y-m-d') . '.csv"');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Report Number', 'Crime Type', 'Status', 'Severity', 'Report Date', 'Incident Date', 'Region', 'District', 'Officer', 'Reporter', 'Description']);
        
        foreach ($report_data as $row) {
            fputcsv($output, [
                $row['report_number'] ?? 'N/A',
                $row['crime_type'] ?? 'N/A',
                $row['status'] ?? 'N/A',
                $row['severity'] ?? 'N/A',
                $row['report_date'] ?? 'N/A',
                $row['incident_date'] ?? 'N/A',
                $row['region_name'] ?? 'N/A',
                $row['district_name'] ?? 'N/A',
                $row['officer_name'] ?? 'N/A',
                $row['reporter_name'] ?? 'N/A',
                $row['description'] ?? 'N/A'
            ]);
        }
        fclose($output);
        exit();
        
    } elseif ($format === 'pdf') {
        // Generate PDF using Dompdf
        require_once 'vendor/autoload.php';
        
        $dompdf = new Dompdf\Dompdf();
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->set_option('isRemoteEnabled', true);
        
        $html = generatePDFHtml($report_data, $type, $start_date, $end_date, $region_id);
        
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        
        $filename = "crime_analytics_" . $type . "_" . date('Y-m-d') . ".pdf";
        $dompdf->stream($filename, array("Attachment" => true));
        exit();
    }
}

// Function to generate PDF HTML content
function generatePDFHtml($report_data, $type, $start_date, $end_date, $region_id) {
    $report_title = ucfirst(str_replace('_', ' ', $type)) . " Report";
    
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title>' . $report_title . '</title>
        <style>
            body { font-family: Arial, sans-serif; margin: 20px; }
            .header { text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 10px; }
            .header h1 { margin: 0; color: #333; }
            .header p { margin: 5px 0; color: #666; }
            table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
            th { background-color: #f2f2f2; font-weight: bold; }
            tr:nth-child(even) { background-color: #f9f9f9; }
            .summary { margin-bottom: 20px; padding: 15px; background-color: #f8f9fa; border-radius: 5px; }
            .footer { margin-top: 30px; text-align: center; color: #666; font-size: 12px; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>Crime Analytics - ' . $report_title . '</h1>
            <p>Period: ' . $start_date . ' to ' . $end_date . '</p>
            <p>Generated on: ' . date('Y-m-d H:i:s') . '</p>
        </div>
        
        <div class="summary">
            <p><strong>Total Records:</strong> ' . count($report_data) . '</p>
            <p><strong>Report Type:</strong> ' . $report_title . '</p>
        </div>';
    
    if (!empty($report_data)) {
        $html .= '
        <table>
            <thead>
                <tr>
                    <th>Report #</th>
                    <th>Crime Type</th>
                    <th>Status</th>
                    <th>Severity</th>
                    <th>Report Date</th>
                    <th>Incident Date</th>
                    <th>Region</th>
                    <th>District</th>
                    <th>Officer</th>
                    <th>Reporter</th>
                </tr>
            </thead>
            <tbody>';
        
        foreach ($report_data as $row) {
            $html .= '
                <tr>
                    <td>' . ($row['report_number'] ?? 'N/A') . '</td>
                    <td>' . ($row['crime_type'] ?? 'N/A') . '</td>
                    <td>' . ($row['status'] ?? 'N/A') . '</td>
                    <td>' . ($row['severity'] ?? 'N/A') . '</td>
                    <td>' . ($row['report_date'] ?? 'N/A') . '</td>
                    <td>' . ($row['incident_date'] ?? 'N/A') . '</td>
                    <td>' . ($row['region_name'] ?? 'N/A') . '</td>
                    <td>' . ($row['district_name'] ?? 'N/A') . '</td>
                    <td>' . ($row['officer_name'] ?? 'N/A') . '</td>
                    <td>' . ($row['reporter_name'] ?? 'N/A') . '</td>
                </tr>';
        }
        
        $html .= '
            </tbody>
        </table>';
    } else {
        $html .= '<p style="text-align: center; color: #666; margin: 40px 0;">No data available for the selected criteria.</p>';
    }
    
    $html .= '
        <div class="footer">
            <p>Generated by Crime Management System</p>
        </div>
    </body>
    </html>';
    
    return $html;
}

// Calculate percentages
$solved_percentage = $overall_stats['total_reports'] > 0 ? 
    round(($overall_stats['solved_cases'] / $overall_stats['total_reports']) * 100, 1) : 0;
$investigation_percentage = $overall_stats['total_reports'] > 0 ? 
    round(($overall_stats['under_investigation'] / $overall_stats['total_reports']) * 100, 1) : 0;

// Handle direct CSV export via GET
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $type = $_GET['type'] ?? 'overview';
    $start_date_export = $_GET['start'] ?? $start_date;
    $end_date_export = $_GET['end'] ?? $end_date;
    $region_id_export = $_GET['region'] ?? '';
    
    generateAnalyticalReport($pdo, $type, 'csv', $start_date_export, $end_date_export, $region_id_export, $user_id);
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics Dashboard - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        .card {
            box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
            border: 1px solid rgba(0, 0, 0, 0.125);
            margin-bottom: 1.5rem;
        }
        .stat-card {
            text-align: center;
            padding: 1.5rem;
        }
        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
        }
        .stat-label {
            color: #6c757d;
            font-size: 0.9rem;
        }
        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }
        .progress {
            height: 8px;
        }
        .sidebar {
            background: #1e293b;
            color: white;
            height: 100vh;
            position: fixed;
            padding: 0;
            box-shadow: 3px 0 15px rgba(0,0,0,0.1);
            z-index: 1000;
            display: flex;
            flex-direction: column;
            width: 280px;
        }
        .main-content {
            margin-left: 280px;
            padding: 20px;
            min-height: 100vh;
            background-color: #f8f9fa;
        }
        @media (max-width: 992px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
        }
        @media (max-width: 768px) {
            .stat-number { font-size: 2rem; }
            .chart-container { height: 250px; }
            .card-body { padding: 1rem; }
        }
        @media (max-width: 576px) {
            .stat-number { font-size: 1.5rem; }
            .card-body { padding: 0.75rem; }
            .btn-responsive { 
                font-size: 0.875rem; 
                padding: 0.375rem 0.75rem; 
            }
        }
        .table-responsive {
            overflow-x: auto;
        }
        .mobile-stack {
            display: flex;
            flex-direction: column;
            gap: 1rem;
        }
        .sidebar {
    background: #1e293b;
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
    background: #6366f1;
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

.user-avatar {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: #6366f1;
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: bold;
}

/* Custom scrollbar for sidebar */
.sidebar-content::-webkit-scrollbar {
    width: 8px;
}

.sidebar-content::-webkit-scrollbar-track {
    background: #1a2332;
    border-radius: 4px;
}

.sidebar-content::-webkit-scrollbar-thumb {
    background: #6366f1;
    border-radius: 4px;
}

.sidebar-content::-webkit-scrollbar-thumb:hover {
    background: #4f46e5;
}

/* Firefox scrollbar */
.sidebar-content {
    scrollbar-width: thin;
    scrollbar-color: #6366f1 #1a2332;
}
    </style>
</head>
<body>
    <div class="d-flex flex-column flex-lg-row">
        <?php include 'senior_officer_sidebar.php'; ?>

        <div class="main-content flex-grow-1">
            <div class="container-fluid">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2">Analytics Dashboard</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button class="btn btn-primary btn-responsive" data-bs-toggle="modal" data-bs-target="#generateReportModal">
                            <i class="fas fa-chart-bar"></i> Generate Report
                        </button>
                    </div>
                </div>

                <!-- Success/Error Messages -->
                <?php if (isset($_SESSION['success_message'])): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <?= $_SESSION['success_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['success_message']); ?>
                <?php endif; ?>

                <?php if (isset($_SESSION['error_message'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <?= $_SESSION['error_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['error_message']); ?>
                <?php endif; ?>

                <?php if (isset($_SESSION['info_message'])): ?>
                    <div class="alert alert-info alert-dismissible fade show" role="alert">
                        <?= $_SESSION['info_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['info_message']); ?>
                <?php endif; ?>

                <!-- Filters -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">Filters</h5>
                    </div>
                    <div class="card-body">
                        <form method="GET" class="row g-3">
                            <div class="col-md-3 col-sm-6">
                                <label for="start_date" class="form-label">Start Date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date" value="<?= $start_date ?>">
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <label for="end_date" class="form-label">End Date</label>
                                <input type="date" class="form-control" id="end_date" name="end_date" value="<?= $end_date ?>">
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <label for="region_filter" class="form-label">Region</label>
                                <select class="form-select" id="region_filter" name="region_filter">
                                    <option value="">All Regions</option>
                                    <?php foreach ($all_regions as $region): ?>
                                        <option value="<?= $region['id'] ?>" <?= $region_filter == $region['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($region['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 col-sm-6">
                                <label for="crime_type_filter" class="form-label">Crime Type</label>
                                <select class="form-select" id="crime_type_filter" name="crime_type_filter">
                                    <option value="">All Crime Types</option>
                                    <?php foreach ($crime_types as $crime_type): ?>
                                        <option value="<?= $crime_type['crime_type'] ?>" <?= $crime_type_filter == $crime_type['crime_type'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($crime_type['crime_type']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-primary btn-responsive">Apply Filters</button>
                                <a href="senior_officer_analytic.php" class="btn btn-outline-secondary btn-responsive">Reset</a>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Overview Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-primary"><?= $overall_stats['total_reports'] ?? 0 ?></div>
                            <div class="stat-label">Total Crime Reports</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-success"><?= $overall_stats['solved_cases'] ?? 0 ?></div>
                            <div class="stat-label">Solved Cases</div>
                            <small class="text-muted"><?= $solved_percentage ?>% of total</small>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-warning"><?= $overall_stats['under_investigation'] ?? 0 ?></div>
                            <div class="stat-label">Under Investigation</div>
                            <small class="text-muted"><?= $investigation_percentage ?>% of total</small>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-info"><?= $overall_stats['reporting_officers'] ?? 0 ?></div>
                            <div class="stat-label">Active Officers</div>
                        </div>
                    </div>
                </div>

                <!-- Charts -->
                <div class="row">
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Crime Type Distribution</h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="crimeDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Case Status Distribution</h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="statusDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-lg-8 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Monthly Crime Trend</h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="monthlyTrendChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-4 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Regional Distribution</h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="regionalDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Detailed Tables -->
                <div class="row">
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Top Districts by Crime Rate</h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>District</th>
                                                <th>Region</th>
                                                <th>Crime Count</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($top_districts)): ?>
                                                <?php foreach ($top_districts as $district): ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars($district['district_name']) ?></td>
                                                        <td><?= htmlspecialchars($district['region_name']) ?></td>
                                                        <td><span class="badge bg-danger"><?= $district['crime_count'] ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="3" class="text-center text-muted">No district data available</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">Top Performing Officers</h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Officer</th>
                                                <th>Cases</th>
                                                <th>Solved</th>
                                                <th>Success Rate</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (!empty($officer_performance)): ?>
                                                <?php foreach ($officer_performance as $officer): ?>
                                                    <tr>
                                                        <td><?= htmlspecialchars($officer['full_name']) ?></td>
                                                        <td><?= $officer['cases_handled'] ?></td>
                                                        <td><?= $officer['solved_cases'] ?></td>
                                                        <td>
                                                            <div class="progress">
                                                                <div class="progress-bar bg-success" style="width: <?= $officer['success_rate'] ?>%">
                                                                    <?= $officer['success_rate'] ?>%
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted">No officer performance data available</td>
                                                </tr>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Generate Report Modal -->
    <div class="modal fade" id="generateReportModal" tabindex="-1" aria-labelledby="generateReportModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="">
                    <div class="modal-header">
                        <h5 class="modal-title" id="generateReportModalLabel">Generate Analytical Report</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="report_type" class="form-label">Report Type</label>
                            <select class="form-select" id="report_type" name="report_type" required>
                                <option value="overview">Overview Report</option>
                                <option value="solved_cases">Solved Cases Report</option>
                                <option value="pending_cases">Pending Cases Report</option>
                                <option value="high_severity">High Severity Cases</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label for="report_format" class="form-label">Format</label>
                            <select class="form-select" id="report_format" name="report_format" required>
                                <option value="csv">CSV</option>
                                <option value="pdf">PDF</option>
                            </select>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="custom_start_date" class="form-label">Start Date</label>
                                <input type="date" class="form-control" id="custom_start_date" name="custom_start_date" value="<?= $start_date ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="custom_end_date" class="form-label">End Date</label>
                                <input type="date" class="form-control" id="custom_end_date" name="custom_end_date" value="<?= $end_date ?>" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="custom_region" class="form-label">Region (Optional)</label>
                            <select class="form-select" id="custom_region" name="custom_region">
                                <option value="">All Regions</option>
                                <?php foreach ($all_regions as $region): ?>
                                    <option value="<?= $region['id'] ?>"><?= htmlspecialchars($region['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="generate_report" class="btn btn-primary">Generate Report</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Crime Distribution Chart
            <?php if (!empty($crime_distribution)): ?>
            new Chart(document.getElementById('crimeDistributionChart').getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: [<?php 
                        $labels = [];
                        foreach ($crime_distribution as $crime) {
                            $labels[] = "'" . addslashes($crime['crime_type']) . "'";
                        }
                        echo implode(', ', $labels);
                    ?>],
                    datasets: [{
                        data: [<?php 
                            $data = [];
                            foreach ($crime_distribution as $crime) {
                                $data[] = $crime['count'];
                            }
                            echo implode(', ', $data);
                        ?>],
                        backgroundColor: ['#FF6384', '#36A2EB', '#FFCE56', '#4BC0C0', '#9966FF', '#FF9F40', '#FF6384', '#C9CBCF']
                    }]
                },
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
            <?php else: ?>
            document.getElementById('crimeDistributionChart').innerHTML = '<div class="text-center text-muted p-4">No crime distribution data available</div>';
            <?php endif; ?>

            // Status Distribution Chart
            <?php if (!empty($status_distribution)): ?>
            new Chart(document.getElementById('statusDistributionChart').getContext('2d'), {
                type: 'pie',
                data: {
                    labels: [<?php 
                        $labels = [];
                        foreach ($status_distribution as $status) {
                            $labels[] = "'" . addslashes($status['status']) . "'";
                        }
                        echo implode(', ', $labels);
                    ?>],
                    datasets: [{
                        data: [<?php 
                            $data = [];
                            foreach ($status_distribution as $status) {
                                $data[] = $status['count'];
                            }
                            echo implode(', ', $data);
                        ?>],
                        backgroundColor: ['#28a745', '#ffc107', '#17a2b8', '#dc3545']
                    }]
                },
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
            <?php else: ?>
            document.getElementById('statusDistributionChart').innerHTML = '<div class="text-center text-muted p-4">No status distribution data available</div>';
            <?php endif; ?>

            // Monthly Trend Chart
            <?php if (!empty($monthly_trend)): ?>
            new Chart(document.getElementById('monthlyTrendChart').getContext('2d'), {
                type: 'line',
                data: {
                    labels: [<?php 
                        $labels = [];
                        foreach ($monthly_trend as $trend) {
                            $labels[] = "'" . date('M Y', strtotime($trend['month'] . '-01')) . "'";
                        }
                        echo implode(', ', $labels);
                    ?>],
                    datasets: [{
                        label: 'Crime Reports',
                        data: [<?php 
                            $data = [];
                            foreach ($monthly_trend as $trend) {
                                $data[] = $trend['crime_count'];
                            }
                            echo implode(', ', $data);
                        ?>],
                        borderColor: '#36A2EB',
                        backgroundColor: 'rgba(54, 162, 235, 0.1)',
                        fill: true,
                        tension: 0.4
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
            <?php else: ?>
            document.getElementById('monthlyTrendChart').innerHTML = '<div class="text-center text-muted p-4">No trend data available</div>';
            <?php endif; ?>

            // Regional Distribution Chart
            <?php if (!empty($regional_distribution)): ?>
            new Chart(document.getElementById('regionalDistributionChart').getContext('2d'), {
                type: 'bar',
                data: {
                    labels: [<?php 
                        $labels = [];
                        foreach ($regional_distribution as $region) {
                            $labels[] = "'" . addslashes($region['region_name']) . "'";
                        }
                        echo implode(', ', $labels);
                    ?>],
                    datasets: [{
                        label: 'Crime Count',
                        data: [<?php 
                            $data = [];
                            foreach ($regional_distribution as $region) {
                                $data[] = $region['crime_count'];
                            }
                            echo implode(', ', $data);
                        ?>],
                        backgroundColor: '#17a2b8'
                    }]
                },
                options: { 
                    responsive: true, 
                    maintainAspectRatio: false,
                    indexAxis: 'y'
                }
            });
            <?php else: ?>
            document.getElementById('regionalDistributionChart').innerHTML = '<div class="text-center text-muted p-4">No regional data available</div>';
            <?php endif; ?>
        });
    </script>
</body>
</html>