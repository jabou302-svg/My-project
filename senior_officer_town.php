<?php
// senior_officer_town.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Get filter parameters
$selected_region_id = $_GET['region'] ?? null;
$selected_district_id = $_GET['district'] ?? null;
$search_query = $_GET['search'] ?? '';
$sort_by = $_GET['sort'] ?? 'name';
$sort_order = $_GET['order'] ?? 'asc';

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['add_town'])) {
        // Add new town
        $district_id = $_POST['district_id'] ?? '';
        $name = trim($_POST['name'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $description = trim($_POST['description'] ?? '');
        
        try {
            // Check for duplicate town name in the same district
            $check_duplicate = $conn->prepare("SELECT COUNT(*) as count FROM towns WHERE name = ? AND district_id = ?");
            $check_duplicate->execute([$name, $district_id]);
            $duplicate_count = $check_duplicate->fetch()['count'];
            
            if ($duplicate_count > 0) {
                $_SESSION['error'] = "Error: A town with the name '$name' already exists in this district.";
            } else {
                $stmt = $conn->prepare("INSERT INTO towns (district_id, name, latitude, longitude, description) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$district_id, $name, $latitude, $longitude, $description]);
                
                // Log activity
                logActivity($conn, $session['user_id'], 'Town added', "New town '$name' was added to district ID $district_id");
                
                $_SESSION['success'] = "Town added successfully!";
                header("Location: senior_officer_town.php" . buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order));
                exit();
            }
            
        } catch(PDOException $e) {
            $_SESSION['error'] = "Error adding town: " . $e->getMessage();
        }
    }
    elseif (isset($_POST['update_town'])) {
        // Update existing town
        $town_id = $_POST['town_id'] ?? '';
        $district_id = $_POST['district_id'] ?? '';
        $name = trim($_POST['name'] ?? '');
        $latitude = trim($_POST['latitude'] ?? '');
        $longitude = trim($_POST['longitude'] ?? '');
        $description = trim($_POST['description'] ?? '');
        
        try {
            // Check for duplicate town name in the same district (excluding current town)
            $check_duplicate = $conn->prepare("SELECT COUNT(*) as count FROM towns WHERE name = ? AND district_id = ? AND id != ?");
            $check_duplicate->execute([$name, $district_id, $town_id]);
            $duplicate_count = $check_duplicate->fetch()['count'];
            
            if ($duplicate_count > 0) {
                $_SESSION['error'] = "Error: A town with the name '$name' already exists in this district.";
            } else {
                $stmt = $conn->prepare("UPDATE towns SET district_id = ?, name = ?, latitude = ?, longitude = ?, description = ? WHERE id = ?");
                $stmt->execute([$district_id, $name, $latitude, $longitude, $description, $town_id]);
                
                // Log activity
                logActivity($conn, $session['user_id'], 'Town updated', "Town ID $town_id was updated");
                
                $_SESSION['success'] = "Town updated successfully!";
                header("Location: senior_officer_town.php" . buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order));
                exit();
            }
            
        } catch(PDOException $e) {
            $_SESSION['error'] = "Error updating town: " . $e->getMessage();
        }
    }
    elseif (isset($_POST['delete_town'])) {
        // Delete town
        $town_id = $_POST['town_id'] ?? '';
        
        try {
            // Check if town has dependent records in crime_reports table
            $check_reports = $conn->prepare("SELECT COUNT(*) as report_count FROM crime_reports WHERE town_id = ?");
            $check_reports->execute([$town_id]);
            $report_count = $check_reports->fetch()['report_count'];
            
            if ($report_count > 0) {
                $_SESSION['error'] = "Cannot delete town. It has $report_count crime report(s) associated with it.";
            } else {
                $stmt = $conn->prepare("DELETE FROM towns WHERE id = ?");
                $stmt->execute([$town_id]);
                
                // Log activity
                logActivity($conn, $session['user_id'], 'Town deleted', "Town ID $town_id was deleted");
                
                $_SESSION['success'] = "Town deleted successfully!";
            }
            
            header("Location: senior_officer_town.php" . buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order));
            exit();
            
        } catch(PDOException $e) {
            $_SESSION['error'] = "Error deleting town: " . $e->getMessage();
            header("Location: senior_officer_town.php" . buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order));
            exit();
        }
    }
}

// Function to build query string for redirects
function buildQueryString($region_id = null, $district_id = null, $search = '', $sort = 'name', $order = 'asc') {
    $params = [];
    if ($region_id) $params['region'] = $region_id;
    if ($district_id) $params['district'] = $district_id;
    if ($search) $params['search'] = $search;
    if ($sort != 'name') $params['sort'] = $sort;
    if ($order != 'asc') $params['order'] = $order;
    
    return $params ? '?' . http_build_query($params) : '';
}

// Fetch all regions for dropdown
try {
    $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
    $regions_stmt->execute();
    $regions = $regions_stmt->fetchAll();
} catch(PDOException $e) {
    die("Error fetching regions: " . $e->getMessage());
}

// Fetch districts based on selected region
$districts = [];
if ($selected_region_id) {
    try {
        $districts_stmt = $conn->prepare("SELECT * FROM districts WHERE region_id = ? ORDER BY name");
        $districts_stmt->execute([$selected_region_id]);
        $districts = $districts_stmt->fetchAll();
    } catch(PDOException $e) {
        die("Error fetching districts: " . $e->getMessage());
    }
} else {
    // Fetch all districts if no region is selected
    try {
        $districts_stmt = $conn->prepare("SELECT * FROM districts ORDER BY name");
        $districts_stmt->execute();
        $districts = $districts_stmt->fetchAll();
    } catch(PDOException $e) {
        die("Error fetching districts: " . $e->getMessage());
    }
}

// Build SQL query for towns with filtering and sorting
$where_conditions = [];
$params = [];

if ($selected_region_id) {
    $where_conditions[] = "d.region_id = ?";
    $params[] = $selected_region_id;
}

if ($selected_district_id) {
    $where_conditions[] = "t.district_id = ?";
    $params[] = $selected_district_id;
}

if ($search_query) {
    $where_conditions[] = "(t.name LIKE ? OR t.description LIKE ? OR d.name LIKE ? OR r.name LIKE ?)";
    $params[] = "%$search_query%";
    $params[] = "%$search_query%";
    $params[] = "%$search_query%";
    $params[] = "%$search_query%";
}

$where_clause = $where_conditions ? "WHERE " . implode(" AND ", $where_conditions) : "";

// Validate sort column and order
$allowed_sort_columns = ['t.id', 't.name', 'd.name', 'r.name', 'report_count', 't.created_at'];
$sort_by = in_array($sort_by, $allowed_sort_columns) ? $sort_by : 't.name';
$sort_order = strtolower($sort_order) === 'desc' ? 'DESC' : 'ASC';

// Fetch towns with district and region information and statistics
try {
    $base_query = "
        SELECT t.*, d.name as district_name, d.region_id, r.name as region_name,
               (SELECT COUNT(*) FROM crime_reports cr WHERE cr.town_id = t.id) as report_count,
               t.created_at
        FROM towns t
        LEFT JOIN districts d ON t.district_id = d.id
        LEFT JOIN regions r ON d.region_id = r.id
        $where_clause
        ORDER BY $sort_by $sort_order
    ";
    
    $towns_stmt = $conn->prepare($base_query);
    $towns_stmt->execute($params);
    $towns = $towns_stmt->fetchAll();
    
} catch(PDOException $e) {
    die("Error fetching towns: " . $e->getMessage());
}

// Fetch town details for editing
$edit_town = null;
if (isset($_GET['edit'])) {
    $edit_id = $_GET['edit'];
    try {
        $edit_stmt = $conn->prepare("SELECT * FROM towns WHERE id = ?");
        $edit_stmt->execute([$edit_id]);
        $edit_town = $edit_stmt->fetch();
        
        if (!$edit_town) {
            $_SESSION['error'] = "Town not found!";
            header("Location: senior_officer_town.php" . buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order));
            exit();
        }
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error fetching town details: " . $e->getMessage();
    }
}

// Get selected region and district names for display
$selected_region_name = '';
$selected_district_name = '';

if ($selected_region_id) {
    foreach ($regions as $region) {
        if ($region['id'] == $selected_region_id) {
            $selected_region_name = $region['name'];
            break;
        }
    }
}

if ($selected_district_id) {
    foreach ($districts as $district) {
        if ($district['id'] == $selected_district_id) {
            $selected_district_name = $district['name'];
            break;
        }
    }
}

// Get statistics for filter badges
$active_filters = [];
if ($selected_region_id) $active_filters[] = "Region: " . $selected_region_name;
if ($selected_district_id) $active_filters[] = "District: " . $selected_district_name;
if ($search_query) $active_filters[] = "Search: \"$search_query\"";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Town Management - Crime Management System</title>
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
        }

        body {
            background-color: #f1f5f9;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            overflow-x: hidden;
        }

        /* Mobile First Approach */
        .sidebar {
            background: #1e293b;
            color: white;
            height: 100vh;
            position: fixed;
            padding: 0;
            box-shadow: 3px 0 15px rgba(0,0,0,0.1);
            z-index: 1050;
            display: flex;
            flex-direction: column;
            width: 280px;
            transform: translateX(-100%);
            transition: transform 0.3s ease;
        }

        .sidebar.active {
            transform: translateX(0);
        }

        .main-content {
            margin-left: 0;
            padding: 15px;
            min-height: 100vh;
            transition: margin-left 0.3s ease;
        }

        .main-content.sidebar-open {
            margin-left: 280px;
        }

        /* Mobile Header */
        .mobile-header {
            display: none;
            background: white;
            padding: 15px;
            border-bottom: 1px solid #e2e8f0;
            position: sticky;
            top: 0;
            z-index: 1040;
        }

        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            border: none;
            position: relative;
            overflow: hidden;
            margin-bottom: 15px;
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

        .stat-card.danger::before { background: var(--danger); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.success::before { background: var(--secondary); }
        .stat-card.info::before { background: var(--info); }

        .stat-number {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .stat-label {
            color: #64748b;
            font-size: 0.8rem;
            font-weight: 500;
        }

        .stat-icon {
            position: absolute;
            top: 15px;
            right: 15px;
            font-size: 1.2rem;
            opacity: 0.2;
        }

        .card {
            border: none;
            border-radius: 12px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }

        .card-header {
            background: white;
            border-bottom: 1px solid #e2e8f0;
            padding: 15px;
            font-weight: 600;
            border-radius: 12px 12px 0 0 !important;
        }

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            white-space: nowrap;
        }

        .badge {
            padding: 4px 8px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 0.75rem;
        }

        .btn-primary {
            background: var(--primary);
            border: none;
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 500;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
        }

        .form-control, .form-select {
            border-radius: 8px;
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
            font-size: 0.9rem;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }

        .action-buttons {
            white-space: nowrap;
        }

        .action-buttons .btn {
            padding: 4px 8px;
            margin: 1px;
        }

        .coordinates {
            font-family: monospace;
            background: #f8fafc;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 0.75rem;
        }

        .region-badge {
            background: #e0f2fe;
            color: #0369a1;
            font-size: 0.7rem;
        }

        .district-badge {
            background: #f0fdf4;
            color: #166534;
            font-size: 0.7rem;
        }

        .filter-badge {
            background: #fef3c7;
            color: #92400e;
            font-size: 0.7rem;
        }

        .sortable {
            cursor: pointer;
            user-select: none;
        }

        .sortable:hover {
            background-color: #f8fafc;
        }

        .search-box {
            position: relative;
        }

        .search-icon {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #64748b;
        }

        .search-input {
            padding-left: 40px;
        }

        .table-hover tbody tr:hover {
            background-color: #f8fafc;
        }

        .active-filters {
            background: #f1f5f9;
            border-radius: 8px;
            padding: 12px;
            margin-bottom: 15px;
        }

        .location-hierarchy {
            font-size: 0.8rem;
            color: #64748b;
        }

        /* Mobile Menu Button */
        .mobile-menu-btn {
            display: none;
            background: none;
            border: none;
            font-size: 1.5rem;
            color: var(--primary);
            padding: 5px 10px;
        }

        /* Responsive Table */
        .table-responsive {
            border-radius: 8px;
        }

        /* Mobile Optimizations */
        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                transform: translateX(-100%);
            }
            
            .sidebar.active {
                transform: translateX(0);
            }

            .main-content {
                padding: 10px;
            }

            .main-content.sidebar-open {
                margin-left: 0;
            }

            .mobile-header {
                display: flex;
                justify-content: between;
                align-items: center;
            }

            .mobile-menu-btn {
                display: block;
            }

            .navbar-brand {
                font-size: 1.1rem;
            }

            .stat-card {
                padding: 15px;
            }

            .stat-number {
                font-size: 1.3rem;
            }

            .stat-icon {
                font-size: 1rem;
            }

            .card-header {
                padding: 12px 15px;
            }

            .table th, .table td {
                padding: 8px 6px;
                font-size: 0.8rem;
            }

            .btn-group-sm > .btn {
                padding: 3px 6px;
                font-size: 0.75rem;
            }

            .coordinates {
                font-size: 0.7rem;
            }

            /* Stack form elements on mobile */
            .row.g-3 > [class*="col-"] {
                margin-bottom: 10px;
            }

            /* Hide less important columns on mobile */
            .mobile-hidden {
                display: none;
            }

            /* Make action buttons more touch-friendly */
            .action-buttons .btn {
                min-width: 36px;
                min-height: 36px;
                display: inline-flex;
                align-items: center;
                justify-content: center;
            }

            /* Adjust filter badges */
            .active-filters {
                padding: 10px;
            }

            .active-filters .badge {
                margin-bottom: 5px;
            }
        }

        @media (max-width: 576px) {
            .stat-card {
                margin-bottom: 10px;
            }

            .card-body {
                padding: 15px;
            }

            .btn {
                font-size: 0.85rem;
            }

            /* Single column layout for very small screens */
            .col-md-4, .col-md-8 {
                margin-bottom: 20px;
            }

            /* Further reduce table padding */
            .table th, .table td {
                padding: 6px 4px;
            }

            /* Hide ID column on very small screens */
            .id-column {
                display: none;
            }
        }

        @media (min-width: 769px) {
            .sidebar {
                transform: translateX(0);
            }

            .main-content {
                margin-left: 280px;
            }

            .mobile-header {
                display: none;
            }
        }

        /* Print Styles */
        @media print {
            .sidebar, .mobile-header, .mobile-menu-btn, .action-buttons {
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

        /* Sidebar Styles */
        .sidebar-header {
            padding: 20px;
            border-bottom: 1px solid #374151;
            text-align: center;
            flex-shrink: 0;
        }

        .sidebar-logo {
            max-height: 80px;
            max-width: 80px;
            margin-bottom: 10px;
            border-radius: 50%;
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
            width: 6px;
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

        /* Overlay for mobile sidebar */
        .sidebar-overlay {
            display: none;
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0,0,0,0.5);
            z-index: 1040;
        }

        .sidebar-overlay.active {
            display: block;
        }
    </style>
</head>
<body>
    <!-- Mobile Header -->
    <div class="mobile-header d-lg-none">
        <button class="mobile-menu-btn" id="mobileMenuBtn">
            <i class="bi bi-list"></i>
        </button>
        <div class="navbar-brand">
            <i class="bi bi-geo-alt text-primary me-2"></i>
            <span class="fw-bold">Town Management</span>
        </div>
        <div class="ms-auto">
            <span class="badge bg-info"><?php echo count($towns); ?></span>
        </div>
    </div>

    <!-- Sidebar Overlay for Mobile -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Include Sidebar -->
    <?php include 'senior_officer_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content" id="mainContent">
        <!-- Desktop Navbar -->
        <nav class="navbar navbar-expand-lg navbar-light bg-white rounded shadow-sm mb-4 d-none d-lg-flex">
            <div class="container-fluid">
                <h4 class="mb-0">
                    <i class="bi bi-geo-alt text-primary me-2"></i>
                    Town Management
                    <?php if ($selected_region_name || $selected_district_name): ?>
                        <span class="text-muted">
                            <?php if ($selected_region_name) echo "- " . htmlspecialchars($selected_region_name); ?>
                            <?php if ($selected_district_name) echo " - " . htmlspecialchars($selected_district_name); ?>
                        </span>
                    <?php endif; ?>
                </h4>
                <div class="d-flex align-items-center">
                    <span class="text-muted me-3 d-none d-md-block">Senior Officer: <?php echo htmlspecialchars($session['full_name']); ?></span>
                    <span class="badge bg-info">Total Towns: <?php echo count($towns); ?></span>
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

        <!-- Active Filters -->
        <?php if (!empty($active_filters)): ?>
        <div class="active-filters">
            <div class="d-flex align-items-center flex-wrap mb-2">
                <strong class="me-2 mb-2">Active Filters:</strong>
                <?php foreach($active_filters as $filter): ?>
                    <span class="badge filter-badge me-2 mb-2"><?php echo htmlspecialchars($filter); ?></span>
                <?php endforeach; ?>
                <a href="senior_officer_town.php" class="btn btn-sm btn-outline-secondary mb-2">Clear All</a>
            </div>
            <small class="text-muted">Showing <?php echo count($towns); ?> town(s)</small>
        </div>
        <?php endif; ?>

        <!-- Statistics Cards -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo count($towns); ?></div>
                    <div class="stat-label">Total Towns</div>
                    <i class="bi bi-geo-alt stat-icon"></i>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card success">
                    <?php
                    $total_districts = count(array_unique(array_column($towns, 'district_id')));
                    ?>
                    <div class="stat-number"><?php echo $total_districts; ?></div>
                    <div class="stat-label">Districts Covered</div>
                    <i class="bi bi-map stat-icon"></i>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card warning">
                    <?php
                    $total_reports = array_sum(array_column($towns, 'report_count'));
                    ?>
                    <div class="stat-number"><?php echo $total_reports; ?></div>
                    <div class="stat-label">Total Reports</div>
                    <i class="bi bi-file-text stat-icon"></i>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card info">
                    <?php
                    $total_regions = count(array_unique(array_column($towns, 'region_id')));
                    ?>
                    <div class="stat-number"><?php echo $total_regions; ?></div>
                    <div class="stat-label">Regions Covered</div>
                    <i class="bi bi-globe stat-icon"></i>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <!-- Add/Edit Town Form -->
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-plus-circle me-2"></i>
                        <?php echo $edit_town ? 'Edit Town' : 'Add New Town'; ?>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="townForm">
                            <?php if ($edit_town): ?>
                                <input type="hidden" name="town_id" value="<?php echo $edit_town['id']; ?>">
                            <?php endif; ?>
                            
                            <div class="mb-3">
                                <label class="form-label">Region *</label>
                                <select class="form-select" name="region_id" required id="regionSelect" onchange="this.form.submit()">
                                    <option value="">Select Region</option>
                                    <?php foreach($regions as $region): ?>
                                        <option value="<?php echo $region['id']; ?>"
                                            <?php 
                                            if ($edit_town) {
                                                // For edit, we'll populate district first, then region will be auto-selected
                                            } elseif ($selected_region_id && $selected_region_id == $region['id']) echo 'selected';
                                            ?>>
                                            <?php echo htmlspecialchars($region['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">District *</label>
                                <select class="form-select" name="district_id" required id="districtSelect">
                                    <option value="">Select District</option>
                                    <?php foreach($districts as $district): ?>
                                        <option value="<?php echo $district['id']; ?>"
                                            <?php 
                                            if ($edit_town && $edit_town['district_id'] == $district['id']) echo 'selected';
                                            elseif (!$edit_town && $selected_district_id && $selected_district_id == $district['id']) echo 'selected';
                                            ?>>
                                            <?php echo htmlspecialchars($district['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Town Name *</label>
                                <input type="text" class="form-control" name="name" 
                                       value="<?php echo $edit_town ? htmlspecialchars($edit_town['name']) : ''; ?>" 
                                       required maxlength="100" id="townName">
                                <div class="form-text" id="duplicateWarning" style="display: none; color: #dc3545;">
                                    <i class="bi bi-exclamation-triangle"></i> A town with this name already exists in the selected district.
                                </div>
                            </div>
                            
                            <div class="row g-2">
                                <div class="col-sm-6">
                                    <div class="mb-3">
                                        <label class="form-label">Latitude *</label>
                                        <input type="text" class="form-control" name="latitude" 
                                               value="<?php echo $edit_town ? htmlspecialchars($edit_town['latitude']) : ''; ?>" 
                                               placeholder="e.g., 13.4534" required maxlength="100">
                                        <div class="form-text">e.g., 13.4534</div>
                                    </div>
                                </div>
                                <div class="col-sm-6">
                                    <div class="mb-3">
                                        <label class="form-label">Longitude *</label>
                                        <input type="text" class="form-control" name="longitude" 
                                               value="<?php echo $edit_town ? htmlspecialchars($edit_town['longitude']) : ''; ?>" 
                                               placeholder="e.g., -16.5775" required maxlength="100">
                                        <div class="form-text">e.g., -16.5775</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Description</label>
                                <textarea class="form-control" name="description" rows="3" 
                                          placeholder="Optional description of the town" maxlength="65535"><?php echo $edit_town ? htmlspecialchars($edit_town['description']) : ''; ?></textarea>
                            </div>
                            
                            <div class="d-grid gap-2">
                                <?php if ($edit_town): ?>
                                    <button type="submit" name="update_town" class="btn btn-warning" id="submitBtn">
                                        <i class="bi bi-check-circle me-1"></i> Update Town
                                    </button>
                                    <a href="senior_officer_town.php<?php echo buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order); ?>" class="btn btn-outline-secondary">
                                        <i class="bi bi-x-circle me-1"></i> Cancel
                                    </a>
                                <?php else: ?>
                                    <button type="submit" name="add_town" class="btn btn-primary" id="submitBtn">
                                        <i class="bi bi-plus-circle me-1"></i> Add Town
                                    </button>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Search and Filter -->
                <div class="card mt-4">
                    <div class="card-header">
                        <i class="bi bi-search me-2"></i>Search & Filter
                    </div>
                    <div class="card-body">
                        <form method="GET" id="searchForm">
                            <!-- Search -->
                            <div class="mb-3">
                                <label class="form-label">Search Towns</label>
                                <div class="search-box">
                                    <i class="bi bi-search search-icon"></i>
                                    <input type="text" class="form-control search-input" name="search" 
                                           placeholder="Search by name, description, district, or region..." 
                                           value="<?php echo htmlspecialchars($search_query); ?>">
                                </div>
                            </div>
                            
                            <!-- Region Filter -->
                            <div class="mb-3">
                                <label class="form-label">Filter by Region</label>
                                <select class="form-select" name="region" onchange="this.form.submit()">
                                    <option value="">All Regions</option>
                                    <?php foreach($regions as $region): ?>
                                        <option value="<?php echo $region['id']; ?>" 
                                            <?php echo $selected_region_id == $region['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($region['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <!-- District Filter -->
                            <div class="mb-3">
                                <label class="form-label">Filter by District</label>
                                <select class="form-select" name="district" onchange="this.form.submit()">
                                    <option value="">All Districts</option>
                                    <?php foreach($districts as $district): ?>
                                        <option value="<?php echo $district['id']; ?>" 
                                            <?php echo $selected_district_id == $district['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($district['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <!-- Sort Options -->
                            <div class="mb-3">
                                <label class="form-label">Sort By</label>
                                <select class="form-select" name="sort">
                                    <option value="t.name" <?php echo $sort_by == 't.name' ? 'selected' : ''; ?>>Name</option>
                                    <option value="d.name" <?php echo $sort_by == 'd.name' ? 'selected' : ''; ?>>District</option>
                                    <option value="r.name" <?php echo $sort_by == 'r.name' ? 'selected' : ''; ?>>Region</option>
                                    <option value="report_count" <?php echo $sort_by == 'report_count' ? 'selected' : ''; ?>>Report Count</option>
                                    <option value="t.created_at" <?php echo $sort_by == 't.created_at' ? 'selected' : ''; ?>>Date Created</option>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Sort Order</label>
                                <select class="form-select" name="order">
                                    <option value="asc" <?php echo $sort_order == 'ASC' ? 'selected' : ''; ?>>Ascending (A-Z)</option>
                                    <option value="desc" <?php echo $sort_order == 'DESC' ? 'selected' : ''; ?>>Descending (Z-A)</option>
                                </select>
                            </div>
                            
                            <div class="d-grid gap-2">
                                <button type="submit" class="btn btn-primary">
                                    <i class="bi bi-funnel me-1"></i> Apply Filters
                                </button>
                                <?php if ($selected_region_id || $selected_district_id || $search_query || $sort_by != 't.name' || $sort_order != 'ASC'): ?>
                                    <a href="senior_officer_town.php" class="btn btn-outline-secondary">
                                        <i class="bi bi-x-circle me-1"></i> Clear All
                                    </a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Quick Actions -->
                <div class="card mt-4">
                    <div class="card-header">
                        <i class="bi bi-lightning me-2"></i>Quick Actions
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <a href="senior_officer_region.php" class="btn btn-outline-primary">
                                <i class="bi bi-globe me-2"></i>Manage Regions
                            </a>
                            <a href="senior_officer_district.php" class="btn btn-outline-success">
                                <i class="bi bi-map me-2"></i>Manage Districts
                            </a>
                            <a href="senior_officer_crime_report.php" class="btn btn-outline-warning">
                                <i class="bi bi-file-text me-2"></i>View Crime Reports
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Towns List -->
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
                        <span class="mb-2 mb-md-0">
                            <?php if ($selected_region_name || $selected_district_name): ?>
                                <small class="text-muted d-block d-md-inline">Towns in</small>
                                <?php if ($selected_region_name): ?>
                                    <span class="fw-bold"><?php echo htmlspecialchars($selected_region_name); ?></span>
                                <?php endif; ?>
                                <?php if ($selected_district_name): ?>
                                    <span class="text-muted"> - </span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($selected_district_name); ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="fw-bold">All Towns</span>
                            <?php endif; ?>
                        </span>
                        <div class="d-flex align-items-center">
                            <span class="badge bg-primary me-2"><?php echo count($towns); ?> towns</span>
                            <?php if ($search_query): ?>
                                <span class="badge bg-info d-none d-sm-inline">Search: "<?php echo htmlspecialchars($search_query); ?>"</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="card-body">
                        <?php if (empty($towns)): ?>
                            <div class="text-center text-muted py-5">
                                <i class="bi bi-geo-alt display-4 d-block mb-3"></i>
                                <h5>No Towns Found</h5>
                                <p class="mb-4">
                                    <?php if ($selected_region_id || $selected_district_id || $search_query): ?>
                                        No towns match your current filters. Try adjusting your search criteria.
                                    <?php else: ?>
                                        No towns found. Start by adding your first town using the form on the left.
                                    <?php endif; ?>
                                </p>
                                <?php if ($selected_region_id || $selected_district_id || $search_query): ?>
                                    <a href="senior_officer_town.php" class="btn btn-primary">
                                        <i class="bi bi-x-circle me-1"></i> Clear Filters
                                    </a>
                                <?php else: ?>
                                    <a href="#townForm" class="btn btn-primary" onclick="document.getElementById('townForm').scrollIntoView()">
                                        <i class="bi bi-plus-circle me-1"></i> Add First Town
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover table-sm">
                                    <thead>
                                        <tr>
                                            <th class="sortable id-column" onclick="sortTable('t.id')">
                                                ID 
                                                <?php if ($sort_by == 't.id'): ?>
                                                    <i class="bi bi-arrow-<?php echo $sort_order == 'ASC' ? 'up' : 'down'; ?>"></i>
                                                <?php endif; ?>
                                            </th>
                                            <th class="sortable" onclick="sortTable('t.name')">
                                                Town Name
                                                <?php if ($sort_by == 't.name'): ?>
                                                    <i class="bi bi-arrow-<?php echo $sort_order == 'ASC' ? 'up' : 'down'; ?>"></i>
                                                <?php endif; ?>
                                            </th>
                                            <th class="sortable mobile-hidden" onclick="sortTable('d.name')">
                                                District
                                                <?php if ($sort_by == 'd.name'): ?>
                                                    <i class="bi bi-arrow-<?php echo $sort_order == 'ASC' ? 'up' : 'down'; ?>"></i>
                                                <?php endif; ?>
                                            </th>
                                            <th class="sortable mobile-hidden" onclick="sortTable('r.name')">
                                                Region
                                                <?php if ($sort_by == 'r.name'): ?>
                                                    <i class="bi bi-arrow-<?php echo $sort_order == 'ASC' ? 'up' : 'down'; ?>"></i>
                                                <?php endif; ?>
                                            </th>
                                            <th class="mobile-hidden">Coordinates</th>
                                            <th class="sortable" onclick="sortTable('report_count')">
                                                Reports
                                                <?php if ($sort_by == 'report_count'): ?>
                                                    <i class="bi bi-arrow-<?php echo $sort_order == 'ASC' ? 'up' : 'down'; ?>"></i>
                                                <?php endif; ?>
                                            </th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($towns as $town): ?>
                                        <tr>
                                            <td class="id-column"><?php echo $town['id']; ?></td>
                                            <td>
                                                <div class="d-flex flex-column">
                                                    <strong class="mb-1"><?php echo htmlspecialchars($town['name']); ?></strong>
                                                    <?php if (!empty($town['description'])): ?>
                                                        <small class="text-muted"><?php echo htmlspecialchars($town['description']); ?></small>
                                                    <?php endif; ?>
                                                    <div class="d-block d-md-none mt-1">
                                                        <span class="badge district-badge me-1"><?php echo htmlspecialchars($town['district_name']); ?></span>
                                                        <span class="badge region-badge"><?php echo htmlspecialchars($town['region_name']); ?></span>
                                                    </div>
                                                    <div class="d-block d-md-none mt-1">
                                                        <small class="coordinates"><?php echo htmlspecialchars($town['latitude']); ?>, <?php echo htmlspecialchars($town['longitude']); ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="mobile-hidden">
                                                <span class="badge district-badge"><?php echo htmlspecialchars($town['district_name']); ?></span>
                                            </td>
                                            <td class="mobile-hidden">
                                                <span class="badge region-badge"><?php echo htmlspecialchars($town['region_name']); ?></span>
                                            </td>
                                            <td class="mobile-hidden">
                                                <span class="coordinates">Lat: <?php echo htmlspecialchars($town['latitude']); ?></span><br>
                                                <span class="coordinates">Lng: <?php echo htmlspecialchars($town['longitude']); ?></span>
                                            </td>
                                            <td>
                                                <span class="badge bg-warning"><?php echo $town['report_count']; ?></span>
                                            </td>
                                            <td class="action-buttons">
                                                <div class="btn-group btn-group-sm">
                                                    <!-- Edit Button -->
                                                    <a href="senior_officer_town.php?edit=<?php echo $town['id']; ?><?php echo buildQueryString($selected_region_id, $selected_district_id, $search_query, $sort_by, $sort_order); ?>" 
                                                       class="btn btn-outline-primary" title="Edit Town">
                                                        <i class="bi bi-pencil"></i>
                                                    </a>
                                                    
                                                    <!-- View Reports -->
                                                    <a href="senior_officer_crime_report.php?town=<?php echo $town['id']; ?>" 
                                                       class="btn btn-outline-info" title="View Crime Reports">
                                                        <i class="bi bi-file-text"></i>
                                                    </a>
                                                    
                                                    <!-- Delete Button -->
                                                    <button type="button" class="btn btn-outline-danger" 
                                                            data-bs-toggle="modal" 
                                                            data-bs-target="#deleteModal<?php echo $town['id']; ?>"
                                                            title="Delete Town">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </div>

                                                <!-- Delete Confirmation Modal -->
                                                <div class="modal fade" id="deleteModal<?php echo $town['id']; ?>" tabindex="-1">
                                                    <div class="modal-dialog">
                                                        <div class="modal-content">
                                                            <div class="modal-header">
                                                                <h5 class="modal-title">Confirm Delete</h5>
                                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                            </div>
                                                            <div class="modal-body">
                                                                <p>Are you sure you want to delete the town <strong><?php echo htmlspecialchars($town['name']); ?></strong>?</p>
                                                                <?php if ($town['report_count'] > 0): ?>
                                                                    <div class="alert alert-warning">
                                                                        <small>
                                                                            This town has <?php echo $town['report_count']; ?> crime report(s) associated with it.
                                                                            You cannot delete a town that has associated crime reports.
                                                                        </small>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="modal-footer">
                                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                                <?php if ($town['report_count'] == 0): ?>
                                                                    <form method="POST" class="d-inline">
                                                                        <input type="hidden" name="town_id" value="<?php echo $town['id']; ?>">
                                                                        <button type="submit" name="delete_town" class="btn btn-danger">Delete Town</button>
                                                                    </form>
                                                                <?php endif; ?>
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

                <!-- Town Statistics -->
                <div class="card mt-4">
                    <div class="card-header">
                        <i class="bi bi-bar-chart me-2"></i>Town Statistics
                    </div>
                    <div class="card-body">
                        <div class="row text-center g-2">
                            <div class="col-6 col-md-3">
                                <div class="border rounded p-2">
                                    <div class="h5 text-primary mb-1"><?php echo count($towns); ?></div>
                                    <small class="text-muted">Total Towns</small>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="border rounded p-2">
                                    <div class="h5 text-success mb-1"><?php echo $total_districts; ?></div>
                                    <small class="text-muted">Districts Covered</small>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="border rounded p-2">
                                    <div class="h5 text-warning mb-1"><?php echo $total_reports; ?></div>
                                    <small class="text-muted">Total Reports</small>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="border rounded p-2">
                                    <div class="h5 text-info mb-1"><?php echo $total_regions; ?></div>
                                    <small class="text-muted">Regions Covered</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Mobile sidebar functionality
            const mobileMenuBtn = document.getElementById('mobileMenuBtn');
            const sidebar = document.querySelector('.sidebar');
            const mainContent = document.getElementById('mainContent');
            const sidebarOverlay = document.getElementById('sidebarOverlay');

            function toggleSidebar() {
                sidebar.classList.toggle('active');
                mainContent.classList.toggle('sidebar-open');
                sidebarOverlay.classList.toggle('active');
                document.body.style.overflow = sidebar.classList.contains('active') ? 'hidden' : '';
            }

            if (mobileMenuBtn) {
                mobileMenuBtn.addEventListener('click', toggleSidebar);
            }

            if (sidebarOverlay) {
                sidebarOverlay.addEventListener('click', toggleSidebar);
            }

            // Close sidebar when clicking on a link (mobile)
            const sidebarLinks = document.querySelectorAll('.sidebar .nav-link');
            sidebarLinks.forEach(link => {
                link.addEventListener('click', function() {
                    if (window.innerWidth < 769) {
                        toggleSidebar();
                    }
                });
            });

            // Form validation
            const townForm = document.getElementById('townForm');
            if (townForm) {
                townForm.addEventListener('submit', function(e) {
                    const districtId = document.querySelector('select[name="district_id"]').value;
                    const name = document.querySelector('input[name="name"]').value.trim();
                    const latitude = document.querySelector('input[name="latitude"]').value.trim();
                    const longitude = document.querySelector('input[name="longitude"]').value.trim();
                    
                    if (!districtId) {
                        e.preventDefault();
                        alert('Please select a district');
                        return;
                    }
                    
                    if (!name) {
                        e.preventDefault();
                        alert('Town name is required');
                        return;
                    }
                    
                    if (!latitude || !longitude) {
                        e.preventDefault();
                        alert('Both latitude and longitude are required');
                        return;
                    }
                    
                    // Basic coordinate validation
                    const latRegex = /^-?\d+(\.\d+)?$/;
                    const longRegex = /^-?\d+(\.\d+)?$/;
                    
                    if (!latRegex.test(latitude) || !longRegex.test(longitude)) {
                        e.preventDefault();
                        alert('Please enter valid coordinates (numbers only)');
                        return;
                    }
                });
            }

            // Real-time duplicate checking
            const districtSelect = document.getElementById('districtSelect');
            const townName = document.getElementById('townName');
            const duplicateWarning = document.getElementById('duplicateWarning');
            const submitBtn = document.getElementById('submitBtn');

            function checkDuplicate() {
                const districtId = districtSelect.value;
                const townNameValue = townName.value.trim();
                
                if (districtId && townNameValue) {
                    // In a real implementation, you would make an AJAX call here
                    // For now, we'll rely on server-side validation
                    console.log('Checking duplicate for:', townNameValue, 'in district:', districtId);
                }
            }

            if (districtSelect && townName) {
                districtSelect.addEventListener('change', checkDuplicate);
                townName.addEventListener('input', checkDuplicate);
            }

            // Auto-dismiss alerts after 5 seconds
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                setTimeout(() => {
                    if (alert.parentNode) {
                        const bsAlert = new bootstrap.Alert(alert);
                        bsAlert.close();
                    }
                }, 5000);
            });

            // Quick search on Enter key
            const searchInput = document.querySelector('input[name="search"]');
            if (searchInput) {
                searchInput.addEventListener('keypress', function(e) {
                    if (e.key === 'Enter') {
                        document.getElementById('searchForm').submit();
                    }
                });
            }

            // Update districts when region changes
            const regionSelect = document.getElementById('regionSelect');
            if (regionSelect) {
                regionSelect.addEventListener('change', function() {
                    // This will trigger form submission due to onchange="this.form.submit()"
                });
            }

            // Handle window resize
            function handleResize() {
                if (window.innerWidth >= 769) {
                    sidebar.classList.remove('active');
                    mainContent.classList.remove('sidebar-open');
                    sidebarOverlay.classList.remove('active');
                    document.body.style.overflow = '';
                }
            }

            window.addEventListener('resize', handleResize);
        });

        // Sort table function
        function sortTable(column) {
            const urlParams = new URLSearchParams(window.location.search);
            const currentSort = urlParams.get('sort');
            const currentOrder = urlParams.get('order');
            
            let newOrder = 'asc';
            if (currentSort === column && currentOrder === 'asc') {
                newOrder = 'desc';
            }
            
            urlParams.set('sort', column);
            urlParams.set('order', newOrder);
            
            window.location.href = 'senior_officer_town.php?' + urlParams.toString();
        }

        // Quick filter functions
        function quickFilter(regionId, districtId = null) {
            let url = 'senior_officer_town.php?region=' + regionId;
            if (districtId) {
                url += '&district=' + districtId;
            }
            window.location.href = url;
        }

        function quickSearch(query) {
            window.location.href = 'senior_officer_town.php?search=' + encodeURIComponent(query);
        }
    </script>
</body>
</html>