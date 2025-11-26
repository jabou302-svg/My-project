<?php
// senior_officer_management.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Approve Officer
    if (isset($_POST['approve_officer'])) {
        $officer_id = $_POST['officer_id'];
        $stmt = $conn->prepare("UPDATE users SET approval_status = 'Verified' WHERE id = ?");
        $stmt->execute([$officer_id]);
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Officer approved', "Officer ID: $officer_id was approved");
        
        $_SESSION['success'] = "Officer approved successfully!";
    }
    
    // Reject Officer
    if (isset($_POST['reject_officer'])) {
        $officer_id = $_POST['officer_id'];
        $stmt = $conn->prepare("UPDATE users SET approval_status = 'Rejected' WHERE id = ?");
        $stmt->execute([$officer_id]);
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Officer rejected', "Officer ID: $officer_id was rejected");
        
        $_SESSION['success'] = "Officer rejected successfully!";
    }
    
    // Activate/Deactivate Officer
    if (isset($_POST['toggle_officer_status'])) {
        $officer_id = $_POST['officer_id'];
        $current_status = $_POST['current_status'];
        $new_status = $current_status ? 0 : 1;
        
        $stmt = $conn->prepare("UPDATE users SET is_active = ? WHERE id = ?");
        $stmt->execute([$new_status, $officer_id]);
        
        $action = $new_status ? 'activated' : 'deactivated';
        logActivity($conn, $session['user_id'], "Officer $action", "Officer ID: $officer_id was $action");
        
        $_SESSION['success'] = "Officer {$action} successfully!";
    }
    
    // Reset Officer Password
    if (isset($_POST['reset_officer_password'])) {
        $officer_id = $_POST['officer_id'];
        $temporary_password = generateTemporaryPassword();
        $hashed_password = password_hash($temporary_password, PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $stmt->execute([$hashed_password, $officer_id]);
        
        logActivity($conn, $session['user_id'], 'Password reset', "Password was reset for Officer ID: $officer_id");
        
        $_SESSION['success'] = "Password reset successfully! Temporary password: <strong>$temporary_password</strong>";
    }
    
    // Update Region
    if (isset($_POST['update_region'])) {
        $region_id = $_POST['region_id'];
        $name = $_POST['name'];
        $latitude = $_POST['latitude'];
        $longitude = $_POST['longitude'];
        $description = $_POST['description'];
        
        $stmt = $conn->prepare("UPDATE regions SET name = ?, latitude = ?, longitude = ?, description = ? WHERE id = ?");
        $stmt->execute([$name, $latitude, $longitude, $description, $region_id]);
        
        logActivity($conn, $session['user_id'], 'Region updated', "Region ID: $region_id was updated");
        
        $_SESSION['success'] = "Region updated successfully!";
    }
    
    // Add District
    if (isset($_POST['add_district'])) {
        $region_id = $_POST['region_id'];
        $name = $_POST['name'];
        $latitude = $_POST['latitude'];
        $longitude = $_POST['longitude'];
        $description = $_POST['description'];
        
        $stmt = $conn->prepare("INSERT INTO districts (region_id, name, latitude, longitude, description) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$region_id, $name, $latitude, $longitude, $description]);
        
        logActivity($conn, $session['user_id'], 'District added', "District '$name' was added to Region ID: $region_id");
        
        $_SESSION['success'] = "District added successfully!";
    }
    
    // Add Town
    if (isset($_POST['add_town'])) {
        $district_id = $_POST['district_id'];
        $name = $_POST['name'];
        $latitude = $_POST['latitude'];
        $longitude = $_POST['longitude'];
        $description = $_POST['description'];
        
        $stmt = $conn->prepare("INSERT INTO towns (district_id, name, latitude, longitude, description) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$district_id, $name, $latitude, $longitude, $description]);
        
        logActivity($conn, $session['user_id'], 'Town added', "Town '$name' was added to District ID: $district_id");
        
        $_SESSION['success'] = "Town added successfully!";
    }
    
    header("Location: senior_officer_management.php");
    exit();
}

// Fetch data for the management page
try {
    // Get senior officer's region (if assigned)
    $senior_officer_region = null;
    $region_stmt = $conn->prepare("SELECT region_id FROM users WHERE id = ?");
    $region_stmt->execute([$session['user_id']]);
    $region_result = $region_stmt->fetch();
    $senior_officer_region = $region_result['region_id'] ?? null;

    // Fetch all officers (filtered by region if assigned)
    if ($senior_officer_region) {
        $officers_stmt = $conn->prepare("
            SELECT u.*, r.name as region_name 
            FROM users u 
            LEFT JOIN regions r ON u.region_id = r.id 
            WHERE u.role = 'officer' AND u.region_id = ?
            ORDER BY u.created_at DESC
        ");
        $officers_stmt->execute([$senior_officer_region]);
    } else {
        $officers_stmt = $conn->prepare("
            SELECT u.*, r.name as region_name 
            FROM users u 
            LEFT JOIN regions r ON u.region_id = r.id 
            WHERE u.role = 'officer'
            ORDER BY u.created_at DESC
        ");
        $officers_stmt->execute();
    }
    $officers = $officers_stmt->fetchAll();

    // Fetch pending officers for approval
    if ($senior_officer_region) {
        $pending_stmt = $conn->prepare("
            SELECT u.*, r.name as region_name 
            FROM users u 
            LEFT JOIN regions r ON u.region_id = r.id 
            WHERE u.role = 'officer' AND u.approval_status = 'Pending' AND u.region_id = ?
            ORDER BY u.created_at DESC
        ");
        $pending_stmt->execute([$senior_officer_region]);
    } else {
        $pending_stmt = $conn->prepare("
            SELECT u.*, r.name as region_name 
            FROM users u 
            LEFT JOIN regions r ON u.region_id = r.id 
            WHERE u.role = 'officer' AND u.approval_status = 'Pending'
            ORDER BY u.created_at DESC
        ");
        $pending_stmt->execute();
    }
    $pending_officers = $pending_stmt->fetchAll();

    // Fetch all regions
    $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
    $regions_stmt->execute();
    $regions = $regions_stmt->fetchAll();

    // Fetch districts with region names
    $districts_stmt = $conn->prepare("
        SELECT d.*, r.name as region_name 
        FROM districts d 
        LEFT JOIN regions r ON d.region_id = r.id 
        ORDER BY r.name, d.name
    ");
    $districts_stmt->execute();
    $districts = $districts_stmt->fetchAll();

    // Fetch towns with district and region names
    $towns_stmt = $conn->prepare("
        SELECT t.*, d.name as district_name, r.name as region_name 
        FROM towns t 
        LEFT JOIN districts d ON t.district_id = d.id 
        LEFT JOIN regions r ON d.region_id = r.id 
        ORDER BY r.name, d.name, t.name
        LIMIT 100
    ");
    $towns_stmt->execute();
    $towns = $towns_stmt->fetchAll();

    // Statistics
    $total_officers = count($officers);
    $active_officers = count(array_filter($officers, function($officer) {
        return $officer['is_active'];
    }));
    $pending_approvals = count($pending_officers);
    $verified_officers = count(array_filter($officers, function($officer) {
        return $officer['approval_status'] === 'Verified';
    }));

} catch(PDOException $e) {
    die("Error fetching data: " . $e->getMessage());
}

// Helper function to generate temporary password
function generateTemporaryPassword($length = 8) {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $password = '';
    for ($i = 0; $i < $length; $i++) {
        $password .= $chars[rand(0, strlen($chars) - 1)];
    }
    return $password;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Officer Management - Crime Management System</title>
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
        }

        .sidebar {
            background: #1e293b;
            color: white;
            height: 100vh;
            position: fixed;
            padding: 0;
            box-shadow: 3px 0 15px rgba(0,0,0,0.1);
            z-index: 1000;
        }

        .main-content {
            margin-left: 280px;
            padding: 20px;
            min-height: 100vh;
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

        .stat-card.danger::before { background: var(--danger); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.success::before { background: var(--secondary); }
        .stat-card.info::before { background: var(--info); }

        .stat-number {
            font-size: 2.2rem;
            font-weight: 700;
            margin-bottom: 5px;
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
        }

        .card-header {
            background: white;
            border-bottom: 1px solid #e2e8f0;
            padding: 15px 20px;
            font-weight: 600;
            border-radius: 12px 12px 0 0 !important;
        }

        .table th {
            border-top: none;
            font-weight: 600;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 500;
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

        .nav-tabs .nav-link {
            border: none;
            color: #64748b;
            font-weight: 500;
            padding: 12px 20px;
        }

        .nav-tabs .nav-link.active {
            color: var(--primary);
            border-bottom: 2px solid var(--primary);
            background: transparent;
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
    <!-- Include Sidebar -->
    <?php include 'senior_officer_sidebar.php'; ?>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-light bg-white rounded shadow-sm mb-4">
            <div class="container-fluid">
                <h4 class="mb-0">
                    <i class="bi bi-people-fill text-primary me-2"></i>
                    Officer & Region Management
                </h4>
                <div class="d-flex align-items-center">
                    <span class="text-muted me-3">Senior Officer: <?php echo htmlspecialchars($session['full_name']); ?></span>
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
                    <div class="stat-number"><?php echo $total_officers; ?></div>
                    <div class="stat-label">Total Officers</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $active_officers; ?></div>
                    <div class="stat-label">Active Officers</div>
                    <i class="bi bi-person-check stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $pending_approvals; ?></div>
                    <div class="stat-label">Pending Approvals</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $verified_officers; ?></div>
                    <div class="stat-label">Verified Officers</div>
                    <i class="bi bi-shield-check stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Management Tabs -->
        <div class="card">
            <div class="card-header">
                <ul class="nav nav-tabs card-header-tabs" id="managementTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="officers-tab" data-bs-toggle="tab" data-bs-target="#officers" type="button" role="tab">
                            <i class="bi bi-people me-1"></i>Officer Management
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="pending-tab" data-bs-toggle="tab" data-bs-target="#pending" type="button" role="tab">
                            <i class="bi bi-clock me-1"></i>Pending Approvals
                            <?php if ($pending_approvals > 0): ?>
                                <span class="badge bg-danger ms-1"><?php echo $pending_approvals; ?></span>
                            <?php endif; ?>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="regions-tab" data-bs-toggle="tab" data-bs-target="#regions" type="button" role="tab">
                            <i class="bi bi-map me-1"></i>Regions & Locations
                        </button>
                    </li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content" id="managementTabsContent">
                    
                    <!-- Officers Tab -->
                    <div class="tab-pane fade show active" id="officers" role="tabpanel">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Email</th>
                                        <th>Phone</th>
                                        <th>Region</th>
                                        <th>Status</th>
                                        <th>Approval</th>
                                        <th>Last Login</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($officers as $officer): ?>
                                    <tr>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center me-2" style="width: 32px; height: 32px;">
                                                    <?php echo strtoupper(substr($officer['full_name'], 0, 1)); ?>
                                                </div>
                                                <?php echo htmlspecialchars($officer['full_name']); ?>
                                            </div>
                                        </td>
                                        <td><?php echo htmlspecialchars($officer['email']); ?></td>
                                        <td><?php echo htmlspecialchars($officer['phone'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($officer['region_name'] ?? 'N/A'); ?></td>
                                        <td>
                                            <span class="badge <?php echo $officer['is_active'] ? 'bg-success' : 'bg-danger'; ?>">
                                                <?php echo $officer['is_active'] ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="badge 
                                                <?php 
                                                switch($officer['approval_status']) {
                                                    case 'Verified': echo 'bg-success'; break;
                                                    case 'Pending': echo 'bg-warning'; break;
                                                    case 'Rejected': echo 'bg-danger'; break;
                                                    default: echo 'bg-secondary';
                                                }
                                                ?>">
                                                <?php echo htmlspecialchars($officer['approval_status']); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php echo $officer['last_login'] ? date('M j, Y g:i A', strtotime($officer['last_login'])) : 'Never'; ?>
                                        </td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <!-- Activate/Deactivate -->
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                    <input type="hidden" name="current_status" value="<?php echo $officer['is_active']; ?>">
                                                    <button type="submit" name="toggle_officer_status" class="btn btn-<?php echo $officer['is_active'] ? 'warning' : 'success'; ?>">
                                                        <i class="bi bi-<?php echo $officer['is_active'] ? 'pause' : 'play'; ?>"></i>
                                                    </button>
                                                </form>
                                                
                                                <!-- Reset Password -->
                                                <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#resetPasswordModal" 
                                                    data-officer-id="<?php echo $officer['id']; ?>" 
                                                    data-officer-name="<?php echo htmlspecialchars($officer['full_name']); ?>">
                                                    <i class="bi bi-key"></i>
                                                </button>
                                                
                                                <!-- View Details -->
                                                <a href="officer_details.php?id=<?php echo $officer['id']; ?>" class="btn btn-primary">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($officers)): ?>
                                    <tr>
                                        <td colspan="8" class="text-center text-muted py-4">
                                            <i class="bi bi-people display-4 d-block mb-2"></i>
                                            No officers found
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Pending Approvals Tab -->
                    <div class="tab-pane fade" id="pending" role="tabpanel">
                        <?php if (!empty($pending_officers)): ?>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                Review and approve officer registration requests below.
                            </div>
                        <?php endif; ?>
                        
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Email</th>
                                        <th>Phone</th>
                                        <th>Police Station</th>
                                        <th>Region</th>
                                        <th>Registration Date</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($pending_officers as $officer): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($officer['full_name']); ?></td>
                                        <td><?php echo htmlspecialchars($officer['email']); ?></td>
                                        <td><?php echo htmlspecialchars($officer['phone'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($officer['police_station'] ?? 'N/A'); ?></td>
                                        <td><?php echo htmlspecialchars($officer['region_name'] ?? 'N/A'); ?></td>
                                        <td><?php echo date('M j, Y', strtotime($officer['created_at'])); ?></td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                    <button type="submit" name="approve_officer" class="btn btn-success">
                                                        <i class="bi bi-check-lg me-1"></i>Approve
                                                    </button>
                                                </form>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="officer_id" value="<?php echo $officer['id']; ?>">
                                                    <button type="submit" name="reject_officer" class="btn btn-danger">
                                                        <i class="bi bi-x-lg me-1"></i>Reject
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($pending_officers)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center text-muted py-4">
                                            <i class="bi bi-check-circle display-4 d-block mb-2"></i>
                                            No pending approvals
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Regions Tab -->
                    <div class="tab-pane fade" id="regions" role="tabpanel">
                        <div class="row">
                            <!-- Regions List -->
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <span>Regions</span>
                                        <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addRegionModal">
                                            <i class="bi bi-plus me-1"></i>Add Region
                                        </button>
                                    </div>
                                    <div class="card-body">
                                        <div class="list-group">
                                            <?php foreach($regions as $region): ?>
                                            <div class="list-group-item">
                                                <div class="d-flex justify-content-between align-items-center">
                                                    <div>
                                                        <h6 class="mb-1"><?php echo htmlspecialchars($region['name']); ?></h6>
                                                        <small class="text-muted">
                                                            Coordinates: <?php echo htmlspecialchars($region['latitude']); ?>, <?php echo htmlspecialchars($region['longitude']); ?>
                                                        </small>
                                                    </div>
                                                    <button class="btn btn-sm btn-outline-primary" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#editRegionModal"
                                                        data-region-id="<?php echo $region['id']; ?>"
                                                        data-region-name="<?php echo htmlspecialchars($region['name']); ?>"
                                                        data-region-lat="<?php echo htmlspecialchars($region['latitude']); ?>"
                                                        data-region-lng="<?php echo htmlspecialchars($region['longitude']); ?>"
                                                        data-region-desc="<?php echo htmlspecialchars($region['description']); ?>">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Districts and Towns -->
                            <div class="col-md-6">
                                <div class="card">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <span>Districts & Towns</span>
                                        <div class="btn-group">
                                            <button class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#addDistrictModal">
                                                <i class="bi bi-plus me-1"></i>Add District
                                            </button>
                                            <button class="btn btn-sm btn-info" data-bs-toggle="modal" data-bs-target="#addTownModal">
                                                <i class="bi bi-plus me-1"></i>Add Town
                                            </button>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                                            <table class="table table-sm">
                                                <thead>
                                                    <tr>
                                                        <th>Type</th>
                                                        <th>Name</th>
                                                        <th>Parent</th>
                                                        <th>Coordinates</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach($districts as $district): ?>
                                                    <tr>
                                                        <td><span class="badge bg-primary">District</span></td>
                                                        <td><?php echo htmlspecialchars($district['name']); ?></td>
                                                        <td><?php echo htmlspecialchars($district['region_name']); ?></td>
                                                        <td>
                                                            <small class="text-muted">
                                                                <?php echo $district['latitude'] ? htmlspecialchars($district['latitude']) : 'N/A'; ?>, 
                                                                <?php echo $district['longitude'] ? htmlspecialchars($district['longitude']) : 'N/A'; ?>
                                                            </small>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                    
                                                    <?php foreach($towns as $town): ?>
                                                    <tr>
                                                        <td><span class="badge bg-success">Town</span></td>
                                                        <td><?php echo htmlspecialchars($town['name']); ?></td>
                                                        <td>
                                                            <small>
                                                                <?php echo htmlspecialchars($town['district_name']); ?> 
                                                                (<?php echo htmlspecialchars($town['region_name']); ?>)
                                                            </small>
                                                        </td>
                                                        <td>
                                                            <small class="text-muted">
                                                                <?php echo $town['latitude'] ? htmlspecialchars($town['latitude']) : 'N/A'; ?>, 
                                                                <?php echo $town['longitude'] ? htmlspecialchars($town['longitude']) : 'N/A'; ?>
                                                            </small>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Reset Password Modal -->
    <div class="modal fade" id="resetPasswordModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Reset Officer Password</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <input type="hidden" name="officer_id" id="resetOfficerId">
                        <p>Are you sure you want to reset the password for <strong id="resetOfficerName"></strong>?</p>
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            A temporary password will be generated and displayed. The officer will need to change it upon next login.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="reset_officer_password" class="btn btn-primary">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Region Modal -->
    <div class="modal fade" id="editRegionModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Region</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <input type="hidden" name="region_id" id="editRegionId">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Region Name</label>
                            <input type="text" class="form-control" name="name" id="editRegionName" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Latitude</label>
                                    <input type="text" class="form-control" name="latitude" id="editRegionLat" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Longitude</label>
                                    <input type="text" class="form-control" name="longitude" id="editRegionLng" required>
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" id="editRegionDesc" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="update_region" class="btn btn-primary">Update Region</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add District Modal -->
    <div class="modal fade" id="addDistrictModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New District</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Region</label>
                            <select class="form-select" name="region_id" required>
                                <option value="">Select Region</option>
                                <?php foreach($regions as $region): ?>
                                    <option value="<?php echo $region['id']; ?>"><?php echo htmlspecialchars($region['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">District Name</label>
                            <input type="text" class="form-control" name="name" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Latitude</label>
                                    <input type="text" class="form-control" name="latitude">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Longitude</label>
                                    <input type="text" class="form-control" name="longitude">
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_district" class="btn btn-primary">Add District</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Town Modal -->
    <div class="modal fade" id="addTownModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Town</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">District</label>
                            <select class="form-select" name="district_id" required>
                                <option value="">Select District</option>
                                <?php foreach($districts as $district): ?>
                                    <option value="<?php echo $district['id']; ?>">
                                        <?php echo htmlspecialchars($district['name']); ?> (<?php echo htmlspecialchars($district['region_name']); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Town Name</label>
                            <input type="text" class="form-control" name="name" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Latitude</label>
                                    <input type="text" class="form-control" name="latitude">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Longitude</label>
                                    <input type="text" class="form-control" name="longitude">
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_town" class="btn btn-primary">Add Town</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Reset Password Modal
        document.getElementById('resetPasswordModal').addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            const officerId = button.getAttribute('data-officer-id');
            const officerName = button.getAttribute('data-officer-name');
            
            document.getElementById('resetOfficerId').value = officerId;
            document.getElementById('resetOfficerName').textContent = officerName;
        });

        // Edit Region Modal
        document.getElementById('editRegionModal').addEventListener('show.bs.modal', function (event) {
            const button = event.relatedTarget;
            const regionId = button.getAttribute('data-region-id');
            const regionName = button.getAttribute('data-region-name');
            const regionLat = button.getAttribute('data-region-lat');
            const regionLng = button.getAttribute('data-region-lng');
            const regionDesc = button.getAttribute('data-region-desc');
            
            document.getElementById('editRegionId').value = regionId;
            document.getElementById('editRegionName').value = regionName;
            document.getElementById('editRegionLat').value = regionLat;
            document.getElementById('editRegionLng').value = regionLng;
            document.getElementById('editRegionDesc').value = regionDesc;
        });

        // Tab persistence
        document.addEventListener('DOMContentLoaded', function() {
            const activeTab = localStorage.getItem('activeManagementTab');
            if (activeTab) {
                const tab = new bootstrap.Tab(document.getElementById(activeTab + '-tab'));
                tab.show();
            }

            // Save active tab on change
            const tabEls = document.querySelectorAll('button[data-bs-toggle="tab"]');
            tabEls.forEach(tabEl => {
                tabEl.addEventListener('shown.bs.tab', function (event) {
                    const activeTab = event.target.getAttribute('id').replace('-tab', '');
                    localStorage.setItem('activeManagementTab', activeTab);
                });
            });
        });
    </script>
</body>
</html>