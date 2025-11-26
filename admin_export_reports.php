<?php
session_start();
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

require_once 'db_connection.php';
$database = new Database();
$conn = $database->getConnection();

// Get export format
$format = $_GET['format'] ?? 'excel';
$export_type = $_GET['export'] ?? '';

if ($export_type) {
    // Apply the same filters as the main page
    $status_filter = $_GET['status'] ?? 'all';
    $region_filter = $_GET['region'] ?? 'all';
    $crime_type_filter = $_GET['crime_type'] ?? 'all';
    $date_from = $_GET['date_from'] ?? '';
    $date_to = $_GET['date_to'] ?? '';
    $search_term = $_GET['search'] ?? '';

    // Build query with filters (same as main page)
    $query = "SELECT cr.*, r.name as region_name, uc.full_name as created_by_name, oc.full_name as officer_in_charge_name 
              FROM crime_reports cr 
              LEFT JOIN regions r ON cr.region_id = r.id 
              LEFT JOIN users uc ON cr.created_by = uc.id 
              LEFT JOIN users oc ON cr.officer_in_charge = oc.id 
              WHERE 1=1";

    $params = [];

    if ($status_filter !== 'all') {
        $query .= " AND cr.status = ?";
        $params[] = $status_filter;
    }

    if ($region_filter !== 'all') {
        $query .= " AND cr.region_id = ?";
        $params[] = $region_filter;
    }

    if ($crime_type_filter !== 'all') {
        $query .= " AND cr.crime_type = ?";
        $params[] = $crime_type_filter;
    }

    if (!empty($date_from)) {
        $query .= " AND DATE(cr.report_date) >= ?";
        $params[] = $date_from;
    }

    if (!empty($date_to)) {
        $query .= " AND DATE(cr.report_date) <= ?";
        $params[] = $date_to;
    }

    if (!empty($search_term)) {
        $query .= " AND (cr.report_number LIKE ? OR cr.crime_type LIKE ? OR cr.location LIKE ? OR cr.description LIKE ? OR cr.reporter_name LIKE ?)";
        $search_like = "%$search_term%";
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
        $params[] = $search_like;
    }

    // If user is officer, only show their assigned reports and reports they created
    if ($_SESSION['role'] === 'officer') {
        $query .= " AND (cr.officer_in_charge = ? OR cr.created_by = ?)";
        $params[] = $_SESSION['user_id'];
        $params[] = $_SESSION['user_id'];
    }

    $query .= " ORDER BY cr.created_at DESC";

    $stmt = $conn->prepare($query);
    $stmt->execute($params);
    $crime_reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Set headers based on format
    switch($format) {
        case 'excel':
            header('Content-Type: application/vnd.ms-excel');
            header('Content-Disposition: attachment; filename="crime-reports-' . date('Y-m-d') . '.xls"');
            break;
        case 'pdf':
            // Use DomPDF for PDF generation
            require_once 'vendor/autoload.php'; // Make sure this path is correct
            
            // Create PDF instance
            $dompdf = new Dompdf\Dompdf();
            $dompdf->setPaper('A4', 'landscape');
            
            // Generate HTML content for PDF
            $html = generatePDFContent($crime_reports, $status_filter, $region_filter, $crime_type_filter, $date_from, $date_to);
            
            // Load HTML content
            $dompdf->loadHtml($html);
            
            // Render PDF
            $dompdf->render();
            
            // Output PDF
            $dompdf->stream('crime-reports-' . date('Y-m-d') . '.pdf', ['Attachment' => true]);
            exit();
            
        case 'csv':
        default:
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="crime-reports-' . date('Y-m-d') . '.csv"');
            break;
    }

    // Output data for Excel and CSV
    if ($format === 'csv') {
        $output = fopen('php://output', 'w');
        
        // Add BOM for UTF-8
        fputs($output, $bom = (chr(0xEF) . chr(0xBB) . chr(0xBF)));
        
        // Headers
        fputcsv($output, [
            'Report Number', 'Crime Type', 'Location', 'Region', 'Report Date', 
            'Status', 'Reporter Name', 'Reporter Contact', 'Officer In Charge', 'Description'
        ]);
        
        // Data
        foreach ($crime_reports as $report) {
            fputcsv($output, [
                $report['report_number'],
                $report['crime_type'],
                $report['location'],
                $report['region_name'],
                $report['report_date'],
                $report['status'],
                $report['reporter_name'],
                $report['reporter_contact'],
                $report['officer_in_charge_name'],
                substr($report['description'], 0, 100) // Limit description length for CSV
            ]);
        }
        
        fclose($output);
    } else {
        // For Excel, output HTML table
        echo "<!DOCTYPE html>
        <html>
        <head>
            <style>
                table { border-collapse: collapse; width: 100%; font-family: Arial, sans-serif; }
                th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
                th { background-color: #f2f2f2; font-weight: bold; }
                tr:nth-child(even) { background-color: #f9f9f9; }
                .header { text-align: center; margin-bottom: 20px; }
            </style>
            <title>Crime Reports Export</title>
        </head>
        <body>
            <div class='header'>
                <h2>Crime Reports - " . date('Y-m-d') . "</h2>
                <p>Generated on: " . date('Y-m-d H:i:s') . "</p>
            </div>
            <table>
                <tr>
                    <th>Report Number</th>
                    <th>Crime Type</th>
                    <th>Location</th>
                    <th>Region</th>
                    <th>Report Date</th>
                    <th>Status</th>
                    <th>Reporter Name</th>
                    <th>Reporter Contact</th>
                    <th>Officer In Charge</th>
                    <th>Description</th>
                </tr>";
        
        foreach ($crime_reports as $report) {
            echo "<tr>
                    <td>{$report['report_number']}</td>
                    <td>{$report['crime_type']}</td>
                    <td>{$report['location']}</td>
                    <td>{$report['region_name']}</td>
                    <td>{$report['report_date']}</td>
                    <td>{$report['status']}</td>
                    <td>{$report['reporter_name']}</td>
                    <td>{$report['reporter_contact']}</td>
                    <td>{$report['officer_in_charge_name']}</td>
                    <td>" . substr($report['description'], 0, 100) . "</td>
                  </tr>";
        }
        echo "</table>
            <p style='margin-top: 20px;'>Total Reports: " . count($crime_reports) . "</p>
        </body>
        </html>";
    }
    exit();
} else {
    // If no export parameter, redirect back
    header("Location: crime_report.php");
    exit();
}

/**
 * Generate HTML content for PDF
 */
function generatePDFContent($crime_reports, $status_filter, $region_filter, $crime_type_filter, $date_from, $date_to) {
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <style>
            body { font-family: DejaVu Sans, sans-serif; font-size: 12px; }
            .header { text-align: center; margin-bottom: 20px; border-bottom: 2px solid #333; padding-bottom: 10px; }
            .header h1 { color: #333; margin: 0; }
            .header p { color: #666; margin: 5px 0; }
            .filters { margin: 15px 0; padding: 10px; background: #f5f5f5; border-radius: 5px; }
            .filters h3 { margin: 0 0 10px 0; color: #333; }
            .filter-item { margin: 5px 0; }
            table { width: 100%; border-collapse: collapse; margin: 20px 0; }
            th { background-color: #2c3e50; color: white; padding: 10px; text-align: left; border: 1px solid #ddd; }
            td { padding: 8px; border: 1px solid #ddd; }
            tr:nth-child(even) { background-color: #f9f9f9; }
            tr:hover { background-color: #f5f5f5; }
            .summary { margin-top: 20px; padding: 15px; background: #e8f4f8; border-radius: 5px; }
            .status-solved { color: #27ae60; }
            .status-investigation { color: #f39c12; }
            .status-closed { color: #7f8c8d; }
            .status-dismissed { color: #e74c3c; }
            .footer { margin-top: 30px; text-align: center; color: #7f8c8d; font-size: 10px; border-top: 1px solid #ddd; padding-top: 10px; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>Crime Management System</h1>
            <h2>Crime Reports Export</h2>
            <p>Generated on: ' . date('F j, Y g:i A') . '</p>
        </div>';

    // Add filters information
    $html .= '<div class="filters">
        <h3>Applied Filters:</h3>
        <div class="filter-item"><strong>Status:</strong> ' . ($status_filter === 'all' ? 'All Statuses' : ucfirst($status_filter)) . '</div>
        <div class="filter-item"><strong>Date Range:</strong> ' . 
        (!empty($date_from) ? 'From ' . date('M j, Y', strtotime($date_from)) : 'No start date') . 
        (!empty($date_to) ? ' to ' . date('M j, Y', strtotime($date_to)) : '') . '</div>
    </div>';

    // Add summary
    $html .= '<div class="summary">
        <h3>Report Summary</h3>
        <p><strong>Total Reports:</strong> ' . count($crime_reports) . '</p>
        <p><strong>Report Period:</strong> ' . date('F j, Y', strtotime($crime_reports[0]['created_at'] ?? 'now')) . ' to ' . date('F j, Y') . '</p>
    </div>';

    // Add table
    $html .= '<table>
        <thead>
            <tr>
                <th>Report #</th>
                <th>Crime Type</th>
                <th>Location</th>
                <th>Region</th>
                <th>Report Date</th>
                <th>Status</th>
                <th>Reporter</th>
                <th>Officer</th>
            </tr>
        </thead>
        <tbody>';

    foreach ($crime_reports as $report) {
        $status_class = '';
        switch($report['status']) {
            case 'Solved': $status_class = 'status-solved'; break;
            case 'Under Investigation': $status_class = 'status-investigation'; break;
            case 'Closed': $status_class = 'status-closed'; break;
            case 'Dismissed': $status_class = 'status-dismissed'; break;
        }
        
        $html .= '<tr>
            <td>' . htmlspecialchars($report['report_number']) . '</td>
            <td>' . htmlspecialchars($report['crime_type']) . '</td>
            <td>' . htmlspecialchars($report['location']) . '</td>
            <td>' . htmlspecialchars($report['region_name'] ?? 'N/A') . '</td>
            <td>' . date('M j, Y', strtotime($report['report_date'])) . '</td>
            <td class="' . $status_class . '">' . htmlspecialchars($report['status']) . '</td>
            <td>' . htmlspecialchars($report['reporter_name'] ?? 'N/A') . '</td>
            <td>' . htmlspecialchars($report['officer_in_charge_name'] ?? 'Not assigned') . '</td>
        </tr>';
    }

    $html .= '</tbody>
    </table>';

    // Add footer
    $html .= '<div class="footer">
        <p>This report was generated automatically by the Crime Management System.</p>
        <p>© ' . date('Y') . ' Crime Management System. All rights reserved.</p>
    </div>';

    $html .= '</body></html>';

    return $html;
}
?>