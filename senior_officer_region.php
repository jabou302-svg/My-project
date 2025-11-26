<?php
session_start();
require_once 'db_connection.php';

// Check if user is logged in and is a senior officer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'senior officer') {
    header('Location: login.php');
    exit();
}

// Create database connection using your Database class
$database = new Database();
$pdo = $database->getConnection();

// Get user information
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Handle PDF export
if (isset($_GET['export']) && $_GET['format'] === 'pdf') {
    // Include DomPDF
    require_once 'vendor/autoload.php';
    
    // Get all data for export
    $export_sql = "SELECT d.name as district_name, r.name as region_name, d.latitude, d.longitude, d.description,
                          t.name as town_name, t.latitude as town_latitude, t.longitude as town_longitude, t.description as town_description
                   FROM districts d 
                   LEFT JOIN regions r ON d.region_id = r.id 
                   LEFT JOIN towns t ON d.id = t.district_id 
                   ORDER BY r.name, d.name, t.name";
    $export_stmt = $pdo->prepare($export_sql);
    $export_stmt->execute();
    $export_data = $export_stmt->fetchAll();
    
    // Create PDF content
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <style>
            body { font-family: Arial, sans-serif; margin: 20px; }
            .header { text-align: center; margin-bottom: 30px; border-bottom: 2px solid #333; padding-bottom: 10px; }
            .header h1 { color: #333; margin: 0; }
            .header p { color: #666; margin: 5px 0; }
            table { width: 100%; border-collapse: collapse; margin-top: 20px; }
            th { background-color: #f8f9fa; border: 1px solid #ddd; padding: 8px; text-align: left; }
            td { border: 1px solid #ddd; padding: 8px; }
            .no-data { text-align: center; padding: 20px; color: #666; }
            .section { margin-bottom: 30px; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>Regions, Districts & Towns Report</h1>
            <p>Generated on: ' . date('F j, Y') . '</p>
            <p>Crime Management System</p>
        </div>
    ';
    
    if (count($export_data) > 0) {
        $html .= '
        <table>
            <thead>
                <tr>
                    <th>Region</th>
                    <th>District</th>
                    <th>District Latitude</th>
                    <th>District Longitude</th>
                    <th>District Description</th>
                    <th>Town</th>
                    <th>Town Latitude</th>
                    <th>Town Longitude</th>
                    <th>Town Description</th>
                </tr>
            </thead>
            <tbody>';
        
        foreach ($export_data as $row) {
            $html .= '
                <tr>
                    <td>' . htmlspecialchars($row['region_name']) . '</td>
                    <td>' . htmlspecialchars($row['district_name']) . '</td>
                    <td>' . htmlspecialchars($row['latitude']) . '</td>
                    <td>' . htmlspecialchars($row['longitude']) . '</td>
                    <td>' . htmlspecialchars($row['description']) . '</td>
                    <td>' . htmlspecialchars($row['town_name']) . '</td>
                    <td>' . htmlspecialchars($row['town_latitude']) . '</td>
                    <td>' . htmlspecialchars($row['town_longitude']) . '</td>
                    <td>' . htmlspecialchars($row['town_description']) . '</td>
                </tr>';
        }
        
        $html .= '
            </tbody>
        </table>';
    } else {
        $html .= '<div class="no-data">No data available for export</div>';
    }
    
    $html .= '</body></html>';
    
    try {
        // Create DomPDF instance
        $dompdf = new Dompdf\Dompdf();
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();
        
        // Output the PDF
        $dompdf->stream('regions_districts_towns_' . date('Y-m-d') . '.pdf', [
            'Attachment' => true
        ]);
        exit();
        
    } catch (Exception $e) {
        $_SESSION['error_message'] = "PDF generation failed: " . $e->getMessage();
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit();
    }
}

// Handle district addition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_districts'])) {
    $region_id = $_POST['region_id'];
    $district_names = $_POST['district_name'];
    $latitudes = $_POST['latitude'];
    $longitudes = $_POST['longitude'];
    $descriptions = $_POST['description'];
    
    $success_count = 0;
    $error_count = 0;
    $duplicate_count = 0;
    
    for ($i = 0; $i < count($district_names); $i++) {
        if (!empty(trim($district_names[$i]))) {
            $district_name = trim($district_names[$i]);
            $latitude = !empty($latitudes[$i]) ? $latitudes[$i] : NULL;
            $longitude = !empty($longitudes[$i]) ? $longitudes[$i] : NULL;
            $description = !empty($descriptions[$i]) ? trim($descriptions[$i]) : NULL;
            
            // Check for duplicate district in the same region
            $check_sql = "SELECT id FROM districts WHERE region_id = ? AND name = ?";
            $check_stmt = $pdo->prepare($check_sql);
            $check_stmt->execute([$region_id, $district_name]);
            
            if ($check_stmt->fetch()) {
                $duplicate_count++;
                continue; // Skip this district
            }
            
            $sql = "INSERT INTO districts (region_id, name, latitude, longitude, description) 
                    VALUES (?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            
            if ($stmt->execute([$region_id, $district_name, $latitude, $longitude, $description])) {
                $success_count++;
                logActivity($pdo, $user_id, 'District added', "Added district: $district_name to region ID: $region_id");
            } else {
                $error_count++;
            }
        }
    }
    
    if ($success_count > 0) {
        $_SESSION['success_message'] = "Successfully added $success_count district(s)";
    }
    if ($error_count > 0) {
        $_SESSION['error_message'] = "Failed to add $error_count district(s)";
    }
    if ($duplicate_count > 0) {
        $_SESSION['warning_message'] = "$duplicate_count district(s) were skipped because they already exist in this region";
    }
    
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit();
}

// Handle town addition
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_towns'])) {
    $district_id = $_POST['district_id'];
    $town_names = $_POST['town_name'];
    $town_latitudes = $_POST['town_latitude'];
    $town_longitudes = $_POST['town_longitude'];
    $town_descriptions = $_POST['town_description'];
    
    $success_count = 0;
    $error_count = 0;
    $duplicate_count = 0;
    
    for ($i = 0; $i < count($town_names); $i++) {
        if (!empty(trim($town_names[$i]))) {
            $town_name = trim($town_names[$i]);
            $latitude = !empty($town_latitudes[$i]) ? $town_latitudes[$i] : NULL;
            $longitude = !empty($town_longitudes[$i]) ? $town_longitudes[$i] : NULL;
            $description = !empty($town_descriptions[$i]) ? trim($town_descriptions[$i]) : NULL;
            
            // Check for duplicate town in the same district
            $check_sql = "SELECT id FROM towns WHERE district_id = ? AND name = ?";
            $check_stmt = $pdo->prepare($check_sql);
            $check_stmt->execute([$district_id, $town_name]);
            
            if ($check_stmt->fetch()) {
                $duplicate_count++;
                continue; // Skip this town
            }
            
            $sql = "INSERT INTO towns (district_id, name, latitude, longitude, description) 
                    VALUES (?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            
            if ($stmt->execute([$district_id, $town_name, $latitude, $longitude, $description])) {
                $success_count++;
                logActivity($pdo, $user_id, 'Town added', "Added town: $town_name to district ID: $district_id");
            } else {
                $error_count++;
            }
        }
    }
    
    if ($success_count > 0) {
        $_SESSION['success_message'] = "Successfully added $success_count town(s)";
    }
    if ($error_count > 0) {
        $_SESSION['error_message'] = "Failed to add $error_count town(s)";
    }
    if ($duplicate_count > 0) {
        $_SESSION['warning_message'] = "$duplicate_count town(s) were skipped because they already exist in this district";
    }
    
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit();
}

// Handle district deletion
if (isset($_GET['delete_district'])) {
    $district_id = $_GET['delete_district'];
    
    $check_sql = "SELECT name, region_id FROM districts WHERE id = ?";
    $check_stmt = $pdo->prepare($check_sql);
    $check_stmt->execute([$district_id]);
    $district = $check_stmt->fetch();
    
    if ($district) {
        // Check if district has towns
        $towns_check_sql = "SELECT COUNT(*) as town_count FROM towns WHERE district_id = ?";
        $towns_check_stmt = $pdo->prepare($towns_check_sql);
        $towns_check_stmt->execute([$district_id]);
        $town_count = $towns_check_stmt->fetch()['town_count'];
        
        if ($town_count > 0) {
            $_SESSION['error_message'] = "Cannot delete district. It has $town_count town(s) associated with it. Please delete the towns first.";
        } else {
            $delete_sql = "DELETE FROM districts WHERE id = ?";
            $delete_stmt = $pdo->prepare($delete_sql);
            
            if ($delete_stmt->execute([$district_id])) {
                $_SESSION['success_message'] = "District deleted successfully";
                logActivity($pdo, $user_id, 'District deleted', "Deleted district: {$district['name']} from region ID: {$district['region_id']}");
            } else {
                $_SESSION['error_message'] = "Failed to delete district";
            }
        }
    } else {
        $_SESSION['error_message'] = "District not found";
    }
    
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit();
}

// Handle town deletion
if (isset($_GET['delete_town'])) {
    $town_id = $_GET['delete_town'];
    
    $check_sql = "SELECT name, district_id FROM towns WHERE id = ?";
    $check_stmt = $pdo->prepare($check_sql);
    $check_stmt->execute([$town_id]);
    $town = $check_stmt->fetch();
    
    if ($town) {
        $delete_sql = "DELETE FROM towns WHERE id = ?";
        $delete_stmt = $pdo->prepare($delete_sql);
        
        if ($delete_stmt->execute([$town_id])) {
            $_SESSION['success_message'] = "Town deleted successfully";
            logActivity($pdo, $user_id, 'Town deleted', "Deleted town: {$town['name']} from district ID: {$town['district_id']}");
        } else {
            $_SESSION['error_message'] = "Failed to delete town";
        }
    } else {
        $_SESSION['error_message'] = "Town not found";
    }
    
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit();
}

// Handle CSV and Excel export requests
if (isset($_GET['export']) && in_array($_GET['format'], ['csv', 'excel'])) {
    $format = $_GET['format'];
    
    // Get all data for export
    $export_sql = "SELECT d.name as district_name, r.name as region_name, d.latitude, d.longitude, d.description,
                          t.name as town_name, t.latitude as town_latitude, t.longitude as town_longitude, t.description as town_description
                   FROM districts d 
                   LEFT JOIN regions r ON d.region_id = r.id 
                   LEFT JOIN towns t ON d.id = t.district_id 
                   ORDER BY r.name, d.name, t.name";
    $export_stmt = $pdo->prepare($export_sql);
    $export_stmt->execute();
    $export_data = $export_stmt->fetchAll();
    
    if ($format === 'csv') {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="regions_districts_towns_' . date('Y-m-d') . '.csv"');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Region', 'District', 'District Latitude', 'District Longitude', 'District Description', 
                         'Town', 'Town Latitude', 'Town Longitude', 'Town Description']);
        
        foreach ($export_data as $row) {
            fputcsv($output, [
                $row['region_name'],
                $row['district_name'],
                $row['latitude'],
                $row['longitude'],
                $row['description'],
                $row['town_name'],
                $row['town_latitude'],
                $row['town_longitude'],
                $row['town_description']
            ]);
        }
        fclose($output);
        exit();
    } elseif ($format === 'excel') {
        header('Content-Type: application/vnd.ms-excel');
        header('Content-Disposition: attachment; filename="regions_districts_towns_' . date('Y-m-d') . '.xls"');
        
        echo "<table border='1'>";
        echo "<tr><th>Region</th><th>District</th><th>District Latitude</th><th>District Longitude</th><th>District Description</th><th>Town</th><th>Town Latitude</th><th>Town Longitude</th><th>Town Description</th></tr>";
        
        foreach ($export_data as $row) {
            echo "<tr>";
            echo "<td>" . htmlspecialchars($row['region_name']) . "</td>";
            echo "<td>" . htmlspecialchars($row['district_name']) . "</td>";
            echo "<td>" . htmlspecialchars($row['latitude']) . "</td>";
            echo "<td>" . htmlspecialchars($row['longitude']) . "</td>";
            echo "<td>" . htmlspecialchars($row['description']) . "</td>";
            echo "<td>" . htmlspecialchars($row['town_name']) . "</td>";
            echo "<td>" . htmlspecialchars($row['town_latitude']) . "</td>";
            echo "<td>" . htmlspecialchars($row['town_longitude']) . "</td>";
            echo "<td>" . htmlspecialchars($row['town_description']) . "</td>";
            echo "</tr>";
        }
        echo "</table>";
        exit();
    }
}

// Get filter parameters
$region_filter = isset($_GET['region_filter']) ? $_GET['region_filter'] : '';
$district_filter = isset($_GET['district_filter']) ? $_GET['district_filter'] : '';
$search_term = isset($_GET['search']) ? $_GET['search'] : '';
$view_type = isset($_GET['view']) ? $_GET['view'] : 'districts'; // districts or towns

// Set records per page
$records_per_page = isset($_GET['records_per_page']) ? intval($_GET['records_per_page']) : 10;
$records_per_page = in_array($records_per_page, [5, 10, 25, 50, 100]) ? $records_per_page : 10;

// Get current page
$current_page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$offset = ($current_page - 1) * $records_per_page;

// Build query based on view type
if ($view_type === 'districts') {
    $sql = "SELECT d.*, r.name as region_name 
            FROM districts d 
            LEFT JOIN regions r ON d.region_id = r.id 
            WHERE 1=1";
} else {
    $sql = "SELECT t.*, d.name as district_name, r.name as region_name 
            FROM towns t 
            LEFT JOIN districts d ON t.district_id = d.id 
            LEFT JOIN regions r ON d.region_id = r.id 
            WHERE 1=1";
}

$params = [];
$param_types = "";

if (!empty($region_filter)) {
    if ($view_type === 'districts') {
        $sql .= " AND d.region_id = ?";
    } else {
        $sql .= " AND d.region_id = ?";
    }
    $params[] = $region_filter;
    $param_types .= "i";
}

if (!empty($district_filter) && $view_type === 'towns') {
    $sql .= " AND t.district_id = ?";
    $params[] = $district_filter;
    $param_types .= "i";
}

if (!empty($search_term)) {
    if ($view_type === 'districts') {
        $sql .= " AND (d.name LIKE ? OR r.name LIKE ? OR d.description LIKE ?)";
        $search_param = "%$search_term%";
        $params[] = $search_param;
        $params[] = $search_param;
        $params[] = $search_param;
        $param_types .= "sss";
    } else {
        $sql .= " AND (t.name LIKE ? OR d.name LIKE ? OR r.name LIKE ? OR t.description LIKE ?)";
        $search_param = "%$search_term%";
        $params[] = $search_param;
        $params[] = $search_param;
        $params[] = $search_param;
        $params[] = $search_param;
        $param_types .= "ssss";
    }
}

// Get total count for pagination
$count_sql = "SELECT COUNT(*) as total FROM ($sql) as count_table";
$count_stmt = $pdo->prepare($count_sql);

if (!empty($params)) {
    $count_stmt->execute($params);
} else {
    $count_stmt->execute();
}

$total_records = $count_stmt->fetch()['total'];
$total_pages = ceil($total_records / $records_per_page);

// Add pagination and ordering
$sql .= " ORDER BY " . ($view_type === 'districts' ? "d.name" : "t.name") . " ASC LIMIT ? OFFSET ?";
$params[] = $records_per_page;
$params[] = $offset;
$param_types .= "ii";

// Execute main query
$stmt = $pdo->prepare($sql);

if (!empty($params)) {
    for ($i = 0; $i < count($params); $i++) {
        $param_type = PDO::PARAM_STR;
        if ($param_types[$i] === 'i') {
            $param_type = PDO::PARAM_INT;
        }
        $stmt->bindValue($i + 1, $params[$i], $param_type);
    }
    $stmt->execute();
} else {
    $stmt->execute();
}

$data = $stmt->fetchAll();

// Get all regions for filter dropdown
$regions_sql = "SELECT * FROM regions ORDER BY name";
$regions_stmt = $pdo->prepare($regions_sql);
$regions_stmt->execute();
$all_regions = $regions_stmt->fetchAll();

// Get districts for town filter
$districts_sql = "SELECT * FROM districts ORDER BY name";
$districts_stmt = $pdo->prepare($districts_sql);
$districts_stmt->execute();
$all_districts = $districts_stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Region & District Management - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        .card {
            box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
            border: 1px solid rgba(0, 0, 0, 0.125);
        }
        .table-responsive {
            border-radius: 0.375rem;
        }
        .district-row:hover, .town-row:hover {
            background-color: #f8f9fa;
        }
        .action-buttons .btn {
            margin-right: 0.25rem;
        }
        .pagination {
            margin-bottom: 0;
        }
        .records-per-page {
            max-width: 120px;
        }
        .district-form-row, .town-form-row {
            border: 1px solid #dee2e6;
            border-radius: 0.375rem;
            padding: 1rem;
            margin-bottom: 1rem;
            background-color: #f8f9fa;
        }
        .nav-tabs .nav-link.active {
            font-weight: 600;
        }
        .export-buttons .btn {
            margin-left: 0.5rem;
        }
        
        /* Responsive Sidebar */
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
        
        .sidebar-content {
            scrollbar-width: thin;
            scrollbar-color: #6366f1 #1a2332;
        }
        
        .main-content {
            margin-left: 280px;
            padding: 20px;
            min-height: 100vh;
            background-color: #f8f9fa;
            transition: margin-left 0.3s;
        }
        
        /* Mobile Responsive */
        @media (max-width: 992px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
                margin-bottom: 0;
            }
            
            .main-content {
                margin-left: 0;
                padding: 15px;
            }
            
            .sidebar-content {
                max-height: 300px;
            }
            
            .table-responsive {
                font-size: 0.875rem;
            }
            
            .btn-group {
                flex-wrap: wrap;
            }
            
            .btn-group .btn {
                margin-bottom: 5px;
            }
        }
        
        @media (max-width: 768px) {
            .main-content {
                padding: 10px;
            }
            
            .d-flex.justify-content-between {
                flex-direction: column;
            }
            
            .btn-toolbar {
                margin-top: 10px;
            }
            
            .card-body .row.g-3 {
                margin-bottom: 10px;
            }
            
            .card-body .col-md-3,
            .card-body .col-md-2,
            .card-body .col-md-1 {
                margin-bottom: 10px;
            }
            
            .table th,
            .table td {
                padding: 0.5rem;
                font-size: 0.8rem;
            }
            
            .action-buttons .btn {
                padding: 0.25rem 0.5rem;
                font-size: 0.75rem;
            }
            
            .modal-dialog {
                margin: 10px;
            }
            
            .district-form-row .row.g-3,
            .town-form-row .row.g-3 {
                margin-bottom: 10px;
            }
            
            .nav-tabs .nav-link {
                padding: 0.5rem 1rem;
                font-size: 0.9rem;
            }
        }
        
        @media (max-width: 576px) {
            .sidebar-header {
                padding: 15px;
            }
            
            .sidebar .nav-link {
                padding: 10px 15px;
                font-size: 0.9rem;
            }
            
            .sidebar-footer {
                padding: 10px 15px;
            }
            
            .user-avatar {
                width: 35px;
                height: 35px;
                font-size: 0.9rem;
            }
            
            .h2 {
                font-size: 1.5rem;
            }
            
            .btn {
                font-size: 0.8rem;
                padding: 0.375rem 0.75rem;
            }
            
            .dropdown-menu {
                font-size: 0.8rem;
            }
            
            .pagination .page-link {
                padding: 0.375rem 0.75rem;
                font-size: 0.8rem;
            }
            
            .badge {
                font-size: 0.7rem;
            }
        }
        
        /* Print Styles */
        @media print {
            .sidebar, .btn-toolbar, .nav-tabs, .card-header .btn, .action-buttons {
                display: none !important;
            }
            
            .main-content {
                margin-left: 0 !important;
                padding: 0 !important;
            }
            
            .card {
                border: none !important;
                box-shadow: none !important;
            }
        }
    </style>
</head>
<body>
    <div class="d-flex flex-column flex-lg-row">
        <!-- Include sidebar -->
        <?php include 'senior_officer_sidebar.php'; ?>

        <!-- Main content -->
        <div class="main-content flex-grow-1">
            <div class="container-fluid">
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2">Region & District Management</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <div class="btn-group me-2">
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addDistrictModal">
                                <i class="fas fa-plus-circle"></i> <span class="d-none d-md-inline">Add Districts</span>
                            </button>
                            <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addTownModal">
                                <i class="fas fa-plus-circle"></i> <span class="d-none d-md-inline">Add Towns</span>
                            </button>
                        </div>
                        <div class="dropdown export-buttons">
                            <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="fas fa-download"></i> <span class="d-none d-md-inline">Export</span>
                            </button>
                            <ul class="dropdown-menu">
                                <li><a class="dropdown-item" href="?export=data&format=csv"><i class="fas fa-file-csv"></i> Export as CSV</a></li>
                                <li><a class="dropdown-item" href="?export=data&format=excel"><i class="fas fa-file-excel"></i> Export as Excel</a></li>
                                <li><a class="dropdown-item" href="?export=data&format=pdf"><i class="fas fa-file-pdf"></i> Export as PDF</a></li>
                            </ul>
                        </div>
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

                <?php if (isset($_SESSION['warning_message'])): ?>
                    <div class="alert alert-warning alert-dismissible fade show" role="alert">
                        <?= $_SESSION['warning_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['warning_message']); ?>
                <?php endif; ?>

                <!-- View Tabs -->
                <ul class="nav nav-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?= $view_type === 'districts' ? 'active' : '' ?>" 
                           href="?view=districts&region_filter=<?= $region_filter ?>&search=<?= urlencode($search_term) ?>&records_per_page=<?= $records_per_page ?>">
                            <i class="fas fa-map-marker-alt"></i> <span class="d-none d-sm-inline">Districts</span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $view_type === 'towns' ? 'active' : '' ?>" 
                           href="?view=towns&region_filter=<?= $region_filter ?>&district_filter=<?= $district_filter ?>&search=<?= urlencode($search_term) ?>&records_per_page=<?= $records_per_page ?>">
                            <i class="fas fa-building"></i> <span class="d-none d-sm-inline">Towns</span>
                        </a>
                    </li>
                </ul>

                <!-- Filters and Search -->
                <div class="card mb-4">
                    <div class="card-body">
                        <form method="GET" class="row g-3">
                            <input type="hidden" name="view" value="<?= $view_type ?>">
                            <div class="col-12 col-md-6 col-lg-3">
                                <label for="region_filter" class="form-label">Filter by Region</label>
                                <select class="form-select" id="region_filter" name="region_filter">
                                    <option value="">All Regions</option>
                                    <?php foreach ($all_regions as $region): ?>
                                        <option value="<?= $region['id'] ?>" <?= $region_filter == $region['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($region['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php if ($view_type === 'towns'): ?>
                            <div class="col-12 col-md-6 col-lg-3">
                                <label for="district_filter" class="form-label">Filter by District</label>
                                <select class="form-select" id="district_filter" name="district_filter">
                                    <option value="">All Districts</option>
                                    <?php foreach ($all_districts as $district): ?>
                                        <option value="<?= $district['id'] ?>" <?= $district_filter == $district['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($district['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                            <div class="col-12 col-md-6 col-lg-3">
                                <label for="search" class="form-label">Search</label>
                                <input type="text" class="form-control" id="search" name="search" 
                                       value="<?= htmlspecialchars($search_term) ?>" 
                                       placeholder="Search <?= $view_type ?>...">
                            </div>
                            <div class="col-12 col-md-6 col-lg-2">
                                <label for="records_per_page" class="form-label">Records per page</label>
                                <select class="form-select records-per-page" id="records_per_page" name="records_per_page">
                                    <option value="5" <?= $records_per_page == 5 ? 'selected' : '' ?>>5</option>
                                    <option value="10" <?= $records_per_page == 10 ? 'selected' : '' ?>>10</option>
                                    <option value="25" <?= $records_per_page == 25 ? 'selected' : '' ?>>25</option>
                                    <option value="50" <?= $records_per_page == 50 ? 'selected' : '' ?>>50</option>
                                    <option value="100" <?= $records_per_page == 100 ? 'selected' : '' ?>>100</option>
                                </select>
                            </div>
                            <div class="col-12 col-lg-1 d-flex align-items-end">
                                <div class="d-grid gap-2 w-100">
                                    <button type="submit" class="btn btn-primary">Apply</button>
                                    <a href="senior_officer_region.php?view=<?= $view_type ?>" class="btn btn-outline-secondary">Reset</a>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Data Table -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <?= $view_type === 'districts' ? 'Districts' : 'Towns' ?> List
                            <span class="badge bg-secondary ms-2"><?= $total_records ?></span>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if (count($data) > 0): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <?php if ($view_type === 'districts'): ?>
                                                <th>District Name</th>
                                                <th class="d-none d-md-table-cell">Region</th>
                                                <th class="d-none d-lg-table-cell">Coordinates</th>
                                                <th class="d-none d-xl-table-cell">Description</th>
                                                <th>Actions</th>
                                            <?php else: ?>
                                                <th>Town Name</th>
                                                <th class="d-none d-md-table-cell">District</th>
                                                <th class="d-none d-lg-table-cell">Region</th>
                                                <th class="d-none d-xl-table-cell">Coordinates</th>
                                                <th class="d-none d-xl-table-cell">Description</th>
                                                <th>Actions</th>
                                            <?php endif; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($data as $item): ?>
                                            <tr class="<?= $view_type === 'districts' ? 'district-row' : 'town-row' ?>">
                                                <?php if ($view_type === 'districts'): ?>
                                                    <td>
                                                        <div class="fw-bold"><?= htmlspecialchars($item['name']) ?></div>
                                                        <small class="text-muted d-md-none">Region: <?= htmlspecialchars($item['region_name']) ?></small>
                                                        <?php if ($item['description']): ?>
                                                            <small class="text-muted d-md-none d-block mt-1"><?= htmlspecialchars(substr($item['description'], 0, 50)) ?><?= strlen($item['description']) > 50 ? '...' : '' ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="d-none d-md-table-cell"><?= htmlspecialchars($item['region_name']) ?></td>
                                                    <td class="d-none d-lg-table-cell">
                                                        <?php if ($item['latitude'] && $item['longitude']): ?>
                                                            <?= htmlspecialchars($item['latitude']) ?>, <?= htmlspecialchars($item['longitude']) ?>
                                                        <?php else: ?>
                                                            <span class="text-muted">Not set</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="d-none d-xl-table-cell">
                                                        <?php if ($item['description']): ?>
                                                            <?= htmlspecialchars(substr($item['description'], 0, 50)) ?>
                                                            <?= strlen($item['description']) > 50 ? '...' : '' ?>
                                                        <?php else: ?>
                                                            <span class="text-muted">No description</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="action-buttons">
                                                        <a href="senior_officer_region.php?delete_district=<?= $item['id'] ?>&view=<?= $view_type ?>" 
                                                           class="btn btn-sm btn-outline-danger" 
                                                           onclick="return confirm('Are you sure you want to delete this district? This action cannot be undone.')"
                                                           data-bs-toggle="tooltip" title="Delete District">
                                                            <i class="fas fa-trash"></i>
                                                        </a>
                                                    </td>
                                                <?php else: ?>
                                                    <td>
                                                        <div class="fw-bold"><?= htmlspecialchars($item['name']) ?></div>
                                                        <small class="text-muted d-md-none">District: <?= htmlspecialchars($item['district_name']) ?></small>
                                                        <small class="text-muted d-md-none">Region: <?= htmlspecialchars($item['region_name']) ?></small>
                                                        <?php if ($item['description']): ?>
                                                            <small class="text-muted d-md-none d-block mt-1"><?= htmlspecialchars(substr($item['description'], 0, 50)) ?><?= strlen($item['description']) > 50 ? '...' : '' ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="d-none d-md-table-cell"><?= htmlspecialchars($item['district_name']) ?></td>
                                                    <td class="d-none d-lg-table-cell"><?= htmlspecialchars($item['region_name']) ?></td>
                                                    <td class="d-none d-xl-table-cell">
                                                        <?php if ($item['latitude'] && $item['longitude']): ?>
                                                            <?= htmlspecialchars($item['latitude']) ?>, <?= htmlspecialchars($item['longitude']) ?>
                                                        <?php else: ?>
                                                            <span class="text-muted">Not set</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="d-none d-xl-table-cell">
                                                        <?php if ($item['description']): ?>
                                                            <?= htmlspecialchars(substr($item['description'], 0, 50)) ?>
                                                            <?= strlen($item['description']) > 50 ? '...' : '' ?>
                                                        <?php else: ?>
                                                            <span class="text-muted">No description</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="action-buttons">
                                                        <a href="senior_officer_region.php?delete_town=<?= $item['id'] ?>&view=<?= $view_type ?>" 
                                                           class="btn btn-sm btn-outline-danger" 
                                                           onclick="return confirm('Are you sure you want to delete this town? This action cannot be undone.')"
                                                           data-bs-toggle="tooltip" title="Delete Town">
                                                            <i class="fas fa-trash"></i>
                                                        </a>
                                                    </td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <!-- Pagination -->
                            <?php if ($total_pages > 1): ?>
                                <nav aria-label="Data pagination">
                                    <ul class="pagination justify-content-center flex-wrap">
                                        <li class="page-item <?= $current_page == 1 ? 'disabled' : '' ?>">
                                            <a class="page-link" 
                                               href="?page=<?= $current_page - 1 ?>&records_per_page=<?= $records_per_page ?>&region_filter=<?= $region_filter ?>&district_filter=<?= $district_filter ?>&search=<?= urlencode($search_term) ?>&view=<?= $view_type ?>">
                                                Previous
                                            </a>
                                        </li>
                                        
                                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                            <li class="page-item <?= $i == $current_page ? 'active' : '' ?>">
                                                <a class="page-link" 
                                                   href="?page=<?= $i ?>&records_per_page=<?= $records_per_page ?>&region_filter=<?= $region_filter ?>&district_filter=<?= $district_filter ?>&search=<?= urlencode($search_term) ?>&view=<?= $view_type ?>">
                                                    <?= $i ?>
                                                </a>
                                            </li>
                                        <?php endfor; ?>
                                        
                                        <li class="page-item <?= $current_page == $total_pages ? 'disabled' : '' ?>">
                                            <a class="page-link" 
                                               href="?page=<?= $current_page + 1 ?>&records_per_page=<?= $records_per_page ?>&region_filter=<?= $region_filter ?>&district_filter=<?= $district_filter ?>&search=<?= urlencode($search_term) ?>&view=<?= $view_type ?>">
                                                Next
                                            </a>
                                        </li>
                                    </ul>
                                </nav>
                            <?php endif; ?>

                            <div class="text-muted text-center">
                                Showing <?= count($data) ?> of <?= $total_records ?> <?= $view_type ?>
                            </div>

                        <?php else: ?>
                            <div class="text-center py-4">
                                <i class="fas fa-<?= $view_type === 'districts' ? 'map-marker-alt' : 'building' ?> fa-3x text-muted mb-3"></i>
                                <h5>No <?= $view_type ?> found</h5>
                                <p class="text-muted">
                                    <?php if (!empty($region_filter) || !empty($search_term)): ?>
                                        Try adjusting your filters or search terms.
                                    <?php else: ?>
                                        No <?= $view_type ?> have been added yet.
                                    <?php endif; ?>
                                </p>
                                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#add<?= $view_type === 'districts' ? 'District' : 'Town' ?>Modal">
                                    <i class="fas fa-plus-circle"></i> Add Your First <?= ucfirst($view_type === 'districts' ? 'District' : 'Town') ?>
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Add District Modal -->
    <div class="modal fade" id="addDistrictModal" tabindex="-1" aria-labelledby="addDistrictModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" action="">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addDistrictModalLabel">Add Multiple Districts</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="region_id" class="form-label">Region *</label>
                            <select class="form-select" id="region_id" name="region_id" required>
                                <option value="">Select Region</option>
                                <?php foreach ($all_regions as $region): ?>
                                    <option value="<?= $region['id'] ?>"><?= htmlspecialchars($region['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label">Districts</label>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="addMoreDistricts">
                                    <i class="fas fa-plus"></i> Add More Rows
                                </button>
                            </div>
                            
                            <div id="districtsContainer">
                                <div class="district-form-row">
                                    <div class="row g-3">
                                        <div class="col-12 col-md-6">
                                            <label class="form-label">District Name *</label>
                                            <input type="text" class="form-control" name="district_name[]" placeholder="Enter district name" required>
                                        </div>
                                        <div class="col-12 col-md-3">
                                            <label class="form-label">Latitude</label>
                                            <input type="text" class="form-control" name="latitude[]" placeholder="e.g., 13.456400">
                                        </div>
                                        <div class="col-12 col-md-3">
                                            <label class="form-label">Longitude</label>
                                            <input type="text" class="form-control" name="longitude[]" placeholder="e.g., -16.581400">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Description</label>
                                            <textarea class="form-control" name="description[]" rows="2" placeholder="Optional description"></textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_districts" class="btn btn-primary">Add Districts</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Town Modal -->
    <div class="modal fade" id="addTownModal" tabindex="-1" aria-labelledby="addTownModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" action="">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addTownModalLabel">Add Multiple Towns</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="district_id" class="form-label">District *</label>
                            <select class="form-select" id="district_id" name="district_id" required>
                                <option value="">Select District</option>
                                <?php foreach ($all_districts as $district): ?>
                                    <option value="<?= $district['id'] ?>"><?= htmlspecialchars($district['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <label class="form-label">Towns</label>
                                <button type="button" class="btn btn-sm btn-outline-primary" id="addMoreTowns">
                                    <i class="fas fa-plus"></i> Add More Rows
                                </button>
                            </div>
                            
                            <div id="townsContainer">
                                <div class="town-form-row">
                                    <div class="row g-3">
                                        <div class="col-12 col-md-6">
                                            <label class="form-label">Town Name *</label>
                                            <input type="text" class="form-control" name="town_name[]" placeholder="Enter town name" required>
                                        </div>
                                        <div class="col-12 col-md-3">
                                            <label class="form-label">Latitude</label>
                                            <input type="text" class="form-control" name="town_latitude[]" placeholder="e.g., 13.456400">
                                        </div>
                                        <div class="col-12 col-md-3">
                                            <label class="form-label">Longitude</label>
                                            <input type="text" class="form-control" name="town_longitude[]" placeholder="e.g., -16.581400">
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Description</label>
                                            <textarea class="form-control" name="town_description[]" rows="2" placeholder="Optional description"></textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_towns" class="btn btn-primary">Add Towns</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Add more district rows dynamically
        document.getElementById('addMoreDistricts').addEventListener('click', function() {
            const container = document.getElementById('districtsContainer');
            const newRow = document.createElement('div');
            newRow.className = 'district-form-row';
            newRow.innerHTML = `
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label">District Name *</label>
                        <input type="text" class="form-control" name="district_name[]" placeholder="Enter district name" required>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label">Latitude</label>
                        <input type="text" class="form-control" name="latitude[]" placeholder="e.g., 13.456400">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label">Longitude</label>
                        <input type="text" class="form-control" name="longitude[]" placeholder="e.g., -16.581400">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Description</label>
                        <textarea class="form-control" name="description[]" rows="2" placeholder="Optional description"></textarea>
                    </div>
                    <div class="col-12">
                        <button type="button" class="btn btn-sm btn-outline-danger remove-row">
                            <i class="fas fa-times"></i> Remove This Row
                        </button>
                    </div>
                </div>
            `;
            container.appendChild(newRow);

            newRow.querySelector('.remove-row').addEventListener('click', function() {
                container.removeChild(newRow);
            });
        });

        // Add more town rows dynamically
        document.getElementById('addMoreTowns').addEventListener('click', function() {
            const container = document.getElementById('townsContainer');
            const newRow = document.createElement('div');
            newRow.className = 'town-form-row';
            newRow.innerHTML = `
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label">Town Name *</label>
                        <input type="text" class="form-control" name="town_name[]" placeholder="Enter town name" required>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label">Latitude</label>
                        <input type="text" class="form-control" name="town_latitude[]" placeholder="e.g., 13.456400">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label">Longitude</label>
                        <input type="text" class="form-control" name="town_longitude[]" placeholder="e.g., -16.581400">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Description</label>
                        <textarea class="form-control" name="town_description[]" rows="2" placeholder="Optional description"></textarea>
                    </div>
                    <div class="col-12">
                        <button type="button" class="btn btn-sm btn-outline-danger remove-row">
                            <i class="fas fa-times"></i> Remove This Row
                        </button>
                    </div>
                </div>
            `;
            container.appendChild(newRow);

            newRow.querySelector('.remove-row').addEventListener('click', function() {
                container.removeChild(newRow);
            });
        });

        // Auto-dismiss alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);

        // Initialize tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl)
        });

        // Mobile sidebar toggle (optional enhancement)
        function toggleSidebar() {
            const sidebar = document.querySelector('.sidebar');
            const mainContent = document.querySelector('.main-content');
            sidebar.classList.toggle('active');
            mainContent.classList.toggle('active');
        }
    </script>
</body>
</html>