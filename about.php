<?php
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
// Fetch system information
$logo_path = "";
$system_name = "Crime Management System";
$contact_email = "admin@crime-management.com";
$system_version = "2.1.0";
$notifications = [];
$unread_count = 0;

try {
    // Get system settings
    $settings_stmt = $conn->prepare("SELECT setting_key, setting_value FROM system_settings");
    $settings_stmt->execute();
    $settings = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    if (isset($settings['system_logo'])) {
        $logo_path = $settings['system_logo'];
    }
    if (isset($settings['system_name'])) {
        $system_name = $settings['system_name'];
    }
    if (isset($settings['contact_email'])) {
        $contact_email = $settings['contact_email'];
    }

    // Get notifications for admin
    $notif_stmt = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id IS NULL ORDER BY created_at DESC LIMIT 10");
    $notif_stmt->execute([$_SESSION['user_id']]);
    $notifications = $notif_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Count unread notifications
    $unread_stmt = $conn->prepare("SELECT COUNT(*) as unread_count FROM notifications WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0");
    $unread_stmt->execute([$_SESSION['user_id']]);
    $unread_count = $unread_stmt->fetch(PDO::FETCH_ASSOC)['unread_count'];

    // Get system statistics for about page
    $stats_stmt = $conn->prepare("
        SELECT 
            (SELECT COUNT(*) FROM users) as total_users,
            (SELECT COUNT(*) FROM users WHERE role = 'officer') as total_officers,
            (SELECT COUNT(*) FROM crime_reports) as total_reports,
            (SELECT COUNT(*) FROM crime_reports WHERE status = 'Solved') as solved_cases,
            (SELECT COUNT(*) FROM regions) as total_regions,
            (SELECT COUNT(*) FROM help_requests) as help_requests
    ");
    $stats_stmt->execute();
    $system_stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

    // Get recent activity for version history - FIXED: using 'timestamp' instead of 'created_at'
    $activity_stmt = $conn->prepare("
        SELECT al.*, u.full_name 
        FROM activity_logs al 
        LEFT JOIN users u ON al.user_id = u.id 
        ORDER BY al.timestamp DESC 
        LIMIT 10
    ");
    $activity_stmt->execute();
    $recent_activity = $activity_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching data: " . $e->getMessage());
}

// Predefined system information
$system_info = [
    'name' => $system_name,
    'version' => $system_version,
    'description' => 'A comprehensive crime management and reporting system designed for law enforcement agencies to efficiently manage crime reports, officer assignments, and regional crime data.',
    'developed_by' => 'Crime Management System Team',
    'contact_email' => $contact_email,
    'release_date' => '2024-01-15',
    'last_updated' => '2025-10-21'
];

$features = [
    [
        'icon' => 'bi-shield-check',
        'title' => 'Secure Authentication',
        'description' => 'Role-based access control with secure login and session management'
    ],
    [
        'icon' => 'bi-file-earmark-text',
        'title' => 'Crime Reporting',
        'description' => 'Comprehensive crime report management with tracking and status updates'
    ],
    [
        'icon' => 'bi-people',
        'title' => 'User Management',
        'description' => 'Complete officer and admin management with verification system'
    ],
    [
        'icon' => 'bi-map',
        'title' => 'Regional Management',
        'description' => 'Geographic organization with regions, districts, and towns'
    ],
    [
        'icon' => 'bi-bar-chart',
        'title' => 'Analytics & Reporting',
        'description' => 'Advanced analytics and reporting with export capabilities'
    ],
    [
        'icon' => 'bi-question-circle',
        'title' => 'Help Desk System',
        'description' => 'Integrated help and support system for users'
    ]
];

$team_members = [
    [
        'name' => 'Jabou Sarr',
        'role' => 'System Administrator',
        'email' => 'jabou302@gmail.com',
        'avatar' => 'JS'
    ],
    [
        'name' => 'Bakary Marong',
        'role' => 'Technical Lead',
        'email' => 'marongbakary12@gmail.com',
        'avatar' => 'BM'
    ],
    [
        'name' => 'Musa Manneh',
        'role' => 'Support Officer',
        'email' => 'mannehmusa23@gmail.com',
        'avatar' => 'MM'
    ]
];

$version_history = [
    [
        'version' => '2.1.0',
        'date' => '2025-10-21',
        'changes' => ['Enhanced analytics dashboard', 'Improved help desk system', 'Bug fixes and performance improvements']
    ],
    [
        'version' => '2.0.0',
        'date' => '2025-08-15',
        'changes' => ['Major UI overhaul', 'Added regional management', 'Integrated mapping features']
    ],
    [
        'version' => '1.5.0',
        'date' => '2025-05-10',
        'changes' => ['Added evidence management', 'Enhanced reporting system', 'Mobile responsiveness improvements']
    ],
    [
        'version' => '1.0.0',
        'date' => '2025-01-15',
        'changes' => ['Initial system release', 'Basic crime reporting', 'User management system']
    ]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>About - <?php echo htmlspecialchars($system_name); ?></title>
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

        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            border: none;
            position: relative;
            overflow: hidden;
            text-align: center;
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

        .feature-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            text-align: center;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            height: 100%;
            border-left: 4px solid var(--primary);
        }

        .feature-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .feature-icon {
            font-size: 2.5rem;
            margin-bottom: 15px;
            color: var(--primary);
        }

        .team-card {
            background: white;
            border-radius: 12px;
            padding: 25px;
            text-align: center;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            height: 100%;
        }

        .team-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .team-avatar {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 1.5rem;
            margin: 0 auto 15px;
        }

        .version-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 15px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            border-left: 4px solid var(--primary);
            transition: all 0.3s;
        }

        .version-card:hover {
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }

        .version-badge {
            background: var(--primary);
            color: white;
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.8rem;
            font-weight: 500;
        }

        .system-info-card {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border-radius: 12px;
            padding: 30px;
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .tech-badge {
            background: #e0f2fe;
            color: #0369a1;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
            margin: 2px;
            display: inline-block;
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
        }
    </style>
</head>
<body>
    <!-- Sidebar -->
    <div class="sidebar col-md-3 col-lg-2 d-md-block">
        <div class="sidebar-header">
            <?php if (!empty($logo_path)): ?>
                <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="sidebar-logo">
            <?php else: ?>
                <div class="text-center text-white">
                    <i class="bi bi-shield-check" style="font-size: 2rem;"></i>
                    <h5 class="mt-2 mb-0">Crime Management</h5>
                    <small>Admin Dashboard</small>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="sidebar-content">
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link" href="admin_dashboard.php">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </li>
                
                <li class="nav-item">
                    <a class="nav-link" href="user_management.php">
                        <i class="bi bi-people"></i> User Management
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="crime_report.php">
                        <i class="bi bi-file-earmark-text"></i> Crime Reports
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="region.php">
                        <i class="bi bi-map"></i> Regions
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="analytic.php">
                        <i class="bi bi-bar-chart"></i> Analytics
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="activity_log.php">
                        <i class="bi bi-clock-history"></i> Activity Log
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="permission.php">
                        <i class="bi bi-shield-check"></i> Permissions
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="settings.php">
                        <i class="bi bi-gear"></i> System Settings
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="help_Support.php">
                        <i class="bi bi-question-circle"></i> Help & Support
                    </a>
                </li>
                <li class="nav-item">
    <a class="nav-link" href="admin_survey.php">
        <i class="bi bi-clipboard-data me-2"></i>Surveys
    </a>
</li>
                <li class="nav-item">
                    <a class="nav-link active" href="about.php">
                        <i class="bi bi-info-circle"></i> About
                    </a>
                </li>
            </ul>
        </div>
        
        <div class="sidebar-footer">
            <div class="d-flex align-items-center">
                <div class="user-avatar me-2">
                    <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                </div>
                <div class="flex-grow-1">
                    <div class="text-white small"><?php echo htmlspecialchars($_SESSION['full_name']); ?></div>
                    <div class="text-muted small">Administrator</div>
                </div>
            </div>
            <div class="mt-2">
                <a class="nav-link text-danger p-0" href="logout.php">
                    <i class="bi bi-box-arrow-right me-1"></i> Logout
                </a>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0">About <?php echo htmlspecialchars($system_name); ?></h4>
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
                                            </div>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <div class="d-flex justify-content-between px-3 py-2">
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
                            <li><a class="dropdown-item" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                        </ul>
                    </div>
                </div>
            </div>
        </nav>

        <!-- System Overview -->
        <div class="system-info-card mb-4">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h1 class="display-6 fw-bold mb-2"><?php echo htmlspecialchars($system_info['name']); ?></h1>
                    <p class="lead mb-3"><?php echo htmlspecialchars($system_info['description']); ?></p>
                    <div class="row">
                        <div class="col-md-6">
                            <p class="mb-1"><i class="bi bi-tag me-2"></i>Version: <?php echo htmlspecialchars($system_info['version']); ?></p>
                            <p class="mb-1"><i class="bi bi-calendar me-2"></i>Released: <?php echo date('F j, Y', strtotime($system_info['release_date'])); ?></p>
                        </div>
                        <div class="col-md-6">
                            <p class="mb-1"><i class="bi bi-people me-2"></i>Developed by: <?php echo htmlspecialchars($system_info['developed_by']); ?></p>
                            <p class="mb-0"><i class="bi bi-envelope me-2"></i>Contact: <?php echo htmlspecialchars($system_info['contact_email']); ?></p>
                        </div>
                    </div>
                </div>
                <div class="col-md-4 text-center">
                    <?php if (!empty($logo_path)): ?>
                        <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="img-fluid" style="max-height: 150px;">
                    <?php else: ?>
                        <i class="bi bi-shield-check display-1 text-white"></i>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- System Statistics -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $system_stats['total_users']; ?></div>
                    <div class="stat-label">Total Users</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $system_stats['total_officers']; ?></div>
                    <div class="stat-label">Officers</div>
                    <i class="bi bi-shield-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $system_stats['total_reports']; ?></div>
                    <div class="stat-label">Crime Reports</div>
                    <i class="bi bi-file-earmark-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $system_stats['solved_cases']; ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Left Column - Features & Team -->
            <div class="col-lg-8">
                <!-- Key Features -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-star me-2"></i>Key Features</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <?php foreach($features as $feature): ?>
                                <div class="col-md-6 mb-3">
                                    <div class="feature-card">
                                        <i class="bi <?php echo $feature['icon']; ?> feature-icon"></i>
                                        <h6><?php echo htmlspecialchars($feature['title']); ?></h6>
                                        <p class="text-muted mb-0"><?php echo htmlspecialchars($feature['description']); ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>

                <!-- Development Team -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-people me-2"></i>Development Team</h5>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <?php foreach($team_members as $member): ?>
                                <div class="col-md-4 mb-3">
                                    <div class="team-card">
                                        <div class="team-avatar">
                                            <?php echo htmlspecialchars($member['avatar']); ?>
                                        </div>
                                        <h6 class="mb-1"><?php echo htmlspecialchars($member['name']); ?></h6>
                                        <p class="text-muted small mb-2"><?php echo htmlspecialchars($member['role']); ?></p>
                                        <a href="mailto:<?php echo htmlspecialchars($member['email']); ?>" class="text-decoration-none small">
                                            <i class="bi bi-envelope me-1"></i><?php echo htmlspecialchars($member['email']); ?>
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column - Version History & Technical Info -->
            <div class="col-lg-4">
                <!-- Version History -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Version History</h5>
                    </div>
                    <div class="card-body">
                        <?php foreach($version_history as $version): ?>
                            <div class="version-card">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="version-badge">v<?php echo htmlspecialchars($version['version']); ?></span>
                                    <small class="text-muted"><?php echo date('M j, Y', strtotime($version['date'])); ?></small>
                                </div>
                                <ul class="mb-0 ps-3">
                                    <?php foreach($version['changes'] as $change): ?>
                                        <li class="small"><?php echo htmlspecialchars($change); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Technical Information -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-cpu me-2"></i>Technical Information</h5>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <strong>Server Environment</strong>
                            <div class="mt-2">
                                <span class="tech-badge">PHP <?php echo phpversion(); ?></span>
                                <span class="tech-badge">MySQL</span>
                                <span class="tech-badge">Apache</span>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <strong>Technologies Used</strong>
                            <div class="mt-2">
                                <span class="tech-badge">Bootstrap 5</span>
                                <span class="tech-badge">Chart.js</span>
                                <span class="tech-badge">PDO</span>
                                <span class="tech-badge">JavaScript</span>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <strong>Security Features</strong>
                            <div class="mt-2">
                                <span class="tech-badge">Password Hashing</span>
                                <span class="tech-badge">SQL Injection Prevention</span>
                                <span class="tech-badge">XSS Protection</span>
                                <span class="tech-badge">Session Management</span>
                            </div>
                        </div>
                        
                        <hr>
                        
                        <div class="text-center">
                            <small class="text-muted">
                                System Uptime: <?php echo round((time() - strtotime($system_info['release_date'])) / (60 * 60 * 24)); ?> days
                            </small>
                        </div>
                    </div>
                </div>

                <!-- Support Information -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-life-preserver me-2"></i>Support & Documentation</h5>
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <a href="help_Support.php" class="btn btn-outline-primary text-start">
                                <i class="bi bi-question-circle me-2"></i> Help & Support
                            </a>
                            <a href="activity_log.php" class="btn btn-outline-info text-start">
                                <i class="bi bi-clock-history me-2"></i> System Activity
                            </a>
                            <a href="settings.php" class="btn btn-outline-warning text-start">
                                <i class="bi bi-gear me-2"></i> System Settings
                            </a>
                        </div>
                        <hr>
                        <div class="text-center">
                            <small class="text-muted">
                                For technical support, please contact:<br>
                                <a href="mailto:<?php echo htmlspecialchars($contact_email); ?>"><?php echo htmlspecialchars($contact_email); ?></a>
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Recent System Activity -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-activity me-2"></i>Recent System Activity</h5>
                <a href="activity_log.php" class="btn btn-sm btn-outline-primary">View All</a>
            </div>
            <div class="card-body">
                <?php if (empty($recent_activity)): ?>
                    <div class="text-center py-3">
                        <i class="bi bi-inbox display-4 text-muted"></i>
                        <p class="mt-3 text-muted">No recent activity found.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>User</th>
                                    <th>Action</th>
                                    <th>Details</th>
                                    <th>Timestamp</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($recent_activity as $activity): ?>
                                    <tr>
                                        <td>
                                            <?php echo htmlspecialchars($activity['full_name'] ?? 'System'); ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($activity['action']); ?></td>
                                        <td><?php echo htmlspecialchars($activity['details']); ?></td>
                                        <!-- FIXED: Using 'timestamp' instead of 'created_at' -->
                                        <td><?php echo date('M j, Y g:i A', strtotime($activity['timestamp'])); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);

        // Add smooth scrolling for better UX
        document.addEventListener('DOMContentLoaded', function() {
            // Add loading animation to cards
            const cards = document.querySelectorAll('.card, .stat-card, .feature-card, .team-card');
            cards.forEach((card, index) => {
                card.style.opacity = '0';
                card.style.transform = 'translateY(20px)';
                
                setTimeout(() => {
                    card.style.transition = 'all 0.5s ease';
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, index * 100);
            });
        });
    </script>
</body>
</html>