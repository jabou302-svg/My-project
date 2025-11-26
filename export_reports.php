<?php
// export_reports.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Get senior officer's region (if assigned)
$senior_officer_region = null;
try {
    $region_stmt = $conn->prepare("SELECT region_id FROM users WHERE id = ?");
    $region_stmt->execute([$session['user_id']]);
    $region_result = $region_stmt->fetch();
    $senior_officer_region = $region_result['region_id'] ?? null;
} catch(PDOException $e) {
    // Continue without region restriction if error
}

// Handle filters
$region_filter = $_GET['region'] ?? '';
$status_filter = $_GET['status'] ?? '';
$crime_type_filter = $_GET['crime_type'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$search = $_GET['search'] ?? '';

// Build query with filters
$query = "
    SELECT cr.*, 
           r.name as region_name,
           d.name as district_name,
           t.name as town_name,
           u.full_name as officer_name,
           uc.full_name as created_by_name
    FROM crime_reports cr
    LEFT JOIN regions r ON cr.region_id = r.id
    LEFT JOIN districts d ON cr.district_id = d.id
    LEFT JOIN towns t ON cr.town_id = t.id
    LEFT JOIN users u ON cr.officer_in_charge = u.id
    LEFT JOIN users uc ON cr.created_by = uc.id
    WHERE 1=1
";

$params = [];

// Apply region filter if senior officer is assigned to a region
if ($senior_officer_region) {
    $query .= " AND cr.region_id = ?";
    $params[] = $senior_officer_region;
} elseif ($region_filter) {
    $query .= " AND cr.region_id = ?";
    $params[] = $region_filter;
}

if ($status_filter) {
    $query .= " AND cr.status = ?";
    $params[] = $status_filter;
}

if ($crime_type_filter) {
    $query .= " AND cr.crime_type LIKE ?";
    $params[] = "%$crime_type_filter%";
}

if ($date_from) {
    $query .= " AND DATE(cr.report_date) >= ?";
    $params[] = $date_from;
}

if ($date_to) {
    $query .= " AND DATE(cr.report_date) <= ?";
    $params[] = $date_to;
}

if ($search) {
    $query .= " AND (cr.crime_type LIKE ? OR cr.location LIKE ? OR cr.reporter_name LIKE ? OR cr.report_number LIKE ?)";
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

$query .= " ORDER BY cr.created_at DESC";

try {
    $stmt = $conn->prepare($query);
    $stmt->execute($params);
    $crime_reports = $stmt->fetchAll();

    // Set headers for download
    $filename = "crime_reports_" . date('Y-m-d_H-i-s') . ".csv";
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    // Create output stream
    $output = fopen('php://output', 'w');
    
    // Add UTF-8 BOM for Excel
    fputs($output, "\xEF\xBB\xBF");
    
    // Headers with proper Excel formatting
    $headers = [
        'Report ID',
        'Crime Type', 
        'Description',
        'Reporter Name',
        'Reporter Contact',
        'Reporter Type',
        'Location',
        'Town',
        'District', 
        'Region',
        'Report Date',
        'Incident Date',
        'Status',
        'Severity Level',
        'Verification Status',
        'Assigned Officer',
        'Created By Officer',
        'Date Created',
        'Last Updated'
    ];
    
    fputcsv($output, $headers);
    
    // Data rows
    foreach ($crime_reports as $report) {
        $row = [
            $report['report_number'] ?? 'N/A',
            $report['crime_type'] ?? 'N/A',
            $this->cleanForCSV($report['description'] ?? 'N/A'),
            $report['reporter_name'] ?? 'N/A',
            $report['reporter_contact'] ?? 'N/A',
            $report['reporter_type'] ?? 'N/A',
            $report['location'] ?? 'N/A',
            $report['town_name'] ?? 'N/A',
            $report['district_name'] ?? 'N/A',
            $report['region_name'] ?? 'N/A',
            $report['report_date'] ? date('Y-m-d H:i', strtotime($report['report_date'])) : 'N/A',
            $report['incident_date'] ? date('Y-m-d H:i', strtotime($report['incident_date'])) : 'N/A',
            $report['status'] ?? 'N/A',
            ucfirst($report['severity'] ?? 'medium'),
            ucfirst(str_replace('_', ' ', $report['verification_status'] ?? 'pending')),
            $report['officer_name'] ?? 'Not Assigned',
            $report['created_by_name'] ?? 'N/A',
            $report['created_at'] ? date('Y-m-d H:i', strtotime($report['created_at'])) : 'N/A',
            $report['updated_at'] ? date('Y-m-d H:i', strtotime($report['updated_at'])) : 'N/A'
        ];
        fputcsv($output, $row);
    }
    
    fclose($output);
    exit;
    
} catch(PDOException $e) {
    error_log("Export Error: " . $e->getMessage());
    
    if (session_status() == PHP_SESSION_NONE) {
        session_start();
    }
    
    $_SESSION['error'] = "Error exporting reports: " . $e->getMessage();
    header("Location: senior_officer_crime_report.php?" . $_SERVER['QUERY_STRING']);
    exit();
}

// Helper function to clean data for CSV
function cleanForCSV($data) {
    if ($data === null) return '';
    // Remove multiple spaces and newlines
    $data = preg_replace('/\s+/', ' ', $data);
    // Trim and return
    return trim($data);
}
?>