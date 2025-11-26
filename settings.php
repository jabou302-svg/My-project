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

// Handle settings update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_settings'])) {
    $maintenance_mode = isset($_POST['maintenance_mode']) ? 1 : 0;
    $maintenance_message = trim($_POST['maintenance_message']);
    $allowed_ips = trim($_POST['allowed_ips']);
    $system_name = trim($_POST['system_name']);
    $contact_email = trim($_POST['contact_email']);
    $records_per_page = intval($_POST['records_per_page']);
    $auto_logout_minutes = intval($_POST['auto_logout_minutes']);
    $max_login_attempts = intval($_POST['max_login_attempts']);
    $password_min_length = intval($_POST['password_min_length']);
    $require_strong_password = isset($_POST['require_strong_password']) ? 1 : 0;
    $enable_2fa = isset($_POST['enable_2fa']) ? 1 : 0;

    try {
        // Update maintenance settings
        $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES 
                               ('maintenance_mode', ?), 
                               ('maintenance_message', ?),
                               ('allowed_ips', ?)
                               ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $stmt->execute([$maintenance_mode, $maintenance_message, $allowed_ips]);

        // Update other system settings
        $other_settings = [
            'system_name' => $system_name,
            'contact_email' => $contact_email,
            'records_per_page' => $records_per_page,
            'auto_logout_minutes' => $auto_logout_minutes,
            'max_login_attempts' => $max_login_attempts,
            'password_min_length' => $password_min_length,
            'require_strong_password' => $require_strong_password,
            'enable_2fa' => $enable_2fa
        ];

        foreach ($other_settings as $key => $value) {
            $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)
                                   ON DUPLICATE KEY UPDATE setting_value = ?");
            $stmt->execute([$key, $value, $value]);
        }

        // Log the activity
        $action = $maintenance_mode ? 'Maintenance mode enabled' : 'Maintenance mode disabled';
        $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
        $log_stmt->execute([$_SESSION['user_id'], 'Settings updated', $action]);

        $_SESSION['success'] = "Settings updated successfully!";
        
        // If maintenance mode was just enabled, show warning
        if ($maintenance_mode) {
            $_SESSION['warning'] = "Maintenance mode is now ENABLED. Regular users will not be able to access the system.";
        }
        
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error updating settings: " . $e->getMessage();
    }
    
    header("Location: settings.php");
    exit();
}

// Fetch current settings
$settings = [];
try {
    $stmt = $conn->prepare("SELECT setting_key, setting_value FROM system_settings");
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($results as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
} catch(PDOException $e) {
    die("Error fetching settings: " . $e->getMessage());
}

// Set default values if settings don't exist
$default_settings = [
    'maintenance_mode' => '0',
    'maintenance_message' => 'System is currently under maintenance. Please check back later.',
    'allowed_ips' => '',
    'system_name' => 'Crime Management System',
    'contact_email' => 'admin@crime-management.com',
    'records_per_page' => '20',
    'auto_logout_minutes' => '30',
    'max_login_attempts' => '5',
    'password_min_length' => '8',
    'require_strong_password' => '1',
    'enable_2fa' => '1'
];

foreach ($default_settings as $key => $default_value) {
    if (!isset($settings[$key])) {
        $settings[$key] = $default_value;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Settings - Crime Management System</title>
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
            color: #334155;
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

        .form-check-input:checked {
            background-color: var(--primary);
            border-color: var(--primary);
        }

        .settings-section {
            border-left: 4px solid var(--primary);
            padding-left: 15px;
            margin-bottom: 30px;
        }

        .maintenance-alert {
            border-left: 4px solid var(--warning);
            background: #fffbeb;
        }

        .form-text {
            color: #64748b;
            font-size: 0.875rem;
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
            <?php 
            // Fetch system logo
            $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
            $logo_stmt->execute();
            $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
            ?>
            <?php if ($logo_result && !empty($logo_result['setting_value'])): ?>
                <img src="<?php echo htmlspecialchars($logo_result['setting_value']); ?>" alt="System Logo" class="sidebar-logo" style="max-height: 100px; max-width: 100px; border-radius:50%;">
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
                    <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#addAdminModal">
                        <i class="bi bi-person-plus"></i> Add Admin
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
                    <a class="nav-link active" href="settings.php">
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
                    <h4 class="mb-0">System Settings</h4>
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

        <?php if (isset($_SESSION['warning'])): ?>
            <div class="alert alert-warning alert-dismissible fade show" role="alert">
                <?php echo $_SESSION['warning']; unset($_SESSION['warning']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <?php echo $_SESSION['error']; unset($_SESSION['error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Settings Form -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-gear me-2"></i>System Configuration
            </div>
            <div class="card-body">
                <form method="POST" action="">
                    <!-- Maintenance Mode Section -->
                    <div class="settings-section">
                        <h5 class="mb-3">
                            <i class="bi bi-tools me-2"></i>Maintenance Mode
                            <?php if ($settings['maintenance_mode'] == '1'): ?>
                                <span class="badge bg-warning ms-2">ACTIVE</span>
                            <?php endif; ?>
                        </h5>
                        
                        <?php if ($settings['maintenance_mode'] == '1'): ?>
                            <div class="alert maintenance-alert mb-4">
                                <i class="bi bi-exclamation-triangle me-2"></i>
                                <strong>Maintenance mode is currently ENABLED.</strong> Regular users will see the maintenance message and cannot access the system.
                            </div>
                        <?php endif; ?>

                        <div class="row mb-4">
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="maintenance_mode" name="maintenance_mode" 
                                           value="1" <?php echo $settings['maintenance_mode'] == '1' ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-bold" for="maintenance_mode">
                                        Enable Maintenance Mode
                                    </label>
                                </div>
                                <div class="form-text">
                                    When enabled, only administrators and allowed IPs can access the system.
                                </div>
                            </div>
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-12">
                                <label for="maintenance_message" class="form-label">Maintenance Message</label>
                                <textarea class="form-control" id="maintenance_message" name="maintenance_message" 
                                          rows="3" placeholder="Enter the message to display during maintenance"><?php echo htmlspecialchars($settings['maintenance_message']); ?></textarea>
                                <div class="form-text">
                                    This message will be shown to users when maintenance mode is active.
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-12">
                                <label for="allowed_ips" class="form-label">Allowed IP Addresses</label>
                                <input type="text" class="form-control" id="allowed_ips" name="allowed_ips" 
                                       value="<?php echo htmlspecialchars($settings['allowed_ips']); ?>" 
                                       placeholder="e.g., 192.168.1.1, 10.0.0.1">
                                <div class="form-text">
                                    Comma-separated list of IP addresses that can access the system during maintenance. Leave empty to allow only administrators.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- General Settings Section -->
                    <div class="settings-section">
                        <h5 class="mb-3"><i class="bi bi-building me-2"></i>General Settings</h5>
                        
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="system_name" class="form-label">System Name</label>
                                <input type="text" class="form-control" id="system_name" name="system_name" 
                                       value="<?php echo htmlspecialchars($settings['system_name']); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="contact_email" class="form-label">Contact Email</label>
                                <input type="email" class="form-control" id="contact_email" name="contact_email" 
                                       value="<?php echo htmlspecialchars($settings['contact_email']); ?>" required>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="records_per_page" class="form-label">Records Per Page</label>
                                <input type="number" class="form-control" id="records_per_page" name="records_per_page" 
                                       value="<?php echo htmlspecialchars($settings['records_per_page']); ?>" min="5" max="100" required>
                            </div>
                            <div class="col-md-6">
                                <label for="auto_logout_minutes" class="form-label">Auto Logout (Minutes)</label>
                                <input type="number" class="form-control" id="auto_logout_minutes" name="auto_logout_minutes" 
                                       value="<?php echo htmlspecialchars($settings['auto_logout_minutes']); ?>" min="1" max="240" required>
                                <div class="form-text">
                                    Automatic logout after specified minutes of inactivity.
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Security Settings Section -->
                    <div class="settings-section">
                        <h5 class="mb-3"><i class="bi bi-shield-lock me-2"></i>Security Settings</h5>
                        
                        <div class="row mb-3">
                            <div class="col-md-6">
                                <label for="max_login_attempts" class="form-label">Max Login Attempts</label>
                                <input type="number" class="form-control" id="max_login_attempts" name="max_login_attempts" 
                                       value="<?php echo htmlspecialchars($settings['max_login_attempts']); ?>" min="1" max="10" required>
                                <div class="form-text">
                                    Maximum number of failed login attempts before account lockout.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label for="password_min_length" class="form-label">Minimum Password Length</label>
                                <input type="number" class="form-control" id="password_min_length" name="password_min_length" 
                                       value="<?php echo htmlspecialchars($settings['password_min_length']); ?>" min="6" max="20" required>
                            </div>
                        </div>

                        <div class="row mb-3">
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="require_strong_password" name="require_strong_password" 
                                           value="1" <?php echo $settings['require_strong_password'] == '1' ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="require_strong_password">
                                        Require Strong Passwords
                                    </label>
                                </div>
                                <div class="form-text">
                                    Enforce passwords with uppercase, lowercase, numbers, and special characters.
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="enable_2fa" name="enable_2fa" 
                                           value="1" <?php echo $settings['enable_2fa'] == '1' ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="enable_2fa">
                                        Enable Two-Factor Authentication
                                    </label>
                                </div>
                                <div class="form-text">
                                    Require 2FA for all user accounts (when implemented).
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Submit Button -->
                    <div class="text-end mt-4">
                        <button type="submit" name="update_settings" class="btn btn-primary btn-lg">
                            <i class="bi bi-check-circle me-2"></i>Save Settings
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Current System Status Card -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-info-circle me-2"></i>System Status
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <h6>Maintenance Mode</h6>
                        <p>
                            <?php if ($settings['maintenance_mode'] == '1'): ?>
                                <span class="badge bg-warning">ENABLED</span>
                                <small class="text-muted d-block mt-1">Users will see maintenance message</small>
                            <?php else: ?>
                                <span class="badge bg-success">DISABLED</span>
                                <small class="text-muted d-block mt-1">System is fully accessible</small>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="col-md-6">
                        <h6>Allowed IPs During Maintenance</h6>
                        <p>
                            <?php if (!empty($settings['allowed_ips'])): ?>
                                <code><?php echo htmlspecialchars($settings['allowed_ips']); ?></code>
                            <?php else: ?>
                                <span class="text-muted">Only administrators</span>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="row mt-3">
                    <div class="col-md-6">
                        <h6>Security Features</h6>
                        <ul class="list-unstyled">
                            <li>
                                <i class="bi bi-<?php echo $settings['require_strong_password'] == '1' ? 'check' : 'x'; ?>-circle text-<?php echo $settings['require_strong_password'] == '1' ? 'success' : 'danger'; ?> me-2"></i>
                                Strong Passwords
                            </li>
                            <li>
                                <i class="bi bi-<?php echo $settings['enable_2fa'] == '1' ? 'check' : 'x'; ?>-circle text-<?php echo $settings['enable_2fa'] == '1' ? 'success' : 'danger'; ?> me-2"></i>
                                Two-Factor Authentication
                            </li>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <h6>System Limits</h6>
                        <ul class="list-unstyled">
                            <li><strong>Records per page:</strong> <?php echo htmlspecialchars($settings['records_per_page']); ?></li>
                            <li><strong>Auto logout:</strong> <?php echo htmlspecialchars($settings['auto_logout_minutes']); ?> minutes</li>
                            <li><strong>Max login attempts:</strong> <?php echo htmlspecialchars($settings['max_login_attempts']); ?></li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        // Toggle maintenance mode warning
        document.getElementById('maintenance_mode').addEventListener('change', function() {
            if (this.checked) {
                if (!confirm('Are you sure you want to enable maintenance mode? Regular users will not be able to access the system.')) {
                    this.checked = false;
                }
            }
        });

        // Show/hide custom date range based on selection
        document.getElementById('time_period').addEventListener('change', function() {
            const customRange = document.getElementById('customDateRange');
            if (this.value === 'custom') {
                customRange.style.display = 'flex';
            } else {
                customRange.style.display = 'none';
            }
        });
    </script>
</body>
</html>