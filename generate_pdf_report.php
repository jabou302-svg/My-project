<?php
session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";
$conn = null;

try {
    $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $exception) {
    die("Database connection failed: " . $exception->getMessage());
}

// Get filter parameters
$report_type = $_GET['report_type'] ?? 'overview';
$region_id = $_GET['region_id'] ?? null;
$time_period = $_GET['time_period'] ?? 'all';
$date_from = $_GET['date_from'] ?? null;
$date_to = $_GET['date_to'] ?? null;

// Build WHERE clause based on filters
$where_conditions = [];
$params = [];

if ($region_id && $region_id !== '') {
    $where_conditions[] = "cr.region_id = ?";
    $params[] = $region_id;
}

// Handle time period filters
if ($time_period !== 'all') {
    switch ($time_period) {
        case '7days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
            break;
        case '30days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
            break;
        case '90days':
            $where_conditions[] = "cr.report_date >= DATE_SUB(NOW(), INTERVAL 90 DAY)";
            break;
        case 'custom':
            if ($date_from && $date_to) {
                $where_conditions[] = "cr.report_date BETWEEN ? AND ?";
                $params[] = $date_from;
                $params[] = $date_to . ' 23:59:59';
            }
            break;
    }
}

$where_clause = "";
if (!empty($where_conditions)) {
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
}

// Fetch data for PDF report
$analytics = [];

try {
    // Total crime reports
    $stmt = $conn->prepare("SELECT COUNT(*) as total_reports FROM crime_reports cr $where_clause");
    $stmt->execute($params);
    $analytics['total_reports'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_reports'];

    // Reports by status
    $stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM crime_reports cr $where_clause GROUP BY status");
    $stmt->execute($params);
    $analytics['reports_by_status'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Reports by region
    $stmt = $conn->prepare("SELECT r.name as region_name, COUNT(cr.id) as count 
                           FROM regions r 
                           LEFT JOIN crime_reports cr ON r.id = cr.region_id 
                           $where_clause 
                           GROUP BY r.id, r.name 
                           ORDER BY count DESC");
    $stmt->execute($params);
    $analytics['reports_by_region'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get region name if filtering by region
    $current_region = null;
    if ($region_id) {
        $stmt = $conn->prepare("SELECT name FROM regions WHERE id = ?");
        $stmt->execute([$region_id]);
        $current_region = $stmt->fetch(PDO::FETCH_ASSOC)['name'];
    }

} catch(PDOException $e) {
    die("Error fetching data for PDF: " . $e->getMessage());
}

// Generate simple HTML PDF (in real application, use TCPDF or similar)
$html_content = "
<!DOCTYPE html>
<html>
<head>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; }
        .header { text-align: center; border-bottom: 2px solid #333; padding-bottom: 10px; margin-bottom: 20px; }
        .section { margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        .stat-box { display: inline-block; width: 45%; margin: 10px; padding: 15px; border: 1px solid #ccc; }
    </style>
</head>
<body>
    <div class='header'>
        <h1>Crime Management System - Analytics Report</h1>
        <p>Generated on: " . date('F j, Y g:i A') . "</p>
    </div>

    <div class='section'>
        <h2>Report Summary</h2>
        <div class='stat-box'>
            <h3>Total Reports: " . $analytics['total_reports'] . "</h3>
        </div>
        " . ($current_region ? "<p><strong>Region:</strong> " . $current_region . "</p>" : "") . "
        <p><strong>Time Period:</strong> " . ucfirst($time_period) . "</p>
    </div>

    <div class='section'>
        <h2>Reports by Status</h2>
        <table>
            <tr><th>Status</th><th>Count</th></tr>
";

foreach ($analytics['reports_by_status'] as $status) {
    $html_content .= "<tr><td>" . $status['status'] . "</td><td>" . $status['count'] . "</td></tr>";
}

$html_content .= "
        </table>
    </div>

    <div class='section'>
        <h2>Reports by Region</h2>
        <table>
            <tr><th>Region</th><th>Count</th></tr>
";

foreach ($analytics['reports_by_region'] as $region) {
    $html_content .= "<tr><td>" . $region['region_name'] . "</td><td>" . $region['count'] . "</td></tr>";
}

$html_content .= "
        </table>
    </div>

    <div class='footer'>
        <p><em>This report was generated automatically by the Crime Management System.</em></p>
    </div>
</body>
</html>
";

// Set headers for PDF download
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="crime_report_' . date('Y-m-d') . '.pdf"');

// In a real application, you would use a PDF library like TCPDF or Dompdf
// For this demo, we'll output HTML with a message
echo "<html><body>";
echo "<h1>PDF Export</h1>";
echo "<p>In a real application, this would be a PDF file. The content would be generated using a PDF library like TCPDF or Dompdf.</p>";
echo "<p>For now, you can use the browser's print function to save as PDF.</p>";
echo "<div style='border: 1px solid #ccc; padding: 20px; margin: 20px;'>";
echo $html_content;
echo "</div>";
echo "</body></html>";
?>