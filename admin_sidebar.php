<?php
// admin_sidebar.php

// Start session if not already started
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Include database connection
require_once 'db_connection.php';

// Get logo path from database
$logo_path = "";
try {
    // Use the class-based approach
    $database = new Database();
    $conn = $database->getConnection();
    
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    if ($logo_result && !empty($logo_result['setting_value'])) {
        $logo_path = $logo_result['setting_value'];
    }
} catch(PDOException $e) {
    // Log error but don't break the page
    error_log("Error fetching logo: " . $e->getMessage());
}
?>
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
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'admin_dashboard.php' ? 'active' : ''; ?>" href="admin_dashboard.php">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#addAdminModal">
                    <i class="bi bi-person-plus"></i> Add Admin/Senior Officer
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#addSeniorOfficerModal">
                    <i class="bi bi-person-badge"></i> Add Senior Officer
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#" data-bs-toggle="modal" data-bs-target="#uploadLogoModal">
                    <i class="bi bi-upload"></i> Upload Logo
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'user_management.php' ? 'active' : ''; ?>" href="user_management.php">
                    <i class="bi bi-people"></i> User Management
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'crime_report.php' ? 'active' : ''; ?>" href="crime_report.php">
                    <i class="bi bi-file-earmark-text"></i> Crime Reports
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'region.php' ? 'active' : ''; ?>" href="region.php">
                    <i class="bi bi-map"></i> Regions
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'analytic.php' ? 'active' : ''; ?>" href="analytic.php">
                    <i class="bi bi-bar-chart"></i> Analytics
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'activity_log.php' ? 'active' : ''; ?>" href="activity_log.php">
                    <i class="bi bi-clock-history"></i> Activity Log
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'permission.php' ? 'active' : ''; ?>" href="permission.php">
                    <i class="bi bi-shield-check"></i> Permissions
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'settings.php' ? 'active' : ''; ?>" href="settings.php">
                    <i class="bi bi-gear"></i> System Settings
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'help_Support.php' ? 'active' : ''; ?>" href="help_Support.php">
                    <i class="bi bi-question-circle"></i> Help & Support
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'admin_survey.php' ? 'active' : ''; ?>" href="admin_survey.php">
                    <i class="bi bi-clipboard-data me-2"></i>Surveys
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'about.php' ? 'active' : ''; ?>" href="about.php">
                    <i class="bi bi-info-circle"></i> About
                </a>
            </li>
        </ul>
    </div>
    
    <div class="sidebar-footer">
        <div class="d-flex align-items-center">
            <div class="user-avatar me-2">
                <?php echo isset($_SESSION['full_name']) ? strtoupper(substr($_SESSION['full_name'], 0, 1)) : 'A'; ?>
            </div>
            <div class="flex-grow-1">
                <div class="text-white small"><?php echo isset($_SESSION['full_name']) ? htmlspecialchars($_SESSION['full_name']) : 'Administrator'; ?></div>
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