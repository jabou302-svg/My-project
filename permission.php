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

// Handle role changes
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['change_role'])) {
        $user_id = $_POST['user_id'];
        $new_role = $_POST['role'];
        
        // Prevent self-demotion from admin
        if ($user_id == $_SESSION['user_id'] && $new_role != 'admin') {
            $_SESSION['error'] = "You cannot change your own role from admin.";
        } else {
            $stmt = $conn->prepare("UPDATE users SET role = ? WHERE id = ?");
            if ($stmt->execute([$new_role, $user_id])) {
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'Role changed', ?)");
                $user_info = $conn->prepare("SELECT full_name FROM users WHERE id = ?");
                $user_info->execute([$user_id]);
                $user = $user_info->fetch(PDO::FETCH_ASSOC);
                $log_stmt->execute([$_SESSION['user_id'], "Changed role for {$user['full_name']} to {$new_role}"]);
                
                $_SESSION['success'] = "User role updated successfully!";
            } else {
                $_SESSION['error'] = "Failed to update user role.";
            }
        }
        header("Location: permission.php");
        exit();
    }
    
    // Handle approval status changes
    if (isset($_POST['change_approval'])) {
        $user_id = $_POST['user_id'];
        $approval_status = $_POST['approval_status'];
        $reason = $_POST['reason'] ?? '';
        
        $stmt = $conn->prepare("UPDATE users SET approval_status = ? WHERE id = ?");
        if ($stmt->execute([$approval_status, $user_id])) {
            // Log the activity
            $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'Approval status changed', ?)");
            $user_info = $conn->prepare("SELECT full_name FROM users WHERE id = ?");
            $user_info->execute([$user_id]);
            $user = $user_info->fetch(PDO::FETCH_ASSOC);
            $log_details = "Changed approval status for {$user['full_name']} to {$approval_status}";
            if ($reason) {
                $log_details .= ". Reason: {$reason}";
            }
            $log_stmt->execute([$_SESSION['user_id'], $log_details]);
            
            $_SESSION['success'] = "User approval status updated successfully!";
        } else {
            $_SESSION['error'] = "Failed to update user approval status.";
        }
        header("Location: permission.php");
        exit();
    }
    
    // Handle user activation/deactivation
    if (isset($_POST['toggle_active'])) {
        $user_id = $_POST['user_id'];
        $current_status = $_POST['current_status'];
        $new_status = $current_status ? 0 : 1;
        
        // Prevent self-deactivation
        if ($user_id == $_SESSION['user_id'] && $new_status == 0) {
            $_SESSION['error'] = "You cannot deactivate your own account.";
        } else {
            $stmt = $conn->prepare("UPDATE users SET is_active = ? WHERE id = ?");
            if ($stmt->execute([$new_status, $user_id])) {
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'User status changed', ?)");
                $user_info = $conn->prepare("SELECT full_name FROM users WHERE id = ?");
                $user_info->execute([$user_id]);
                $user = $user_info->fetch(PDO::FETCH_ASSOC);
                $status_text = $new_status ? 'activated' : 'deactivated';
                $log_stmt->execute([$_SESSION['user_id'], "{$status_text} user {$user['full_name']}"]);
                
                $_SESSION['success'] = "User status updated successfully!";
            } else {
                $_SESSION['error'] = "Failed to update user status.";
            }
        }
        header("Location: permission.php");
        exit();
    }
}

// Get filter parameters
$search = $_GET['search'] ?? '';
$role_filter = $_GET['role'] ?? '';
$approval_filter = $_GET['approval_status'] ?? '';
$status_filter = $_GET['status'] ?? '';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 15;
$offset = ($page - 1) * $per_page;

// Build WHERE conditions
$where_conditions = [];
$params = [];

if (!empty($search)) {
    $where_conditions[] = "(u.full_name LIKE ? OR u.email LIKE ? OR u.badge_number LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if (!empty($role_filter)) {
    $where_conditions[] = "u.role = ?";
    $params[] = $role_filter;
}

if (!empty($approval_filter)) {
    $where_conditions[] = "u.approval_status = ?";
    $params[] = $approval_filter;
}

if (!empty($status_filter)) {
    $status_value = $status_filter === 'active' ? 1 : 0;
    $where_conditions[] = "u.is_active = ?";
    $params[] = $status_value;
}

$where_sql = '';
if (!empty($where_conditions)) {
    $where_sql = "WHERE " . implode(" AND ", $where_conditions);
}

// Get total count for pagination
$count_sql = "SELECT COUNT(*) as total FROM users u $where_sql";
$count_stmt = $conn->prepare($count_sql);
$count_stmt->execute($params);
$total_records = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_records / $per_page);

// Get users with their information
$sql = "SELECT u.*, r.name as region_name 
        FROM users u 
        LEFT JOIN regions r ON u.region_id = r.id 
        $where_sql 
        ORDER BY 
            CASE 
                WHEN u.role = 'admin' THEN 1
                WHEN u.role = 'senior officer' THEN 2
                WHEN u.role = 'officer' THEN 3
                ELSE 4
            END,
            u.created_at DESC 
        LIMIT $per_page OFFSET $offset";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get system logo
$logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
$logo_stmt->execute();
$logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
$logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

// Get statistics for dashboard - updated to include senior officers
$stats_sql = "
    SELECT 
        COUNT(*) as total_users,
        SUM(CASE WHEN role = 'admin' THEN 1 ELSE 0 END) as admin_count,
        SUM(CASE WHEN role = 'senior officer' THEN 1 ELSE 0 END) as senior_officer_count,
        SUM(CASE WHEN role = 'officer' THEN 1 ELSE 0 END) as officer_count,
        SUM(CASE WHEN approval_status = 'Pending' THEN 1 ELSE 0 END) as pending_count,
        SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count
    FROM users
";
$stats_stmt = $conn->prepare($stats_sql);
$stats_stmt->execute();
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Permissions - Crime Management System</title>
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
            --senior: #8b5cf6;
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

        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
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

        .stat-card.primary::before { background: var(--primary); }
        .stat-card.success::before { background: var(--secondary); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.danger::before { background: var(--danger); }
        .stat-card.info::before { background: var(--info); }
        .stat-card.senior::before { background: var(--senior); }

        .stat-number {
            font-size: 1.8rem;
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
            font-size: 1.5rem;
            margin-bottom: 10px;
            opacity: 0.8;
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
            padding: 8px 16px;
            border-radius: 8px;
            font-weight: 500;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
        }

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .filter-controls {
            background: white;
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
        }

        .form-control, .form-select {
            border-radius: 8px;
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
            transition: all 0.3s;
            font-size: 0.9rem;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
        }

        .badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 0.75rem;
        }

        .role-badge.admin {
            background: #e0e7ff;
            color: var(--primary);
        }

        .role-badge.senior-officer {
            background: #f3e8ff;
            color: var(--senior);
        }

        .role-badge.officer {
            background: #dcfce7;
            color: var(--secondary);
        }

        .status-badge.active {
            background: #d1fae5;
            color: var(--secondary);
        }

        .status-badge.inactive {
            background: #fee2e2;
            color: var(--danger);
        }

        .approval-badge.pending {
            background: #fef3c7;
            color: var(--warning);
        }

        .approval-badge.verified {
            background: #d1fae5;
            color: var(--secondary);
        }

        .approval-badge.rejected {
            background: #fee2e2;
            color: var(--danger);
        }

        .action-dropdown {
            min-width: 200px;
        }

        .user-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .user-details {
            line-height: 1.4;
        }

        .user-name {
            font-weight: 600;
            color: var(--dark);
        }

        .user-email {
            font-size: 0.85rem;
            color: #64748b;
        }

        .pagination .page-link {
            border-radius: 8px;
            margin: 0 2px;
            border: 1px solid #e2e8f0;
            color: var(--primary);
        }

        .pagination .page-item.active .page-link {
            background: var(--primary);
            border-color: var(--primary);
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #94a3b8;
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.5;
        }

        .modal-content {
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }

        .role-section {
            border-left: 4px solid;
            padding-left: 15px;
            margin-bottom: 20px;
        }

        .role-section.admin {
            border-left-color: var(--primary);
            background: #f8faff;
        }

        .role-section.senior-officer {
            border-left-color: var(--senior);
            background: #faf5ff;
        }

        .role-section.officer {
            border-left-color: var(--secondary);
            background: #f0fdf4;
        }

        .role-header {
            font-weight: 600;
            margin-bottom: 15px;
            display: flex;
            align-items: center;
            gap: 10px;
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
                    <a class="nav-link" href="analytic.php">
                        <i class="bi bi-bar-chart"></i> Analytics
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
                    <a class="nav-link" href="activity_log.php">
                        <i class="bi bi-clock-history"></i> Activity Log
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="permission.php">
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
                    <a class="nav-link" href="about.php">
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
                    <h4 class="mb-0">User Permissions Management</h4>
                </div>
                <div class="d-flex align-items-center">
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                            <small class="text-muted d-block">Administrator</small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="admin_dashboard.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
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
            <div class="col-md-2 col-6">
                <div class="stat-card primary">
                    <i class="bi bi-people stat-icon text-primary"></i>
                    <div class="stat-number"><?php echo $stats['total_users']; ?></div>
                    <div class="stat-label">Total Users</div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="stat-card success">
                    <i class="bi bi-shield-check stat-icon text-success"></i>
                    <div class="stat-number"><?php echo $stats['admin_count']; ?></div>
                    <div class="stat-label">Administrators</div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="stat-card senior">
                    <i class="bi bi-person-badge stat-icon" style="color: #8b5cf6;"></i>
                    <div class="stat-number"><?php echo $stats['senior_officer_count']; ?></div>
                    <div class="stat-label">Senior Officers</div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="stat-card info">
                    <i class="bi bi-person-badge stat-icon text-info"></i>
                    <div class="stat-number"><?php echo $stats['officer_count']; ?></div>
                    <div class="stat-label">Officers</div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="stat-card warning">
                    <i class="bi bi-clock-history stat-icon text-warning"></i>
                    <div class="stat-number"><?php echo $stats['pending_count']; ?></div>
                    <div class="stat-label">Pending Approval</div>
                </div>
            </div>
            <div class="col-md-2 col-6">
                <div class="stat-card success">
                    <i class="bi bi-check-circle stat-icon text-success"></i>
                    <div class="stat-number"><?php echo $stats['active_count']; ?></div>
                    <div class="stat-label">Active Users</div>
                </div>
            </div>
        </div>

        <!-- Filter Controls -->
        <div class="filter-controls">
            <form method="GET" id="filterForm">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">Search Users</label>
                        <input type="text" class="form-control" name="search" placeholder="Name, email, or badge number..." value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Role</label>
                        <select class="form-select" name="role">
                            <option value="">All Roles</option>
                            <option value="admin" <?php echo $role_filter == 'admin' ? 'selected' : ''; ?>>Administrator</option>
                            <option value="senior officer" <?php echo $role_filter == 'senior officer' ? 'selected' : ''; ?>>Senior Officer</option>
                            <option value="officer" <?php echo $role_filter == 'officer' ? 'selected' : ''; ?>>Officer</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Approval Status</label>
                        <select class="form-select" name="approval_status">
                            <option value="">All Statuses</option>
                            <option value="Pending" <?php echo $approval_filter == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                            <option value="Verified" <?php echo $approval_filter == 'Verified' ? 'selected' : ''; ?>>Verified</option>
                            <option value="Rejected" <?php echo $approval_filter == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Account Status</label>
                        <select class="form-select" name="status">
                            <option value="">All Statuses</option>
                            <option value="active" <?php echo $status_filter == 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo $status_filter == 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">&nbsp;</label>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-funnel me-1"></i> Filter
                            </button>
                        </div>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label">&nbsp;</label>
                        <div class="d-grid">
                            <a href="permission.php" class="btn btn-outline-secondary">Clear</a>
                        </div>
                    </div>
                </div>
                <div class="row mt-3">
                    <div class="col-12">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <span class="text-muted">Showing <?php echo count($users); ?> of <?php echo $total_records; ?> users</span>
                            </div>
                            <div>
                                <?php if (!empty($search) || !empty($role_filter) || !empty($approval_filter) || !empty($status_filter)): ?>
                                    <span class="badge bg-primary">Filtered Results</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <!-- Users Table with Role Sections -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>User Permissions</span>
                <div class="btn-group">
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="refreshPage()">
                        <i class="bi bi-arrow-clockwise"></i> Refresh
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($users)): ?>
                    <div class="empty-state">
                        <i class="bi bi-people"></i>
                        <h5>No users found</h5>
                        <p class="text-muted">No users match your current filters.</p>
                        <?php if (!empty($search) || !empty($role_filter) || !empty($approval_filter) || !empty($status_filter)): ?>
                            <a href="permission.php" class="btn btn-primary mt-2">Clear Filters</a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php
                    // Group users by role
                    $users_by_role = [
                        'admin' => [],
                        'senior officer' => [],
                        'officer' => []
                    ];
                    
                    foreach($users as $user) {
                        $users_by_role[$user['role']][] = $user;
                    }
                    ?>
                    
                    <?php foreach($users_by_role as $role => $role_users): ?>
                        <?php if (!empty($role_users)): ?>
                            <div class="role-section <?php echo str_replace(' ', '-', $role); ?> p-3">
                                <div class="role-header">
                                    <i class="bi bi-<?php 
                                        if ($role == 'admin') echo 'shield-check';
                                        elseif ($role == 'senior officer') echo 'star-fill';
                                        else echo 'person-badge';
                                    ?>"></i>
                                    <span class="text-uppercase">
                                        <?php 
                                        if ($role == 'admin') echo 'Administrators';
                                        elseif ($role == 'senior officer') echo 'Senior Officers';
                                        else echo 'Officers';
                                        ?>
                                        <span class="badge bg-secondary ms-2"><?php echo count($role_users); ?></span>
                                    </span>
                                </div>
                                
                                <div class="table-responsive">
                                    <table class="table table-hover mb-0">
                                        <thead>
                                            <tr>
                                                <th width="25%">User</th>
                                                <th width="10%">Role</th>
                                                <th width="15%">Approval Status</th>
                                                <th width="10%">Account Status</th>
                                                <th width="15%">Region</th>
                                                <th width="15%">Last Login</th>
                                                <th width="10%">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach($role_users as $user): ?>
                                            <tr>
                                                <td>
                                                    <div class="user-info">
                                                        <div class="user-avatar" style="width: 36px; height: 36px; font-size: 0.8rem;">
                                                            <?php echo strtoupper(substr($user['full_name'], 0, 1)); ?>
                                                        </div>
                                                        <div class="user-details">
                                                            <div class="user-name"><?php echo htmlspecialchars($user['full_name']); ?></div>
                                                            <div class="user-email"><?php echo htmlspecialchars($user['email']); ?></div>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span class="badge role-badge <?php echo str_replace(' ', '-', $user['role']); ?>">
                                                        <?php 
                                                        if ($user['role'] == 'admin') echo 'Administrator';
                                                        elseif ($user['role'] == 'senior officer') echo 'Senior Officer';
                                                        else echo 'Officer';
                                                        ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge approval-badge <?php echo strtolower($user['approval_status']); ?>">
                                                        <?php echo htmlspecialchars($user['approval_status']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge status-badge <?php echo $user['is_active'] ? 'active' : 'inactive'; ?>">
                                                        <?php echo $user['is_active'] ? 'Active' : 'Inactive'; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="text-muted">
                                                        <?php echo $user['region_name'] ? htmlspecialchars($user['region_name']) : 'N/A'; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="text-muted" style="font-size: 0.85rem;">
                                                        <?php echo $user['last_login'] ? date('M j, Y g:i A', strtotime($user['last_login'])) : 'Never'; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <div class="dropdown">
                                                        <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                                            <i class="bi bi-gear"></i> Actions
                                                        </button>
                                                        <ul class="dropdown-menu action-dropdown">
                                                            <!-- Role Change -->
                                                            <li>
                                                                <form method="POST" class="d-inline">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <div class="dropdown-item">
                                                                        <label class="form-label small">Change Role:</label>
                                                                        <select name="role" class="form-select form-select-sm" onchange="this.form.submit()" <?php echo $user['id'] == $_SESSION['user_id'] ? 'disabled' : ''; ?>>
                                                                            <option value="officer" <?php echo $user['role'] == 'officer' ? 'selected' : ''; ?>>Officer</option>
                                                                            <option value="senior officer" <?php echo $user['role'] == 'senior officer' ? 'selected' : ''; ?>>Senior Officer</option>
                                                                            <option value="admin" <?php echo $user['role'] == 'admin' ? 'selected' : ''; ?>>Administrator</option>
                                                                        </select>
                                                                        <input type="hidden" name="change_role">
                                                                    </div>
                                                                </form>
                                                            </li>
                                                            <li><hr class="dropdown-divider"></li>
                                                            <!-- Approval Status -->
                                                            <li>
                                                                <form method="POST" class="d-inline">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <div class="dropdown-item">
                                                                        <label class="form-label small">Approval Status:</label>
                                                                        <select name="approval_status" class="form-select form-select-sm" onchange="this.form.submit()">
                                                                            <option value="Pending" <?php echo $user['approval_status'] == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                                                            <option value="Verified" <?php echo $user['approval_status'] == 'Verified' ? 'selected' : ''; ?>>Verified</option>
                                                                            <option value="Rejected" <?php echo $user['approval_status'] == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                                                                        </select>
                                                                        <input type="hidden" name="change_approval">
                                                                    </div>
                                                                </form>
                                                            </li>
                                                            <li><hr class="dropdown-divider"></li>
                                                            <!-- Account Status -->
                                                            <li>
                                                                <form method="POST" class="d-inline">
                                                                    <input type="hidden" name="user_id" value="<?php echo $user['id']; ?>">
                                                                    <input type="hidden" name="current_status" value="<?php echo $user['is_active']; ?>">
                                                                    <button type="submit" name="toggle_active" class="dropdown-item btn btn-sm w-100 text-start" onclick="return confirm('Are you sure you want to <?php echo $user['is_active'] ? 'deactivate' : 'activate'; ?> this user?')">
                                                                        <i class="bi bi-power me-1"></i>
                                                                        <?php echo $user['is_active'] ? 'Deactivate User' : 'Activate User'; ?>
                                                                    </button>
                                                                </form>
                                                            </li>
                                                        </ul>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pagination -->
        <?php if ($total_pages > 1): ?>
        <nav aria-label="User pagination">
            <ul class="pagination justify-content-center">
                <?php if ($page > 1): ?>
                    <li class="page-item">
                        <a class="page-link" href="?<?php echo build_pagination_url($page - 1); ?>" aria-label="Previous">
                            <span aria-hidden="true">&laquo;</span>
                        </a>
                    </li>
                <?php endif; ?>

                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                    <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                        <a class="page-link" href="?<?php echo build_pagination_url($i); ?>"><?php echo $i; ?></a>
                    </li>
                <?php endfor; ?>

                <?php if ($page < $total_pages): ?>
                    <li class="page-item">
                        <a class="page-link" href="?<?php echo build_pagination_url($page + 1); ?>" aria-label="Next">
                            <span aria-hidden="true">&raquo;</span>
                        </a>
                    </li>
                <?php endif; ?>
            </ul>
        </nav>
        <?php endif; ?>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        function refreshPage() {
            window.location.reload();
        }

        // Add confirmation for critical actions
        document.addEventListener('DOMContentLoaded', function() {
            const roleSelects = document.querySelectorAll('select[name="role"]');
            roleSelects.forEach(select => {
                select.addEventListener('change', function() {
                    if (!this.disabled) {
                        if (!confirm('Are you sure you want to change this user\'s role?')) {
                            this.form.reset();
                        }
                    }
                });
            });

            const approvalSelects = document.querySelectorAll('select[name="approval_status"]');
            approvalSelects.forEach(select => {
                select.addEventListener('change', function() {
                    if (!confirm('Are you sure you want to change this user\'s approval status?')) {
                        this.form.reset();
                    }
                });
            });
        });
    </script>
</body>
</html>

<?php
// Helper function to build pagination URLs
function build_pagination_url($page) {
    $params = $_GET;
    $params['page'] = $page;
    return http_build_query($params);
}
?>