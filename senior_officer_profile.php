<?php
session_start();
require_once 'db_connection.php';

// Check if user is logged in and is a senior officer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'senior officer') {
    header('Location: login.php');
    exit();
}

// Create database connection
$database = new Database();
$pdo = $database->getConnection();

// Get user information
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Get user details
$user_sql = "SELECT u.*, r.name as region_name 
             FROM users u 
             LEFT JOIN regions r ON u.region_id = r.id 
             WHERE u.id = ?";
$user_stmt = $pdo->prepare($user_sql);
$user_stmt->execute([$user_id]);
$user = $user_stmt->fetch();

if (!$user) {
    header('Location: login.php');
    exit();
}

// Handle profile update
$update_message = '';
$update_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_profile'])) {
    $full_name = trim($_POST['full_name']);
    $phone = trim($_POST['phone']);
    $police_station = trim($_POST['police_station']);

    // Validate inputs
    if (empty($full_name)) {
        $update_error = 'Full name is required';
    } else {
        try {
            $update_sql = "UPDATE users SET full_name = ?, phone = ?, police_station = ? WHERE id = ?";
            $update_stmt = $pdo->prepare($update_sql);
            $update_stmt->execute([$full_name, $phone, $police_station, $user_id]);
            
            $update_message = 'Profile updated successfully!';
            
            // Refresh user data
            $user_stmt->execute([$user_id]);
            $user = $user_stmt->fetch();
            
        } catch (PDOException $e) {
            $update_error = 'Error updating profile: ' . $e->getMessage();
        }
    }
}

// Handle password change
$password_message = '';
$password_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_password'])) {
    $current_password = $_POST['current_password'];
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];

    // Validate inputs
    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $password_error = 'All password fields are required';
    } elseif ($new_password !== $confirm_password) {
        $password_error = 'New passwords do not match';
    } elseif (strlen($new_password) < 8) {
        $password_error = 'New password must be at least 8 characters long';
    } else {
        // Verify current password
        if (password_verify($current_password, $user['password_hash'])) {
            try {
                $new_password_hash = password_hash($new_password, PASSWORD_DEFAULT);
                $password_sql = "UPDATE users SET password_hash = ? WHERE id = ?";
                $password_stmt = $pdo->prepare($password_sql);
                $password_stmt->execute([$new_password_hash, $user_id]);
                
                $password_message = 'Password changed successfully!';
                
            } catch (PDOException $e) {
                $password_error = 'Error changing password: ' . $e->getMessage();
            }
        } else {
            $password_error = 'Current password is incorrect';
        }
    }
}

// Get user activity stats
$stats_sql = "
    SELECT 
        (SELECT COUNT(*) FROM crime_reports WHERE created_by = ?) as total_reports,
        (SELECT COUNT(*) FROM crime_reports WHERE created_by = ? AND status = 'Solved') as solved_reports,
        (SELECT COUNT(*) FROM surveys WHERE created_by = ?) as total_surveys,
        (SELECT COUNT(*) FROM activity_logs WHERE user_id = ?) as total_activities
";
$stats_stmt = $pdo->prepare($stats_sql);
$stats_stmt->execute([$user_id, $user_id, $user_id, $user_id]);
$stats = $stats_stmt->fetch();

// Get recent activities
$activities_sql = "SELECT * FROM activity_logs WHERE user_id = ? ORDER BY timestamp DESC LIMIT 5";
$activities_stmt = $pdo->prepare($activities_sql);
$activities_stmt->execute([$user_id]);
$recent_activities = $activities_stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <style>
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
            background: #f8f9fa;
        }
        @media (max-width: 992px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
        }
        .profile-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 3rem 0;
            margin-bottom: 2rem;
            border-radius: 0.5rem;
        }
        .avatar {
            width: 120px;
            height: 120px;
            border-radius: 50%;
            background: rgba(255,255,255,0.2);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 3rem;
            margin: 0 auto 1rem;
            border: 4px solid white;
        }
        .stat-card {
            text-align: center;
            padding: 1.5rem;
            border-radius: 0.5rem;
            background: white;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
            margin-bottom: 1.5rem;
        }
        .stat-number {
            font-size: 2rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
        }
        .stat-label {
            color: #6c757d;
            font-size: 0.9rem;
        }
        .activity-item {
            border-left: 3px solid #007bff;
            padding-left: 1rem;
            margin-bottom: 1rem;
        }
        .activity-time {
            font-size: 0.875rem;
            color: #6c757d;
        }
        .nav-tabs .nav-link.active {
            background: #007bff;
            color: white;
            border-color: #007bff;
        }
        .form-section {
            background: white;
            border-radius: 0.5rem;
            padding: 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
        }
        .password-strength {
            height: 5px;
            margin-top: 5px;
            border-radius: 2px;
        }
        .strength-weak { background: #dc3545; width: 25%; }
        .strength-fair { background: #ffc107; width: 50%; }
        .strength-good { background: #28a745; width: 75%; }
        .strength-strong { background: #007bff; width: 100%; }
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
    <div class="d-flex flex-column flex-lg-row">
        <?php include 'senior_officer_sidebar.php'; ?>

        <div class="main-content flex-grow-1">
            <div class="container-fluid">
                <!-- Profile Header -->
                <div class="profile-header">
                    <div class="row align-items-center">
                        <div class="col-md-8 text-center text-md-start">
                            <h1 class="display-5 mb-2">
                                <i class="fas fa-user-circle"></i> My Profile
                            </h1>
                            <p class="lead mb-0">Manage your account settings and preferences</p>
                        </div>
                        <div class="col-md-4 text-center">
                            <div class="avatar">
                                <i class="fas fa-user-tie"></i>
                            </div>
                            <h4 class="mb-1"><?= htmlspecialchars($user['full_name']) ?></h4>
                            <p class="mb-0 opacity-75">Senior Officer</p>
                        </div>
                    </div>
                </div>

                <!-- Statistics Cards -->
                <div class="row mb-4">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-primary"><?= $stats['total_reports'] ?></div>
                            <div class="stat-label">Crime Reports</div>
                            <i class="fas fa-clipboard-list fa-2x text-primary opacity-25 mt-2"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-success"><?= $stats['solved_reports'] ?></div>
                            <div class="stat-label">Solved Cases</div>
                            <i class="fas fa-check-circle fa-2x text-success opacity-25 mt-2"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-warning"><?= $stats['total_surveys'] ?></div>
                            <div class="stat-label">Surveys Created</div>
                            <i class="fas fa-poll fa-2x text-warning opacity-25 mt-2"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-info"><?= $stats['total_activities'] ?></div>
                            <div class="stat-label">Total Activities</div>
                            <i class="fas fa-history fa-2x text-info opacity-25 mt-2"></i>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Left Column - Profile Information -->
                    <div class="col-lg-8">
                        <!-- Profile Update Form -->
                        <div class="form-section">
                            <h4 class="mb-4">
                                <i class="fas fa-user-edit text-primary"></i> Profile Information
                            </h4>
                            
                            <?php if ($update_message): ?>
                                <div class="alert alert-success alert-dismissible fade show" role="alert">
                                    <i class="fas fa-check-circle"></i> <?= $update_message ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($update_error): ?>
                                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                    <i class="fas fa-exclamation-circle"></i> <?= $update_error ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>

                            <form method="POST" action="">
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="full_name" class="form-label">Full Name *</label>
                                        <input type="text" class="form-control" id="full_name" name="full_name" 
                                               value="<?= htmlspecialchars($user['full_name']) ?>" required>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="email" class="form-label">Email Address</label>
                                        <input type="email" class="form-control" id="email" 
                                               value="<?= htmlspecialchars($user['email']) ?>" readonly>
                                        <small class="text-muted">Email cannot be changed</small>
                                    </div>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="phone" class="form-label">Phone Number</label>
                                        <input type="tel" class="form-control" id="phone" name="phone" 
                                               value="<?= htmlspecialchars($user['phone'] ?? '') ?>">
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="police_station" class="form-label">Police Station</label>
                                        <input type="text" class="form-control" id="police_station" name="police_station" 
                                               value="<?= htmlspecialchars($user['police_station'] ?? '') ?>">
                                    </div>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">Role</label>
                                        <input type="text" class="form-control" value="Senior Officer" readonly>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">Account Status</label>
                                        <input type="text" class="form-control" 
                                               value="<?= $user['is_active'] ? 'Active' : 'Inactive' ?>" 
                                               style="color: <?= $user['is_active'] ? 'green' : 'red' ?>;" readonly>
                                    </div>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">Region</label>
                                    <input type="text" class="form-control" 
                                           value="<?= htmlspecialchars($user['region_name'] ?? 'Not assigned') ?>" readonly>
                                </div>
                                
                                <button type="submit" name="update_profile" class="btn btn-primary">
                                    <i class="fas fa-save"></i> Update Profile
                                </button>
                            </form>
                        </div>

                        <!-- Password Change Form -->
                        <div class="form-section">
                            <h4 class="mb-4">
                                <i class="fas fa-lock text-warning"></i> Change Password
                            </h4>
                            
                            <?php if ($password_message): ?>
                                <div class="alert alert-success alert-dismissible fade show" role="alert">
                                    <i class="fas fa-check-circle"></i> <?= $password_message ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>
                            
                            <?php if ($password_error): ?>
                                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                                    <i class="fas fa-exclamation-circle"></i> <?= $password_error ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                                </div>
                            <?php endif; ?>

                            <form method="POST" action="">
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="current_password" class="form-label">Current Password *</label>
                                        <input type="password" class="form-control" id="current_password" name="current_password" required>
                                    </div>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label for="new_password" class="form-label">New Password *</label>
                                        <input type="password" class="form-control" id="new_password" name="new_password" required 
                                               minlength="8" onkeyup="checkPasswordStrength(this.value)">
                                        <div class="password-strength" id="password-strength"></div>
                                        <small class="text-muted">Minimum 8 characters</small>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="confirm_password" class="form-label">Confirm New Password *</label>
                                        <input type="password" class="form-control" id="confirm_password" name="confirm_password" required>
                                        <div id="password-match" class="mt-1"></div>
                                    </div>
                                </div>
                                
                                <button type="submit" name="change_password" class="btn btn-warning">
                                    <i class="fas fa-key"></i> Change Password
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Right Column - Recent Activities & Quick Info -->
                    <div class="col-lg-4">
                        <!-- Account Information -->
                        <div class="form-section">
                            <h5 class="mb-3">
                                <i class="fas fa-info-circle text-info"></i> Account Information
                            </h5>
                            <div class="list-group list-group-flush">
                                <div class="list-group-item d-flex justify-content-between align-items-center">
                                    <span>Member Since</span>
                                    <strong><?= date('M j, Y', strtotime($user['created_at'])) ?></strong>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center">
                                    <span>Last Login</span>
                                    <strong>
                                        <?= $user['last_login'] ? date('M j, Y g:i A', strtotime($user['last_login'])) : 'Never' ?>
                                    </strong>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center">
                                    <span>Approval Status</span>
                                    <span class="badge bg-<?= $user['approval_status'] === 'Verified' ? 'success' : ($user['approval_status'] === 'Pending' ? 'warning' : 'danger') ?>">
                                        <?= $user['approval_status'] ?>
                                    </span>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center">
                                    <span>Account Status</span>
                                    <span class="badge bg-<?= $user['is_active'] ? 'success' : 'danger' ?>">
                                        <?= $user['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Recent Activities -->
                        <div class="form-section">
                            <h5 class="mb-3">
                                <i class="fas fa-history text-success"></i> Recent Activities
                            </h5>
                            <?php if (empty($recent_activities)): ?>
                                <p class="text-muted">No recent activities</p>
                            <?php else: ?>
                                <?php foreach ($recent_activities as $activity): ?>
                                    <div class="activity-item">
                                        <p class="mb-1"><?= htmlspecialchars($activity['action']) ?></p>
                                        <small class="activity-time">
                                            <i class="fas fa-clock"></i> 
                                            <?= date('M j, g:i A', strtotime($activity['timestamp'])) ?>
                                        </small>
                                    </div>
                                <?php endforeach; ?>
                                <div class="text-center mt-3">
                                    <a href="senior_officer_activity_logs.php" class="btn btn-outline-primary btn-sm">
                                        View All Activities
                                    </a>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Quick Actions -->
                        <div class="form-section">
                            <h5 class="mb-3">
                                <i class="fas fa-bolt text-danger"></i> Quick Actions
                            </h5>
                            <div class="d-grid gap-2">
                                <a href="senior_officer_dashboard.php" class="btn btn-outline-primary">
                                    <i class="fas fa-tachometer-alt"></i> Dashboard
                                </a>
                                <a href="senior_officer_crime_reports.php" class="btn btn-outline-success">
                                    <i class="fas fa-clipboard-list"></i> Crime Reports
                                </a>
                                <a href="senior_officer_reports.php" class="btn btn-outline-warning">
                                    <i class="fas fa-chart-bar"></i> Analytics Reports
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        function checkPasswordStrength(password) {
            const strengthBar = document.getElementById('password-strength');
            let strength = 0;
            
            if (password.length >= 8) strength++;
            if (password.match(/[a-z]+/)) strength++;
            if (password.match(/[A-Z]+/)) strength++;
            if (password.match(/[0-9]+/)) strength++;
            if (password.match(/[!@#$%^&*()_+\-=\[\]{};':"\\|,.<>\/?]+/)) strength++;
            
            strengthBar.className = 'password-strength';
            
            if (strength <= 2) {
                strengthBar.classList.add('strength-weak');
            } else if (strength === 3) {
                strengthBar.classList.add('strength-fair');
            } else if (strength === 4) {
                strengthBar.classList.add('strength-good');
            } else {
                strengthBar.classList.add('strength-strong');
            }
        }

        // Check password match
        document.getElementById('confirm_password').addEventListener('keyup', function() {
            const newPassword = document.getElementById('new_password').value;
            const confirmPassword = this.value;
            const matchIndicator = document.getElementById('password-match');
            
            if (confirmPassword === '') {
                matchIndicator.innerHTML = '';
            } else if (newPassword === confirmPassword) {
                matchIndicator.innerHTML = '<small class="text-success"><i class="fas fa-check"></i> Passwords match</small>';
            } else {
                matchIndicator.innerHTML = '<small class="text-danger"><i class="fas fa-times"></i> Passwords do not match</small>';
            }
        });

        // Auto-dismiss alerts after 5 seconds
        document.addEventListener('DOMContentLoaded', function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                setTimeout(() => {
                    const bsAlert = new bootstrap.Alert(alert);
                    bsAlert.close();
                }, 5000);
            });
        });
    </script>
</body>
</html>