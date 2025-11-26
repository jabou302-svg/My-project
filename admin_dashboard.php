<?php
// admin_dashboard.php

session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';

// Create database connection
$database = new Database();
$conn = $database->getConnection();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Handle logo upload
    if (isset($_FILES['logo'])) {
        $uploadDir = 'uploads/logos/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $fileName = uniqid() . '_' . basename($_FILES['logo']['name']);
        $targetFilePath = $uploadDir . $fileName;
        
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $targetFilePath)) {
            $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) 
                                   VALUES ('system_logo', ?) 
                                   ON DUPLICATE KEY UPDATE setting_value = ?");
            $stmt->execute([$targetFilePath, $targetFilePath]);
            $_SESSION['success'] = "Logo uploaded successfully!";
            header("Location: admin_dashboard.php");
            exit();
        } else {
            $_SESSION['error'] = "Failed to upload logo.";
        }
    }

    // Handle add admin or senior officer
    if (isset($_POST['add_admin'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $role = $_POST['role'];
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            if ($role === 'admin') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'admin', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Admin added successfully!";
                    logActivity($conn, $_SESSION['user_id'], "Admin added", "Added new admin: $full_name");
                } else {
                    $_SESSION['error'] = "Failed to add admin.";
                }
            } elseif ($role === 'senior officer') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'senior officer', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Senior Officer added successfully!";
                    logActivity($conn, $_SESSION['user_id'], "Senior officer added", "Added new senior officer: $full_name");
                } else {
                    $_SESSION['error'] = "Failed to add senior officer.";
                }
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: admin_dashboard.php");
        exit();
    }

    // Handle add senior officer (separate form)
    if (isset($_POST['add_senior_officer'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $police_station = trim($_POST['police_station']);
        $region_id = $_POST['region_id'] ?: null;
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, phone, password_hash, role, police_station, region_id, approval_status, is_active) 
                                         VALUES (?, ?, ?, ?, 'senior officer', ?, ?, 'Verified', 1)");
            if ($insert_stmt->execute([$full_name, $email, $phone, $password, $police_station, $region_id])) {
                $_SESSION['success'] = "Senior Officer added successfully!";
                logActivity($conn, $_SESSION['user_id'], "Senior officer added", "Added new senior officer: $full_name");
            } else {
                $_SESSION['error'] = "Failed to add senior officer.";
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: admin_dashboard.php");
        exit();
    }

    // Handle notification actions
    if (isset($_POST['mark_notification_read'])) {
        $notification_id = $_POST['notification_id'];
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        $stmt->execute([$notification_id, $_SESSION['user_id']]);
        header("Location: admin_dashboard.php");
        exit();
    }

    if (isset($_POST['mark_all_read'])) {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        header("Location: admin_dashboard.php");
        exit();
    }

    // Handle report generation from map
    if (isset($_POST['generate_report'])) {
        $report_type = $_POST['report_type'];
        $region_id = $_POST['region_id'] ?? null;
        $date_from = $_POST['date_from'] ?? null;
        $date_to = $_POST['date_to'] ?? null;
        
        $_SESSION['report_type'] = $report_type;
        $_SESSION['region_id'] = $region_id;
        $_SESSION['date_from'] = $date_from;
        $_SESSION['date_to'] = $date_to;
        
        header("Location: analytic.php");
        exit();
    }
}

// Fetch statistics and data
$stats = [];
$notifications = [];
$unread_count = 0;
$crime_reports = [];
$pending_officers = [];

try {
    // Get notifications for admin
    $notif_stmt = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id IS NULL ORDER BY created_at DESC LIMIT 10");
    $notif_stmt->execute([$_SESSION['user_id']]);
    $notifications = $notif_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Count unread notifications
    $unread_stmt = $conn->prepare("SELECT COUNT(*) as unread_count FROM notifications WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0");
    $unread_stmt->execute([$_SESSION['user_id']]);
    $unread_count = $unread_stmt->fetch(PDO::FETCH_ASSOC)['unread_count'];

    // Total users
    $stmt = $conn->prepare("SELECT COUNT(*) as total_users FROM users");
    $stmt->execute();
    $stats['total_users'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_users'];

    // Total officers
    $stmt = $conn->prepare("SELECT COUNT(*) as total_officers FROM users WHERE role = 'officer'");
    $stmt->execute();
    $stats['total_officers'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_officers'];

    // Total senior officers
    $stmt = $conn->prepare("SELECT COUNT(*) as total_senior_officers FROM users WHERE role = 'senior officer'");
    $stmt->execute();
    $stats['total_senior_officers'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_senior_officers'];

    // Total admins
    $stmt = $conn->prepare("SELECT COUNT(*) as total_admins FROM users WHERE role = 'admin'");
    $stmt->execute();
    $stats['total_admins'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_admins'];

    // Pending officer approvals
    $stmt = $conn->prepare("SELECT COUNT(*) as pending_approvals FROM users WHERE role = 'officer' AND approval_status = 'Pending'");
    $stmt->execute();
    $stats['pending_approvals'] = $stmt->fetch(PDO::FETCH_ASSOC)['pending_approvals'];

    // Total crime reports
    $stmt = $conn->prepare("SELECT COUNT(*) as total_reports FROM crime_reports");
    $stmt->execute();
    $stats['total_reports'] = $stmt->fetch(PDO::FETCH_ASSOC)['total_reports'];

    // Reports by status
    $stmt = $conn->prepare("SELECT status, COUNT(*) as count FROM crime_reports GROUP BY status");
    $stmt->execute();
    $stats['reports_by_status'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Reports by region with detailed counts
    $stmt = $conn->prepare("SELECT r.id, r.name as region_name, r.latitude, r.longitude, 
                           COUNT(cr.id) as report_count,
                           COUNT(CASE WHEN cr.status = 'Solved' THEN 1 END) as solved_count,
                           COUNT(CASE WHEN cr.status = 'Under Investigation' THEN 1 END) as investigation_count
                           FROM regions r 
                           LEFT JOIN crime_reports cr ON r.id = cr.region_id 
                           GROUP BY r.id, r.name, r.latitude, r.longitude
                           ORDER BY report_count DESC");
    $stmt->execute();
    $stats['reports_by_region'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Recent crime reports for the map
    $stmt = $conn->prepare("SELECT cr.*, r.name as region_name, r.id as region_id
                           FROM crime_reports cr 
                           LEFT JOIN regions r ON cr.region_id = r.id 
                           WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL 
                           ORDER BY cr.created_at DESC 
                           LIMIT 50");
    $stmt->execute();
    $crime_reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Pending officers for approval
    $stmt = $conn->prepare("SELECT * FROM users WHERE role = 'officer' AND approval_status = 'Pending' ORDER BY created_at DESC LIMIT 10");
    $stmt->execute();
    $pending_officers = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching statistics: " . $e->getMessage());
}



?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard - Crime Management System</title>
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
            position: relative;
        }

        @media (max-width: 768px) {
            #crimeMap {
                height: 300px;
            }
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

        @media (max-width: 768px) {
            #fullGambiaMap {
                height: 400px;
            }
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

        /* Map Notification */
        .map-notification {
            position: absolute;
            top: 10px;
            left: 50%;
            transform: translateX(-50%);
            z-index: 1000;
            max-width: 90%;
            text-align: center;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }

        /* Popup Styles */
        .crime-popup, .region-popup {
            min-width: 200px;
        }

        .region-stats {
            font-size: 0.9rem;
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
            .stat-card {
                padding: 15px;
            }
            .stat-number {
                font-size: 1.8rem;
            }
        }
    </style>
</head>
<body>
    <!-- Include Sidebar -->
    <?php include 'admin_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0">Admin Dashboard</h4>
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
                                    <a class="btn btn-sm btn-outline-secondary" href="#">View All</a>
                                </div>
                            </li>
                        </ul>
                    </div>
                    
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                            <small class="text-muted d-block">Administrator</small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="#"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="#"><i class="bi bi-gear me-2"></i>Settings</a></li>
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
            <div class="col-md-2">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['total_users']; ?></div>
                    <div class="stat-label">Total Users</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $stats['total_officers']; ?></div>
                    <div class="stat-label">Verified Officers</div>
                    <i class="bi bi-shield-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $stats['total_senior_officers']; ?></div>
                    <div class="stat-label">Senior Officers</div>
                    <i class="bi bi-person-badge stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['pending_approvals']; ?></div>
                    <div class="stat-label">Pending Approvals</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card danger">
                    <div class="stat-number"><?php echo $stats['total_reports']; ?></div>
                    <div class="stat-label">Crime Reports</div>
                    <i class="bi bi-exclamation-triangle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['total_admins']; ?></div>
                    <div class="stat-label">Admins</div>
                    <i class="bi bi-person-gear stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Map and Charts Row -->
        <div class="row">
            <!-- Crime Map -->
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Crime Heat Map - The Gambia</span>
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
                                            <button class="btn btn-sm btn-success">Approve</button>
                                            <button class="btn btn-sm btn-danger">Reject</button>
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
                        <a href="crime_report.php" class="btn btn-sm btn-primary">View All</a>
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

    <!-- MODALS -->
    <!-- Add Admin Modal -->
    <div class="modal fade" id="addAdminModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Administrator</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Role</label>
                            <select class="form-select" name="role" required>
                                <option value="admin">Administrator</option>
                                <option value="senior officer">Senior Officer</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_admin" class="btn btn-primary">Add User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Senior Officer Modal -->
    <div class="modal fade" id="addSeniorOfficerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Senior Officer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Phone</label>
                            <input type="text" class="form-control" name="phone">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Police Station</label>
                            <input type="text" class="form-control" name="police_station">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Region</label>
                            <select class="form-select" name="region_id">
                                <option value="">Select Region</option>
                                <?php foreach($stats['reports_by_region'] as $region): ?>
                                    <option value="<?php echo $region['id']; ?>">
                                        <?php echo htmlspecialchars($region['region_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_senior_officer" class="btn btn-primary">Add Senior Officer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Upload Logo Modal -->
    <div class="modal fade" id="uploadLogoModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Upload System Logo</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Select Logo Image</label>
                            <input type="file" class="form-control" name="logo" accept="image/*" required>
                            <div class="form-text">Recommended: Square image, PNG format with transparent background</div>
                        </div>
                        <?php 
                        // Get current logo for display
                        $current_logo = "";
                        try {
                            $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
                            $logo_stmt->execute();
                            $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
                            if ($logo_result && !empty($logo_result['setting_value'])) {
                                $current_logo = $logo_result['setting_value'];
                            }
                        } catch(PDOException $e) {
                            // Ignore error for display
                        }
                        ?>
                        <?php if (!empty($current_logo)): ?>
                        <div class="alert alert-info">
                            <strong>Current Logo:</strong><br>
                            <img src="<?php echo htmlspecialchars($current_logo); ?>" alt="Current Logo" style="max-height: 60px; margin-top: 10px;">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Upload Logo</button>
                    </div>
                </form>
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
                                    <a href="region.php" class="btn btn-outline-success btn-sm">
                                        <i class="bi bi-geo-alt me-1"></i> Manage Regions
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <a href="analytic.php" class="btn btn-primary">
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
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="row mb-4">
                            <div class="col-12">
                                <h6>Select Report Type</h6>
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="report-type-card" onclick="selectReportType('overview')">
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
                                    <select class="form-select" name="time_period" id="time_period">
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
                                    <input type="date" class="form-control" name="date_from" id="date_from">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">To Date</label>
                                    <input type="date" class="form-control" name="date_to" id="date_to">
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Report Format</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="format" id="format_html" value="html" checked>
                                <label class="form-check-label" for="format_html">
                                    <i class="bi bi-file-earmark-text me-1"></i> HTML (Web View)
                                </label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="format" id="format_pdf" value="pdf">
                                <label class="form-check-label" for="format_pdf">
                                    <i class="bi bi-file-pdf me-1"></i> PDF Document
                                </label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="format" id="format_csv" value="csv">
                                <label class="form-check-label" for="format_csv">
                                    <i class="bi bi-file-spreadsheet me-1"></i> CSV Data
                                </label>
                            </div>
                        </div>

                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            The generated report will include crime statistics, trends, and analysis based on your selected criteria.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="generate_report" class="btn btn-primary">
                            <i class="bi bi-gear me-1"></i> Generate Report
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
        const crimeReports = <?php echo json_encode($crime_reports); ?>;

        // Store all markers for filtering
        let allMarkers = [];
        let regionMarkers = [];
        let currentFilter = 'all'; // 'all' or 'recent'

        // Function to calculate date 7 days ago
        function getSevenDaysAgo() {
            const date = new Date();
            date.setDate(date.getDate() - 7);
            return date;
        }

        // Function to filter crime reports by date
        function filterCrimeReportsByDate(reports, days = 7) {
            const cutoffDate = new Date();
            cutoffDate.setDate(cutoffDate.getDate() - days);
            cutoffDate.setHours(0, 0, 0, 0); // Start of the day
            
            return reports.filter(report => {
                const reportDate = new Date(report.report_date);
                reportDate.setHours(0, 0, 0, 0);
                return reportDate >= cutoffDate;
            });
        }

        // Function to add crime markers to map
        function addCrimeMarkers(reports) {
            // Clear existing crime markers
            allMarkers.forEach(marker => map.removeLayer(marker));
            allMarkers = [];

            reports.forEach(report => {
                if (report.latitude && report.longitude) {
                    const marker = L.marker([parseFloat(report.latitude), parseFloat(report.longitude)], {
                        icon: L.divIcon({
                            className: 'crime-marker',
                            html: '',
                            iconSize: [20, 20]
                        })
                    }).addTo(map);

                    const reportDate = new Date(report.report_date).toLocaleDateString();
                    
                    marker.bindPopup(`
                        <div class="crime-popup">
                            <h6 class="fw-bold">${report.crime_type}</h6>
                            <p class="mb-1"><strong>Location:</strong> ${report.location || 'N/A'}</p>
                            <p class="mb-1"><strong>Region:</strong> ${report.region_name || 'N/A'}</p>
                            <p class="mb-1"><strong>Status:</strong> 
                                <span class="badge ${getStatusBadgeClass(report.status)}">${report.status}</span>
                            </p>
                            <p class="mb-2"><strong>Date:</strong> ${reportDate}</p>
                            <button class="btn btn-sm btn-primary w-100" onclick="viewReportDetails(${report.id})">
                                <i class="bi bi-eye me-1"></i>View Details
                            </button>
                        </div>
                    `);

                    allMarkers.push(marker);
                }
            });
        }

        // Function to get status badge class
        function getStatusBadgeClass(status) {
            switch(status) {
                case 'Solved': return 'bg-success';
                case 'Under Investigation': return 'bg-warning';
                case 'Closed': return 'bg-secondary';
                case 'Dismissed': return 'bg-danger';
                default: return 'bg-primary';
            }
        }

        // Function to add region markers to map
        function addRegionMarkers() {
            // Clear existing region markers
            regionMarkers.forEach(marker => map.removeLayer(marker));
            regionMarkers = [];

            Object.keys(regions).forEach(region => {
                const coords = regions[region];
                const regionData = regionCrimeData.find(r => r.region_name === region);
                const crimeCount = regionData ? regionData.report_count : 0;
                
                const marker = L.marker([coords.lat, coords.lng], {
                    icon: L.divIcon({
                        className: 'region-marker',
                        html: `<div class="crime-count-badge">${crimeCount}</div>`,
                        iconSize: [30, 30]
                    })
                }).addTo(map).bindPopup(`
                    <div class="region-popup">
                        <h6 class="fw-bold">${region}</h6>
                        <div class="region-stats">
                            <div class="d-flex justify-content-between mb-1">
                                <span>Total Cases:</span>
                                <span class="fw-bold">${crimeCount}</span>
                            </div>
                            <div class="d-flex justify-content-between mb-1">
                                <span>Solved:</span>
                                <span class="text-success fw-bold">${regionData ? regionData.solved_count : 0}</span>
                            </div>
                            <div class="d-flex justify-content-between mb-2">
                                <span>Investigating:</span>
                                <span class="text-warning fw-bold">${regionData ? regionData.investigation_count : 0}</span>
                            </div>
                        </div>
                        <button class="btn btn-sm btn-primary w-100" onclick="generateRegionReport(${regionData ? regionData.id : 0})">
                            <i class="bi bi-bar-chart me-1"></i>Generate Report
                        </button>
                    </div>
                `);

                regionMarkers.push(marker);
            });
        }

        // Function to update button states
        function updateButtonStates(activeButton) {
            const showAllBtn = document.getElementById('showAll');
            const showRecentBtn = document.getElementById('showRecent');
            
            if (activeButton === 'all') {
                showAllBtn.classList.remove('btn-outline-primary');
                showAllBtn.classList.add('btn-primary', 'active');
                showRecentBtn.classList.remove('btn-primary', 'active');
                showRecentBtn.classList.add('btn-outline-primary');
            } else {
                showRecentBtn.classList.remove('btn-outline-primary');
                showRecentBtn.classList.add('btn-primary', 'active');
                showAllBtn.classList.remove('btn-primary', 'active');
                showAllBtn.classList.add('btn-outline-primary');
            }
        }

        // Function to show map notification
        function showMapNotification(message, type = 'info') {
            // Remove existing notification if any
            const existingNotification = document.querySelector('.map-notification');
            if (existingNotification) {
                existingNotification.remove();
            }

            const notification = document.createElement('div');
            notification.className = `alert alert-${type} alert-dismissible fade show map-notification`;
            notification.style.cssText = `
                position: absolute;
                top: 10px;
                left: 50%;
                transform: translateX(-50%);
                z-index: 1000;
                max-width: 90%;
                text-align: center;
                box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            `;
            
            notification.innerHTML = `
                <div class="d-flex align-items-center">
                    <i class="bi ${type === 'info' ? 'bi-info-circle' : 'bi-check-circle'} me-2"></i>
                    <span class="flex-grow-1">${message}</span>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
                </div>
            `;
            
            document.getElementById('crimeMap').appendChild(notification);
            
            // Auto remove after 4 seconds
            setTimeout(() => {
                if (notification.parentNode) {
                    notification.remove();
                }
            }, 4000);
        }

        // Initialize map with all markers
        function initializeMap() {
            addRegionMarkers();
            addCrimeMarkers(crimeReports);
            updateButtonStates('all');
            showMapNotification(`Showing all ${crimeReports.length} crime reports`, 'info');
        }

        // Initialize the map
        initializeMap();

        // Map filter buttons functionality
        document.getElementById('showAll').addEventListener('click', function() {
            if (currentFilter === 'all') return;
            
            currentFilter = 'all';
            updateButtonStates('all');
            addCrimeMarkers(crimeReports);
            showMapNotification(`Showing all ${crimeReports.length} crime reports`, 'info');
        });

        document.getElementById('showRecent').addEventListener('click', function() {
            if (currentFilter === 'recent') return;
            
            currentFilter = 'recent';
            updateButtonStates('recent');
            const recentReports = filterCrimeReportsByDate(crimeReports, 7);
            addCrimeMarkers(recentReports);
            
            const recentCount = recentReports.length;
            const totalCount = crimeReports.length;
            const percentage = totalCount > 0 ? Math.round((recentCount / totalCount) * 100) : 0;
            
            showMapNotification(
                `Showing ${recentCount} crime reports from the last 7 days (${percentage}% of total)`, 
                'info'
            );
        });

        // Initialize Full Gambia Map when modal is shown
        document.getElementById('fullGambiaMapModal').addEventListener('shown.bs.modal', function () {
            // Initialize full map
            const fullMap = L.map('fullGambiaMap').setView([13.4432, -15.3101], 9);

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }).addTo(fullMap);

            // Add region markers with crime counts to full map
            Object.keys(regions).forEach(region => {
                const coords = regions[region];
                const regionData = regionCrimeData.find(r => r.region_name === region);
                const crimeCount = regionData ? regionData.report_count : 0;
                
                // Create a circle marker with size based on crime count
                const radius = Math.max(15, Math.min(50, crimeCount * 5));
                
                const regionMarker = L.circleMarker([coords.lat, coords.lng], {
                    radius: radius,
                    fillColor: crimeCount > 0 ? '#ef4444' : '#6366f1',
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
                `;

                regionMarker.bindPopup(popupContent);
                
                // Add tooltip on hover
                regionMarker.bindTooltip(`
                    <div class="text-center">
                        <strong>${region}</strong><br>
                        ${crimeCount} Crime Cases
                    </div>
                `, { permanent: false, direction: 'top' });
            });

            // Add individual crime reports as small markers
            crimeReports.forEach(report => {
                if (report.latitude && report.longitude) {
                    L.circleMarker([parseFloat(report.latitude), parseFloat(report.longitude)], {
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
                }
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

        // Add responsive behavior for mobile devices
        function handleResize() {
            const isMobile = window.innerWidth < 768;
            const mapElement = document.getElementById('crimeMap');
            
            if (isMobile) {
                mapElement.style.height = '300px';
                // Adjust map view for mobile
                setTimeout(() => {
                    map.invalidateSize();
                }, 100);
            } else {
                mapElement.style.height = '500px';
                setTimeout(() => {
                    map.invalidateSize();
                }, 100);
            }
        }

        // Initial resize handling
        handleResize();
        
        // Listen for window resize
        window.addEventListener('resize', handleResize);
    </script>
</body>
</html>