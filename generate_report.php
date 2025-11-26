<?php
// generate_report.php
require_once 'db_connection.php';
session_start();

// Check authentication
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'senior officer') {
    header("Location: login.php");
    exit();
}

// Include Dompdf autoload
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use Dompdf\Options;

$session = $_SESSION;
$database = new Database();
$conn = $database->getConnection();

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['generate_report'])) {
    $report_type = $_POST['report_type'] ?? 'overview';
    $region_id = $_POST['region_id'] ?? null;
    $time_period = $_POST['time_period'] ?? 'all';
    $date_from = $_POST['date_from'] ?? null;
    $date_to = $_POST['date_to'] ?? null;
    $format = $_POST['format'] ?? 'pdf';
    
    // Get senior officer's region
    $senior_officer_region = null;
    try {
        $region_stmt = $conn->prepare("SELECT region_id FROM users WHERE id = ?");
        $region_stmt->execute([$session['user_id']]);
        $region_result = $region_stmt->fetch();
        $senior_officer_region = $region_result['region_id'] ?? null;
    } catch(PDOException $e) {
        // Continue without region restriction if error
    }
    
    // Build query conditions
    $where_conditions = [];
    $params = [];
    
    // Region filter
    if ($region_id && $region_id !== '') {
        $where_conditions[] = "cr.region_id = ?";
        $params[] = $region_id;
    } elseif ($senior_officer_region) {
        $where_conditions[] = "cr.region_id = ?";
        $params[] = $senior_officer_region;
    }
    
    // Date filter
    if ($time_period === 'custom' && $date_from && $date_to) {
        $where_conditions[] = "cr.report_date BETWEEN ? AND ?";
        $params[] = $date_from;
        $params[] = $date_to;
    } elseif ($time_period !== 'all') {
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
        }
    }
    
    $where_clause = "";
    if (!empty($where_conditions)) {
        $where_clause = "WHERE " . implode(" AND ", $where_conditions);
    }
    
    try {
        // Get report data - FIXED: Use created_by instead of officer_id
        $query = "
            SELECT 
                cr.*,
                r.name as region_name,
                u.full_name as officer_name,
                cr.created_at as report_created
            FROM crime_reports cr
            LEFT JOIN regions r ON cr.region_id = r.id
            LEFT JOIN users u ON cr.created_by = u.id
            $where_clause
            ORDER BY cr.report_date DESC
        ";
        
        $stmt = $conn->prepare($query);
        $stmt->execute($params);
        $report_data = $stmt->fetchAll();
        
        // Get summary statistics
        $summary_query = "
            SELECT 
                COUNT(*) as total_reports,
                COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_count,
                COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigating_count,
                COUNT(CASE WHEN cr.status = 'Closed' THEN 1 END) as closed_count,
                COUNT(CASE WHEN cr.status = 'Dismissed' THEN 1 END) as dismissed_count,
                COUNT(CASE WHEN cr.severity = 'High' THEN 1 END) as high_severity,
                COUNT(CASE WHEN cr.severity = 'Medium' THEN 1 END) as medium_severity,
                COUNT(CASE WHEN cr.severity = 'Low' THEN 1 END) as low_severity
            FROM crime_reports cr
            $where_clause
        ";
        
        $summary_stmt = $conn->prepare($summary_query);
        $summary_stmt->execute($params);
        $summary = $summary_stmt->fetch();
        
        // Get crime type distribution
        $crime_type_query = "
            SELECT crime_type, COUNT(*) as count 
            FROM crime_reports cr
            $where_clause
            GROUP BY crime_type 
            ORDER BY count DESC
        ";
        
        $crime_type_stmt = $conn->prepare($crime_type_query);
        $crime_type_stmt->execute($params);
        $crime_types = $crime_type_stmt->fetchAll();
        
        // Get region name for report
        $region_name = "All Regions";
        if ($region_id) {
            $region_stmt = $conn->prepare("SELECT name FROM regions WHERE id = ?");
            $region_stmt->execute([$region_id]);
            $region_result = $region_stmt->fetch();
            $region_name = $region_result['name'] ?? "Region $region_id";
        }
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Report generated', "Type: $report_type, Format: $format, Region: $region_id");
        
        // Generate report based on format
        if ($format === 'pdf') {
            generatePDFWithDompdf($report_data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name);
        } elseif ($format === 'csv') {
            generateCSVReport($report_data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name);
        }
        
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error generating report: " . $e->getMessage();
        header("Location: senior_officer_dashboard.php");
        exit();
    }
}

function generatePDFWithDompdf($data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name) {
    // Configure Dompdf
    $options = new Options();
    $options->set('isHtml5ParserEnabled', true);
    $options->set('isRemoteEnabled', true);
    $options->set('defaultFont', 'Arial');
    
    $dompdf = new Dompdf($options);
    
    // Generate HTML content
    $html = generatePDFHTML($data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name);
    
    // Load HTML content
    $dompdf->loadHtml($html);
    
    // Set paper size and orientation
    $dompdf->setPaper('A4', 'portrait');
    
    // Render PDF
    $dompdf->render();
    
    // Generate filename
    $filename = "crime_report_" . date('Y-m-d_His') . ".pdf";
    
    // Output PDF
    $dompdf->stream($filename, [
        'Attachment' => true,
        'compress' => true
    ]);
    
    exit;
}

function generatePDFHTML($data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name) {
    $title = strtoupper($report_type) . " CRIME REPORT";
    $date_range = "";
    if ($date_from && $date_to) {
        $date_range = "Period: " . date('M j, Y', strtotime($date_from)) . " to " . date('M j, Y', strtotime($date_to));
    } else {
        $date_range = "Period: All Time";
    }
    
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
        <title>Crime Report</title>
        <style>
            body { 
                font-family: Arial, sans-serif; 
                margin: 20px; 
                color: #333;
                font-size: 12px;
                line-height: 1.4;
            }
            .header { 
                text-align: center; 
                border-bottom: 3px solid #333; 
                padding-bottom: 15px; 
                margin-bottom: 20px; 
            }
            .header h1 { 
                color: #2c3e50; 
                margin-bottom: 5px;
                font-size: 20px;
            }
            .header .subtitle { 
                color: #7f8c8d; 
                font-size: 12px;
                margin: 2px 0;
            }
            .summary { 
                background: #f8f9fa; 
                padding: 15px; 
                border: 1px solid #ddd;
                margin-bottom: 20px; 
            }
            .summary h2 {
                margin-top: 0;
                font-size: 14px;
                color: #2c3e50;
            }
            .summary-grid { 
                display: table;
                width: 100%;
                border-collapse: collapse;
            }
            .stat-row {
                display: table-row;
            }
            .stat-card { 
                display: table-cell;
                background: white; 
                padding: 10px; 
                border: 1px solid #ddd;
                text-align: center;
                vertical-align: middle;
            }
            .stat-number { 
                font-size: 16px; 
                font-weight: bold; 
                color: #2c3e50;
                display: block;
            }
            .stat-label { 
                font-size: 10px; 
                color: #7f8c8d;
                display: block;
            }
            table { 
                width: 100%; 
                border-collapse: collapse; 
                margin: 15px 0;
                font-size: 10px;
            }
            th { 
                background: #34495e; 
                color: white; 
                padding: 8px; 
                text-align: left; 
                font-weight: bold;
                border: 1px solid #2c3e50;
            }
            td { 
                padding: 6px; 
                border: 1px solid #ddd; 
            }
            tr:nth-child(even) { 
                background: #f8f9fa; 
            }
            .section { 
                margin-bottom: 20px; 
                page-break-inside: avoid;
            }
            .section-title { 
                background: #ecf0f1; 
                padding: 8px 12px; 
                border-left: 4px solid #3498db; 
                margin-bottom: 10px;
                font-weight: bold;
                font-size: 13px;
            }
            .footer { 
                margin-top: 30px; 
                text-align: center; 
                color: #7f8c8d; 
                font-size: 10px; 
                border-top: 1px solid #ddd; 
                padding-top: 10px; 
            }
            .badge { 
                padding: 2px 6px; 
                border-radius: 3px; 
                font-size: 9px; 
                font-weight: bold;
                display: inline-block;
            }
            .badge-solved { background: #27ae60; color: white; }
            .badge-investigating { background: #f39c12; color: white; }
            .badge-closed { background: #95a5a6; color: white; }
            .badge-dismissed { background: #e74c3c; color: white; }
            .text-center { text-align: center; }
            .mb-10 { margin-bottom: 10px; }
            .page-break { page-break-before: always; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>' . $title . '</h1>
            <div class="subtitle">' . $date_range . '</div>
            <div class="subtitle">Region: ' . htmlspecialchars($region_name) . '</div>
            <div class="subtitle">Generated on: ' . date('F j, Y g:i A') . '</div>
        </div>
        
        <div class="summary">
            <h2>Executive Summary</h2>
            <div class="summary-grid">
                <div class="stat-row">
                    <div class="stat-card">
                        <span class="stat-number">' . $summary['total_reports'] . '</span>
                        <span class="stat-label">Total Reports</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-number">' . $summary['solved_count'] . '</span>
                        <span class="stat-label">Cases Solved</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-number">' . $summary['investigating_count'] . '</span>
                        <span class="stat-label">Under Investigation</span>
                    </div>
                    <div class="stat-card">
                        <span class="stat-number">' . $summary['high_severity'] . '</span>
                        <span class="stat-label">High Severity</span>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="section">
            <div class="section-title">Crime Type Distribution</div>
            <table>
                <thead>
                    <tr>
                        <th>Crime Type</th>
                        <th>Number of Cases</th>
                        <th>Percentage</th>
                    </tr>
                </thead>
                <tbody>';
    
    $total_cases = $summary['total_reports'];
    foreach ($crime_types as $crime) {
        $percentage = $total_cases > 0 ? round(($crime['count'] / $total_cases) * 100, 2) : 0;
        $html .= '
                    <tr>
                        <td>' . htmlspecialchars($crime['crime_type']) . '</td>
                        <td class="text-center">' . $crime['count'] . '</td>
                        <td class="text-center">' . $percentage . '%</td>
                    </tr>';
    }
    
    $html .= '
                </tbody>
            </table>
        </div>
        
        <div class="section">
            <div class="section-title">Status Overview</div>
            <table>
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Count</th>
                        <th>Percentage</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Solved</td>
                        <td class="text-center">' . $summary['solved_count'] . '</td>
                        <td class="text-center">' . ($total_cases > 0 ? round(($summary['solved_count'] / $total_cases) * 100, 2) : 0) . '%</td>
                    </tr>
                    <tr>
                        <td>Under Investigation</td>
                        <td class="text-center">' . $summary['investigating_count'] . '</td>
                        <td class="text-center">' . ($total_cases > 0 ? round(($summary['investigating_count'] / $total_cases) * 100, 2) : 0) . '%</td>
                    </tr>
                    <tr>
                        <td>Closed</td>
                        <td class="text-center">' . $summary['closed_count'] . '</td>
                        <td class="text-center">' . ($total_cases > 0 ? round(($summary['closed_count'] / $total_cases) * 100, 2) : 0) . '%</td>
                    </tr>
                    <tr>
                        <td>Dismissed</td>
                        <td class="text-center">' . $summary['dismissed_count'] . '</td>
                        <td class="text-center">' . ($total_cases > 0 ? round(($summary['dismissed_count'] / $total_cases) * 100, 2) : 0) . '%</td>
                    </tr>
                </tbody>
            </table>
        </div>';
    
    // Only show detailed data if there are records
    if (!empty($data)) {
        $html .= '
        <div class="section">
            <div class="section-title">Detailed Case Report (' . count($data) . ' cases)</div>
            <table>
                <thead>
                    <tr>
                        <th>Case ID</th>
                        <th>Crime Type</th>
                        <th>Region</th>
                        <th>Status</th>
                        <th>Severity</th>
                        <th>Report Date</th>
                    </tr>
                </thead>
                <tbody>';
        
        foreach ($data as $row) {
            $status_class = 'badge-investigating';
            switch($row['status']) {
                case 'Solved': $status_class = 'badge-solved'; break;
                case 'Closed': $status_class = 'badge-closed'; break;
                case 'Dismissed': $status_class = 'badge-dismissed'; break;
                default: $status_class = 'badge-investigating';
            }
            
            $html .= '
                    <tr>
                        <td>' . htmlspecialchars($row['report_number'] ?? 'CR-' . $row['id']) . '</td>
                        <td>' . htmlspecialchars($row['crime_type']) . '</td>
                        <td>' . htmlspecialchars($row['region_name'] ?? 'N/A') . '</td>
                        <td><span class="badge ' . $status_class . '">' . $row['status'] . '</span></td>
                        <td>' . htmlspecialchars($row['severity'] ?? 'Medium') . '</td>
                        <td>' . date('M j, Y', strtotime($row['report_date'])) . '</td>
                    </tr>';
        }
        
        $html .= '
                </tbody>
            </table>
        </div>';
    }
    
    $html .= '
        <div class="footer">
            This report was generated automatically by the Crime Management System.<br>
            Confidential - For authorized personnel only.
        </div>
    </body>
    </html>';
    
    return $html;
}

function generateCSVReport($data, $summary, $crime_types, $report_type, $date_from, $date_to, $region_name) {
    $filename = "crime_report_" . date('Y-m-d_His') . ".csv";
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');
    
    $output = fopen('php://output', 'w');
    
    // Add BOM for UTF-8 to help with Excel compatibility
    fputs($output, "\xEF\xBB\xBF");
    
    // Add header information
    fputcsv($output, [strtoupper($report_type) . " CRIME REPORT"]);
    fputcsv($output, ['Generated on:', date('F j, Y g:i A')]);
    fputcsv($output, ['Period:', $date_from && $date_to ? "$date_from to $date_to" : "All Time"]);
    fputcsv($output, ['Region:', $region_name]);
    fputcsv($output, []); // Empty line
    
    // Summary section
    fputcsv($output, ['EXECUTIVE SUMMARY']);
    fputcsv($output, ['Total Reports', $summary['total_reports']]);
    fputcsv($output, ['Solved Cases', $summary['solved_count']]);
    fputcsv($output, ['Under Investigation', $summary['investigating_count']]);
    fputcsv($output, ['Closed Cases', $summary['closed_count']]);
    fputcsv($output, ['Dismissed Cases', $summary['dismissed_count']]);
    fputcsv($output, ['High Severity', $summary['high_severity']]);
    fputcsv($output, ['Medium Severity', $summary['medium_severity']]);
    fputcsv($output, ['Low Severity', $summary['low_severity']]);
    fputcsv($output, []); // Empty line
    
    // Crime type distribution
    fputcsv($output, ['CRIME TYPE DISTRIBUTION']);
    fputcsv($output, ['Crime Type', 'Count', 'Percentage']);
    
    $total_cases = $summary['total_reports'];
    foreach ($crime_types as $crime) {
        $percentage = $total_cases > 0 ? round(($crime['count'] / $total_cases) * 100, 2) : 0;
        fputcsv($output, [
            $crime['crime_type'],
            $crime['count'],
            $percentage . '%'
        ]);
    }
    fputcsv($output, []); // Empty line
    
    // Status distribution
    fputcsv($output, ['STATUS DISTRIBUTION']);
    fputcsv($output, ['Status', 'Count', 'Percentage']);
    fputcsv($output, ['Solved', $summary['solved_count'], $total_cases > 0 ? round(($summary['solved_count'] / $total_cases) * 100, 2) . '%' : '0%']);
    fputcsv($output, ['Under Investigation', $summary['investigating_count'], $total_cases > 0 ? round(($summary['investigating_count'] / $total_cases) * 100, 2) . '%' : '0%']);
    fputcsv($output, ['Closed', $summary['closed_count'], $total_cases > 0 ? round(($summary['closed_count'] / $total_cases) * 100, 2) . '%' : '0%']);
    fputcsv($output, ['Dismissed', $summary['dismissed_count'], $total_cases > 0 ? round(($summary['dismissed_count'] / $total_cases) * 100, 2) . '%' : '0%']);
    fputcsv($output, []); // Empty line
    
    // Detailed data (only if there are records)
    if (!empty($data)) {
        fputcsv($output, ['DETAILED CASE REPORT (' . count($data) . ' cases)']);
        fputcsv($output, [
            'Case ID', 
            'Crime Type', 
            'Region', 
            'Status', 
            'Severity', 
            'Report Date',
            'Location',
            'Description',
            'Reporting Officer'
        ]);
        
        foreach ($data as $row) {
            fputcsv($output, [
                $row['report_number'] ?? 'CR-' . $row['id'],
                $row['crime_type'],
                $row['region_name'] ?? 'N/A',
                $row['status'],
                $row['severity'] ?? 'Medium',
                $row['report_date'],
                $row['location'] ?? 'N/A',
                substr($row['description'] ?? '', 0, 100), // Limit description length
                $row['officer_name'] ?? 'N/A'
            ]);
        }
    }
    
    fclose($output);
    exit;
}
?>