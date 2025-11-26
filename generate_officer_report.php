<?php
session_start();

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

// Include database connection
require_once 'db_connection.php';

// Include DomPDF and PhpSpreadsheet (adjust paths as needed)
require_once 'vendor/autoload.php';

use Dompdf\Dompdf;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

// Check if user is logged in and is officer
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'officer') {
    header("Location: login.php");
    exit();
}

// Check if report parameters are set
if (!isset($_SESSION['report_params'])) {
    $_SESSION['error'] = "No report parameters found. Please generate a report first.";
    header("Location: officer_report.php");
    exit();
}

$report_params = $_SESSION['report_params'];
$officer_id = $_SESSION['user_id'];

try {
    // Initialize database connection
    $database = new Database();
    $conn = $database->getConnection();

    // Get officer information
    $officer_stmt = $conn->prepare("
        SELECT u.full_name, u.email, u.phone, r.name as region_name 
        FROM users u 
        LEFT JOIN regions r ON u.region_id = r.id 
        WHERE u.id = ?
    ");
    $officer_stmt->execute([$officer_id]);
    $officer_info = $officer_stmt->fetch(PDO::FETCH_ASSOC);

    // Generate report data based on type
    $report_data = [];
    $report_title = "";
    
    switch ($report_params['type']) {
        case 'case_summary':
            $report_title = "Case Summary Report";
            $case_stmt = $conn->prepare("
                SELECT 
                    cr.report_number,
                    cr.crime_type,
                    cr.description,
                    cr.reporter_name,
                    cr.reporter_contact,
                    cr.location,
                    cr.report_date,
                    cr.status,
                    cr.severity,
                    r.name as region_name,
                    d.name as district_name
                FROM crime_reports cr
                LEFT JOIN regions r ON cr.region_id = r.id
                LEFT JOIN districts d ON cr.district_id = d.id
                WHERE cr.created_by = ? 
                AND DATE(cr.report_date) BETWEEN ? AND ?
                ORDER BY cr.report_date DESC
            ");
            $case_stmt->execute([$officer_id, $report_params['date_from'], $report_params['date_to']]);
            $report_data = $case_stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'evidence_summary':
            $report_title = "Evidence Summary Report";
            $evidence_stmt = $conn->prepare("
                SELECT 
                    cr.report_number,
                    cr.crime_type,
                    e.file_path,
                    e.description as evidence_description,
                    e.uploaded_at
                FROM crime_reports cr
                LEFT JOIN evidence e ON cr.id = e.report_id
                WHERE cr.created_by = ? 
                AND DATE(cr.report_date) BETWEEN ? AND ?
                ORDER BY cr.report_date DESC
            ");
            $evidence_stmt->execute([$officer_id, $report_params['date_from'], $report_params['date_to']]);
            $report_data = $evidence_stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'performance':
            $report_title = "Performance Report";
            $performance_stmt = $conn->prepare("
                SELECT 
                    COUNT(*) as total_cases,
                    SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END) as solved_cases,
                    SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END) as investigation_cases,
                    SUM(CASE WHEN status = 'Closed' THEN 1 ELSE 0 END) as closed_cases,
                    SUM(CASE WHEN status = 'Dismissed' THEN 1 ELSE 0 END) as dismissed_cases,
                    AVG(CASE WHEN status = 'Solved' THEN TIMESTAMPDIFF(HOUR, report_date, updated_at) ELSE NULL END) as avg_solve_hours,
                    MIN(report_date) as first_case_date,
                    MAX(report_date) as last_case_date
                FROM crime_reports 
                WHERE created_by = ? 
                AND DATE(report_date) BETWEEN ? AND ?
            ");
            $performance_stmt->execute([$officer_id, $report_params['date_from'], $report_params['date_to']]);
            $report_data = $performance_stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'monthly_activity':
            $report_title = "Monthly Activity Report";
            $monthly_stmt = $conn->prepare("
                SELECT 
                    DATE_FORMAT(report_date, '%Y-%m') as month,
                    COUNT(*) as total_cases,
                    SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END) as solved_cases,
                    SUM(CASE WHEN status = 'Under Investigation' THEN 1 ELSE 0 END) as investigation_cases,
                    AVG(TIMESTAMPDIFF(HOUR, report_date, 
                        CASE WHEN status = 'Solved' THEN updated_at ELSE NOW() END)) as avg_resolution_hours
                FROM crime_reports
                WHERE created_by = ? 
                AND DATE(report_date) BETWEEN ? AND ?
                GROUP BY DATE_FORMAT(report_date, '%Y-%m')
                ORDER BY month DESC
            ");
            $monthly_stmt->execute([$officer_id, $report_params['date_from'], $report_params['date_to']]);
            $report_data = $monthly_stmt->fetchAll(PDO::FETCH_ASSOC);
            break;
    }

    // Generate report based on format
    switch ($report_params['format']) {
        case 'pdf':
            generatePDFReport($report_title, $report_data, $report_params, $officer_info);
            break;
            
        case 'excel':
            generateExcelReport($report_title, $report_data, $report_params, $officer_info);
            break;
            
        default:
            // Default to HTML preview (remove HTML option as requested, but keep for fallback)
            $_SESSION['error'] = "Invalid format selected. Please choose PDF or Excel.";
            header("Location: officer_report.php");
            exit();
            break;
    }

    // Clear report parameters after generation
    unset($_SESSION['report_params']);

} catch(PDOException $e) {
    error_log("Report generation error: " . $e->getMessage());
    $_SESSION['error'] = "Report generation failed. Please try again.";
    header("Location: officer_report.php");
    exit();
}

function generatePDFReport($title, $data, $params, $officer_info) {
    // Initialize DomPDF
    $dompdf = new Dompdf();
    $dompdf->setPaper('A4', 'portrait');
    
    // Generate HTML content for PDF
    $html = generatePDFHTML($title, $data, $params, $officer_info);
    
    // Load HTML content
    $dompdf->loadHtml($html);
    
    // Render PDF
    $dompdf->render();
    
    // Output PDF
    $filename = strtolower(str_replace(' ', '_', $title)) . '_' . date('Ymd_His') . '.pdf';
    $dompdf->stream($filename, array("Attachment" => true));
    exit();
}

function generatePDFHTML($title, $data, $params, $officer_info) {
    ob_start();
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="UTF-8">
        <title><?php echo htmlspecialchars($title); ?></title>
        <style>
            body { font-family: Arial, sans-serif; margin: 20px; color: #333; }
            .header { text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 10px; }
            .header h1 { margin: 0; color: #2c3e50; }
            .info-table { width: 100%; margin-bottom: 20px; border-collapse: collapse; }
            .info-table td { padding: 8px; border-bottom: 1px solid #ddd; }
            .info-table td:first-child { font-weight: bold; width: 30%; }
            .report-table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            .report-table th { background-color: #f8f9fa; border: 1px solid #ddd; padding: 12px; text-align: left; font-weight: bold; }
            .report-table td { border: 1px solid #ddd; padding: 10px; }
            .footer { margin-top: 50px; text-align: center; font-size: 12px; color: #666; }
            .badge { padding: 4px 8px; border-radius: 4px; font-size: 12px; font-weight: bold; }
            .badge-success { background-color: #d4edda; color: #155724; }
            .badge-warning { background-color: #fff3cd; color: #856404; }
            .badge-danger { background-color: #f8d7da; color: #721c24; }
            .badge-secondary { background-color: #e2e3e5; color: #383d41; }
            .badge-info { background-color: #d1ecf1; color: #0c5460; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1><?php echo htmlspecialchars($title); ?></h1>
        </div>
        
        <table class="info-table">
            <tr>
                <td>Generated by:</td>
                <td><?php echo htmlspecialchars($officer_info['full_name']); ?></td>
            </tr>
            <tr>
                <td>Period:</td>
                <td><?php echo date('M j, Y', strtotime($params['date_from'])) . ' to ' . date('M j, Y', strtotime($params['date_to'])); ?></td>
            </tr>
            <tr>
                <td>Generated on:</td>
                <td><?php echo date('M j, Y g:i A'); ?></td>
            </tr>
            <?php if (!empty($officer_info['region_name'])): ?>
            <tr>
                <td>Region:</td>
                <td><?php echo htmlspecialchars($officer_info['region_name']); ?></td>
            </tr>
            <?php endif; ?>
        </table>
        
        <?php 
        switch ($params['type']) {
            case 'case_summary': 
                generateCaseSummaryPDFContent($data);
                break;
            case 'evidence_summary': 
                generateEvidenceSummaryPDFContent($data);
                break;
            case 'performance': 
                generatePerformancePDFContent($data);
                break;
            case 'monthly_activity': 
                generateMonthlyActivityPDFContent($data);
                break;
        }
        ?>
        
        <div class="footer">
            <p>Generated by Crime Management System | <?php echo date('M j, Y g:i A'); ?></p>
        </div>
    </body>
    </html>
    <?php
    return ob_get_clean();
}

function generateCaseSummaryPDFContent($data) {
    ?>
    <h3>Case Summary</h3>
    <?php if (empty($data)): ?>
        <p>No cases found for the selected period.</p>
    <?php else: ?>
        <table class="report-table">
            <thead>
                <tr>
                    <th>Report #</th>
                    <th>Crime Type</th>
                    <th>Reporter</th>
                    <th>Location</th>
                    <th>Date</th>
                    <th>Status</th>
                    <th>Severity</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data as $row): ?>
                <tr>
                    <td><?php echo htmlspecialchars($row['report_number']); ?></td>
                    <td><?php echo htmlspecialchars($row['crime_type']); ?></td>
                    <td><?php echo htmlspecialchars($row['reporter_name']); ?></td>
                    <td><?php echo htmlspecialchars($row['location']); ?></td>
                    <td><?php echo date('M j, Y', strtotime($row['report_date'])); ?></td>
                    <td>
                        <span class="badge badge-<?php 
                            switch($row['status']) {
                                case 'Solved': echo 'success'; break;
                                case 'Under Investigation': echo 'warning'; break;
                                case 'Closed': echo 'secondary'; break;
                                case 'Dismissed': echo 'danger'; break;
                                default: echo 'info';
                            }
                        ?>">
                            <?php echo htmlspecialchars($row['status']); ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge badge-<?php 
                            switch($row['severity']) {
                                case 'high': echo 'danger'; break;
                                case 'medium': echo 'warning'; break;
                                case 'low': echo 'success'; break;
                                default: echo 'secondary';
                            }
                        ?>">
                            <?php echo htmlspecialchars($row['severity']); ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p><strong>Total Cases:</strong> <?php echo count($data); ?></p>
    <?php endif;
}

function generateEvidenceSummaryPDFContent($data) {
    ?>
    <h3>Evidence Summary</h3>
    <?php if (empty($data)): ?>
        <p>No evidence found for the selected period.</p>
    <?php else: ?>
        <table class="report-table">
            <thead>
                <tr>
                    <th>Report #</th>
                    <th>Crime Type</th>
                    <th>Evidence File</th>
                    <th>Description</th>
                    <th>Uploaded</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data as $row): ?>
                <tr>
                    <td><?php echo htmlspecialchars($row['report_number']); ?></td>
                    <td><?php echo htmlspecialchars($row['crime_type']); ?></td>
                    <td><?php echo htmlspecialchars($row['file_path'] ?? 'No file'); ?></td>
                    <td><?php echo htmlspecialchars($row['evidence_description'] ?? 'No description'); ?></td>
                    <td><?php echo date('M j, Y', strtotime($row['uploaded_at'])); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p><strong>Total Evidence Items:</strong> <?php echo count($data); ?></p>
    <?php endif;
}

function generatePerformancePDFContent($data) {
    ?>
    <h3>Performance Metrics</h3>
    <?php if (empty($data)): ?>
        <p>No performance data available for the selected period.</p>
    <?php else: 
        $row = $data[0];
        $success_rate = $row['total_cases'] > 0 ? ($row['solved_cases'] / $row['total_cases']) * 100 : 0;
    ?>
        <table class="report-table">
            <tr>
                <td><strong>Total Cases:</strong></td>
                <td><?php echo $row['total_cases']; ?></td>
            </tr>
            <tr>
                <td><strong>Solved Cases:</strong></td>
                <td><?php echo $row['solved_cases']; ?></td>
            </tr>
            <tr>
                <td><strong>Under Investigation:</strong></td>
                <td><?php echo $row['investigation_cases']; ?></td>
            </tr>
            <tr>
                <td><strong>Closed Cases:</strong></td>
                <td><?php echo $row['closed_cases']; ?></td>
            </tr>
            <tr>
                <td><strong>Dismissed Cases:</strong></td>
                <td><?php echo $row['dismissed_cases']; ?></td>
            </tr>
            <tr>
                <td><strong>Average Solve Time (hours):</strong></td>
                <td><?php echo round($row['avg_solve_hours'] ?? 0, 1); ?></td>
            </tr>
            <tr>
                <td><strong>First Case Date:</strong></td>
                <td><?php echo $row['first_case_date'] ? date('M j, Y', strtotime($row['first_case_date'])) : 'N/A'; ?></td>
            </tr>
            <tr>
                <td><strong>Last Case Date:</strong></td>
                <td><?php echo $row['last_case_date'] ? date('M j, Y', strtotime($row['last_case_date'])) : 'N/A'; ?></td>
            </tr>
            <tr>
                <td><strong>Success Rate:</strong></td>
                <td><?php echo round($success_rate, 1); ?>%</td>
            </tr>
        </table>
    <?php endif;
}

function generateMonthlyActivityPDFContent($data) {
    ?>
    <h3>Monthly Activity</h3>
    <?php if (empty($data)): ?>
        <p>No monthly activity data available.</p>
    <?php else: ?>
        <table class="report-table">
            <thead>
                <tr>
                    <th>Month</th>
                    <th>Total Cases</th>
                    <th>Solved Cases</th>
                    <th>Under Investigation</th>
                    <th>Avg Resolution (hours)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data as $row): ?>
                <tr>
                    <td><?php echo htmlspecialchars($row['month']); ?></td>
                    <td><?php echo $row['total_cases']; ?></td>
                    <td><?php echo $row['solved_cases']; ?></td>
                    <td><?php echo $row['investigation_cases']; ?></td>
                    <td><?php echo round($row['avg_resolution_hours'] ?? 0, 1); ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif;
}

function generateExcelReport($title, $data, $params, $officer_info) {
    // Create new Spreadsheet
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    
    // Set document properties
    $spreadsheet->getProperties()
        ->setCreator($officer_info['full_name'])
        ->setLastModifiedBy($officer_info['full_name'])
        ->setTitle($title)
        ->setSubject('Officer Report');
    
    // Set header information
    $sheet->setCellValue('A1', $title);
    $sheet->mergeCells('A1:E1');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    
    $sheet->setCellValue('A3', 'Generated by:');
    $sheet->setCellValue('B3', $officer_info['full_name']);
    
    $sheet->setCellValue('A4', 'Period:');
    $sheet->setCellValue('B4', date('M j, Y', strtotime($params['date_from'])) . ' to ' . date('M j, Y', strtotime($params['date_to'])));
    
    $sheet->setCellValue('A5', 'Generated on:');
    $sheet->setCellValue('B5', date('M j, Y g:i A'));
    
    if (!empty($officer_info['region_name'])) {
        $sheet->setCellValue('A6', 'Region:');
        $sheet->setCellValue('B6', $officer_info['region_name']);
    }
    
    // Add report content based on type
    $startRow = 8;
    
    switch ($params['type']) {
        case 'case_summary':
            generateCaseSummaryExcelContent($sheet, $data, $startRow);
            break;
        case 'evidence_summary':
            generateEvidenceSummaryExcelContent($sheet, $data, $startRow);
            break;
        case 'performance':
            generatePerformanceExcelContent($sheet, $data, $startRow);
            break;
        case 'monthly_activity':
            generateMonthlyActivityExcelContent($sheet, $data, $startRow);
            break;
    }
    
    // Auto-size columns
    foreach (range('A', $sheet->getHighestDataColumn()) as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    
    // Set headers for download
    $filename = strtolower(str_replace(' ', '_', $title)) . '_' . date('Ymd_His') . '.xlsx';
    
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    header('Pragma: no-cache');
    
    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit();
}

function generateCaseSummaryExcelContent($sheet, $data, $startRow) {
    $sheet->setCellValue('A' . $startRow, 'Case Summary');
    $sheet->mergeCells('A' . $startRow . ':G' . $startRow);
    $sheet->getStyle('A' . $startRow)->getFont()->setBold(true)->setSize(14);
    $startRow++;
    
    if (empty($data)) {
        $sheet->setCellValue('A' . $startRow, 'No cases found for the selected period.');
        return;
    }
    
    // Headers
    $headers = ['Report #', 'Crime Type', 'Reporter Name', 'Reporter Contact', 'Location', 'Report Date', 'Status', 'Severity'];
    $col = 'A';
    foreach ($headers as $header) {
        $sheet->setCellValue($col . $startRow, $header);
        $sheet->getStyle($col . $startRow)->getFont()->setBold(true);
        $sheet->getStyle($col . $startRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E0E0');
        $col++;
    }
    $startRow++;
    
    // Data
    foreach ($data as $row) {
        $sheet->setCellValue('A' . $startRow, $row['report_number']);
        $sheet->setCellValue('B' . $startRow, $row['crime_type']);
        $sheet->setCellValue('C' . $startRow, $row['reporter_name']);
        $sheet->setCellValue('D' . $startRow, $row['reporter_contact']);
        $sheet->setCellValue('E' . $startRow, $row['location']);
        $sheet->setCellValue('F' . $startRow, date('M j, Y', strtotime($row['report_date'])));
        $sheet->setCellValue('G' . $startRow, $row['status']);
        $sheet->setCellValue('H' . $startRow, $row['severity']);
        $startRow++;
    }
    
    // Summary
    $sheet->setCellValue('A' . $startRow, 'Total Cases:');
    $sheet->setCellValue('B' . $startRow, count($data));
    $sheet->getStyle('A' . $startRow . ':B' . $startRow)->getFont()->setBold(true);
}

function generateEvidenceSummaryExcelContent($sheet, $data, $startRow) {
    $sheet->setCellValue('A' . $startRow, 'Evidence Summary');
    $sheet->mergeCells('A' . $startRow . ':E' . $startRow);
    $sheet->getStyle('A' . $startRow)->getFont()->setBold(true)->setSize(14);
    $startRow++;
    
    if (empty($data)) {
        $sheet->setCellValue('A' . $startRow, 'No evidence found for the selected period.');
        return;
    }
    
    // Headers
    $headers = ['Report #', 'Crime Type', 'Evidence File', 'Evidence Description', 'Uploaded At'];
    $col = 'A';
    foreach ($headers as $header) {
        $sheet->setCellValue($col . $startRow, $header);
        $sheet->getStyle($col . $startRow)->getFont()->setBold(true);
        $sheet->getStyle($col . $startRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E0E0');
        $col++;
    }
    $startRow++;
    
    // Data
    foreach ($data as $row) {
        $sheet->setCellValue('A' . $startRow, $row['report_number']);
        $sheet->setCellValue('B' . $startRow, $row['crime_type']);
        $sheet->setCellValue('C' . $startRow, $row['file_path'] ?? 'No file');
        $sheet->setCellValue('D' . $startRow, $row['evidence_description'] ?? 'No description');
        $sheet->setCellValue('E' . $startRow, date('M j, Y g:i A', strtotime($row['uploaded_at'])));
        $startRow++;
    }
    
    // Summary
    $sheet->setCellValue('A' . $startRow, 'Total Evidence Items:');
    $sheet->setCellValue('B' . $startRow, count($data));
    $sheet->getStyle('A' . $startRow . ':B' . $startRow)->getFont()->setBold(true);
}

function generatePerformanceExcelContent($sheet, $data, $startRow) {
    $sheet->setCellValue('A' . $startRow, 'Performance Metrics');
    $sheet->mergeCells('A' . $startRow . ':B' . $startRow);
    $sheet->getStyle('A' . $startRow)->getFont()->setBold(true)->setSize(14);
    $startRow++;
    
    if (empty($data)) {
        $sheet->setCellValue('A' . $startRow, 'No performance data available for the selected period.');
        return;
    }
    
    $row = $data[0];
    $success_rate = $row['total_cases'] > 0 ? ($row['solved_cases'] / $row['total_cases']) * 100 : 0;
    
    $metrics = [
        'Total Cases' => $row['total_cases'],
        'Solved Cases' => $row['solved_cases'],
        'Under Investigation' => $row['investigation_cases'],
        'Closed Cases' => $row['closed_cases'],
        'Dismissed Cases' => $row['dismissed_cases'],
        'Average Solve Time (hours)' => round($row['avg_solve_hours'] ?? 0, 1),
        'First Case Date' => $row['first_case_date'] ? date('M j, Y', strtotime($row['first_case_date'])) : 'N/A',
        'Last Case Date' => $row['last_case_date'] ? date('M j, Y', strtotime($row['last_case_date'])) : 'N/A',
        'Success Rate (%)' => round($success_rate, 1)
    ];
    
    foreach ($metrics as $label => $value) {
        $sheet->setCellValue('A' . $startRow, $label);
        $sheet->setCellValue('B' . $startRow, $value);
        $startRow++;
    }
}

function generateMonthlyActivityExcelContent($sheet, $data, $startRow) {
    $sheet->setCellValue('A' . $startRow, 'Monthly Activity');
    $sheet->mergeCells('A' . $startRow . ':E' . $startRow);
    $sheet->getStyle('A' . $startRow)->getFont()->setBold(true)->setSize(14);
    $startRow++;
    
    if (empty($data)) {
        $sheet->setCellValue('A' . $startRow, 'No monthly activity data available.');
        return;
    }
    
    // Headers
    $headers = ['Month', 'Total Cases', 'Solved Cases', 'Under Investigation', 'Average Resolution (hours)'];
    $col = 'A';
    foreach ($headers as $header) {
        $sheet->setCellValue($col . $startRow, $header);
        $sheet->getStyle($col . $startRow)->getFont()->setBold(true);
        $sheet->getStyle($col . $startRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E0E0E0');
        $col++;
    }
    $startRow++;
    
    // Data
    foreach ($data as $row) {
        $sheet->setCellValue('A' . $startRow, $row['month']);
        $sheet->setCellValue('B' . $startRow, $row['total_cases']);
        $sheet->setCellValue('C' . $startRow, $row['solved_cases']);
        $sheet->setCellValue('D' . $startRow, $row['investigation_cases']);
        $sheet->setCellValue('E' . $startRow, round($row['avg_resolution_hours'] ?? 0, 1));
        $startRow++;
    }
}
?>