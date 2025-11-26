<?php
// senior_officer_dashboard.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Handle notification actions
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['mark_notification_read'])) {
    $notification_id = $_POST['notification_id'];
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
    $stmt->execute([$notification_id, $session['user_id']]);
    
    // Log activity
    logActivity($conn, $session['user_id'], 'Notification marked as read', "Notification ID: $notification_id");
    
    header("Location: senior_officer_dashboard.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['mark_all_read'])) {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
    $stmt->execute([$session['user_id']]);
    
    // Log activity
    logActivity($conn, $session['user_id'], 'All notifications marked as read');
    
    header("Location: senior_officer_dashboard.php");
    exit();
}

// Handle report generation from map
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['generate_report'])) {
    $report_type = $_POST['report_type'];
    $region_id = $_POST['region_id'] ?? null;
    $date_from = $_POST['date_from'] ?? null;
    $date_to = $_POST['date_to'] ?? null;
    
    // Set session variables for report parameters
    $_SESSION['report_type'] = $report_type;
    $_SESSION['region_id'] = $region_id;
    $_SESSION['date_from'] = $date_from;
    $_SESSION['date_to'] = $date_to;
    
    // Log activity
    logActivity($conn, $session['user_id'], 'Report generated', "Type: $report_type, Region: $region_id");
    
    // Redirect to reports page
    header("Location: generate_report.php");
    exit();
}

// Fetch statistics and data
$stats = [];
$notifications = [];
$unread_count = 0;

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

try {
    // Get notifications for senior officer
    $notif_stmt = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id IS NULL ORDER BY created_at DESC LIMIT 10");
    $notif_stmt->execute([$session['user_id']]);
    $notifications = $notif_stmt->fetchAll();

    // Count unread notifications
    $unread_stmt = $conn->prepare("SELECT COUNT(*) as unread_count FROM notifications WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0");
    $unread_stmt->execute([$session['user_id']]);
    $unread_count = $unread_stmt->fetch()['unread_count'];

    // Total officers in senior officer's region (if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT COUNT(*) as total_officers FROM users WHERE role = 'officer' AND region_id = ?");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) as total_officers FROM users WHERE role = 'officer'");
        $stmt->execute();
    }
    $stats['total_officers'] = $stmt->fetch()['total_officers'];

    // Pending officer approvals in senior officer's region (if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT COUNT(*) as pending_approvals FROM users WHERE role = 'officer' AND approval_status = 'Pending' AND region_id = ?");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) as pending_approvals FROM users WHERE role = 'officer' AND approval_status = 'Pending'");
        $stmt->execute();
    }
    $stats['pending_approvals'] = $stmt->fetch()['pending_approvals'];

    // Total crime reports in senior officer's region (if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT COUNT(*) as total_reports FROM crime_reports WHERE region_id = ?");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT COUNT(*) as total_reports FROM crime_reports");
        $stmt->execute();
    }
    $stats['total_reports'] = $stmt->fetch()['total_reports'];

    // Reports by status in senior officer's region (if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM crime_reports WHERE region_id = ? GROUP BY status");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM crime_reports GROUP BY status");
        $stmt->execute();
    }
    $stats['reports_by_status'] = $stmt->fetchAll();

    // Reports by region with detailed counts (filtered by senior officer's region if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT r.id, r.name as region_name, r.latitude, r.longitude, 
                               COUNT(cr.id) as report_count,
                               COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_count,
                               COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigation_count
                               FROM regions r 
                               LEFT JOIN crime_reports cr ON r.id = cr.region_id 
                               WHERE r.id = ?
                               GROUP BY r.id, r.name, r.latitude, r.longitude
                               ORDER BY report_count DESC");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT r.id, r.name as region_name, r.latitude, r.longitude, 
                               COUNT(cr.id) as report_count,
                               COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_count,
                               COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigation_count
                               FROM regions r 
                               LEFT JOIN crime_reports cr ON r.id = cr.region_id 
                               GROUP BY r.id, r.name, r.latitude, r.longitude
                               ORDER BY report_count DESC");
        $stmt->execute();
    }
    $stats['reports_by_region'] = $stmt->fetchAll();

    // Recent crime reports for the map (filtered by senior officer's region if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT cr.*, r.name as region_name, r.id as region_id
                               FROM crime_reports cr 
                               LEFT JOIN regions r ON cr.region_id = r.id 
                               WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL 
                               AND cr.region_id = ?
                               ORDER BY cr.created_at DESC 
                               LIMIT 50");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT cr.*, r.name as region_name, r.id as region_id
                               FROM crime_reports cr 
                               LEFT JOIN regions r ON cr.region_id = r.id 
                               WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL 
                               ORDER BY cr.created_at DESC 
                               LIMIT 50");
        $stmt->execute();
    }
    $crime_reports = $stmt->fetchAll();

    // Recent crime reports for the last 7 days (filtered by senior officer's region if assigned)
    $seven_days_ago = date('Y-m-d H:i:s', strtotime('-7 days'));
    if ($senior_officer_region) {
        $stmt_recent = $conn->prepare("SELECT cr.*, r.name as region_name, r.id as region_id
                               FROM crime_reports cr 
                               LEFT JOIN regions r ON cr.region_id = r.id 
                               WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL 
                               AND cr.region_id = ?
                               AND cr.report_date >= ?
                               ORDER BY cr.created_at DESC 
                               LIMIT 50");
        $stmt_recent->execute([$senior_officer_region, $seven_days_ago]);
    } else {
        $stmt_recent = $conn->prepare("SELECT cr.*, r.name as region_name, r.id as region_id
                               FROM crime_reports cr 
                               LEFT JOIN regions r ON cr.region_id = r.id 
                               WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL 
                               AND cr.report_date >= ?
                               ORDER BY cr.created_at DESC 
                               LIMIT 50");
        $stmt_recent->execute([$seven_days_ago]);
    }
    $recent_crime_reports = $stmt_recent->fetchAll();

    // Pending officers for approval in senior officer's region (if assigned)
    if ($senior_officer_region) {
        $stmt = $conn->prepare("SELECT * FROM users WHERE role = 'officer' AND approval_status = 'Pending' AND region_id = ? ORDER BY created_at DESC LIMIT 10");
        $stmt->execute([$senior_officer_region]);
    } else {
        $stmt = $conn->prepare("SELECT * FROM users WHERE role = 'officer' AND approval_status = 'Pending' ORDER BY created_at DESC LIMIT 10");
        $stmt->execute();
    }
    $pending_officers = $stmt->fetchAll();

} catch(PDOException $e) {
    die("Error fetching statistics: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Senior Officer Dashboard - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Leaflet CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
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

        /* Custom scrollbar for sidebar */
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

        /* Firefox scrollbar */
        .sidebar-content {
            scrollbar-width: thin;
            scrollbar-color: var(--primary) #1a2332;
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

        #crimeMap {
            height: 500px;
            border-radius: 10px;
            overflow: hidden;
        }

        .crime-marker {
            background: var(--danger);
            border: 3px solid white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }

        .region-marker {
            background: var(--primary);
            border: 3px solid white;
            border-radius: 50%;
            width: 15px;
            height: 15px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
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

        .modal-content {
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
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

        .notification-item {
            padding: 10px 15px;
            border-bottom: 1px solid #e9ecef;
            transition: background-color 0.2s;
        }

        .notification-item:hover {
            background-color: #f8f9fa;
        }

        .notification-item.unread {
            background-color: #f0f9ff;
            border-left: 3px solid var(--primary);
        }

        .notification-item:last-child {
            border-bottom: none;
        }

        .notification-time {
            font-size: 0.75rem;
            color: #6c757d;
        }

        /* Full Map Modal Styles */
        #fullGambiaMap {
            height: 600px;
            border-radius: 10px;
            overflow: hidden;
        }

        .region-polygon {
            fill: var(--primary);
            fill-opacity: 0.6;
            stroke: white;
            stroke-width: 2;
            transition: all 0.3s;
        }

        .region-polygon:hover {
            fill-opacity: 0.9;
            stroke-width: 3;
        }

        .region-label {
            font-weight: bold;
            font-size: 14px;
            text-anchor: middle;
            pointer-events: none;
            fill: white;
            text-shadow: 1px 1px 2px rgba(0,0,0,0.8);
        }

        .crime-count-badge {
            background: var(--danger);
            color: white;
            border-radius: 12px;
            padding: 4px 8px;
            font-size: 12px;
            font-weight: bold;
        }

        /* Report Generation Modal */
        .report-type-card {
            border: 2px solid #e2e8f0;
            border-radius: 8px;
            padding: 15px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s;
            margin-bottom: 10px;
        }

        .report-type-card:hover, .report-type-card.selected {
            border-color: var(--primary);
            background-color: #f0f9ff;
        }

        .report-type-card.selected {
            background-color: #e0f2fe;
        }

        /* Button group styles */
        .btn-group .btn.active {
            background: var(--primary);
            border-color: var(--primary);
            color: white;
        }

        .btn-group .btn:not(.active) {
            background: white;
            border-color: var(--primary);
            color: var(--primary);
        }

        .btn-group .btn:not(.active):hover {
            background: var(--primary);
            color: white;
        }

        /* Mobile responsiveness */
        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
            #crimeMap, #fullGambiaMap {
                height: 300px;
            }
        }
    </style>
</head>
<body>
    <!-- Include Sidebar -->
    <?php include 'senior_officer_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0">Senior Officer Dashboard</h4>
                </div>
                <div class="d-flex align-items-center">
                    <!-- Notifications Dropdown -->
                    <div class="dropdown me-3">
                        <button class="btn btn-outline-primary btn-sm dropdown-toggle position-relative" type="button" data-bs-toggle="dropdown">
                            <i class="bi bi-bell"></i>
                            <?php if ($unread_count > 0): ?>
                                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger">
                                    <?php echo $unread_count; ?>
                                </span>
                            <?php endif; ?>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end" style="min-width: 350px;">
                            <li><h6 class="dropdown-header">Notifications (<?php echo $unread_count; ?> unread)</h6></li>
                            <?php if (empty($notifications)): ?>
                                <li><a class="dropdown-item text-center text-muted" href="#">No notifications</a></li>
                            <?php else: ?>
                                <?php foreach($notifications as $notification): ?>
                                    <li>
                                        <div class="notification-item <?php echo $notification['is_read'] ? '' : 'unread'; ?>">
                                            <div class="d-flex justify-content-between align-items-start">
                                                <div class="flex-grow-1">
                                                    <p class="mb-1"><?php echo htmlspecialchars($notification['message']); ?></p>
                                                    <small class="notification-time">
                                                        <?php echo date('M j, g:i A', strtotime($notification['created_at'])); ?>
                                                    </small>
                                                </div>
                                                <?php if (!$notification['is_read']): ?>
                                                    <form method="POST" class="ms-2">
                                                        <input type="hidden" name="notification_id" value="<?php echo $notification['id']; ?>">
                                                        <button type="submit" name="mark_notification_read" class="btn btn-sm btn-outline-primary">
                                                            <i class="bi bi-check-lg"></i>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <div class="d-flex justify-content-between px-3 py-2">
                                    <?php if ($unread_count > 0): ?>
                                        <form method="POST">
                                            <button type="submit" name="mark_all_read" class="btn btn-sm btn-primary">Mark All Read</button>
                                        </form>
                                    <?php endif; ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="senior_officer_notifications.php">View All</a>
                                </div>
                            </li>
                        </ul>
                    </div>
                    
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr($session['full_name'], 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($session['full_name']); ?>
                            <small class="text-muted d-block">Senior Officer</small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="senior_officer_profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="settings.php"><i class="bi bi-gear me-2"></i>Settings</a></li>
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

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $stats['total_officers']; ?></div>
                    <div class="stat-label">Officers</div>
                    <i class="bi bi-shield-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['pending_approvals']; ?></div>
                    <div class="stat-label">Pending Approvals</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card danger">
                    <div class="stat-number"><?php echo $stats['total_reports']; ?></div>
                    <div class="stat-label">Crime Reports</div>
                    <i class="bi bi-exclamation-triangle stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Map and Charts Row -->
        <div class="row">
            <!-- Crime Map -->
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span id="mapTitle">Crime Heat Map - The Gambia (All Crimes)</span>
                        <div class="btn-group">
                            <button class="btn btn-sm btn-primary active" id="showAll">All Crimes</button>
                            <button class="btn btn-sm btn-outline-primary" id="showRecent">Recent (7 days)</button>
                            <button class="btn btn-sm btn-info" data-bs-toggle="modal" data-bs-target="#fullGambiaMapModal">
                                <i class="bi bi-map me-1"></i> View Full Map
                            </button>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div id="crimeMap"></div>
                    </div>
                </div>
            </div>

            <!-- Quick Stats -->
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header">Report Status Distribution</div>
                    <div class="card-body">
                        <canvas id="statusChart" height="250"></canvas>
                    </div>
                </div>
                
                <div class="card">
                    <div class="card-header">Reports by Region</div>
                    <div class="card-body">
                        <canvas id="regionChart" height="250"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Pending Approvals and Recent Activity -->
        <div class="row mt-4">
            <!-- Pending Officer Approvals -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Pending Officer Approvals</span>
                        <span class="badge bg-warning"><?php echo count($pending_officers); ?> pending</span>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Email</th>
                                        <th>Station</th>
                                        <th>Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($pending_officers as $officer): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($officer['full_name']); ?></td>
                                        <td><?php echo htmlspecialchars($officer['email']); ?></td>
                                        <td><?php echo htmlspecialchars($officer['police_station'] ?? 'N/A'); ?></td>
                                        <td><?php echo date('M j, Y', strtotime($officer['created_at'])); ?></td>
                                        <td>
                                            <form method="POST" action="approve_officer.php" class="d-inline">
                                                <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                <button type="submit" name="approve_officer" class="btn btn-sm btn-success">Approve</button>
                                            </form>
                                            <form method="POST" action="reject_officer.php" class="d-inline">
                                                <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                <button type="submit" name="reject_officer" class="btn btn-sm btn-danger">Reject</button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($pending_officers)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted">No pending approvals</td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Recent Crime Reports -->
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Recent Crime Reports</span>
                        <a href="senior_officer_crime_report.php" class="btn btn-sm btn-primary">View All</a>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Report ID</th>
                                        <th>Crime Type</th>
                                        <th>Region</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach(array_slice($crime_reports, 0, 5) as $report): ?>
                                    <tr>
                                        <td>#<?php echo htmlspecialchars($report['report_number'] ?? $report['id']); ?></td>
                                        <td><?php echo htmlspecialchars($report['crime_type']); ?></td>
                                        <td><?php echo htmlspecialchars($report['region_name'] ?? 'N/A'); ?></td>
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
                                        <td><?php echo date('M j, Y', strtotime($report['report_date'])); ?></td>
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

    <!-- Full Gambia Map Modal -->
    <div class="modal fade" id="fullGambiaMapModal" tabindex="-1" aria-labelledby="fullGambiaMapModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="fullGambiaMapModalLabel">
                        <i class="bi bi-map me-2"></i>The Gambia - Crime Distribution by Region
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-2"></i>
                        Hover over any region to see detailed crime statistics. Click on a region to view detailed reports.
                    </div>
                    <div id="fullGambiaMap"></div>
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <h6>Region Crime Statistics</h6>
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Region</th>
                                            <th>Total Cases</th>
                                            <th>Solved</th>
                                            <th>Under Investigation</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($stats['reports_by_region'] as $region): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($region['region_name']); ?></td>
                                            <td><span class="badge bg-primary"><?php echo $region['report_count']; ?></span></td>
                                            <td><span class="badge bg-success"><?php echo $region['solved_count']; ?></span></td>
                                            <td><span class="badge bg-warning"><?php echo $region['investigation_count']; ?></span></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h6>Map Legend</h6>
                            <div class="d-flex align-items-center mb-2">
                                <div class="region-legend" style="width: 20px; height: 20px; background: var(--primary); margin-right: 10px; border-radius: 4px;"></div>
                                <span>Region Boundary</span>
                            </div>
                            <div class="d-flex align-items-center mb-2">
                                <div class="crime-legend" style="width: 20px; height: 20px; background: var(--danger); margin-right: 10px; border-radius: 50%;"></div>
                                <span>Individual Crime Report</span>
                            </div>
                            <div class="mt-3">
                                <h6>Quick Actions</h6>
                                <div class="d-grid gap-2">
                                    <button class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#generateReportModal">
                                        <i class="bi bi-bar-chart me-1"></i> Generate Regional Reports
                                    </button>
                                    <a href="senior_officer_region.php" class="btn btn-outline-success btn-sm">
                                        <i class="bi bi-geo-alt me-1"></i> Manage Regions
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <a href="senior_officer_analytic.php" class="btn btn-primary">
                        <i class="bi bi-bar-chart me-1"></i> View Detailed Analytics
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Generate Report Modal -->
<div class="modal fade" id="generateReportModal" tabindex="-1" aria-labelledby="generateReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="generateReportModalLabel">
                    <i class="bi bi-file-earmark-bar-graph me-2"></i>Generate Crime Report
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="generate_report.php" id="reportForm">
                <div class="modal-body">
                    <div class="row mb-4">
                        <div class="col-12">
                            <h6>Select Report Type</h6>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="report-type-card selected" onclick="selectReportType('overview')">
                                        <i class="bi bi-speedometer2 text-primary" style="font-size: 2rem;"></i>
                                        <h6 class="mt-2">Overview Dashboard</h6>
                                        <small class="text-muted">Comprehensive system overview</small>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="report-type-card" onclick="selectReportType('regional')">
                                        <i class="bi bi-map text-success" style="font-size: 2rem;"></i>
                                        <h6 class="mt-2">Regional Analysis</h6>
                                        <small class="text-muted">Crime distribution by region</small>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="report-type-card" onclick="selectReportType('detailed')">
                                        <i class="bi bi-file-text text-warning" style="font-size: 2rem;"></i>
                                        <h6 class="mt-2">Detailed Report</h6>
                                        <small class="text-muted">Comprehensive crime analysis</small>
                                    </div>
                                </div>
                            </div>
                            <input type="hidden" name="report_type" id="report_type" value="overview">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Select Region</label>
                                <select class="form-select" name="region_id" id="report_region">
                                    <option value="">All Regions</option>
                                    <?php foreach($stats['reports_by_region'] as $region): ?>
                                        <option value="<?php echo $region['id']; ?>">
                                            <?php echo htmlspecialchars($region['region_name']); ?> (<?php echo $region['report_count']; ?> cases)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">Time Period</label>
                                <select class="form-select" name="time_period" id="time_period" onchange="toggleCustomDateRange()">
                                    <option value="all">All Time</option>
                                    <option value="7days">Last 7 Days</option>
                                    <option value="30days">Last 30 Days</option>
                                    <option value="90days">Last 90 Days</option>
                                    <option value="custom">Custom Range</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="row" id="customDateRange" style="display: none;">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">From Date</label>
                                <input type="date" class="form-control" name="date_from" id="date_from" max="<?php echo date('Y-m-d'); ?>">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">To Date</label>
                                <input type="date" class="form-control" name="date_to" id="date_to" max="<?php echo date('Y-m-d'); ?>">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Report Format</label>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="format" id="format_pdf" value="pdf" checked>
                            <label class="form-check-label" for="format_pdf">
                                <i class="bi bi-file-pdf me-1"></i> PDF Document (Recommended)
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="format" id="format_csv" value="csv">
                            <label class="form-check-label" for="format_csv">
                                <i class="bi bi-file-spreadsheet me-1"></i> CSV Data (For Analysis)
                            </label>
                        </div>
                    </div>

                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-2"></i>
                        <strong>PDF Reports:</strong> Professional formatted documents suitable for printing and sharing.<br>
                        <strong>CSV Files:</strong> Raw data export for further analysis in Excel or other tools.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" name="generate_report" class="btn btn-primary" id="generateReportBtn">
                        <i class="bi bi-download me-1"></i> Generate Report
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Leaflet JS -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    
    <script>
        // Initialize Main Map
        const map = L.map('crimeMap').setView([13.4432, -15.3101], 10);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);

        // Region coordinates for The Gambia
        const regions = {
            'Banjul': { lat: 13.4534, lng: -16.5775 },
            'Kanifing Municipal': { lat: 13.4534, lng: -16.6915 },
            'West Coast': { lat: 13.2500, lng: -16.3333 },
            'North Bank': { lat: 13.5333, lng: -16.0000 },
            'Lower River': { lat: 13.3833, lng: -15.8667 },
            'Central River': { lat: 13.6000, lng: -14.9167 },
            'Upper River': { lat: 13.4167, lng: -14.2167 }
        };

        // Region crime data from PHP
        const regionCrimeData = <?php echo json_encode($stats['reports_by_region']); ?>;

        // Crime reports data from PHP
        const allCrimeReports = <?php echo json_encode($crime_reports); ?>;
        const recentCrimeReports = <?php echo json_encode($recent_crime_reports); ?>;

        // Map filter functionality
        let currentMarkers = [];
        let currentRegionMarkers = [];

        // Function to clear all crime markers from map
        function clearCrimeMarkers() {
            currentMarkers.forEach(marker => {
                map.removeLayer(marker);
            });
            currentMarkers = [];
        }

        // Function to clear all region markers from map
        function clearRegionMarkers() {
            currentRegionMarkers.forEach(marker => {
                map.removeLayer(marker);
            });
            currentRegionMarkers = [];
        }

        // Function to add crime markers to map
        function addCrimeMarkers(reports) {
            reports.forEach(report => {
                if (report.latitude && report.longitude) {
                    const marker = L.marker([parseFloat(report.latitude), parseFloat(report.longitude)], {
                        icon: L.divIcon({
                            className: 'crime-marker',
                            html: '',
                            iconSize: [20, 20]
                        })
                    }).addTo(map);

                    marker.bindPopup(`
                        <div>
                            <h6>${report.crime_type}</h6>
                            <p><strong>Location:</strong> ${report.location || 'N/A'}</p>
                            <p><strong>Region:</strong> ${report.region_name || 'N/A'}</p>
                            <p><strong>Status:</strong> ${report.status}</p>
                            <p><strong>Date:</strong> ${new Date(report.report_date).toLocaleDateString()}</p>
                            <button class="btn btn-sm btn-primary" onclick="viewReportDetails(${report.id})">
                                View Details
                            </button>
                        </div>
                    `);

                    currentMarkers.push(marker);
                }
            });
        }

        // Function to add region markers to map
        function addRegionMarkers(reports) {
            // Calculate counts for each region
            const regionCounts = {};
            reports.forEach(report => {
                if (report.region_id) {
                    if (!regionCounts[report.region_id]) {
                        regionCounts[report.region_id] = 0;
                    }
                    regionCounts[report.region_id]++;
                }
            });

            // Add region markers with counts
            Object.keys(regions).forEach(region => {
                const coords = regions[region];
                const regionData = regionCrimeData.find(r => r.region_name === region);
                const regionId = regionData ? regionData.id : null;
                const crimeCount = regionId ? (regionCounts[regionId] || 0) : 0;
                
                const regionMarker = L.marker([coords.lat, coords.lng], {
                    icon: L.divIcon({
                        className: 'region-marker',
                        html: `<div class="crime-count-badge">${crimeCount}</div>`,
                        iconSize: [30, 30]
                    })
                }).addTo(map);

                regionMarker.bindPopup(`
                    <div>
                        <h6>${region}</h6>
                        <p><strong>Total Cases:</strong> ${crimeCount}</p>
                        <p><strong>Solved:</strong> ${regionData ? regionData.solved_count : 0}</p>
                        <p><strong>Under Investigation:</strong> ${regionData ? regionData.investigation_count : 0}</p>
                        <button class="btn btn-sm btn-primary mt-2" onclick="generateRegionReport(${regionId || 0})">
                            Generate Report
                        </button>
                    </div>
                `);

                currentRegionMarkers.push(regionMarker);
            });
        }

        // Function to show all crimes
        function showAllCrimes() {
            clearCrimeMarkers();
            clearRegionMarkers();
            addCrimeMarkers(allCrimeReports);
            addRegionMarkers(allCrimeReports);
            
            // Update button states
            document.getElementById('showAll').classList.add('active');
            document.getElementById('showAll').classList.remove('btn-outline-primary');
            document.getElementById('showAll').classList.add('btn-primary');
            
            document.getElementById('showRecent').classList.remove('active');
            document.getElementById('showRecent').classList.remove('btn-primary');
            document.getElementById('showRecent').classList.add('btn-outline-primary');
            
            // Update map title
            document.getElementById('mapTitle').textContent = 'Crime Heat Map - The Gambia (All Crimes)';
        }

        // Function to show recent crimes (last 7 days)
        function showRecentCrimes() {
            clearCrimeMarkers();
            clearRegionMarkers();
            addCrimeMarkers(recentCrimeReports);
            addRegionMarkers(recentCrimeReports);
            
            // Update button states
            document.getElementById('showRecent').classList.add('active');
            document.getElementById('showRecent').classList.remove('btn-outline-primary');
            document.getElementById('showRecent').classList.add('btn-primary');
            
            document.getElementById('showAll').classList.remove('active');
            document.getElementById('showAll').classList.remove('btn-primary');
            document.getElementById('showAll').classList.add('btn-outline-primary');
            
            // Update map title
            document.getElementById('mapTitle').textContent = 'Crime Heat Map - The Gambia (Last 7 Days)';
        }

        // Map filter buttons
        document.getElementById('showAll').addEventListener('click', showAllCrimes);
        document.getElementById('showRecent').addEventListener('click', showRecentCrimes);

        // Initialize with all crimes
        showAllCrimes();

        // Initialize Full Gambia Map when modal is shown
        document.getElementById('fullGambiaMapModal').addEventListener('shown.bs.modal', function () {
            // Initialize full map
            const fullMap = L.map('fullGambiaMap').setView([13.4432, -15.3101], 9);

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }).addTo(fullMap);

            let fullMapCurrentMarkers = [];
            let fullMapShowRecent = false;

            // Function to clear markers from full map
            function clearFullMapMarkers() {
                fullMapCurrentMarkers.forEach(marker => {
                    fullMap.removeLayer(marker);
                });
                fullMapCurrentMarkers = [];
            }

            // Function to add markers to full map
            function addMarkersToFullMap(reports) {
                reports.forEach(report => {
                    if (report.latitude && report.longitude) {
                        const marker = L.circleMarker([parseFloat(report.latitude), parseFloat(report.longitude)], {
                            radius: 4,
                            fillColor: '#ef4444',
                            color: '#ffffff',
                            weight: 1,
                            opacity: 1,
                            fillOpacity: 0.8
                        }).addTo(fullMap).bindTooltip(`
                            ${report.crime_type}<br>
                            ${report.region_name}
                        `);
                        fullMapCurrentMarkers.push(marker);
                    }
                });
            }

            // Add region markers with crime counts to full map
            Object.keys(regions).forEach(region => {
                const coords = regions[region];
                const regionData = regionCrimeData.find(r => r.region_name === region);
                const crimeCount = regionData ? regionData.report_count : 0;
                const recentCount = recentCrimeReports.filter(r => r.region_name === region).length;
                
                // Create a circle marker with size based on crime count
                const currentCount = fullMapShowRecent ? recentCount : crimeCount;
                const radius = Math.max(15, Math.min(50, currentCount * 5));
                
                const regionMarker = L.circleMarker([coords.lat, coords.lng], {
                    radius: radius,
                    fillColor: currentCount > 0 ? '#ef4444' : '#6366f1',
                    color: '#ffffff',
                    weight: 2,
                    opacity: 1,
                    fillOpacity: 0.7
                }).addTo(fullMap);

                // Create custom popup content
                const popupContent = `
                    <div class="text-center">
                        <h6 class="fw-bold">${region}</h6>
                        <div class="mb-2">
                            <span class="badge bg-primary fs-6">${currentCount} ${fullMapShowRecent ? 'Recent' : 'Total'} Cases</span>
                        </div>
                        <div class="row small">
                            <div class="col-6">
                                <span class="badge bg-success">${regionData ? regionData.solved_count : 0} Solved</span>
                            </div>
                            <div class="col-6">
                                <span class="badge bg-warning">${regionData ? regionData.investigation_count : 0} Investigating</span>
                            </div>
                        </div>
                        <div class="mt-2">
                            <button class="btn btn-sm btn-outline-primary" onclick="generateRegionReport(${regionData ? regionData.id : 0})">
                                Generate Report
                            </button>
                        </div>
                    </div>
                `;

                regionMarker.bindPopup(popupContent);
                
                // Add tooltip on hover
                regionMarker.bindTooltip(`
                    <div class="text-center">
                        <strong>${region}</strong><br>
                        ${currentCount} Crime Cases
                    </div>
                `, { permanent: false, direction: 'top' });

                fullMapCurrentMarkers.push(regionMarker);
            });

            // Add individual crime reports as small markers
            addMarkersToFullMap(allCrimeReports);

            // Add filter buttons to full map
            const filterControl = L.control({position: 'topright'});
            filterControl.onAdd = function(map) {
                const div = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
                div.innerHTML = `
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-primary active" id="fullMapShowAll">
                            All
                        </button>
                        <button type="button" class="btn btn-outline-primary" id="fullMapShowRecent">
                            Last 7 Days
                        </button>
                    </div>
                `;
                return div;
            };
            filterControl.addTo(fullMap);

            // Add event listeners for full map filter buttons
            document.getElementById('fullMapShowAll').addEventListener('click', function() {
                fullMapShowRecent = false;
                clearFullMapMarkers();
                
                // Re-add region markers and crime markers for all data
                Object.keys(regions).forEach(region => {
                    const coords = regions[region];
                    const regionData = regionCrimeData.find(r => r.region_name === region);
                    const crimeCount = regionData ? regionData.report_count : 0;
                    
                    const radius = Math.max(15, Math.min(50, crimeCount * 5));
                    
                    const regionMarker = L.circleMarker([coords.lat, coords.lng], {
                        radius: radius,
                        fillColor: crimeCount > 0 ? '#ef4444' : '#6366f1',
                        color: '#ffffff',
                        weight: 2,
                        opacity: 1,
                        fillOpacity: 0.7
                    }).addTo(fullMap).bindPopup(`
                        <div class="text-center">
                            <h6 class="fw-bold">${region}</h6>
                            <div class="mb-2">
                                <span class="badge bg-primary fs-6">${crimeCount} Total Cases</span>
                            </div>
                            <div class="row small">
                                <div class="col-6">
                                    <span class="badge bg-success">${regionData ? regionData.solved_count : 0} Solved</span>
                                </div>
                                <div class="col-6">
                                    <span class="badge bg-warning">${regionData ? regionData.investigation_count : 0} Investigating</span>
                                </div>
                            </div>
                            <div class="mt-2">
                                <button class="btn btn-sm btn-outline-primary" onclick="generateRegionReport(${regionData ? regionData.id : 0})">
                                    Generate Report
                                </button>
                            </div>
                        </div>
                    `);
                    
                    fullMapCurrentMarkers.push(regionMarker);
                });

                addMarkersToFullMap(allCrimeReports);

                // Update button states
                document.getElementById('fullMapShowAll').classList.add('active');
                document.getElementById('fullMapShowAll').classList.remove('btn-outline-primary');
                document.getElementById('fullMapShowAll').classList.add('btn-primary');
                
                document.getElementById('fullMapShowRecent').classList.remove('active');
                document.getElementById('fullMapShowRecent').classList.remove('btn-primary');
                document.getElementById('fullMapShowRecent').classList.add('btn-outline-primary');
            });

            document.getElementById('fullMapShowRecent').addEventListener('click', function() {
                fullMapShowRecent = true;
                clearFullMapMarkers();
                
                // Re-add region markers and crime markers for recent data
                Object.keys(regions).forEach(region => {
                    const coords = regions[region];
                    const regionData = regionCrimeData.find(r => r.region_name === region);
                    const recentCount = recentCrimeReports.filter(r => r.region_name === region).length;
                    
                    const radius = Math.max(15, Math.min(50, recentCount * 5));
                    
                    const regionMarker = L.circleMarker([coords.lat, coords.lng], {
                        radius: radius,
                        fillColor: recentCount > 0 ? '#ef4444' : '#6366f1',
                        color: '#ffffff',
                        weight: 2,
                        opacity: 1,
                        fillOpacity: 0.7
                    }).addTo(fullMap).bindPopup(`
                        <div class="text-center">
                            <h6 class="fw-bold">${region}</h6>
                            <div class="mb-2">
                                <span class="badge bg-primary fs-6">${recentCount} Recent Cases</span>
                            </div>
                            <div class="row small">
                                <div class="col-6">
                                    <span class="badge bg-success">${regionData ? regionData.solved_count : 0} Solved</span>
                                </div>
                                <div class="col-6">
                                    <span class="badge bg-warning">${regionData ? regionData.investigation_count : 0} Investigating</span>
                                </div>
                            </div>
                            <div class="mt-2">
                                <button class="btn btn-sm btn-outline-primary" onclick="generateRegionReport(${regionData ? regionData.id : 0})">
                                    Generate Report
                                </button>
                            </div>
                        </div>
                    `);
                    
                    fullMapCurrentMarkers.push(regionMarker);
                });

                addMarkersToFullMap(recentCrimeReports);

                // Update button states
                document.getElementById('fullMapShowRecent').classList.add('active');
                document.getElementById('fullMapShowRecent').classList.remove('btn-outline-primary');
                document.getElementById('fullMapShowRecent').classList.add('btn-primary');
                
                document.getElementById('fullMapShowAll').classList.remove('active');
                document.getElementById('fullMapShowAll').classList.remove('btn-primary');
                document.getElementById('fullMapShowAll').classList.add('btn-outline-primary');
            });

            // Clean up map when modal is closed
            document.getElementById('fullGambiaMapModal').addEventListener('hidden.bs.modal', function () {
                fullMap.remove();
            });
        });

        // Report Generation Functions
        function generateRegionReport(regionId) {
            // Set the region in the report form
            document.getElementById('report_region').value = regionId;
            // Show the report generation modal
            const reportModal = new bootstrap.Modal(document.getElementById('generateReportModal'));
            reportModal.show();
        }

        function viewReportDetails(reportId) {
            // Redirect to report details page
            window.location.href = `crime_report_details.php?id=${reportId}`;
        }

        function selectReportType(type) {
            // Remove selected class from all cards
            document.querySelectorAll('.report-type-card').forEach(card => {
                card.classList.remove('selected');
            });
            
            // Add selected class to clicked card
            event.currentTarget.classList.add('selected');
            
            // Set the hidden input value
            document.getElementById('report_type').value = type;
        }

        // Time period change handler
        document.getElementById('time_period').addEventListener('change', function() {
            const customRange = document.getElementById('customDateRange');
            if (this.value === 'custom') {
                customRange.style.display = 'flex';
            } else {
                customRange.style.display = 'none';
            }
        });

        // Initialize Charts
        const statusCtx = document.getElementById('statusChart').getContext('2d');
        const statusData = {
            labels: <?php echo json_encode(array_column($stats['reports_by_status'], 'status')); ?>,
            datasets: [{
                data: <?php echo json_encode(array_column($stats['reports_by_status'], 'count')); ?>,
                backgroundColor: ['#f59e0b', '#10b981', '#64748b', '#ef4444'],
                borderWidth: 1
            }]
        };

        new Chart(statusCtx, {
            type: 'doughnut',
            data: statusData,
            options: {
                responsive: true,
                plugins: {
                    legend: { position: 'bottom' }
                }
            }
        });

        const regionCtx = document.getElementById('regionChart').getContext('2d');
        const regionData = {
            labels: <?php echo json_encode(array_column($stats['reports_by_region'], 'region_name')); ?>,
            datasets: [{
                label: 'Crime Reports',
                data: <?php echo json_encode(array_column($stats['reports_by_region'], 'report_count')); ?>,
                backgroundColor: '#6366f1',
                borderColor: '#4f46e5',
                borderWidth: 1
            }]
        };

        new Chart(regionCtx, {
            type: 'bar',
            data: regionData,
            options: {
                responsive: true,
                scales: { y: { beginAtZero: true } },
                plugins: { legend: { display: false } }
            }
        });
    </script>
</body>
</html>