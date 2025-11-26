<?php
session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';
$database = new Database();
$conn = $database->getConnection();

// Handle user actions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Approve/Reject Officer
    if (isset($_POST['approve_officer'])) {
        $user_id = $_POST['user_id'];
        $action = $_POST['action'];
        
        $status = $action === 'approve' ? 'Verified' : 'Rejected';
        $stmt = $conn->prepare("UPDATE users SET approval_status = ? WHERE id = ?");
        if ($stmt->execute([$status, $user_id])) {
            $_SESSION['success'] = "Officer {$action}d successfully!";
            
            // Log the activity - function is now in db_connection.php
            logActivity($conn, $_SESSION['user_id'], "Officer {$action}d", "Officer ID {$user_id} was {$action}d by admin");
        } else {
            $_SESSION['error'] = "Failed to {$action} officer.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Update User Status
    if (isset($_POST['update_status'])) {
        $user_id = $_POST['user_id'];
        $is_active = $_POST['is_active'];
        
        $stmt = $conn->prepare("UPDATE users SET is_active = ? WHERE id = ?");
        if ($stmt->execute([$is_active, $user_id])) {
            $_SESSION['success'] = "User status updated successfully!";
            
            // Log the activity
            $status_text = $is_active ? 'activated' : 'deactivated';
            logActivity($conn, $_SESSION['user_id'], "User {$status_text}", "User ID {$user_id} was {$status_text} by admin");
        } else {
            $_SESSION['error'] = "Failed to update user status.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Delete User
    if (isset($_POST['delete_user'])) {
        $user_id = $_POST['user_id'];
        
        // Prevent admin from deleting themselves
        if ($user_id == $_SESSION['user_id']) {
            $_SESSION['error'] = "You cannot delete your own account!";
            header("Location: user_management.php");
            exit();
        }
        
        $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
        if ($stmt->execute([$user_id])) {
            $_SESSION['success'] = "User deleted successfully!";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "User deleted", "User ID {$user_id} was deleted by admin");
        } else {
            $_SESSION['error'] = "Failed to delete user.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Edit User
    if (isset($_POST['edit_user'])) {
        $user_id = $_POST['user_id'];
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $role = $_POST['role'];
        
        // For admin/senior officer users, set officer-specific fields to null and auto-verify
        if ($role === 'admin' || $role === 'senior officer') {
            $police_station = null;
            $region_id = null;
            $approval_status = 'Verified'; // Admins and senior officers are automatically verified
        } else {
            $police_station = trim($_POST['police_station']);
            $region_id = $_POST['region_id'];
            // Keep existing approval status for officers unless changed
            $current_user_stmt = $conn->prepare("SELECT approval_status FROM users WHERE id = ?");
            $current_user_stmt->execute([$user_id]);
            $current_user = $current_user_stmt->fetch(PDO::FETCH_ASSOC);
            $approval_status = $current_user['approval_status'];
        }
        
        // Update query without officer_rank and badge_number
        $stmt = $conn->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, police_station = ?, region_id = ?, role = ?, approval_status = ? WHERE id = ?");
        if ($stmt->execute([$full_name, $email, $phone, $police_station, $region_id, $role, $approval_status, $user_id])) {
            $_SESSION['success'] = "User updated successfully!";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "User updated", "User ID {$user_id} was updated by admin");
        } else {
            $_SESSION['error'] = "Failed to update user.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Reset User Password
    if (isset($_POST['reset_password'])) {
        $user_id = $_POST['user_id'];
        
        // Prevent admin from resetting their own password
        if ($user_id == $_SESSION['user_id']) {
            $_SESSION['error'] = "You cannot reset your own password using this feature!";
            header("Location: user_management.php");
            exit();
        }
        
        // Generate a temporary password
        $temporary_password = generateTemporaryPassword();
        $password_hash = password_hash($temporary_password, PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        if ($stmt->execute([$password_hash, $user_id])) {
            $_SESSION['success'] = "Password reset successfully! Temporary password: <strong>{$temporary_password}</strong> - Please inform the user to change it immediately.";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "Password reset", "Password was reset for User ID {$user_id} by admin");
            
            // Store the temporary password in session to show in modal
            $_SESSION['temp_password'] = $temporary_password;
            $_SESSION['reset_user_id'] = $user_id;
        } else {
            $_SESSION['error'] = "Failed to reset password.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Handle Add Admin/Senior Officer
    if (isset($_POST['add_admin'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $role = $_POST['role'];
        
        // Generate a temporary password
        $temporary_password = generateTemporaryPassword();
        $password_hash = password_hash($temporary_password, PASSWORD_DEFAULT);
        
        // Insert query without officer_rank and badge_number
        $stmt = $conn->prepare("INSERT INTO users (full_name, email, phone, password_hash, role, approval_status, is_active) VALUES (?, ?, ?, ?, ?, 'Verified', 1)");
        if ($stmt->execute([$full_name, $email, $phone, $password_hash, $role])) {
            $new_user_id = $conn->lastInsertId();
            $_SESSION['success'] = "{$role} added successfully! Temporary password: <strong>{$temporary_password}</strong> - Please inform the user to change it immediately.";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "{$role} added", "New {$role} ID {$new_user_id} was added by admin");
            
            // Store the temporary password in session to show in modal
            $_SESSION['temp_password'] = $temporary_password;
            $_SESSION['new_user_id'] = $new_user_id;
        } else {
            $_SESSION['error'] = "Failed to add {$role}.";
        }
        header("Location: user_management.php");
        exit();
    }
    
    // Handle Logo Upload
    if (isset($_POST['upload_logo'])) {
        if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/logos/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            $file_extension = pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION);
            $file_name = uniqid() . '_' . $_FILES['logo']['name'];
            $file_path = $upload_dir . $file_name;
            
            // Check if file is an image
            $allowed_types = ['jpg', 'jpeg', 'png', 'gif'];
            if (in_array(strtolower($file_extension), $allowed_types)) {
                if (move_uploaded_file($_FILES['logo']['tmp_name'], $file_path)) {
                    // Update system settings
                    $stmt = $conn->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = 'system_logo'");
                    if ($stmt->execute([$file_path])) {
                        $_SESSION['success'] = "Logo uploaded successfully!";
                        logActivity($conn, $_SESSION['user_id'], "Logo uploaded", "System logo was updated by admin");
                    } else {
                        $_SESSION['error'] = "Failed to update logo in database.";
                    }
                } else {
                    $_SESSION['error'] = "Failed to upload logo.";
                }
            } else {
                $_SESSION['error'] = "Invalid file type. Please upload JPG, JPEG, PNG, or GIF files only.";
            }
        } else {
            $_SESSION['error'] = "Please select a logo file to upload.";
        }
        header("Location: user_management.php");
        exit();
    }
}

// Function to generate temporary password
function generateTemporaryPassword($length = 10) {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $password;
}

// REMOVED: logActivity() function is now in db_connection.php

// Fetch users with filters
$role_filter = $_GET['role'] ?? 'all';
$status_filter = $_GET['status'] ?? 'all';
$search_term = $_GET['search'] ?? '';

$query = "SELECT u.*, r.name as region_name FROM users u LEFT JOIN regions r ON u.region_id = r.id WHERE 1=1";
$params = [];

if ($role_filter !== 'all') {
    $query .= " AND u.role = ?";
    $params[] = $role_filter;
}

if ($status_filter !== 'all') {
    if ($status_filter === 'active') {
        $query .= " AND u.is_active = 1";
    } elseif ($status_filter === 'inactive') {
        $query .= " AND u.is_active = 0";
    } elseif ($status_filter === 'pending') {
        $query .= " AND u.approval_status = 'Pending'";
    } elseif ($status_filter === 'verified') {
        $query .= " AND u.approval_status = 'Verified'";
    } elseif ($status_filter === 'rejected') {
        $query .= " AND u.approval_status = 'Rejected'";
    }
}

if (!empty($search_term)) {
    $query .= " AND (u.full_name LIKE ? OR u.email LIKE ? OR u.police_station LIKE ?)";
    $search_like = "%$search_term%";
    $params[] = $search_like;
    $params[] = $search_like;
    $params[] = $search_like;
}

$query .= " ORDER BY u.created_at DESC";

$stmt = $conn->prepare($query);
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get regions for forms
$regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
$regions_stmt->execute();
$regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get statistics for filters
$total_users = count($users);
$total_admins = 0;
$total_officers = 0;
$total_senior_officers = 0;
$pending_approvals = 0;

foreach ($users as $user) {
    if ($user['role'] === 'admin') $total_admins++;
    if ($user['role'] === 'officer') {
        $total_officers++;
        if ($user['approval_status'] === 'Pending') $pending_approvals++;
    }
    if ($user['role'] === 'senior officer') {
        $total_senior_officers++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - Crime Management System</title>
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
        .stat-card.purple::before { background: #8b5cf6; }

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

        .filter-section {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }

        .officer-fields {
            transition: all 0.3s;
        }

        .password-display {
            background: #f8f9fa;
            border: 2px dashed #dee2e6;
            border-radius: 8px;
            padding: 15px;
            margin: 15px 0;
            font-family: monospace;
            font-size: 1.1rem;
            text-align: center;
            word-break: break-all;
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
                    <h4 class="mb-0">User Management</h4>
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
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_users; ?></div>
                    <div class="stat-label">Total Users</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $total_admins; ?></div>
                    <div class="stat-label">Administrators</div>
                    <i class="bi bi-person-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $total_officers; ?></div>
                    <div class="stat-label">Officers</div>
                    <i class="bi bi-shield-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-2">
                <div class="stat-card purple">
                    <div class="stat-number"><?php echo $total_senior_officers; ?></div>
                    <div class="stat-label">Senior Officers</div>
                    <i class="bi bi-shield-shaded stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $pending_approvals; ?></div>
                    <div class="stat-label">Pending Approvals</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Filters Section -->
        <div class="filter-section">
            <form method="GET" action="">
                <div class="row g-3">
                    <div class="col-md-3">
                        <label class="form-label">Role</label>
                        <select class="form-select" name="role">
                            <option value="all" <?php echo $role_filter === 'all' ? 'selected' : ''; ?>>All Roles</option>
                            <option value="admin" <?php echo $role_filter === 'admin' ? 'selected' : ''; ?>>Administrators</option>
                            <option value="officer" <?php echo $role_filter === 'officer' ? 'selected' : ''; ?>>Officers</option>
                            <option value="senior officer" <?php echo $role_filter === 'senior officer' ? 'selected' : ''; ?>>Senior Officers</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="status">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Status</option>
                            <option value="active" <?php echo $status_filter === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo $status_filter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                            <option value="pending" <?php echo $status_filter === 'pending' ? 'selected' : ''; ?>>Pending Approval</option>
                            <option value="verified" <?php echo $status_filter === 'verified' ? 'selected' : ''; ?>>Verified</option>
                            <option value="rejected" <?php echo $status_filter === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Search</label>
                        <input type="text" class="form-control" name="search" placeholder="Search by name, email, police station..." value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100">Apply Filters</button>
                    </div>
                </div>
            </form>
        </div>

        <!-- Users Table -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>User Management</span>
                <span class="badge bg-primary"><?php echo $total_users; ?> users</span>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Contact</th>
                                <th>Role</th>
                                <th>Police Station</th>
                                <th>Region</th>
                                <th>Status</th>
                                <th>Approval</th>
                                <th>Last Login</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($users as $user): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <div class="user-avatar me-2">
                                            <?php echo strtoupper(substr($user['full_name'], 0, 1)); ?>
                                        </div>
                                        <div>
                                            <div class="fw-bold"><?php echo htmlspecialchars($user['full_name']); ?></div>
                                            <small class="text-muted">Joined: <?php echo date('M j, Y', strtotime($user['created_at'])); ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div><?php echo htmlspecialchars($user['email']); ?></div>
                                    <small class="text-muted"><?php echo htmlspecialchars($user['phone'] ?? 'N/A'); ?></small>
                                </td>
                                <td>
                                    <span class="badge <?php 
                                        echo $user['role'] === 'admin' ? 'bg-danger' : 
                                             ($user['role'] === 'senior officer' ? 'bg-warning' : 'bg-info'); 
                                    ?>">
                                        <?php echo ucfirst($user['role']); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($user['police_station'] && ($user['role'] === 'officer' || $user['role'] === 'senior officer')): ?>
                                        <small class="text-muted"><?php echo htmlspecialchars($user['police_station']); ?></small>
                                    <?php else: ?>
                                        <span class="text-muted">N/A</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($user['region_name'] ?? 'N/A'); ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $user['is_active'] ? 'bg-success' : 'bg-secondary'; ?>">
                                        <?php echo $user['is_active'] ? 'Active' : 'Inactive'; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($user['role'] === 'officer'): ?>
                                        <span class="badge 
                                            <?php 
                                            switch($user['approval_status']) {
                                                case 'Verified': echo 'bg-success'; break;
                                                case 'Pending': echo 'bg-warning'; break;
                                                case 'Rejected': echo 'bg-danger'; break;
                                                default: echo 'bg-secondary';
                                            }
                                            ?>">
                                            <?php echo $user['approval_status']; ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Auto-Verified</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($user['last_login']): ?>
                                        <?php echo date('M j, g:i A', strtotime($user['last_login'])); ?>
                                    <?php else: ?>
                                        <span class="text-muted">Never</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="btn-group">
                                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editUserModal" 
                                                onclick="editUser(<?php echo htmlspecialchars(json_encode($user)); ?>)">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <?php if ($user['role'] === 'officer' && $user['approval_status'] === 'Pending'): ?>
                                            <button class="btn btn-sm btn-outline-success" onclick="approveOfficer(<?php echo $user['id']; ?>, 'approve')">
                                                <i class="bi bi-check-lg"></i>
                                            </button>
                                            <button class="btn btn-sm btn-outline-danger" onclick="approveOfficer(<?php echo $user['id']; ?>, 'reject')">
                                                <i class="bi bi-x-lg"></i>
                                            </button>
                                        <?php endif; ?>
                                        <button class="btn btn-sm btn-outline-<?php echo $user['is_active'] ? 'warning' : 'success'; ?>" 
                                                onclick="toggleStatus(<?php echo $user['id']; ?>, <?php echo $user['is_active'] ? 0 : 1; ?>)">
                                            <i class="bi bi-<?php echo $user['is_active'] ? 'pause' : 'play'; ?>"></i>
                                        </button>
                                        <!-- Password Reset Button -->
                                        <?php if ($user['id'] != $_SESSION['user_id']): ?>
                                            <button class="btn btn-sm btn-outline-info" onclick="resetPassword(<?php echo $user['id']; ?>, '<?php echo htmlspecialchars($user['full_name']); ?>')">
                                                <i class="bi bi-key"></i>
                                            </button>
                                            <button class="btn btn-sm btn-outline-danger" onclick="deleteUser(<?php echo $user['id']; ?>)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($users)): ?>
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    <i class="bi bi-people display-4 d-block mb-2"></i>
                                    No users found matching your criteria
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Add Admin/Senior Officer Modal -->
    <div class="modal fade" id="addAdminModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add Admin/Senior Officer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="add_admin" value="1">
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
                            <input type="tel" class="form-control" name="phone">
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
                        <button type="submit" class="btn btn-primary">Add User</button>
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
                    <input type="hidden" name="upload_logo" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Select Logo</label>
                            <input type="file" class="form-control" name="logo" accept=".jpg,.jpeg,.png,.gif" required>
                            <div class="form-text">Supported formats: JPG, JPEG, PNG, GIF. Max file size: 2MB</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Upload Logo</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit User Modal -->
    <div class="modal fade" id="editUserModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit User</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="user_id" id="edit_user_id">
                    <input type="hidden" name="edit_user" value="1">
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Full Name</label>
                                    <input type="text" class="form-control" name="full_name" id="edit_full_name" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" class="form-control" name="email" id="edit_email" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="tel" class="form-control" name="phone" id="edit_phone">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Role</label>
                                    <select class="form-select" name="role" id="edit_role" required onchange="toggleOfficerFields()">
                                        <option value="admin">Administrator</option>
                                        <option value="officer">Officer</option>
                                        <option value="senior officer">Senior Officer</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="row officer-fields" id="officerFieldsSection">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Police Station</label>
                                    <input type="text" class="form-control" name="police_station" id="edit_police_station">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Region</label>
                                    <select class="form-select" name="region_id" id="edit_region_id">
                                        <option value="">Select Region</option>
                                        <?php foreach($regions as $region): ?>
                                            <option value="<?php echo $region['id']; ?>"><?php echo htmlspecialchars($region['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Update User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Password Reset Confirmation Modal -->
    <div class="modal fade" id="resetPasswordModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Reset Password</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="user_id" id="reset_user_id">
                    <input type="hidden" name="reset_password" value="1">
                    <div class="modal-body">
                        <p>Are you sure you want to reset the password for <strong id="reset_user_name"></strong>?</p>
                        <p class="text-warning">A temporary password will be generated and displayed. The user will need to change it upon next login.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Password Display Modal -->
    <?php if (isset($_SESSION['temp_password']) && isset($_SESSION['reset_user_id'])): ?>
    <div class="modal fade" id="passwordDisplayModal" tabindex="-1" data-bs-backdrop="static">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Password Reset Successful</h5>
                </div>
                <div class="modal-body">
                    <p>The password has been reset successfully for the user.</p>
                    <p><strong>Important:</strong> Please provide this temporary password to the user and instruct them to change it immediately upon login.</p>
                    
                    <div class="password-display">
                        <strong><?php echo $_SESSION['temp_password']; ?></strong>
                    </div>
                    
                    <div class="alert alert-warning mt-3">
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        <strong>Security Notice:</strong> This password will not be shown again. Make sure to copy it now.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" onclick="copyPassword()">
                        <i class="bi bi-clipboard me-1"></i> Copy Password
                    </button>
                    <button type="button" class="btn btn-success" data-bs-dismiss="modal">Done</button>
                </div>
            </div>
        </div>
    </div>
    <?php 
        unset($_SESSION['temp_password']);
        unset($_SESSION['reset_user_id']);
    endif; ?>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        function editUser(user) {
            document.getElementById('edit_user_id').value = user.id;
            document.getElementById('edit_full_name').value = user.full_name;
            document.getElementById('edit_email').value = user.email;
            document.getElementById('edit_phone').value = user.phone || '';
            document.getElementById('edit_role').value = user.role;
            document.getElementById('edit_police_station').value = user.police_station || '';
            document.getElementById('edit_region_id').value = user.region_id || '';
            
            // Toggle officer fields based on role
            toggleOfficerFields();
        }

        function toggleOfficerFields() {
            const role = document.getElementById('edit_role').value;
            const officerFields = document.querySelectorAll('.officer-fields');
            
            if (role === 'admin') {
                officerFields.forEach(field => {
                    field.style.display = 'none';
                });
            } else {
                officerFields.forEach(field => {
                    field.style.display = 'flex';
                });
            }
        }

        function approveOfficer(userId, action) {
            if (confirm(`Are you sure you want to ${action} this officer?`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const userIdInput = document.createElement('input');
                userIdInput.type = 'hidden';
                userIdInput.name = 'user_id';
                userIdInput.value = userId;
                
                const actionInput = document.createElement('input');
                actionInput.type = 'hidden';
                actionInput.name = 'action';
                actionInput.value = action;
                
                const submitInput = document.createElement('input');
                submitInput.type = 'hidden';
                submitInput.name = 'approve_officer';
                submitInput.value = '1';
                
                form.appendChild(userIdInput);
                form.appendChild(actionInput);
                form.appendChild(submitInput);
                document.body.appendChild(form);
                form.submit();
            }
        }

        function toggleStatus(userId, newStatus) {
            const statusText = newStatus ? 'activate' : 'deactivate';
            if (confirm(`Are you sure you want to ${statusText} this user?`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const userIdInput = document.createElement('input');
                userIdInput.type = 'hidden';
                userIdInput.name = 'user_id';
                userIdInput.value = userId;
                
                const statusInput = document.createElement('input');
                statusInput.type = 'hidden';
                statusInput.name = 'is_active';
                statusInput.value = newStatus;
                
                const submitInput = document.createElement('input');
                submitInput.type = 'hidden';
                submitInput.name = 'update_status';
                submitInput.value = '1';
                
                form.appendChild(userIdInput);
                form.appendChild(statusInput);
                form.appendChild(submitInput);
                document.body.appendChild(form);
                form.submit();
            }
        }

        function resetPassword(userId, userName) {
            document.getElementById('reset_user_id').value = userId;
            document.getElementById('reset_user_name').textContent = userName;
            
            const modal = new bootstrap.Modal(document.getElementById('resetPasswordModal'));
            modal.show();
        }

        function deleteUser(userId) {
            if (confirm('Are you sure you want to delete this user? This action cannot be undone.')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const userIdInput = document.createElement('input');
                userIdInput.type = 'hidden';
                userIdInput.name = 'user_id';
                userIdInput.value = userId;
                
                const submitInput = document.createElement('input');
                submitInput.type = 'hidden';
                submitInput.name = 'delete_user';
                submitInput.value = '1';
                
                form.appendChild(userIdInput);
                form.appendChild(submitInput);
                document.body.appendChild(form);
                form.submit();
            }
        }

        function copyPassword() {
            const passwordElement = document.querySelector('.password-display strong');
            const password = passwordElement.textContent;
            
            navigator.clipboard.writeText(password).then(function() {
                const button = document.querySelector('.btn-primary');
                const originalText = button.innerHTML;
                button.innerHTML = '<i class="bi bi-check me-1"></i> Copied!';
                button.classList.remove('btn-primary');
                button.classList.add('btn-success');
                
                setTimeout(() => {
                    button.innerHTML = originalText;
                    button.classList.remove('btn-success');
                    button.classList.add('btn-primary');
                }, 2000);
            });
        }

        // Show password display modal if it exists
        document.addEventListener('DOMContentLoaded', function() {
            const passwordModal = document.getElementById('passwordDisplayModal');
            if (passwordModal) {
                const modal = new bootstrap.Modal(passwordModal);
                modal.show();
            }
            
            // Initialize officer fields visibility
            toggleOfficerFields();
        });

        // Auto-refresh page every 30 seconds to show real-time updates
        setTimeout(() => {
            window.location.reload();
        }, 30000);
    </script>
</body>
</html>