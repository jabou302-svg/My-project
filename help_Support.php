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

// Create response_templates table if it doesn't exist
try {
    $createTableSQL = "
    CREATE TABLE IF NOT EXISTS response_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(255) NOT NULL,
        content TEXT NOT NULL,
        category VARCHAR(50) DEFAULT 'general',
        created_by INT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    )";
    $conn->exec($createTableSQL);
} catch(PDOException $e) {
    // Table might already exist, continue
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (isset($_POST['update_request_status'])) {
        $request_id = $_POST['request_id'] ?? '';
        $status = $_POST['status'] ?? '';
        $admin_notes = $_POST['admin_notes'] ?? '';
        
        if (!empty($request_id) && !empty($status)) {
            try {
                $stmt = $conn->prepare("UPDATE help_requests SET status = ?, admin_notes = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                $stmt->execute([$status, $admin_notes, $request_id]);
                
                // Create notification for the user
                $user_stmt = $conn->prepare("SELECT user_id FROM help_requests WHERE id = ?");
                $user_stmt->execute([$request_id]);
                $user_id = $user_stmt->fetch(PDO::FETCH_ASSOC)['user_id'];
                
                $notif_stmt = $conn->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                $message = "Your help request has been updated to: " . ucfirst(str_replace('_', ' ', $status));
                $notif_stmt->execute([$user_id, $message]);
                
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'Help request updated', ?)");
                $log_stmt->execute([$_SESSION['user_id'], "Updated help request ID $request_id to status: $status"]);
                
                $success_message = "Help request status updated successfully!";
            } catch(PDOException $e) {
                $error_message = "Error updating help request: " . $e->getMessage();
            }
        }
    }
    
    if (isset($_POST['bulk_action'])) {
        $action = $_POST['bulk_action'] ?? '';
        $selected_requests = $_POST['selected_requests'] ?? [];
        
        if (!empty($selected_requests) && !empty($action)) {
            try {
                $placeholders = str_repeat('?,', count($selected_requests) - 1) . '?';
                $stmt = $conn->prepare("UPDATE help_requests SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id IN ($placeholders)");
                $stmt->execute(array_merge([$action], $selected_requests));
                
                // Create notifications for users
                foreach($selected_requests as $request_id) {
                    $user_stmt = $conn->prepare("SELECT user_id FROM help_requests WHERE id = ?");
                    $user_stmt->execute([$request_id]);
                    $user_id = $user_stmt->fetch(PDO::FETCH_ASSOC)['user_id'];
                    
                    $notif_stmt = $conn->prepare("INSERT INTO notifications (user_id, message) VALUES (?, ?)");
                    $message = "Your help request has been updated to: " . ucfirst(str_replace('_', ' ', $action));
                    $notif_stmt->execute([$user_id, $message]);
                }
                
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'Bulk help request update', ?)");
                $log_stmt->execute([$_SESSION['user_id'], "Updated " . count($selected_requests) . " help requests to status: $action"]);
                
                $success_message = "Bulk action completed successfully! Updated " . count($selected_requests) . " requests.";
            } catch(PDOException $e) {
                $error_message = "Error performing bulk action: " . $e->getMessage();
            }
        } else {
            $error_message = "Please select requests and an action to perform.";
        }
    }
    
    if (isset($_POST['add_response_template'])) {
        $template_name = $_POST['template_name'] ?? '';
        $template_content = $_POST['template_content'] ?? '';
        $template_category = $_POST['template_category'] ?? 'general';
        
        if (!empty($template_name) && !empty($template_content)) {
            try {
                $stmt = $conn->prepare("INSERT INTO response_templates (name, content, category, created_by) VALUES (?, ?, ?, ?)");
                $stmt->execute([$template_name, $template_content, $template_category, $_SESSION['user_id']]);
                
                $success_message = "Response template '$template_name' has been added successfully!";
            } catch(PDOException $e) {
                $error_message = "Error adding template: " . $e->getMessage();
            }
        } else {
            $error_message = "Please provide both template name and content.";
        }
    }
    
    if (isset($_POST['delete_template'])) {
        $template_id = $_POST['template_id'] ?? '';
        
        if (!empty($template_id)) {
            try {
                $stmt = $conn->prepare("DELETE FROM response_templates WHERE id = ?");
                $stmt->execute([$template_id]);
                
                $success_message = "Template deleted successfully!";
            } catch(PDOException $e) {
                $error_message = "Error deleting template: " . $e->getMessage();
            }
        }
    }
}

// Handle filters and search
$filter_status = $_GET['filter_status'] ?? 'all';
$filter_priority = $_GET['filter_priority'] ?? 'all';
$filter_category = $_GET['filter_category'] ?? 'all';
$search_term = $_GET['search'] ?? '';

// Build WHERE clause for filters
$where_conditions = [];
$params = [];

if ($filter_status !== 'all') {
    $where_conditions[] = "hr.status = ?";
    $params[] = $filter_status;
}

if ($filter_priority !== 'all') {
    $where_conditions[] = "hr.priority = ?";
    $params[] = $filter_priority;
}

if ($filter_category !== 'all') {
    $where_conditions[] = "hr.category = ?";
    $params[] = $filter_category;
}

if (!empty($search_term)) {
    $where_conditions[] = "(hr.subject LIKE ? OR hr.description LIKE ? OR u.full_name LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}

$where_clause = "";
if (!empty($where_conditions)) {
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
}

// Fetch data for the page
$logo_path = "";
$notifications = [];
$unread_count = 0;
$help_requests = [];
$stats = [];
$response_templates = [];

try {
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    if ($logo_result && !empty($logo_result['setting_value'])) {
        $logo_path = $logo_result['setting_value'];
    }

    // Get notifications for admin
    $notif_stmt = $conn->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id IS NULL ORDER BY created_at DESC LIMIT 10");
    $notif_stmt->execute([$_SESSION['user_id']]);
    $notifications = $notif_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Count unread notifications
    $unread_stmt = $conn->prepare("SELECT COUNT(*) as unread_count FROM notifications WHERE (user_id = ? OR user_id IS NULL) AND is_read = 0");
    $unread_stmt->execute([$_SESSION['user_id']]);
    $unread_count = $unread_stmt->fetch(PDO::FETCH_ASSOC)['unread_count'];

    // Fetch all help requests with user information
    $help_stmt = $conn->prepare("
        SELECT hr.*, u.full_name, u.email, u.role, u.badge_number 
        FROM help_requests hr 
        JOIN users u ON hr.user_id = u.id 
        $where_clause
        ORDER BY 
            CASE 
                WHEN hr.priority = 'urgent' THEN 1
                WHEN hr.priority = 'high' THEN 2
                WHEN hr.priority = 'medium' THEN 3
                ELSE 4
            END,
            hr.created_at DESC
    ");
    $help_stmt->execute($params);
    $help_requests = $help_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get statistics
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_requests,
            SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open_requests,
            SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_requests,
            SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) as resolved_requests,
            SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed_requests,
            SUM(CASE WHEN priority = 'urgent' THEN 1 ELSE 0 END) as urgent_requests,
            SUM(CASE WHEN priority = 'high' THEN 1 ELSE 0 END) as high_requests
        FROM help_requests
    ");
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

    // Get response templates
    $template_stmt = $conn->prepare("SELECT * FROM response_templates ORDER BY name");
    $template_stmt->execute();
    $response_templates = $template_stmt->fetchAll(PDO::FETCH_ASSOC);

    // If no templates exist, insert some default ones
    if (empty($response_templates)) {
        $default_templates = [
            ['Password Reset', 'technical', "We've reset your password as requested. Your new temporary password is: TEMP123. Please log in and change it immediately."],
            ['Technical Issue', 'technical', "Our technical team has been notified of the issue you're experiencing. We're working on a fix and will update you as soon as it's resolved."],
            ['Feature Request', 'feature', "Thank you for your feature request. We've added it to our development backlog and will consider it for future updates."],
            ['Training Request', 'general', "We offer training sessions every Tuesday and Thursday. Please let us know which time works best for you."],
            ['Bug Report', 'bug', "Thank you for reporting this bug. Our development team is investigating the issue and will deploy a fix in our next update."]
        ];
        
        foreach($default_templates as $template) {
            $stmt = $conn->prepare("INSERT INTO response_templates (name, category, content, created_by) VALUES (?, ?, ?, ?)");
            $stmt->execute([$template[0], $template[1], $template[2], $_SESSION['user_id']]);
        }
        
        // Refetch templates
        $template_stmt->execute();
        $response_templates = $template_stmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch(PDOException $e) {
    die("Error fetching data: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Help & Support - Admin - Crime Management System</title>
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

        .status-badge {
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 500;
        }

        .status-open {
            background-color: #fef3c7;
            color: #92400e;
        }

        .status-in_progress {
            background-color: #dbeafe;
            color: #1e40af;
        }

        .status-resolved {
            background-color: #d1fae5;
            color: #065f46;
        }

        .status-closed {
            background-color: #e5e7eb;
            color: #374151;
        }

        .priority-badge {
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 500;
        }

        .priority-low {
            background-color: #d1fae5;
            color: #065f46;
        }

        .priority-medium {
            background-color: #fef3c7;
            color: #92400e;
        }

        .priority-high {
            background-color: #fecaca;
            color: #991b1b;
        }

        .priority-urgent {
            background-color: #dc2626;
            color: white;
            font-weight: bold;
        }

        .category-badge {
            padding: 4px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 500;
            background-color: #e0f2fe;
            color: #0369a1;
        }

        .help-request-card {
            border-left: 4px solid var(--primary);
            transition: all 0.3s;
        }

        .help-request-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 15px rgba(0,0,0,0.1);
        }

        .admin-notes {
            background-color: #f8fafc;
            border-left: 3px solid var(--info);
            padding: 10px 15px;
            border-radius: 0 8px 8px 0;
            margin-top: 10px;
        }

        .urgent-row {
            background-color: #fef2f2 !important;
            border-left: 4px solid #dc2626;
        }

        .high-priority-row {
            background-color: #fffbeb !important;
        }

        .template-card {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 10px;
            cursor: pointer;
            transition: all 0.3s;
        }

        .template-card:hover {
            border-color: var(--primary);
            background-color: #f0f9ff;
        }

        .bulk-actions {
            background-color: #f8fafc;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 20px;
            border: 1px dashed #cbd5e1;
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
                    <a class="nav-link active" href="help_Support.php">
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
                    <h4 class="mb-0">Help & Support - Admin Panel</h4>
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

        <!-- Alert Messages -->
        <?php if (isset($success_message)): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-check-circle me-2"></i> <?php echo $success_message; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle me-2"></i> <?php echo $error_message; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Support Statistics -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $stats['total_requests']; ?></div>
                    <div class="stat-label">Total Help Requests</div>
                    <i class="bi bi-question-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['open_requests']; ?></div>
                    <div class="stat-label">Open Requests</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $stats['in_progress_requests']; ?></div>
                    <div class="stat-label">In Progress</div>
                    <i class="bi bi-gear stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card danger">
                    <div class="stat-number"><?php echo $stats['urgent_requests'] + $stats['high_requests']; ?></div>
                    <div class="stat-label">Urgent/High Priority</div>
                    <i class="bi bi-exclamation-triangle stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Filters and Search -->
        <div class="card mb-4">
            <div class="card-header">
                <i class="bi bi-funnel me-2"></i> Filter Help Requests
            </div>
            <div class="card-body">
                <form method="GET" action="" class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="filter_status">
                            <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="open" <?php echo $filter_status === 'open' ? 'selected' : ''; ?>>Open</option>
                            <option value="in_progress" <?php echo $filter_status === 'in_progress' ? 'selected' : ''; ?>>In Progress</option>
                            <option value="resolved" <?php echo $filter_status === 'resolved' ? 'selected' : ''; ?>>Resolved</option>
                            <option value="closed" <?php echo $filter_status === 'closed' ? 'selected' : ''; ?>>Closed</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Priority</label>
                        <select class="form-select" name="filter_priority">
                            <option value="all" <?php echo $filter_priority === 'all' ? 'selected' : ''; ?>>All Priorities</option>
                            <option value="urgent" <?php echo $filter_priority === 'urgent' ? 'selected' : ''; ?>>Urgent</option>
                            <option value="high" <?php echo $filter_priority === 'high' ? 'selected' : ''; ?>>High</option>
                            <option value="medium" <?php echo $filter_priority === 'medium' ? 'selected' : ''; ?>>Medium</option>
                            <option value="low" <?php echo $filter_priority === 'low' ? 'selected' : ''; ?>>Low</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Category</label>
                        <select class="form-select" name="filter_category">
                            <option value="all" <?php echo $filter_category === 'all' ? 'selected' : ''; ?>>All Categories</option>
                            <option value="technical" <?php echo $filter_category === 'technical' ? 'selected' : ''; ?>>Technical</option>
                            <option value="feature" <?php echo $filter_category === 'feature' ? 'selected' : ''; ?>>Feature Request</option>
                            <option value="bug" <?php echo $filter_category === 'bug' ? 'selected' : ''; ?>>Bug Report</option>
                            <option value="general" <?php echo $filter_category === 'general' ? 'selected' : ''; ?>>General</option>
                            <option value="other" <?php echo $filter_category === 'other' ? 'selected' : ''; ?>>Other</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Search</label>
                        <input type="text" class="form-control" name="search" value="<?php echo htmlspecialchars($search_term); ?>" placeholder="Search requests...">
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-funnel me-1"></i> Apply Filters
                        </button>
                        <a href="help_Support.php" class="btn btn-outline-secondary">
                            <i class="bi bi-arrow-clockwise me-1"></i> Reset
                        </a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Bulk Actions -->
        <form method="POST" action="" id="bulkActionForm">
            <div class="bulk-actions">
                <div class="row align-items-center">
                    <div class="col-md-4">
                        <h6 class="mb-0"><i class="bi bi-check-all me-2"></i> Bulk Actions</h6>
                    </div>
                    <div class="col-md-4">
                        <select class="form-select" name="bulk_action" id="bulkActionSelect">
                            <option value="">Select Action</option>
                            <option value="open">Mark as Open</option>
                            <option value="in_progress">Mark as In Progress</option>
                            <option value="resolved">Mark as Resolved</option>
                            <option value="closed">Mark as Closed</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <button type="submit" class="btn btn-primary w-100" id="bulkActionButton" disabled>
                            <i class="bi bi-play-circle me-1"></i> Apply to Selected
                        </button>
                    </div>
                </div>
            </div>

            <!-- Help Requests Table -->
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>
                        <i class="bi bi-list-check me-2"></i> All Help Requests
                        <span class="badge bg-primary"><?php echo count($help_requests); ?> requests</span>
                    </span>
                    <div>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#responseTemplatesModal">
                            <i class="bi bi-journal-text me-1"></i> Response Templates
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <?php if (empty($help_requests)): ?>
                        <div class="text-center py-5">
                            <i class="bi bi-inbox display-4 text-muted"></i>
                            <p class="mt-3 text-muted">No help requests found matching your criteria.</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th width="40">
                                            <input type="checkbox" id="selectAllCheckbox">
                                        </th>
                                        <th>ID</th>
                                        <th>User</th>
                                        <th>Subject</th>
                                        <th>Category</th>
                                        <th>Priority</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($help_requests as $request): ?>
                                        <tr class="<?php echo $request['priority'] === 'urgent' ? 'urgent-row' : ($request['priority'] === 'high' ? 'high-priority-row' : ''); ?>">
                                            <td>
                                                <input type="checkbox" class="request-checkbox" name="selected_requests[]" value="<?php echo $request['id']; ?>">
                                            </td>
                                            <td>#<?php echo $request['id']; ?></td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <div class="user-avatar me-2" style="width: 30px; height: 30px; font-size: 0.8rem;">
                                                        <?php echo strtoupper(substr($request['full_name'], 0, 1)); ?>
                                                    </div>
                                                    <div>
                                                        <div class="fw-medium"><?php echo htmlspecialchars($request['full_name']); ?></div>
                                                        <small class="text-muted"><?php echo $request['role']; ?></small>
                                                    </div>
                                                </div>
                                            </td>
                                            <td><?php echo htmlspecialchars($request['subject']); ?></td>
                                            <td><span class="category-badge"><?php echo ucfirst($request['category']); ?></span></td>
                                            <td>
                                                <span class="priority-badge priority-<?php echo $request['priority']; ?>">
                                                    <?php echo ucfirst($request['priority']); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="status-badge status-<?php echo $request['status']; ?>">
                                                    <?php echo ucfirst(str_replace('_', ' ', $request['status'])); ?>
                                                </span>
                                            </td>
                                            <td><?php echo date('M j, Y', strtotime($request['created_at'])); ?></td>
                                            <td>
                                                <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#adminRequestModal<?php echo $request['id']; ?>">
                                                    <i class="bi bi-pencil"></i> Manage
                                                </button>
                                            </td>
                                        </tr>
                                        
                                        <!-- Admin Request Management Modal -->
                                        <div class="modal fade" id="adminRequestModal<?php echo $request['id']; ?>" tabindex="-1" aria-labelledby="adminRequestModalLabel<?php echo $request['id']; ?>" aria-hidden="true">
                                            <div class="modal-dialog modal-lg">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="adminRequestModalLabel<?php echo $request['id']; ?>">
                                                            Manage Help Request #<?php echo $request['id']; ?>
                                                        </h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <form method="POST" action="">
                                                        <div class="modal-body">
                                                            <div class="row mb-3">
                                                                <div class="col-md-6">
                                                                    <strong>User:</strong> 
                                                                    <div class="d-flex align-items-center mt-1">
                                                                        <div class="user-avatar me-2" style="width: 30px; height: 30px; font-size: 0.8rem;">
                                                                            <?php echo strtoupper(substr($request['full_name'], 0, 1)); ?>
                                                                        </div>
                                                                        <div>
                                                                            <div><?php echo htmlspecialchars($request['full_name']); ?></div>
                                                                            <small class="text-muted"><?php echo $request['role']; ?> (Badge: <?php echo $request['badge_number']; ?>)</small>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                                <div class="col-md-6">
                                                                    <strong>Contact:</strong> 
                                                                    <div class="mt-1">
                                                                        <div><?php echo htmlspecialchars($request['email']); ?></div>
                                                                        <small class="text-muted">Submitted: <?php echo date('M j, Y g:i A', strtotime($request['created_at'])); ?></small>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                            <div class="row mb-3">
                                                                <div class="col-md-4">
                                                                    <strong>Category:</strong> 
                                                                    <span class="category-badge"><?php echo ucfirst($request['category']); ?></span>
                                                                </div>
                                                                <div class="col-md-4">
                                                                    <strong>Priority:</strong> 
                                                                    <span class="priority-badge priority-<?php echo $request['priority']; ?>">
                                                                        <?php echo ucfirst($request['priority']); ?>
                                                                    </span>
                                                                </div>
                                                                <div class="col-md-4">
                                                                    <strong>Current Status:</strong> 
                                                                    <span class="status-badge status-<?php echo $request['status']; ?>">
                                                                        <?php echo ucfirst(str_replace('_', ' ', $request['status'])); ?>
                                                                    </span>
                                                                </div>
                                                            </div>
                                                            
                                                            <div class="mb-3">
                                                                <strong>Subject:</strong>
                                                                <div class="border rounded p-2 mt-1 bg-light">
                                                                    <?php echo htmlspecialchars($request['subject']); ?>
                                                                </div>
                                                            </div>
                                                            
                                                            <div class="mb-3">
                                                                <strong>Description:</strong>
                                                                <div class="border rounded p-3 mt-2 bg-light">
                                                                    <?php echo nl2br(htmlspecialchars($request['description'])); ?>
                                                                </div>
                                                            </div>
                                                            
                                                            <div class="row mb-3">
                                                                <div class="col-md-6">
                                                                    <label for="status<?php echo $request['id']; ?>" class="form-label">Update Status</label>
                                                                    <select class="form-select" id="status<?php echo $request['id']; ?>" name="status">
                                                                        <option value="open" <?php echo $request['status'] === 'open' ? 'selected' : ''; ?>>Open</option>
                                                                        <option value="in_progress" <?php echo $request['status'] === 'in_progress' ? 'selected' : ''; ?>>In Progress</option>
                                                                        <option value="resolved" <?php echo $request['status'] === 'resolved' ? 'selected' : ''; ?>>Resolved</option>
                                                                        <option value="closed" <?php echo $request['status'] === 'closed' ? 'selected' : ''; ?>>Closed</option>
                                                                    </select>
                                                                </div>
                                                            </div>
                                                            
                                                            <div class="mb-3">
                                                                <label for="admin_notes<?php echo $request['id']; ?>" class="form-label">Admin Response</label>
                                                                <textarea class="form-control" id="admin_notes<?php echo $request['id']; ?>" name="admin_notes" rows="4" placeholder="Add your response or notes for the user..."><?php echo htmlspecialchars($request['admin_notes'] ?? ''); ?></textarea>
                                                                <div class="form-text">This response will be visible to the user and will be sent as a notification.</div>
                                                            </div>

                                                            <div class="mb-3">
                                                                <label class="form-label">Quick Response Templates</label>
                                                                <div>
                                                                    <?php foreach($response_templates as $template): ?>
                                                                        <button type="button" class="btn btn-sm btn-outline-secondary mb-1 template-btn" data-template="<?php echo htmlspecialchars($template['content']); ?>">
                                                                            <?php echo htmlspecialchars($template['name']); ?>
                                                                        </button>
                                                                    <?php endforeach; ?>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <input type="hidden" name="request_id" value="<?php echo $request['id']; ?>">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" name="update_request_status" class="btn btn-primary">Update Request</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </form>

        <!-- Response Templates Modal -->
        <div class="modal fade" id="responseTemplatesModal" tabindex="-1" aria-labelledby="responseTemplatesModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="responseTemplatesModalLabel">
                            <i class="bi bi-journal-text me-2"></i> Response Templates
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row">
                            <?php foreach($response_templates as $template): ?>
                                <div class="col-md-6 mb-3">
                                    <div class="template-card">
                                        <div class="d-flex justify-content-between align-items-start mb-2">
                                            <h6 class="mb-0"><?php echo htmlspecialchars($template['name']); ?></h6>
                                            <form method="POST" action="" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this template?');">
                                                <input type="hidden" name="template_id" value="<?php echo $template['id']; ?>">
                                                <button type="submit" name="delete_template" class="btn btn-sm btn-outline-danger">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                        <p class="small text-muted mb-2"><?php echo htmlspecialchars($template['content']); ?></p>
                                        <button type="button" class="btn btn-sm btn-outline-primary copy-template" data-template="<?php echo htmlspecialchars($template['content']); ?>">
                                            <i class="bi bi-clipboard me-1"></i> Copy to Clipboard
                                        </button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        
                        <hr>
                        
                        <h6 class="mb-3">Add New Template</h6>
                        <form method="POST" action="">
                            <div class="mb-3">
                                <label for="template_name" class="form-label">Template Name</label>
                                <input type="text" class="form-control" id="template_name" name="template_name" placeholder="e.g., Password Reset Response" required>
                            </div>
                            <div class="mb-3">
                                <label for="template_category" class="form-label">Category</label>
                                <select class="form-select" id="template_category" name="template_category">
                                    <option value="general">General</option>
                                    <option value="technical">Technical</option>
                                    <option value="feature">Feature Request</option>
                                    <option value="bug">Bug Report</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="template_content" class="form-label">Template Content</label>
                                <textarea class="form-control" id="template_content" name="template_content" rows="4" placeholder="Enter the template content..." required></textarea>
                            </div>
                            <div class="d-grid">
                                <button type="submit" name="add_response_template" class="btn btn-primary">
                                    <i class="bi bi-plus-circle me-1"></i> Add Template
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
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

        // Bulk actions functionality
        document.addEventListener('DOMContentLoaded', function() {
            const selectAllCheckbox = document.getElementById('selectAllCheckbox');
            const requestCheckboxes = document.querySelectorAll('.request-checkbox');
            const bulkActionSelect = document.getElementById('bulkActionSelect');
            const bulkActionButton = document.getElementById('bulkActionButton');
            
            // Select all functionality
            if (selectAllCheckbox) {
                selectAllCheckbox.addEventListener('change', function() {
                    requestCheckboxes.forEach(checkbox => {
                        checkbox.checked = selectAllCheckbox.checked;
                    });
                    updateBulkActionButton();
                });
            }
            
            // Individual checkbox change
            requestCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    updateBulkActionButton();
                    // Update select all checkbox state
                    if (selectAllCheckbox) {
                        const allChecked = Array.from(requestCheckboxes).every(cb => cb.checked);
                        const someChecked = Array.from(requestCheckboxes).some(cb => cb.checked);
                        selectAllCheckbox.checked = allChecked;
                        selectAllCheckbox.indeterminate = someChecked && !allChecked;
                    }
                });
            });
            
            // Bulk action select change
            if (bulkActionSelect) {
                bulkActionSelect.addEventListener('change', function() {
                    updateBulkActionButton();
                });
            }
            
            function updateBulkActionButton() {
                if (!bulkActionButton) return;
                
                const hasSelection = Array.from(requestCheckboxes).some(cb => cb.checked);
                const hasAction = bulkActionSelect ? bulkActionSelect.value !== '' : false;
                
                bulkActionButton.disabled = !(hasSelection && hasAction);
            }
            
            // Template buttons in modals
            document.querySelectorAll('.template-btn').forEach(button => {
                button.addEventListener('click', function() {
                    const template = this.getAttribute('data-template');
                    const textarea = this.closest('.modal').querySelector('textarea[name="admin_notes"]');
                    if (textarea) {
                        textarea.value = template;
                        // Focus the textarea
                        textarea.focus();
                    }
                });
            });
            
            // Copy template to clipboard
            document.querySelectorAll('.copy-template').forEach(button => {
                button.addEventListener('click', function() {
                    const template = this.getAttribute('data-template');
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(template).then(() => {
                            // Show feedback
                            const originalText = this.innerHTML;
                            this.innerHTML = '<i class="bi bi-check me-1"></i> Copied!';
                            setTimeout(() => {
                                this.innerHTML = originalText;
                            }, 2000);
                        }).catch(err => {
                            console.error('Failed to copy: ', err);
                            fallbackCopyToClipboard(template, this);
                        });
                    } else {
                        fallbackCopyToClipboard(template, this);
                    }
                });
            });
            
            function fallbackCopyToClipboard(text, button) {
                const textArea = document.createElement("textarea");
                textArea.value = text;
                textArea.style.position = "fixed";
                textArea.style.left = "-999999px";
                textArea.style.top = "-999999px";
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                try {
                    document.execCommand('copy');
                    // Show feedback
                    const originalText = button.innerHTML;
                    button.innerHTML = '<i class="bi bi-check me-1"></i> Copied!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                } catch (err) {
                    console.error('Fallback: Oops, unable to copy', err);
                    alert('Failed to copy to clipboard');
                }
                document.body.removeChild(textArea);
            }
            
            // Form validation for bulk actions
            const bulkActionForm = document.getElementById('bulkActionForm');
            if (bulkActionForm) {
                bulkActionForm.addEventListener('submit', function(e) {
                    const selectedRequests = document.querySelectorAll('.request-checkbox:checked');
                    const action = document.getElementById('bulkActionSelect').value;
                    
                    if (selectedRequests.length === 0) {
                        e.preventDefault();
                        alert('Please select at least one request to perform the action.');
                        return false;
                    }
                    
                    if (!action) {
                        e.preventDefault();
                        alert('Please select an action to perform.');
                        return false;
                    }
                    
                    return confirm(`Are you sure you want to update ${selectedRequests.length} request(s) to "${action}"?`);
                });
            }
            
            // Initialize bulk action button state
            updateBulkActionButton();
        });
    </script>
</body>
</html>