<?php
// senior_officer_sidebar.php

// Start session and check auth if not already done
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Database connection
require_once 'db_connection.php';
$database = new Database();
$conn = $database->getConnection();

// Get system logo and user info
$logo_path = "";
$senior_officer_region = null;

try {
    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch();
    if ($logo_result && !empty($logo_result['setting_value'])) {
        $logo_path = $logo_result['setting_value'];
    }

    // Get senior officer's region
    $region_stmt = $conn->prepare("SELECT region_id FROM users WHERE id = ?");
    $region_stmt->execute([$_SESSION['user_id']]);
    $region_result = $region_stmt->fetch();
    $senior_officer_region = $region_result['region_id'] ?? null;
} catch(PDOException $e) {
    // Continue without region restriction if error
}
?>

<!-- Sidebar -->
<div class="sidebar">
    <div class="sidebar-header">
        <?php if (!empty($logo_path)): ?>
            <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="sidebar-logo">
        <?php else: ?>
            <div class="text-center text-white">
                <i class="bi bi-shield-check" style="font-size: 2rem;"></i>
                <h5 class="mt-2 mb-0">Crime Management</h5>
                <small>Senior Officer Dashboard</small>
            </div>
        <?php endif; ?>
    </div>
    
    <div class="sidebar-content">
        <ul class="nav flex-column">
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_dashboard.php' ? 'active' : ''; ?>" href="senior_officer_dashboard.php">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_management.php' ? 'active' : ''; ?>" href="senior_officer_management.php">
                    <i class="bi bi-people"></i> Officer Management
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_crime_report.php' ? 'active' : ''; ?>" href="senior_officer_crime_report.php">
                    <i class="bi bi-file-earmark-text"></i> Crime Reports
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_region.php' ? 'active' : ''; ?>" href="senior_officer_region.php">
                    <i class="bi bi-map"></i> Regions
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_analytic.php' ? 'active' : ''; ?>" href="senior_officer_analytic.php">
                    <i class="bi bi-bar-chart"></i> Analytics
                </a>
            </li>
            
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'help_Support.php' ? 'active' : ''; ?>" href="senior_officer_help_Support.php">
                    <i class="bi bi-question-circle"></i> Help & Support
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'senior_officer_survey.php' ? 'active' : ''; ?>" href="senior_officer_survey.php">
                    <i class="bi bi-clipboard-data"></i> Surveys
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
                <div class="text-white small fw-bold"><?php echo htmlspecialchars($_SESSION['full_name']); ?></div>
                <div class="text-muted small">Senior Officer</div>
                <?php if ($senior_officer_region): ?>
                    <?php 
                    $region_name_stmt = $conn->prepare("SELECT name FROM regions WHERE id = ?");
                    $region_name_stmt->execute([$senior_officer_region]);
                    $region_name_result = $region_name_stmt->fetch();
                    $region_name = $region_name_result ? $region_name_result['name'] : 'N/A';
                    ?>
                    <div class="text-info small">Region: <?php echo htmlspecialchars($region_name); ?></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="mt-2">
            <a class="nav-link text-danger p-0 d-flex align-items-center" href="logout.php">
                <i class="bi bi-box-arrow-right me-2"></i> Logout
            </a>
        </div>
    </div>
</div>