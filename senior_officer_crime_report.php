<?php
// senior_officer_crime_report.php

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
           u.full_name as officer_name
    FROM crime_reports cr
    LEFT JOIN regions r ON cr.region_id = r.id
    LEFT JOIN districts d ON cr.district_id = d.id
    LEFT JOIN towns t ON cr.town_id = t.id
    LEFT JOIN users u ON cr.created_by = u.id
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

// Fetch crime reports
try {
    $stmt = $conn->prepare($query);
    $stmt->execute($params);
    $crime_reports = $stmt->fetchAll();

    // Get statistics
    $total_reports = count($crime_reports);
    $solved_reports = count(array_filter($crime_reports, function($report) {
        return $report['status'] === 'Solved';
    }));
    $investigation_reports = count(array_filter($crime_reports, function($report) {
        return $report['status'] === 'Under Investigation';
    }));
    $closed_reports = count(array_filter($crime_reports, function($report) {
        return $report['status'] === 'Closed';
    }));

    // Get unique crime types for filter
    $crime_types_stmt = $conn->prepare("SELECT DISTINCT crime_type FROM crime_reports WHERE crime_type IS NOT NULL AND crime_type != '' ORDER BY crime_type");
    $crime_types_stmt->execute();
    $crime_types = $crime_types_stmt->fetchAll();

    // Get regions for filter (only if senior officer can see all regions)
    if (!$senior_officer_region) {
        $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
        $regions_stmt->execute();
        $regions = $regions_stmt->fetchAll();
    } else {
        $regions = [];
    }

} catch(PDOException $e) {
    die("Error fetching crime reports: " . $e->getMessage());
}

// Handle report status update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_status'])) {
    $report_id = $_POST['report_id'];
    $new_status = $_POST['status'];
    
    $stmt = $conn->prepare("UPDATE crime_reports SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
    $stmt->execute([$new_status, $report_id]);
    
    // Log activity
    logActivity($conn, $session['user_id'], 'Report status updated', "Crime report ID $report_id status was updated to $new_status");
    
    $_SESSION['success'] = "Report status updated successfully!";
    header("Location: senior_officer_crime_report.php?" . $_SERVER['QUERY_STRING']);
    exit();
}

// Handle assign officer
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['assign_officer'])) {
    $report_id = $_POST['report_id'];
    $officer_id = $_POST['officer_id'];
    
    $stmt = $conn->prepare("UPDATE crime_reports SET officer_in_charge = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
    $stmt->execute([$officer_id, $report_id]);
    
    // Log activity
    logActivity($conn, $session['user_id'], 'Officer assigned to report', "Officer ID $officer_id was assigned to crime report ID $report_id");
    
    $_SESSION['success'] = "Officer assigned successfully!";
    header("Location: senior_officer_crime_report.php?" . $_SERVER['QUERY_STRING']);
    exit();
}

// Fetch officers for assignment dropdown
$officers_stmt = $conn->prepare("
    SELECT id, full_name, police_station 
    FROM users 
    WHERE role = 'officer' AND approval_status = 'Verified' AND is_active = 1
    ORDER BY full_name
");
$officers_stmt->execute();
$officers = $officers_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crime Reports - Crime Management System</title>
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
            font-size: 1.8rem;
            font-weight: 700;
            margin-bottom: 5px;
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
            font-size: 1.5rem;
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
            padding: 15px 20px;
            font-weight: 600;
            border-radius: 12px 12px 0 0 !important;
        }

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 500;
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

        .filter-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .form-control, .form-select {
            border-radius: 8px;
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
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

        .report-row {
            transition: background-color 0.2s;
        }

        .report-row:hover {
            background-color: #f8fafc;
        }

        .action-buttons {
            white-space: nowrap;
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
    <!-- Include Sidebar -->
    <?php include 'senior_officer_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-light bg-white rounded shadow-sm mb-4">
            <div class="container-fluid">
                <h4 class="mb-0">
                    <i class="bi bi-file-earmark-text text-primary me-2"></i>
                    Crime Reports Management
                </h4>
                <div class="d-flex align-items-center">
                    <span class="text-muted me-3">Senior Officer: <?php echo htmlspecialchars($session['full_name']); ?></span>
                    <?php if ($senior_officer_region): ?>
                        <span class="badge bg-info">Region: <?php echo htmlspecialchars($regions[0]['name'] ?? 'Assigned Region'); ?></span>
                    <?php endif; ?>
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

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_reports; ?></div>
                    <div class="stat-label">Total Reports</div>
                    <i class="bi bi-file-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $solved_reports; ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $investigation_reports; ?></div>
                    <div class="stat-label">Under Investigation</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $closed_reports; ?></div>
                    <div class="stat-label">Closed Cases</div>
                    <i class="bi bi-archive stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Filters Section -->
        <div class="filter-section">
            <form method="GET" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">Search</label>
                    <input type="text" class="form-control" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search reports...">
                </div>
                
                <?php if (!$senior_officer_region): ?>
                <div class="col-md-2">
                    <label class="form-label">Region</label>
                    <select class="form-select" name="region">
                        <option value="">All Regions</option>
                        <?php foreach($regions as $region): ?>
                            <option value="<?php echo $region['id']; ?>" <?php echo $region_filter == $region['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($region['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                
                <div class="col-md-2">
                    <label class="form-label">Status</label>
                    <select class="form-select" name="status">
                        <option value="">All Status</option>
                        <option value="Under Investigation" <?php echo $status_filter == 'Under Investigation' ? 'selected' : ''; ?>>Under Investigation</option>
                        <option value="Solved" <?php echo $status_filter == 'Solved' ? 'selected' : ''; ?>>Solved</option>
                        <option value="Closed" <?php echo $status_filter == 'Closed' ? 'selected' : ''; ?>>Closed</option>
                        <option value="Dismissed" <?php echo $status_filter == 'Dismissed' ? 'selected' : ''; ?>>Dismissed</option>
                    </select>
                </div>
                
                <div class="col-md-2">
                    <label class="form-label">Crime Type</label>
                    <select class="form-select" name="crime_type">
                        <option value="">All Types</option>
                        <?php foreach($crime_types as $type): ?>
                            <option value="<?php echo htmlspecialchars($type['crime_type']); ?>" <?php echo $crime_type_filter == $type['crime_type'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($type['crime_type']); ?>
                            </option>
                        <?php endforeach; ?>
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
                
                <div class="col-12">
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-funnel me-1"></i> Apply Filters
                        </button>
                        <a href="senior_officer_crime_report.php" class="btn btn-outline-secondary">
                            <i class="bi bi-arrow-clockwise me-1"></i> Reset
                        </a>
                        <!-- ADDED: Report Crime Button -->
                        <a href="senior_officer_create_report.php" class="btn btn-success ms-auto">
                            <i class="bi bi-plus-circle me-1"></i> Report Crime
                        </a>
                        <div class="ms-2">
                            <span class="text-muted">Showing <?php echo $total_reports; ?> reports</span>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <!-- Crime Reports Table -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Crime Reports</span>
                <!-- Replace the single export button with a dropdown -->
<div class="dropdown">
    <button class="btn btn-sm btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown">
        <i class="bi bi-download me-1"></i> Export Reports
    </button>
    <ul class="dropdown-menu">
        <li><a class="dropdown-item" href="export_reports.php?<?php echo http_build_query($_GET); ?>">
            <i class="bi bi-file-earmark-text me-2"></i>Export as CSV
        </a></li>
        <li><a class="dropdown-item" href="export_reports_excel.php?<?php echo http_build_query($_GET); ?>">
            <i class="bi bi-file-earmark-spreadsheet me-2"></i>Export as Excel
        </a></li>
    </ul>
</div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Report ID</th>
                                <th>Crime Type</th>
                                <th>Reporter</th>
                                <th>Location</th>
                                <th>Region</th>
                                <th>Status</th>
                                <th>Date Reported</th>
                                <th>Officer</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($crime_reports as $report): ?>
                            <tr class="report-row">
                                <td>
                                    <strong><?php echo htmlspecialchars($report['report_number']); ?></strong>
                                    <?php if ($report['severity'] == 'high'): ?>
                                        <span class="badge bg-danger ms-1" title="High Severity">!</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['crime_type']); ?></td>
                                <td>
                                    <div>
                                        <strong><?php echo htmlspecialchars($report['reporter_name']); ?></strong>
                                        <br>
                                        <small class="text-muted"><?php echo htmlspecialchars($report['reporter_type']); ?></small>
                                    </div>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($report['location']); ?>
                                    <?php if ($report['town_name']): ?>
                                        <br><small class="text-muted"><?php echo htmlspecialchars($report['town_name']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['region_name']); ?></td>
                                <td>
                                    <span class="badge 
                                        <?php 
                                        switch($report['status']) {
                                            case 'Solved': echo 'bg-success'; break;
                                            case 'Under Investigation': echo 'bg-warning'; break;
                                            case 'Closed': echo 'bg-secondary'; break;
                                            case 'Dismissed': echo 'bg-danger'; break;
                                            default: echo 'bg-primary';
                                        }
                                        ?>">
                                        <?php echo htmlspecialchars($report['status']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php echo date('M j, Y', strtotime($report['report_date'])); ?>
                                    <br>
                                    <small class="text-muted"><?php echo date('g:i A', strtotime($report['report_date'])); ?></small>
                                </td>
                                <td>
                                    <?php if ($report['officer_name']): ?>
                                        <?php echo htmlspecialchars($report['officer_name']); ?>
                                    <?php else: ?>
                                        <span class="text-muted">Not assigned</span>
                                    <?php endif; ?>
                                </td>
                                <td class="action-buttons">
                                    <div class="btn-group btn-group-sm">
                                        <!-- View Details -->
                                        <a href="crime_report_details.php?id=<?php echo $report['id']; ?>" class="btn btn-outline-primary" title="View Details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        
                                        <!-- Update Status Dropdown -->
                                        <div class="dropdown">
                                            <button class="btn btn-outline-warning dropdown-toggle" type="button" data-bs-toggle="dropdown" title="Update Status">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                            <ul class="dropdown-menu">
                                                <li>
                                                    <form method="POST" class="d-inline">
                                                        <input type="hidden" name="report_id" value="<?php echo $report['id']; ?>">
                                                        <input type="hidden" name="status" value="Under Investigation">
                                                        <button type="submit" name="update_status" class="dropdown-item">Under Investigation</button>
                                                    </form>
                                                </li>
                                                <li>
                                                    <form method="POST" class="d-inline">
                                                        <input type="hidden" name="report_id" value="<?php echo $report['id']; ?>">
                                                        <input type="hidden" name="status" value="Solved">
                                                        <button type="submit" name="update_status" class="dropdown-item">Solved</button>
                                                    </form>
                                                </li>
                                                <li>
                                                    <form method="POST" class="d-inline">
                                                        <input type="hidden" name="report_id" value="<?php echo $report['id']; ?>">
                                                        <input type="hidden" name="status" value="Closed">
                                                        <button type="submit" name="update_status" class="dropdown-item">Closed</button>
                                                    </form>
                                                </li>
                                                <li>
                                                    <form method="POST" class="d-inline">
                                                        <input type="hidden" name="report_id" value="<?php echo $report['id']; ?>">
                                                        <input type="hidden" name="status" value="Dismissed">
                                                        <button type="submit" name="update_status" class="dropdown-item">Dismissed</button>
                                                    </form>
                                                </li>
                                            </ul>
                                        </div>
                                        
                                        <!-- Assign Officer Dropdown -->
                                        <div class="dropdown">
                                            <button class="btn btn-outline-info dropdown-toggle" type="button" data-bs-toggle="dropdown" title="Assign Officer">
                                                <i class="bi bi-person-plus"></i>
                                            </button>
                                            <ul class="dropdown-menu">
                                                <?php foreach($officers as $officer): ?>
                                                    <li>
                                                        <form method="POST" class="d-inline">
                                                            <input type="hidden" name="report_id" value="<?php echo $report['id']; ?>">
                                                            <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                            <button type="submit" name="assign_officer" class="dropdown-item">
                                                                <?php echo htmlspecialchars($officer['full_name']); ?>
                                                                <?php if ($officer['police_station']): ?>
                                                                    <small class="text-muted">(<?php echo htmlspecialchars($officer['police_station']); ?>)</small>
                                                                <?php endif; ?>
                                                            </button>
                                                        </form>
                                                    </li>
                                                <?php endforeach; ?>
                                                <?php if (empty($officers)): ?>
                                                    <li><span class="dropdown-item text-muted">No officers available</span></li>
                                                <?php endif; ?>
                                            </ul>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($crime_reports)): ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    <i class="bi bi-file-text display-4 d-block mb-2"></i>
                                    No crime reports found
                                    <?php if ($region_filter || $status_filter || $crime_type_filter || $date_from || $date_to || $search): ?>
                                        <br>
                                        <small>Try adjusting your filters</small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Quick Actions Card -->
        <div class="row">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-lightning me-2"></i>Quick Actions
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <!-- ADDED: Report Crime Button in Quick Actions -->
                            <a href="senior_officer_create_report.php" class="btn btn-outline-danger">
                                <i class="bi bi-plus-circle me-2"></i>Report a Crime
                            </a>
                            <a href="generate_report.php?<?php echo http_build_query($_GET); ?>" class="btn btn-outline-primary">
                                <i class="bi bi-bar-chart me-2"></i>Generate Analytics Report
                            </a>
                            <a href="senior_officer_dashboard.php" class="btn btn-outline-success">
                                <i class="bi bi-speedometer2 me-2"></i>View Dashboard
                            </a>
                            <a href="senior_officer_management.php" class="btn btn-outline-info">
                                <i class="bi bi-people me-2"></i>Manage Officers
                            </a>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-info-circle me-2"></i>Report Status Guide
                    </div>
                    <div class="card-body">
                        <div class="small">
                            <div class="d-flex align-items-center mb-2">
                                <span class="badge bg-warning me-2">Under Investigation</span>
                                <span>Case is currently being investigated</span>
                            </div>
                            <div class="d-flex align-items-center mb-2">
                                <span class="badge bg-success me-2">Solved</span>
                                <span>Case has been resolved successfully</span>
                            </div>
                            <div class="d-flex align-items-center mb-2">
                                <span class="badge bg-secondary me-2">Closed</span>
                                <span>Case closed without resolution</span>
                            </div>
                            <div class="d-flex align-items-center">
                                <span class="badge bg-danger me-2">Dismissed</span>
                                <span>Case dismissed as invalid or false report</span>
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
        // Auto-submit forms for status updates and officer assignments
        document.addEventListener('DOMContentLoaded', function() {
            // Add confirmation for status changes
            const statusForms = document.querySelectorAll('form[action*="update_status"]');
            statusForms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    if (!confirm('Are you sure you want to update the status of this report?')) {
                        e.preventDefault();
                    }
                });
            });

            // Add confirmation for officer assignments
            const assignForms = document.querySelectorAll('form[action*="assign_officer"]');
            assignForms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    if (!confirm('Are you sure you want to assign this officer to the report?')) {
                        e.preventDefault();
                    }
                });
            });

            // Set max date for date filters to today
            const today = new Date().toISOString().split('T')[0];
            document.querySelector('input[name="date_to"]').max = today;
            document.querySelector('input[name="date_from"]').max = today;
        });
    </script>
</body>
</html>