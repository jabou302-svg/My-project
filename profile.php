<?php


// Include database connection
require_once 'db_connection.php';

// Check if user is logged in and is officer
 $session = checkAuth('officer');

// Initialize database connection
 $database = new Database();
 $conn = $database->getConnection();

// Initialize variables
 $success = '';
 $error = '';

// Get officer's current information
try {
    $officer_stmt = $conn->prepare("
        SELECT u.*, r.name as region_name, r.id as region_id
        FROM users u 
        LEFT JOIN regions r ON u.region_id = r.id 
        WHERE u.id = ?
    ");
    $officer_stmt->execute([$_SESSION['user_id']]);
    $officer = $officer_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$officer) {
        $_SESSION['error'] = "Officer profile not found.";
        header("Location: officer_dashboard.php");
        exit();
    }

    // Get all regions for dropdown
    $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
    $regions_stmt->execute();
    $regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Get recent activity
    $activity_stmt = $conn->prepare("
        SELECT action, details, timestamp 
        FROM activity_logs 
        WHERE user_id = ? 
        ORDER BY timestamp DESC 
        LIMIT 10
    ");
    $activity_stmt->execute([$_SESSION['user_id']]);
    $recent_activity = $activity_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching profile data: " . $e->getMessage());
}

// Handle profile update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile'])) {
    $full_name = trim($_POST['full_name']);
    $phone = trim($_POST['phone']);
    $region_id = $_POST['region_id'];

    // Validate required fields
    if (empty($full_name)) {
        $error = "Full name is required.";
    } else {
        try {
            // Update officer profile
            $update_stmt = $conn->prepare("
                UPDATE users 
                SET full_name = ?, phone = ?, region_id = ?, updated_at = CURRENT_TIMESTAMP 
                WHERE id = ?
            ");
            
            if ($update_stmt->execute([$full_name, $phone, $region_id, $_SESSION['user_id']])) {
                // Update session data
                $_SESSION['full_name'] = $full_name;
                
                // Log the activity using the new function
                logActivity($conn, $_SESSION['user_id'], 'Profile updated', "Updated profile information");
                
                $success = "Profile updated successfully!";
                
                // Refresh officer data
                $officer_stmt->execute([$_SESSION['user_id']]);
                $officer = $officer_stmt->fetch(PDO::FETCH_ASSOC);
            } else {
                $error = "Failed to update profile. Please try again.";
            }
        } catch(PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['change_password'])) {
    $current_password = $_POST['current_password'];
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];

    // Validate passwords
    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $error = "All password fields are required.";
    } elseif ($new_password !== $confirm_password) {
        $error = "New passwords do not match.";
    } elseif (strlen($new_password) < 8) {
        $error = "New password must be at least 8 characters long.";
    } else {
        // Verify current password
        if (password_verify($current_password, $officer['password_hash'])) {
            // Hash new password
            $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);
            
            // Update password
            $password_stmt = $conn->prepare("UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
            
            if ($password_stmt->execute([$new_password_hash, $_SESSION['user_id']])) {
                // Log the activity using the new function
                logActivity($conn, $_SESSION['user_id'], 'Password changed', "Changed account password");
                
                $success = "Password changed successfully!";
            } else {
                $error = "Failed to change password. Please try again.";
            }
        } else {
            $error = "Current password is incorrect.";
        }
    }
}

// Handle ID document upload
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['upload_id_document'])) {
    if (isset($_FILES['id_document']) && $_FILES['id_document']['error'] == UPLOAD_ERR_OK) {
        $uploadDir = 'uploads/id_documents/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        // Validate file type and size
        $allowed_types = ['jpg', 'jpeg', 'png', 'pdf'];
        $max_file_size = 5 * 1024 * 1024; // 5MB
        
        $file_name = $_FILES['id_document']['name'];
        $file_size = $_FILES['id_document']['size'];
        $file_tmp = $_FILES['id_document']['tmp_name'];
        $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
        
        if (!in_array($file_ext, $allowed_types)) {
            $error = "File type not allowed. Allowed types: JPG, PNG, PDF";
        } elseif ($file_size > $max_file_size) {
            $error = "File size too large. Maximum size is 5MB.";
        } else {
            // Generate unique filename
            $new_file_name = 'id_doc_' . $_SESSION['user_id'] . '_' . time() . '.' . $file_ext;
            $targetFilePath = $uploadDir . $new_file_name;
            
            // Delete old ID document if exists
            if (!empty($officer['id_document_path']) && file_exists($officer['id_document_path'])) {
                unlink($officer['id_document_path']);
            }
            
            if (move_uploaded_file($file_tmp, $targetFilePath)) {
                $id_stmt = $conn->prepare("UPDATE users SET id_document_path = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
                
                if ($id_stmt->execute([$targetFilePath, $_SESSION['user_id']])) {
                    // Log the activity using the new function
                    logActivity($conn, $_SESSION['user_id'], 'ID document uploaded', "Uploaded ID document: " . $file_name);
                    
                    $success = "ID document uploaded successfully!";
                    
                    // Refresh officer data
                    $officer_stmt->execute([$_SESSION['user_id']]);
                    $officer = $officer_stmt->fetch(PDO::FETCH_ASSOC);
                } else {
                    $error = "Failed to save ID document record.";
                }
            } else {
                $error = "Failed to upload ID document.";
            }
        }
    } else {
        $error = "Please select a valid ID document file.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Crime Management System</title>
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

        .profile-header {
            background: linear(135deg, var(--primary), var(--primary-dark));
            color: white;
            border-radius: 12px;
            padding: 30px;
            margin-bottom: 20px;
            position: relative;
            overflow: hidden;
        }

        .profile-header::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            width: 200px;
            height: 200px;
            background: rgba(255,255,255,0.1);
            border-radius: 50%;
            transform: translate(100px, -100px);
        }

        .profile-avatar {
            width: 100px;
            height: 100px;
            border-radius: 50%;
            background: rgba(255,255,255,0.2);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
            font-weight: bold;
            border: 4px solid rgba(255,255,255,0.3);
            margin-bottom: 15px;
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

        .activity-item {
            padding: 15px 0;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: flex-start;
        }

        .activity-item:last-child {
            border-bottom: none;
        }

        .activity-icon {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-right: 15px;
            flex-shrink: 0;
        }

        .activity-content {
            flex: 1;
        }

        .activity-time {
            font-size: 0.8rem;
            color: #64748b;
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
            .profile-header {
                padding: 20px;
            }
            .profile-avatar {
                width: 80px;
                height: 80px;
                font-size: 2rem;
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
                    <small>Officer Dashboard</small>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="sidebar-content">
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link" href="officer_dashboard.php">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="officer_crime_report.php">
                        <i class="bi bi-file-earmark-text"></i> Crime Reports
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="my_cases.php">
                        <i class="bi bi-folder"></i> My Cases
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="evidence.php">
                        <i class="bi bi-file-earmark-arrow-up"></i> Evidence
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="reports.php">
                        <i class="bi bi-bar-chart"></i> Reports
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="profile.php">
                        <i class="bi bi-person"></i> Profile
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="help.php">
                        <i class="bi bi-question-circle"></i> Help & Support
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
                    <div class="text-muted small">Officer - <?php echo htmlspecialchars($officer['region_name'] ?? 'N/A'); ?></div>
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
                    <h4 class="mb-0">My Profile</h4>
                </div>
                <div class="d-flex align-items-center">
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                            <small class="text-muted d-block">Officer</small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="my_cases.php"><i class="bi bi-folder me-2"></i>My Cases</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                        </ul>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Alerts -->
        <?php if ($success): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <?php echo $success; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php echo $error; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Profile Header -->
        <div class="profile-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <div class="profile-avatar">
                        <?php echo strtoupper(substr($officer['full_name'], 0, 1)); ?>
                    </div>
                    <h2 class="mb-2"><?php echo htmlspecialchars($officer['full_name']); ?></h2>
                    <p class="mb-0 opacity-75">
                        <i class="bi bi-geo-alt me-2"></i>
                        <?php echo htmlspecialchars($officer['region_name'] ?? 'No region assigned'); ?>
                    </p>
                </div>
                <div class="col-md-4 text-md-end">
                    <span class="badge bg-success fs-6">
                        <i class="bi bi-patch-check me-1"></i>
                        <?php echo htmlspecialchars($officer['approval_status']); ?>
                    </span>
                    <p class="mt-2 mb-0 opacity-75">Member since: <?php echo date('M Y', strtotime($officer['created_at'])); ?></p>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Left Column - Profile Information & Password -->
            <div class="col-lg-8">
                <!-- Profile Information Card -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-person-gear me-2"></i>Profile Information</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">Full Name</label>
                                        <input type="text" class="form-control" name="full_name" value="<?php echo htmlspecialchars($officer['full_name']); ?>" required>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">Email Address</label>
                                        <input type="email" class="form-control" value="<?php echo htmlspecialchars($officer['email']); ?>" readonly>
                                        <div class="form-text">Email cannot be changed</div>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Phone Number</label>
                                <input type="tel" class="form-control" name="phone" value="<?php echo htmlspecialchars($officer['phone'] ?? ''); ?>">
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Region</label>
                                <select class="form-select" name="region_id">
                                    <option value="">Select Region</option>
                                    <?php foreach($regions as $region): ?>
                                        <option value="<?php echo $region['id']; ?>" <?php echo $officer['region_id'] == $region['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($region['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <small class="text-muted">Last updated: <?php echo date('M j, Y g:i A', strtotime($officer['updated_at'])); ?></small>
                                </div>
                                <button type="submit" name="update_profile" class="btn btn-primary">
                                    <i class="bi bi-check-circle me-1"></i> Update Profile
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Change Password Card -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-shield-lock me-2"></i>Change Password</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <div class="mb-3">
                                <label class="form-label">Current Password</label>
                                <input type="password" class="form-control" name="current_password" required>
                            </div>
                            
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">New Password</label>
                                        <input type="password" class="form-control" name="new_password" required minlength="8">
                                        <div class="form-text">Minimum 8 characters</div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-3">
                                        <label class="form-label">Confirm New Password</label>
                                        <input type="password" class="form-control" name="confirm_password" required minlength="8">
                                    </div>
                                </div>
                            </div>
                            
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                Make sure your password is strong and unique. Include uppercase, lowercase, numbers, and symbols.
                            </div>
                            
                            <button type="submit" name="change_password" class="btn btn-primary">
                                <i class="bi bi-key me-1"></i> Change Password
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Right Column - ID Document & Activity -->
            <div class="col-lg-4">
                <!-- ID Document Card -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-file-earmark-person me-2"></i>ID Document</h5>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($officer['id_document_path'])): ?>
                            <div class="text-center mb-3">
                                <i class="bi bi-file-earmark-pdf text-danger" style="font-size: 3rem;"></i>
                                <p class="mt-2 mb-1">ID Document Uploaded</p>
                                <small class="text-muted"><?php echo basename($officer['id_document_path']); ?></small>
                            </div>
                            <div class="d-grid gap-2">
                                <a href="<?php echo htmlspecialchars($officer['id_document_path']); ?>" target="_blank" class="btn btn-outline-primary">
                                    <i class="bi bi-eye me-1"></i> View Document
                                </a>
                            </div>
                            <hr>
                        <?php else: ?>
                            <div class="text-center mb-3">
                                <i class="bi bi-file-earmark-plus text-muted" style="font-size: 3rem;"></i>
                                <p class="mt-2 text-muted">No ID document uploaded</p>
                            </div>
                        <?php endif; ?>
                        
                        <form method="POST" enctype="multipart/form-data">
                            <div class="mb-3">
                                <label class="form-label">Upload ID Document</label>
                                <input type="file" class="form-control" name="id_document" accept=".jpg,.jpeg,.png,.pdf">
                                <div class="form-text">Supported formats: JPG, PNG, PDF. Max size: 5MB</div>
                            </div>
                            <button type="submit" name="upload_id_document" class="btn btn-primary w-100">
                                <i class="bi bi-upload me-1"></i> Upload Document
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Recent Activity Card -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>Recent Activity</h5>
                    </div>
                    <div class="card-body">
                        <?php if (empty($recent_activity)): ?>
                            <div class="text-center py-4">
                                <i class="bi bi-activity text-muted" style="font-size: 2rem;"></i>
                                <p class="mt-2 text-muted">No recent activity</p>
                            </div>
                        <?php else: ?>
                            <div class="activity-list">
                                <?php foreach($recent_activity as $activity): ?>
                                    <div class="activity-item">
                                        <div class="activity-icon">
                                            <i class="bi bi-<?php 
                                                switch($activity['action']) {
                                                    case 'Profile updated': echo 'person-gear'; break;
                                                    case 'Password changed': echo 'shield-lock'; break;
                                                    case 'ID document uploaded': echo 'file-earmark-arrow-up'; break;
                                                    case 'Evidence uploaded': echo 'cloud-upload'; break;
                                                    case 'Evidence deleted': echo 'trash'; break;
                                                    default: echo 'activity';
                                                }
                                            ?>"></i>
                                        </div>
                                        <div class="activity-content">
                                            <div class="fw-medium"><?php echo htmlspecialchars($activity['action']); ?></div>
                                            <div class="text-muted small"><?php echo htmlspecialchars($activity['details']); ?></div>
                                            <div class="activity-time">
                                                <?php echo date('M j, g:i A', strtotime($activity['timestamp'])); ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Password strength indicator
        document.querySelector('input[name="new_password"]').addEventListener('input', function(e) {
            const password = e.target.value;
            const strengthIndicator = document.getElementById('password-strength');
            
            if (!strengthIndicator) {
                const strengthDiv = document.createElement('div');
                strengthDiv.id = 'password-strength';
                strengthDiv.className = 'mt-2';
                e.target.parentNode.appendChild(strengthDiv);
            }
            
            let strength = 0;
            let feedback = '';
            
            if (password.length >= 8) strength++;
            if (password.match(/[a-z]/) && password.match(/[A-Z]/)) strength++;
            if (password.match(/\d/)) strength++;
            if (password.match(/[^a-zA-Z\d]/)) strength++;
            
            switch(strength) {
                case 0:
                case 1:
                    feedback = '<span class="text-danger">Weak password</span>';
                    break;
                case 2:
                    feedback = '<span class="text-warning">Moderate password</span>';
                    break;
                case 3:
                    feedback = '<span class="text-info">Good password</span>';
                    break;
                case 4:
                    feedback = '<span class="text-success">Strong password</span>';
                    break;
            }
            
            document.getElementById('password-strength').innerHTML = feedback;
        });

        // File upload validation for ID document
        document.querySelector('input[name="id_document"]').addEventListener('change', function(e) {
            const file = e.target.files[0];
            if (file) {
                const fileSize = file.size / (1024 * 1024); // MB
                const fileExt = file.name.split('.').pop().toLowerCase();
                const allowedTypes = ['jpg', 'jpeg', 'png', 'pdf'];
                
                if (!allowedTypes.includes(fileExt)) {
                    alert('Please select a JPG, PNG, or PDF file.');
                    e.target.value = '';
                } else if (fileSize > 5) {
                    alert('File size must be less than 5MB.');
                    e.target.value = '';
                }
            }
        });

        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);
    </script>
</body>
</html>