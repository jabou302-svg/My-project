<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';
$database = new Database();
$conn = $database->getConnection();

// Get system logo
$logo_path = "";
$logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
$logo_stmt->execute();
$logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
if ($logo_result && !empty($logo_result['setting_value'])) {
    $logo_path = $logo_result['setting_value'];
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
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, badge_number, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'admin', 'ADMIN', 'Verified', 1)");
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
        header("Location: crime_report.php");
        exit();
    }

// Handle crime report actions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Add new crime report
    if (isset($_POST['add_report'])) {
        $report_number = 'CR-' . date('Ymd') . '-' . rand(1000, 9999);
        $crime_type = trim($_POST['crime_type']);
        $description = trim($_POST['description']);
        $region_id = $_POST['region_id'];
        $location = trim($_POST['location']);
        $latitude = !empty($_POST['latitude']) ? $_POST['latitude'] : null;
        $longitude = !empty($_POST['longitude']) ? $_POST['longitude'] : null;
        $report_date = $_POST['report_date'];
        $status = 'Under Investigation';
        
        // Get reporter information
        $reporter_name = trim($_POST['reporter_name']);
        $reporter_contact = trim($_POST['reporter_contact']);
        $reporter_type = $_POST['reporter_type'];
        
        // For officers, they are automatically assigned as the officer in charge
        $officer_in_charge = $_SESSION['role'] === 'officer' ? $_SESSION['user_id'] : null;
        
        try {
            $stmt = $conn->prepare("INSERT INTO crime_reports (report_number, created_by, officer_in_charge, crime_type, description, region_id, location, latitude, longitude, report_date, status, reporter_name, reporter_contact, reporter_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            if ($stmt->execute([$report_number, $_SESSION['user_id'], $officer_in_charge, $crime_type, $description, $region_id, $location, $latitude, $longitude, $report_date, $status, $reporter_name, $reporter_contact, $reporter_type])) {
                $_SESSION['success'] = "Crime report added successfully! Report Number: " . $report_number;
                
                // Log the activity
                logActivity($conn, $_SESSION['user_id'], "Report created", "Crime report {$report_number} was created by " . ($_SESSION['role'] === 'officer' ? 'officer' : 'user ID ' . $_SESSION['user_id']));
            } else {
                $_SESSION['error'] = "Failed to add crime report. Please try again.";
            }
        } catch(PDOException $e) {
            $_SESSION['error'] = "Database error: " . $e->getMessage();
        }
        header("Location: crime_report.php");
        exit();
    }
    
    // Update report status
    if (isset($_POST['update_status'])) {
        $report_id = $_POST['report_id'];
        $status = $_POST['status'];
        $update_text = trim($_POST['update_text']);
        
        $stmt = $conn->prepare("UPDATE crime_reports SET status = ? WHERE id = ?");
        if ($stmt->execute([$status, $report_id])) {
            // Add update to crime_updates table
            if (!empty($update_text)) {
                $update_stmt = $conn->prepare("INSERT INTO crime_updates (report_id, updated_by, update_text) VALUES (?, ?, ?)");
                $update_stmt->execute([$report_id, $_SESSION['user_id'], $update_text]);
            }
            
            $_SESSION['success'] = "Report status updated successfully!";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "Report status updated", "Crime report ID {$report_id} status was updated to {$status}");
        } else {
            $_SESSION['error'] = "Failed to update report status.";
        }
        header("Location: crime_report.php");
        exit();
    }
    
    // Assign officer to report
    if (isset($_POST['assign_officer'])) {
        $report_id = $_POST['report_id'];
        $officer_id = $_POST['officer_id'];
        
        $stmt = $conn->prepare("UPDATE crime_reports SET officer_in_charge = ? WHERE id = ?");
        if ($stmt->execute([$officer_id, $report_id])) {
            $_SESSION['success'] = "Officer assigned successfully!";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "Officer assigned to report", "Officer ID {$officer_id} was assigned to crime report ID {$report_id}");
        } else {
            $_SESSION['error'] = "Failed to assign officer.";
        }
        header("Location: crime_report.php");
        exit();
    }
    
    // Bulk assign cases to officers - FIXED VERSION
    if (isset($_POST['bulk_assign_cases'])) {
        $report_ids = isset($_POST['report_ids']) ? $_POST['report_ids'] : [];
        $officer_id = $_POST['bulk_officer_id'];
        
        if (!empty($report_ids) && !empty($officer_id)) {
            $success_count = 0;
            $error_count = 0;
            
            // Convert string to array if needed
            if (is_string($report_ids)) {
                $report_ids = explode(',', $report_ids);
            }
            
            foreach ($report_ids as $report_id) {
                $report_id = intval(trim($report_id));
                if ($report_id > 0) {
                    $stmt = $conn->prepare("UPDATE crime_reports SET officer_in_charge = ? WHERE id = ?");
                    if ($stmt->execute([$officer_id, $report_id])) {
                        $success_count++;
                        
                        // Log the activity for each assignment
                        logActivity($conn, $_SESSION['user_id'], "Officer assigned to report", 
                                   "Officer ID {$officer_id} was assigned to crime report ID {$report_id}");
                    } else {
                        $error_count++;
                    }
                }
            }
            
            if ($success_count > 0) {
                $_SESSION['success'] = "Successfully assigned {$success_count} case(s) to officer!";
            }
            if ($error_count > 0) {
                $_SESSION['error'] = "Failed to assign {$error_count} case(s).";
            }
        } else {
            $_SESSION['error'] = "Please select at least one case and an officer.";
        }
        header("Location: crime_report.php");
        exit();
    }
    
    // Delete report
    if (isset($_POST['delete_report'])) {
        $report_id = $_POST['report_id'];
        
        $stmt = $conn->prepare("DELETE FROM crime_reports WHERE id = ?");
        if ($stmt->execute([$report_id])) {
            $_SESSION['success'] = "Report deleted successfully!";
            
            // Log the activity
            logActivity($conn, $_SESSION['user_id'], "Report deleted", "Crime report ID {$report_id} was deleted");
        } else {
            $_SESSION['error'] = "Failed to delete report.";
        }
        header("Location: crime_report.php");
        exit();
    }
    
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
        } else {
            $_SESSION['error'] = "Failed to upload logo.";
        }
        header("Location: crime_report.php");
        exit();
    }
}

// Fetch crime reports with filters
$status_filter = $_GET['status'] ?? 'all';
$region_filter = $_GET['region'] ?? 'all';
$crime_type_filter = $_GET['crime_type'] ?? 'all';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$search_term = $_GET['search'] ?? '';

// Build query with filters
$query = "SELECT cr.*, r.name as region_name, uc.full_name as created_by_name, oc.full_name as officer_in_charge_name 
          FROM crime_reports cr 
          LEFT JOIN regions r ON cr.region_id = r.id 
          LEFT JOIN users uc ON cr.created_by = uc.id 
          LEFT JOIN users oc ON cr.officer_in_charge = oc.id 
          WHERE 1=1";

$params = [];

if ($status_filter !== 'all') {
    $query .= " AND cr.status = ?";
    $params[] = $status_filter;
}

if ($region_filter !== 'all') {
    $query .= " AND cr.region_id = ?";
    $params[] = $region_filter;
}

if ($crime_type_filter !== 'all') {
    $query .= " AND cr.crime_type = ?";
    $params[] = $crime_type_filter;
}

if (!empty($date_from)) {
    $query .= " AND DATE(cr.report_date) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $query .= " AND DATE(cr.report_date) <= ?";
    $params[] = $date_to;
}

if (!empty($search_term)) {
    $query .= " AND (cr.report_number LIKE ? OR cr.crime_type LIKE ? OR cr.location LIKE ? OR cr.description LIKE ? OR cr.reporter_name LIKE ?)";
    $search_like = "%$search_term%";
    $params[] = $search_like;
    $params[] = $search_like;
    $params[] = $search_like;
    $params[] = $search_like;
    $params[] = $search_like;
}

// If user is officer, only show their assigned reports and reports they created
if ($_SESSION['role'] === 'officer') {
    $query .= " AND (cr.officer_in_charge = ? OR cr.created_by = ?)";
    $params[] = $_SESSION['user_id'];
    $params[] = $_SESSION['user_id'];
}

$query .= " ORDER BY cr.created_at DESC";

$stmt = $conn->prepare($query);
$stmt->execute($params);
$crime_reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get regions for filters and forms
$regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
$regions_stmt->execute();
$regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get available officers for assignment
$officers_stmt = $conn->prepare("SELECT id, full_name FROM users WHERE role = 'officer' AND approval_status = 'Verified' AND is_active = 1 ORDER BY full_name");
$officers_stmt->execute();
$officers = $officers_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get unique crime types for filter
$crime_types_stmt = $conn->prepare("SELECT DISTINCT crime_type FROM crime_reports ORDER BY crime_type");
$crime_types_stmt->execute();
$crime_types = $crime_types_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get statistics
$total_reports = count($crime_reports);
$under_investigation = 0;
$solved_reports = 0;
$closed_reports = 0;

foreach ($crime_reports as $report) {
    switch($report['status']) {
        case 'Under Investigation':
            $under_investigation++;
            break;
        case 'Solved':
            $solved_reports++;
            break;
        case 'Closed':
            $closed_reports++;
            break;
    }
}

// Activity logging function - only define if not already defined
if (!function_exists('logActivity')) {
    function logActivity($conn, $user_id, $action, $details) {
        $stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
        $stmt->execute([$user_id, $action, $details]);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crime Reports - Crime Management System</title>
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

        .report-status-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        /* Enhanced Modal Styles */
        .required::after {
            content: " *";
            color: var(--danger);
        }

        .typeahead-dropdown {
            position: absolute;
            z-index: 1000;
            width: 100%;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            max-height: 200px;
            overflow-y: auto;
            display: none;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }

        .typeahead-item {
            padding: 8px 12px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
        }

        .typeahead-item:hover, .typeahead-item.active {
            background: var(--primary);
            color: white;
        }

        .typeahead-item:last-child {
            border-bottom: none;
        }

        .location-details {
            background: #f8fafc;
            border-radius: 8px;
            padding: 10px;
            margin-top: 5px;
            display: none;
        }

        .location-badge {
            font-size: 0.75rem;
            margin-right: 5px;
        }

        .location-wrapper {
            position: relative;
        }

        .case-checkbox {
            transform: scale(1.2);
        }

        .bulk-assign-section {
            background: #f8fafc;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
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
                    <h4 class="mb-0">Crime Reports</h4>
                </div>
                <div class="d-flex align-items-center">
                    <div class="user-avatar me-2">
                        <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                            <small class="text-muted d-block"><?php echo ucfirst($_SESSION['role']); ?></small>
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
                    <div class="stat-number"><?php echo $total_reports; ?></div>
                    <div class="stat-label">Total Reports</div>
                    <i class="bi bi-file-earmark-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $under_investigation; ?></div>
                    <div class="stat-label">Under Investigation</div>
                    <i class="bi bi-search stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $solved_reports; ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card danger">
                    <div class="stat-number"><?php echo $closed_reports; ?></div>
                    <div class="stat-label">Closed Cases</div>
                    <i class="bi bi-archive stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Quick Actions</span>
                <a href="crime_map.php" class="btn btn-sm btn-outline-primary">
                    <i class="bi bi-map me-1"></i> View Crime Map
                </a>
            </div>
            <div class="card-body">
                <div class="d-flex gap-2 flex-wrap">
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addReportModal">
                        <i class="bi bi-plus-circle me-1"></i> Add New Report
                    </button>
                    <a href="crime_map.php" class="btn btn-info">
                        <i class="bi bi-geo-alt me-1"></i> View Crime Map
                    </a>
                    
                    <!-- Export Dropdown -->
                    <div class="dropdown">
                        <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown">
                            <i class="bi bi-download me-1"></i> Export Reports
                        </button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="#" onclick="exportReports('excel')">
                                <i class="bi bi-file-earmark-excel me-2"></i> Export to Excel
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="exportReports('pdf')">
                                <i class="bi bi-file-earmark-pdf me-2"></i> Export to PDF
                            </a></li>
                            <li><a class="dropdown-item" href="#" onclick="exportReports('csv')">
                                <i class="bi bi-file-earmark-text me-2"></i> Export to CSV
                            </a></li>
                        </ul>
                    </div>
                    
                    <!-- Assign Cases Button -->
                    <?php if ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer'): ?>
                        <button class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#assignCasesModal">
                            <i class="bi bi-person-plus me-1"></i> Assign Cases to Officers
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Filters Section -->
        <div class="filter-section">
            <form method="GET" action="">
                <div class="row g-3">
                    <div class="col-md-2">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="status">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Status</option>
                            <option value="Under Investigation" <?php echo $status_filter === 'Under Investigation' ? 'selected' : ''; ?>>Under Investigation</option>
                            <option value="Solved" <?php echo $status_filter === 'Solved' ? 'selected' : ''; ?>>Solved</option>
                            <option value="Closed" <?php echo $status_filter === 'Closed' ? 'selected' : ''; ?>>Closed</option>
                            <option value="Dismissed" <?php echo $status_filter === 'Dismissed' ? 'selected' : ''; ?>>Dismissed</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Region</label>
                        <select class="form-select" name="region">
                            <option value="all" <?php echo $region_filter === 'all' ? 'selected' : ''; ?>>All Regions</option>
                            <?php foreach($regions as $region): ?>
                                <option value="<?php echo $region['id']; ?>" <?php echo $region_filter == $region['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($region['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Crime Type</label>
                        <select class="form-select" name="crime_type">
                            <option value="all" <?php echo $crime_type_filter === 'all' ? 'selected' : ''; ?>>All Types</option>
                            <?php foreach($crime_types as $type): ?>
                                <option value="<?php echo htmlspecialchars($type['crime_type']); ?>" <?php echo $crime_type_filter == $type['crime_type'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($type['crime_type']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Date From</label>
                        <input type="date" class="form-control" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Date To</label>
                        <input type="date" class="form-control" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">Search</label>
                        <input type="text" class="form-control" name="search" placeholder="Report number, location..." value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="crime_report.php" class="btn btn-secondary">Clear Filters</a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Crime Reports Table -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Crime Reports</span>
                <span class="badge bg-primary"><?php echo $total_reports; ?> reports</span>
            </div>
            <div class="card-body">
                <!-- Bulk Assign Section -->
                <?php if ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer'): ?>
                <div class="bulk-assign-section">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <input type="checkbox" id="selectAll" class="form-check-input case-checkbox me-2">
                            <label for="selectAll" class="form-check-label fw-bold">Select All Cases</label>
                        </div>
                        <button class="btn btn-sm btn-warning" onclick="openBulkAssign()">
                            <i class="bi bi-person-plus me-1"></i> Assign Selected Cases
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <?php if ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer'): ?>
                                    <th width="40">Select</th>
                                <?php endif; ?>
                                <th>Report No.</th>
                                <th>Crime Type</th>
                                <th>Location</th>
                                <th>Region</th>
                                <th>Report Date</th>
                                <th>Status</th>
                                <th>Reporter</th>
                                <th>Officer In Charge</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($crime_reports as $report): ?>
                            <tr>
                                <?php if ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer'): ?>
                                    <td>
                                        <input type="checkbox" class="form-check-input case-checkbox case-select" value="<?php echo $report['id']; ?>">
                                    </td>
                                <?php endif; ?>
                                <td>
                                    <strong><?php echo htmlspecialchars($report['report_number']); ?></strong>
                                    <br><small class="text-muted"><?php echo date('M j, Y', strtotime($report['created_at'])); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($report['crime_type']); ?></td>
                                <td>
                                    <?php echo htmlspecialchars($report['location']); ?>
                                    <?php if ($report['latitude'] && $report['longitude']): ?>
                                        <br><small class="text-muted">📍 Has coordinates</small>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($report['region_name'] ?? 'N/A'); ?></td>
                                <td><?php echo date('M j, Y', strtotime($report['report_date'])); ?></td>
                                <td>
                                    <span class="report-status-badge 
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
                                <td>
                                    <?php if (!empty($report['reporter_name'])): ?>
                                        <strong><?php echo htmlspecialchars($report['reporter_name']); ?></strong>
                                        <?php if (!empty($report['reporter_contact'])): ?>
                                            <br><small class="text-muted"><?php echo htmlspecialchars($report['reporter_contact']); ?></small>
                                        <?php endif; ?>
                                        <?php if (!empty($report['reporter_type'])): ?>
                                            <br><small class="badge bg-info"><?php echo htmlspecialchars($report['reporter_type']); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">Not specified</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($report['officer_in_charge_name']): ?>
                                        <?php echo htmlspecialchars($report['officer_in_charge_name']); ?>
                                    <?php else: ?>
                                        <span class="text-muted">Not assigned</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="btn-group">
                                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#viewReportModal" 
                                                onclick="viewReport(<?php echo htmlspecialchars(json_encode($report)); ?>)">
                                            <i class="bi bi-eye"></i>
                                        </button>
                                        <?php if ($_SESSION['role'] === 'admin' || $_SESSION['user_id'] == $report['created_by'] || $_SESSION['user_id'] == $report['officer_in_charge']): ?>
                                            <button class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#updateStatusModal" 
                                                    onclick="updateStatus(<?php echo $report['id']; ?>, '<?php echo $report['status']; ?>')">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer'): ?>
                                            <button class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#assignOfficerModal" 
                                                    onclick="assignOfficer(<?php echo $report['id']; ?>, <?php echo $report['officer_in_charge'] ? $report['officer_in_charge'] : 'null'; ?>)">
                                                <i class="bi bi-person-plus"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if ($_SESSION['role'] === 'admin'): ?>
                                            <button class="btn btn-sm btn-outline-danger" onclick="deleteReport(<?php echo $report['id']; ?>)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (empty($crime_reports)): ?>
                            <tr>
                                <td colspan="<?php echo ($_SESSION['role'] === 'admin' || $_SESSION['role'] === 'senior officer') ? '10' : '9'; ?>" class="text-center text-muted py-4">
                                    <i class="bi bi-file-earmark-x display-4 d-block mb-2"></i>
                                    No crime reports found matching your criteria
                                </td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Add Report Modal -->
    <div class="modal fade" id="addReportModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Crime Report</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" id="addReportForm">
                    <input type="hidden" name="add_report" value="1">
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label required">Crime Type</label>
                                    <select class="form-select" name="crime_type" id="crime_type" required>
                                        <option value="">Select Crime Type</option>
                                        <option value="Theft">Theft</option>
                                        <option value="Assault">Assault</option>
                                        <option value="Burglary">Burglary</option>
                                        <option value="Robbery">Robbery</option>
                                        <option value="Sexual Assault">Sexual Assault</option>
                                        <option value="Domestic Violence">Domestic Violence</option>
                                        <option value="Vandalism">Vandalism</option>
                                        <option value="Fraud">Fraud</option>
                                        <option value="Drug Offense">Drug Offense</option>
                                        <option value="Traffic Violation">Traffic Violation</option>
                                        <option value="Homicide">Homicide</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label required">Report Date & Time</label>
                                    <input type="datetime-local" class="form-control" name="report_date" required id="report_date">
                                </div>
                            </div>
                        </div>
                        
                        <!-- Reporter Information -->
                        <div class="row">
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label class="form-label required">Reporter Name</label>
                                    <input type="text" class="form-control" name="reporter_name" required placeholder="Name of person reporting">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label class="form-label required">Reporter Contact</label>
                                    <input type="text" class="form-control" name="reporter_contact" required placeholder="Phone or email">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label class="form-label required">Reporter Type</label>
                                    <select class="form-select" name="reporter_type" required>
                                        <option value="Victim">Victim</option>
                                        <option value="Witness">Witness</option>
                                        <option value="Anonymous">Anonymous</option>
                                        <option value="Police">Police Officer</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Enhanced Location Search -->
                        <div class="row">
                            <div class="col-12">
                                <div class="mb-3">
                                    <label class="form-label required">Crime Location</label>
                                    <div class="location-wrapper">
                                        <input type="text" class="form-control" name="location" id="location" 
                                               placeholder="Type town, district, or region in The Gambia..." required
                                               autocomplete="off">
                                        <div class="typeahead-dropdown" id="locationDropdown"></div>
                                    </div>
                                    <small class="text-muted">Start typing any location in The Gambia (town, village, district, or region)</small>
                                    
                                    <!-- Location Details Display -->
                                    <div class="location-details" id="locationDetails">
                                        <div class="row small">
                                            <div class="col-4">
                                                <strong>Region:</strong>
                                                <span id="displayRegion">-</span>
                                            </div>
                                            <div class="col-4">
                                                <strong>District:</strong>
                                                <span id="displayDistrict">-</span>
                                            </div>
                                            <div class="col-4">
                                                <strong>Town/Village:</strong>
                                                <span id="displayTown">-</span>
                                            </div>
                                        </div>
                                        <div class="row small mt-1">
                                            <div class="col-6">
                                                <strong>Coordinates:</strong>
                                                <span id="displayCoordinates">-</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label required">Region</label>
                                    <select class="form-select" name="region_id" required>
                                        <option value="">Select Region</option>
                                        <?php foreach($regions as $region): ?>
                                            <option value="<?php echo $region['id']; ?>"><?php echo htmlspecialchars($region['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Coordinates (Optional)</label>
                                    <div class="row g-2">
                                        <div class="col-6">
                                            <input type="number" step="any" class="form-control" name="latitude" placeholder="Latitude" id="latitude">
                                        </div>
                                        <div class="col-6">
                                            <input type="number" step="any" class="form-control" name="longitude" placeholder="Longitude" id="longitude">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label required">Description</label>
                            <textarea class="form-control" name="description" rows="4" required placeholder="Detailed description of the crime incident"></textarea>
                        </div>
                        
                        <!-- Quick Tips -->
                        <div class="alert alert-info">
                            <small>
                                <i class="bi bi-info-circle"></i> 
                                <strong>Location Search Tips:</strong> 
                                Type any location name (town, village, district, or region) and select from the dropdown. 
                                The system will automatically detect the region, district, and coordinates.
                            </small>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="submitReportBtn">Add Report</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Report Modal -->
    <div class="modal fade" id="viewReportModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Crime Report Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="reportDetails">
                    <!-- Details will be loaded via JavaScript -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Update Status Modal -->
    <div class="modal fade" id="updateStatusModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Update Report Status</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="report_id" id="update_report_id">
                    <input type="hidden" name="update_status" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Status</label>
                            <select class="form-select" name="status" id="update_status" required>
                                <option value="Under Investigation">Under Investigation</option>
                                <option value="Solved">Solved</option>
                                <option value="Closed">Closed</option>
                                <option value="Dismissed">Dismissed</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Update Notes</label>
                            <textarea class="form-control" name="update_text" rows="3" placeholder="Add update notes (optional)"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Update Status</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Assign Officer Modal -->
    <div class="modal fade" id="assignOfficerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Assign Officer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="report_id" id="assign_report_id">
                    <input type="hidden" name="assign_officer" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Select Officer</label>
                            <select class="form-select" name="officer_id" id="assign_officer_id" required>
                                <option value="">Select Officer</option>
                                <?php foreach($officers as $officer): ?>
                                    <option value="<?php echo $officer['id']; ?>">
                                        <?php echo htmlspecialchars($officer['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Assign Officer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bulk Assign Cases Modal -->
    <div class="modal fade" id="assignCasesModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Assign Cases to Officers</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" id="bulkAssignForm">
                    <input type="hidden" name="bulk_assign_cases" value="1">
                    <div class="modal-body">
                        <div class="alert alert-info">
                            <i class="bi bi-info-circle me-2"></i>
                            Select multiple cases from the table and assign them to an officer in bulk.
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label required">Select Officer</label>
                            <select class="form-select" name="bulk_officer_id" id="bulk_officer_id" required>
                                <option value="">Select Officer</option>
                                <?php foreach($officers as $officer): ?>
                                    <option value="<?php echo $officer['id']; ?>">
                                        <?php echo htmlspecialchars($officer['full_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Selected Cases</label>
                            <div id="selectedCasesList" class="border rounded p-3" style="max-height: 200px; overflow-y: auto;">
                                <div class="text-muted text-center">No cases selected</div>
                            </div>
                            <input type="hidden" name="report_ids" id="bulk_report_ids" value="">
                        </div>
                        
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            This action will assign all selected cases to the chosen officer. Existing assignments will be overwritten.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary" id="bulkAssignBtn">Assign Selected Cases</button>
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
                        <?php if (!empty($logo_path)): ?>
                        <div class="alert alert-info">
                            <strong>Current Logo:</strong><br>
                            <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="Current Logo" style="max-height: 60px; margin-top: 10px;">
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

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Set current date and time for new report form
        document.addEventListener('DOMContentLoaded', function() {
            const now = new Date();
            const localDateTime = now.toISOString().slice(0, 16);
            document.getElementById('report_date').value = localDateTime;
            
            // Initialize bulk assignment functionality
            initializeBulkAssignment();
        });

        // Bulk Assignment Functionality
        function initializeBulkAssignment() {
            const selectAll = document.getElementById('selectAll');
            const caseCheckboxes = document.querySelectorAll('.case-select');
            
            // Select all functionality
            if (selectAll) {
                selectAll.addEventListener('change', function() {
                    caseCheckboxes.forEach(checkbox => {
                        checkbox.checked = this.checked;
                    });
                    updateSelectedCases();
                });
            }
            
            // Individual checkbox functionality
            caseCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', function() {
                    updateSelectedCases();
                    // Update select all checkbox state
                    if (selectAll) {
                        const allChecked = document.querySelectorAll('.case-select:checked').length === caseCheckboxes.length;
                        const someChecked = document.querySelectorAll('.case-select:checked').length > 0;
                        selectAll.checked = allChecked;
                        selectAll.indeterminate = someChecked && !allChecked;
                    }
                });
            });
            
            updateSelectedCases(); // Initialize display
        }

        function updateSelectedCases() {
            const selectedCases = [];
            const caseCheckboxes = document.querySelectorAll('.case-select:checked');
            const selectedCasesList = document.getElementById('selectedCasesList');
            const bulkReportIds = document.getElementById('bulk_report_ids');
            
            caseCheckboxes.forEach(checkbox => {
                if (checkbox.checked) {
                    selectedCases.push(checkbox.value);
                }
            });
            
            // Update hidden input with comma-separated values
            bulkReportIds.value = selectedCases.join(',');
            
            // Update display
            if (selectedCases.length > 0) {
                selectedCasesList.innerHTML = `
                    <div class="fw-bold mb-2">${selectedCases.length} case(s) selected</div>
                    <div class="small text-muted">Ready for assignment to officer</div>
                `;
            } else {
                selectedCasesList.innerHTML = '<div class="text-muted text-center">No cases selected</div>';
            }
        }

        function openBulkAssign() {
            const selectedCases = document.querySelectorAll('.case-select:checked');
            if (selectedCases.length === 0) {
                alert('Please select at least one case to assign.');
                return;
            }
            
            updateSelectedCases();
            const modal = new bootstrap.Modal(document.getElementById('assignCasesModal'));
            modal.show();
        }

        // Export functionality
        function exportReports(format) {
            // Get current filter parameters
            const urlParams = new URLSearchParams(window.location.search);
            
            // Add export parameters
            urlParams.append('export', '1');
            urlParams.append('format', format);
            
            // Create export URL
            let exportUrl = `admin_export_reports.php?${urlParams.toString()}`;
            
            // Open in new tab/window for download
            window.open(exportUrl, '_blank');
        }

        // Alternative client-side export (for smaller datasets)
        function exportReportsClient(format) {
            const table = document.querySelector('.table');
            let data = [];
            const rows = table.querySelectorAll('tr');
            
            // Get headers
            const headers = [];
            const headerCells = rows[0].querySelectorAll('th');
            headerCells.forEach((cell, index) => {
                // Skip select column for admins/senior officers
                if (index === 0 && (cell.querySelector('input[type="checkbox"]'))) {
                    return; // Skip checkbox column
                }
                headers.push(cell.innerText.replace(/(\r\n|\n|\r)/gm, "").replace(/(\s\s)/gm, " "));
            });
            data.push(headers);
            
            // Get data rows
            for (let i = 1; i < rows.length; i++) {
                let row = [];
                const cols = rows[i].querySelectorAll('td');
                
                cols.forEach((cell, index) => {
                    // Skip select column for admins/senior officers
                    if (index === 0 && cell.querySelector('input[type="checkbox"]')) {
                        return;
                    }
                    let text = cell.innerText.replace(/(\r\n|\n|\r)/gm, "").replace(/(\s\s)/gm, " ");
                    row.push(text);
                });
                
                if (row.length > 0) {
                    data.push(row);
                }
            }
            
            if (format === 'csv') {
                downloadCSV(data, `crime-reports-${new Date().toISOString().split('T')[0]}.csv`);
            } else if (format === 'excel') {
                downloadExcel(data, `crime-reports-${new Date().toISOString().split('T')[0]}.xlsx`);
            }
        }

        function downloadCSV(data, filename) {
            const csvContent = data.map(row => 
                row.map(field => `"${field}"`).join(',')
            ).join('\n');
            
            const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
            const link = document.createElement("a");
            const url = URL.createObjectURL(blob);
            link.setAttribute("href", url);
            link.setAttribute("download", filename);
            link.style.visibility = 'hidden';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        function downloadExcel(data, filename) {
            // For Excel, we'll create an HTML table that Excel can open
            let htmlTable = '<table border="1">';
            
            data.forEach(row => {
                htmlTable += '<tr>';
                row.forEach(cell => {
                    htmlTable += `<td>${cell}</td>`;
                });
                htmlTable += '</tr>';
            });
            
            htmlTable += '</table>';
            
            const blob = new Blob([htmlTable], { type: 'application/vnd.ms-excel' });
            const link = document.createElement("a");
            const url = URL.createObjectURL(blob);
            link.setAttribute("href", url);
            link.setAttribute("download", filename);
            link.style.visibility = 'hidden';
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);
        }

        // Location typeahead functionality
        document.addEventListener('DOMContentLoaded', function() {
            const locationInput = document.getElementById('location');
            const locationDropdown = document.getElementById('locationDropdown');
            const locationDetails = document.getElementById('locationDetails');
            let activeItemIndex = -1;
            let currentLocations = [];

            // Sample location data for The Gambia
            const sampleLocations = [
                {
                    town_name: "Bakau",
                    district_name: "Kanifing",
                    region_name: "Kanifing",
                    full_location: "Bakau, Kanifing, Kanifing",
                    region_id: "2",
                    district_id: "1",
                    town_id: "1",
                    latitude: "13.4695",
                    longitude: "-16.6910"
                },
                {
                    town_name: "Serrekunda",
                    district_name: "Kanifing",
                    region_name: "Kanifing",
                    full_location: "Serrekunda, Kanifing, Kanifing",
                    region_id: "2",
                    district_id: "1",
                    town_id: "2",
                    latitude: "13.4333",
                    longitude: "-16.6667"
                },
                {
                    town_name: "Brikama",
                    district_name: "Brikama",
                    region_name: "West Coast",
                    full_location: "Brikama, Brikama, West Coast",
                    region_id: "3",
                    district_id: "2",
                    town_id: "3",
                    latitude: "13.2714",
                    longitude: "-16.6494"
                },
                {
                    town_name: "Banjul",
                    district_name: "Banjul",
                    region_name: "Banjul",
                    full_location: "Banjul, Banjul, Banjul",
                    region_id: "1",
                    district_id: "3",
                    town_id: "4",
                    latitude: "13.4549",
                    longitude: "-16.5790"
                },
                {
                    town_name: "Farafenni",
                    district_name: "Upper Niumi",
                    region_name: "North Bank",
                    full_location: "Farafenni, Upper Niumi, North Bank",
                    region_id: "5",
                    district_id: "4",
                    town_id: "5",
                    latitude: "13.5667",
                    longitude: "-15.6000"
                }
            ];

            // Location input event listener
            locationInput.addEventListener('input', function() {
                const value = this.value.toLowerCase().trim();
                currentLocations = sampleLocations.filter(loc => 
                    loc.town_name.toLowerCase().includes(value) ||
                    loc.district_name.toLowerCase().includes(value) ||
                    loc.region_name.toLowerCase().includes(value) ||
                    loc.full_location.toLowerCase().includes(value)
                );

                if (currentLocations.length > 0 && value.length > 1) {
                    showLocationDropdown(currentLocations);
                } else {
                    hideLocationDropdown();
                    hideLocationDetails();
                }
            });

            locationInput.addEventListener('keydown', function(e) {
                const items = locationDropdown.querySelectorAll('.typeahead-item');
                
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    activeItemIndex = Math.min(activeItemIndex + 1, items.length - 1);
                    updateActiveItem(items);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    activeItemIndex = Math.max(activeItemIndex - 1, -1);
                    updateActiveItem(items);
                } else if (e.key === 'Enter' && activeItemIndex >= 0) {
                    e.preventDefault();
                    items[activeItemIndex].click();
                } else if (e.key === 'Escape') {
                    hideLocationDropdown();
                }
            });

            function showLocationDropdown(filteredLocations) {
                locationDropdown.innerHTML = '';
                filteredLocations.forEach((location, index) => {
                    const item = document.createElement('div');
                    item.className = 'typeahead-item';
                    item.innerHTML = `
                        <div class="fw-bold">${location.town_name}</div>
                        <div class="small text-muted">
                            <span class="badge bg-primary location-badge">${location.district_name}</span>
                            <span class="badge bg-secondary location-badge">${location.region_name}</span>
                        </div>
                    `;
                    item.addEventListener('click', function() {
                        selectLocation(location);
                    });
                    item.addEventListener('mouseenter', function() {
                        activeItemIndex = index;
                        updateActiveItem();
                    });
                    locationDropdown.appendChild(item);
                });
                locationDropdown.style.display = 'block';
                activeItemIndex = -1;
            }

            function hideLocationDropdown() {
                locationDropdown.style.display = 'none';
                activeItemIndex = -1;
            }

            function updateActiveItem() {
                const items = locationDropdown.querySelectorAll('.typeahead-item');
                items.forEach((child, index) => {
                    child.classList.toggle('active', index === activeItemIndex);
                });
            }

            function selectLocation(location) {
                locationInput.value = location.full_location;
                
                // Set region in dropdown
                document.querySelector('select[name="region_id"]').value = location.region_id;
                
                // Set coordinates
                document.getElementById('latitude').value = location.latitude;
                document.getElementById('longitude').value = location.longitude;
                
                // Display location details
                document.getElementById('displayRegion').textContent = location.region_name;
                document.getElementById('displayDistrict').textContent = location.district_name;
                document.getElementById('displayTown').textContent = location.town_name;
                document.getElementById('displayCoordinates').textContent = 
                    `${location.latitude}, ${location.longitude}`;
                
                locationDetails.style.display = 'block';
                hideLocationDropdown();
            }

            function hideLocationDetails() {
                locationDetails.style.display = 'none';
                document.getElementById('displayRegion').textContent = '-';
                document.getElementById('displayDistrict').textContent = '-';
                document.getElementById('displayTown').textContent = '-';
                document.getElementById('displayCoordinates').textContent = '-';
            }

            // Hide dropdown when clicking outside
            document.addEventListener('click', function(e) {
                if (!locationInput.contains(e.target) && !locationDropdown.contains(e.target)) {
                    hideLocationDropdown();
                }
            });
        });

        function viewReport(report) {
            const statusBadgeClass = {
                'Solved': 'bg-success',
                'Under Investigation': 'bg-warning',
                'Closed': 'bg-secondary',
                'Dismissed': 'bg-danger'
            }[report.status] || 'bg-primary';

            const reporterInfo = report.reporter_name ? `
                <div class="row mt-3">
                    <div class="col-12">
                        <h6>Reporter Information</h6>
                        <p><strong>Name:</strong> ${report.reporter_name}</p>
                        ${report.reporter_contact ? `<p><strong>Contact:</strong> ${report.reporter_contact}</p>` : ''}
                        ${report.reporter_type ? `<p><strong>Type:</strong> <span class="badge bg-info">${report.reporter_type}</span></p>` : ''}
                    </div>
                </div>
            ` : '';

            const details = `
                <div class="row">
                    <div class="col-md-6">
                        <h6>Report Information</h6>
                        <p><strong>Report Number:</strong> ${report.report_number}</p>
                        <p><strong>Crime Type:</strong> ${report.crime_type}</p>
                        <p><strong>Status:</strong> <span class="badge ${statusBadgeClass}">${report.status}</span></p>
                        <p><strong>Report Date:</strong> ${new Date(report.report_date).toLocaleDateString()}</p>
                    </div>
                    <div class="col-md-6">
                        <h6>Location Details</h6>
                        <p><strong>Region:</strong> ${report.region_name || 'N/A'}</p>
                        <p><strong>Location:</strong> ${report.location}</p>
                        ${report.latitude && report.longitude ? 
                            `<p><strong>Coordinates:</strong> ${report.latitude}, ${report.longitude}</p>` : 
                            '<p><strong>Coordinates:</strong> Not specified</p>'
                        }
                    </div>
                </div>
                <div class="row mt-3">
                    <div class="col-12">
                        <h6>Description</h6>
                        <p>${report.description || 'No description provided.'}</p>
                    </div>
                </div>
                ${reporterInfo}
                <div class="row mt-3">
                    <div class="col-md-6">
                        <h6>Personnel</h6>
                        <p><strong>Created By:</strong> ${report.created_by_name}</p>
                        <p><strong>Officer In Charge:</strong> ${report.officer_in_charge_name || 'Not assigned'}</p>
                    </div>
                    <div class="col-md-6">
                        <h6>Timestamps</h6>
                        <p><strong>Created:</strong> ${new Date(report.created_at).toLocaleString()}</p>
                        <p><strong>Last Updated:</strong> ${new Date(report.updated_at).toLocaleString()}</p>
                    </div>
                </div>
            `;
            document.getElementById('reportDetails').innerHTML = details;
        }

        function updateStatus(reportId, currentStatus) {
            document.getElementById('update_report_id').value = reportId;
            document.getElementById('update_status').value = currentStatus;
        }

        function assignOfficer(reportId, currentOfficerId) {
            document.getElementById('assign_report_id').value = reportId;
            document.getElementById('assign_officer_id').value = currentOfficerId || '';
        }

        function deleteReport(reportId) {
            if (confirm('Are you sure you want to delete this crime report? This action cannot be undone.')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const reportIdInput = document.createElement('input');
                reportIdInput.type = 'hidden';
                reportIdInput.name = 'report_id';
                reportIdInput.value = reportId;
                
                const submitInput = document.createElement('input');
                submitInput.type = 'hidden';
                submitInput.name = 'delete_report';
                submitInput.value = '1';
                
                form.appendChild(reportIdInput);
                form.appendChild(submitInput);
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Form validation for add report
        document.getElementById('addReportForm').addEventListener('submit', function(e) {
            const crimeType = document.querySelector('select[name="crime_type"]').value;
            const reporterName = document.querySelector('input[name="reporter_name"]').value.trim();
            const location = document.querySelector('input[name="location"]').value.trim();
            const description = document.querySelector('textarea[name="description"]').value.trim();
            const region = document.querySelector('select[name="region_id"]').value;
            
            if (!crimeType || !reporterName || !location || !description || !region) {
                e.preventDefault();
                alert('Please fill in all required fields (marked with *).');
                return false;
            }
        });

        // Form validation for bulk assign
        document.getElementById('bulkAssignForm').addEventListener('submit', function(e) {
            const officerId = document.getElementById('bulk_officer_id').value;
            const reportIds = document.getElementById('bulk_report_ids').value;
            
            if (!officerId || !reportIds) {
                e.preventDefault();
                alert('Please select an officer and at least one case.');
                return false;
            }
        });
    </script>
</body>
</html>