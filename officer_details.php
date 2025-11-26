<?php
// officer_details.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Get officer ID from query parameter
$officer_id = $_GET['id'] ?? null;

if (!$officer_id) {
    $_SESSION['error'] = "No officer specified.";
    header("Location: senior_officer_management.php");
    exit();
}

// Fetch officer details
try {
    $officer_stmt = $conn->prepare("
        SELECT u.*, r.name as region_name 
        FROM users u 
        LEFT JOIN regions r ON u.region_id = r.id 
        WHERE u.id = ? AND u.role = 'officer'
    ");
    $officer_stmt->execute([$officer_id]);
    $officer = $officer_stmt->fetch();

    if (!$officer) {
        $_SESSION['error'] = "Officer not found.";
        header("Location: senior_officer_management.php");
        exit();
    }

    // Fetch crime reports created by this officer
    $reports_stmt = $conn->prepare("
        SELECT * FROM crime_reports 
        WHERE created_by = ? 
        ORDER BY created_at DESC 
        LIMIT 20
    ");
    $reports_stmt->execute([$officer_id]);
    $crime_reports = $reports_stmt->fetchAll();

    // Fetch statistics
    $total_reports = count($crime_reports);
    $solved_reports = count(array_filter($crime_reports, function($report) {
        return $report['status'] === 'Solved';
    }));
    $active_reports = count(array_filter($crime_reports, function($report) {
        return $report['status'] === 'Under Investigation';
    }));

} catch(PDOException $e) {
    die("Error fetching officer details: " . $e->getMessage());
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Update officer information
    if (isset($_POST['update_officer'])) {
        $full_name = $_POST['full_name'];
        $email = $_POST['email'];
        $phone = $_POST['phone'];
        $police_station = $_POST['police_station'];
        $region_id = $_POST['region_id'];
        $is_active = isset($_POST['is_active']) ? 1 : 0;

        $stmt = $conn->prepare("
            UPDATE users 
            SET full_name = ?, email = ?, phone = ?, police_station = ?, region_id = ?, is_active = ?, updated_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $stmt->execute([$full_name, $email, $phone, $police_station, $region_id, $is_active, $officer_id]);

        // Log activity
        logActivity($conn, $session['user_id'], 'Officer details updated', "Officer ID: $officer_id was updated");

        $_SESSION['success'] = "Officer information updated successfully!";
        header("Location: officer_details.php?id=$officer_id");
        exit();
    }

    // Reset password
    if (isset($_POST['reset_password'])) {
        $temporary_password = generateTemporaryPassword();
        $hashed_password = password_hash($temporary_password, PASSWORD_DEFAULT);
        
        $stmt = $conn->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $stmt->execute([$hashed_password, $officer_id]);
        
        logActivity($conn, $session['user_id'], 'Officer password reset', "Password was reset for Officer ID: $officer_id");
        
        $_SESSION['success'] = "Password reset successfully! Temporary password: <strong>$temporary_password</strong>";
        header("Location: officer_details.php?id=$officer_id");
        exit();
    }

    // Change approval status
    if (isset($_POST['change_approval_status'])) {
        $approval_status = $_POST['approval_status'];
        
        $stmt = $conn->prepare("UPDATE users SET approval_status = ? WHERE id = ?");
        $stmt->execute([$approval_status, $officer_id]);
        
        logActivity($conn, $session['user_id'], 'Officer approval status changed', "Changed approval status for Officer ID: $officer_id to $approval_status");
        
        $_SESSION['success'] = "Approval status updated to $approval_status!";
        header("Location: officer_details.php?id=$officer_id");
        exit();
    }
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

// Fetch all regions for the dropdown
$regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
$regions_stmt->execute();
$all_regions = $regions_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Officer Details - Crime Management System</title>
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
            display: flex;
            flex-direction: column;
            width: 280px;
        }

        .main-content {
            margin-left: 280px;
            padding: 20px;
            min-height: 100vh;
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
            font-size: 1.8rem;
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
            font-size: 1.5rem;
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

        .user-avatar-large {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: var(--primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 2rem;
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
                <div class="d-flex align-items-center">
                    <a href="senior_officer_management.php" class="btn btn-outline-primary btn-sm me-3">
                        <i class="bi bi-arrow-left"></i> Back
                    </a>
                    <h4 class="mb-0">
                        <i class="bi bi-person-badge text-primary me-2"></i>
                        Officer Details
                    </h4>
                </div>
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

        <!-- Officer Header -->
        <div class="card mb-4">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-md-2 text-center">
                        <div class="user-avatar-large mx-auto mb-3">
                            <?php echo strtoupper(substr($officer['full_name'], 0, 1)); ?>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <h3 class="mb-1"><?php echo htmlspecialchars($officer['full_name']); ?></h3>
                        <p class="text-muted mb-2">
                            <i class="bi bi-envelope me-2"></i><?php echo htmlspecialchars($officer['email']); ?>
                        </p>
                        <div class="d-flex flex-wrap gap-2">
                            <span class="badge <?php echo $officer['is_active'] ? 'bg-success' : 'bg-danger'; ?>">
                                <?php echo $officer['is_active'] ? 'Active' : 'Inactive'; ?>
                            </span>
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
                            <?php if ($officer['region_name']): ?>
                                <span class="badge bg-info"><?php echo htmlspecialchars($officer['region_name']); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-md-4 text-end">
                        <div class="btn-group">
                            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#editOfficerModal">
                                <i class="bi bi-pencil me-1"></i> Edit
                            </button>
                            <button class="btn btn-warning" data-bs-toggle="modal" data-bs-target="#resetPasswordModal">
                                <i class="bi bi-key me-1"></i> Reset Password
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_reports; ?></div>
                    <div class="stat-label">Total Reports</div>
                    <i class="bi bi-file-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $solved_reports; ?></div>
                    <div class="stat-label">Solved Cases</div>
                    <i class="bi bi-check-circle stat-icon"></i>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $active_reports; ?></div>
                    <div class="stat-label">Active Investigations</div>
                    <i class="bi bi-clock stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Officer Information Tabs -->
        <div class="card">
            <div class="card-header">
                <ul class="nav nav-tabs card-header-tabs" id="officerTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="profile-tab" data-bs-toggle="tab" data-bs-target="#profile" type="button" role="tab">
                            <i class="bi bi-person me-1"></i>Profile Information
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="reports-tab" data-bs-toggle="tab" data-bs-target="#reports" type="button" role="tab">
                            <i class="bi bi-file-text me-1"></i>Crime Reports
                            <span class="badge bg-primary ms-1"><?php echo $total_reports; ?></span>
                        </button>
                    </li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content" id="officerTabsContent">
                    
                    <!-- Profile Information Tab -->
                    <div class="tab-pane fade show active" id="profile" role="tabpanel">
                        <div class="row">
                            <div class="col-md-6">
                                <table class="table table-borderless">
                                    <tr>
                                        <th width="40%">Full Name:</th>
                                        <td><?php echo htmlspecialchars($officer['full_name']); ?></td>
                                    </tr>
                                    <tr>
                                        <th>Email:</th>
                                        <td><?php echo htmlspecialchars($officer['email']); ?></td>
                                    </tr>
                                    <tr>
                                        <th>Phone:</th>
                                        <td><?php echo htmlspecialchars($officer['phone'] ?? 'Not provided'); ?></td>
                                    </tr>
                                    <tr>
                                        <th>Police Station:</th>
                                        <td><?php echo htmlspecialchars($officer['police_station'] ?? 'Not assigned'); ?></td>
                                    </tr>
                                </table>
                            </div>
                            <div class="col-md-6">
                                <table class="table table-borderless">
                                    <tr>
                                        <th width="40%">Region:</th>
                                        <td><?php echo htmlspecialchars($officer['region_name'] ?? 'Not assigned'); ?></td>
                                    </tr>
                                    <tr>
                                        <th>Account Status:</th>
                                        <td>
                                            <span class="badge <?php echo $officer['is_active'] ? 'bg-success' : 'bg-danger'; ?>">
                                                <?php echo $officer['is_active'] ? 'Active' : 'Inactive'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Approval Status:</th>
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
                                    </tr>
                                    <tr>
                                        <th>Last Login:</th>
                                        <td><?php echo $officer['last_login'] ? date('M j, Y g:i A', strtotime($officer['last_login'])) : 'Never logged in'; ?></td>
                                    </tr>
                                    <tr>
                                        <th>Member Since:</th>
                                        <td><?php echo date('M j, Y', strtotime($officer['created_at'])); ?></td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Crime Reports Tab -->
                    <div class="tab-pane fade" id="reports" role="tabpanel">
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>Report ID</th>
                                        <th>Crime Type</th>
                                        <th>Location</th>
                                        <th>Status</th>
                                        <th>Date Reported</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($crime_reports as $report): ?>
                                    <tr>
                                        <td>#<?php echo htmlspecialchars($report['report_number'] ?? $report['id']); ?></td>
                                        <td><?php echo htmlspecialchars($report['crime_type']); ?></td>
                                        <td><?php echo htmlspecialchars($report['location'] ?? 'N/A'); ?></td>
                                        <td>
                                            <span class="badge 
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
                                        <td><?php echo date('M j, Y', strtotime($report['report_date'])); ?></td>
                                        <td>
                                            <a href="crime_report_details.php?id=<?php echo $report['id']; ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye"></i> View
                                            </a>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($crime_reports)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            <i class="bi bi-file-text display-4 d-block mb-2"></i>
                                            No crime reports found
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Edit Officer Modal -->
    <div class="modal fade" id="editOfficerModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Edit Officer Information</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST">
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Full Name</label>
                                    <input type="text" class="form-control" name="full_name" value="<?php echo htmlspecialchars($officer['full_name']); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Email</label>
                                    <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($officer['email']); ?>" required>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Phone</label>
                                    <input type="text" class="form-control" name="phone" value="<?php echo htmlspecialchars($officer['phone'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Police Station</label>
                                    <input type="text" class="form-control" name="police_station" value="<?php echo htmlspecialchars($officer['police_station'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Region</label>
                                    <select class="form-select" name="region_id">
                                        <option value="">Select Region</option>
                                        <?php foreach($all_regions as $region): ?>
                                            <option value="<?php echo $region['id']; ?>" <?php echo $officer['region_id'] == $region['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($region['name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Account Status</label>
                                    <div class="form-check form-switch mt-2">
                                        <input class="form-check-input" type="checkbox" name="is_active" <?php echo $officer['is_active'] ? 'checked' : ''; ?>>
                                        <label class="form-check-label">Active Account</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Approval Status</label>
                            <select class="form-select" name="approval_status" id="approval_status">
                                <option value="Pending" <?php echo $officer['approval_status'] == 'Pending' ? 'selected' : ''; ?>>Pending</option>
                                <option value="Verified" <?php echo $officer['approval_status'] == 'Verified' ? 'selected' : ''; ?>>Verified</option>
                                <option value="Rejected" <?php echo $officer['approval_status'] == 'Rejected' ? 'selected' : ''; ?>>Rejected</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="update_officer" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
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
                        <p>Are you sure you want to reset the password for <strong><?php echo htmlspecialchars($officer['full_name']); ?></strong>?</p>
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            A temporary password will be generated and displayed. The officer will need to change it upon next login.
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="reset_password" class="btn btn-primary">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Tab persistence
        document.addEventListener('DOMContentLoaded', function() {
            const activeTab = localStorage.getItem('activeOfficerTab');
            if (activeTab) {
                const tab = new bootstrap.Tab(document.getElementById(activeTab + '-tab'));
                tab.show();
            }

            // Save active tab on change
            const tabEls = document.querySelectorAll('button[data-bs-toggle="tab"]');
            tabEls.forEach(tabEl => {
                tabEl.addEventListener('shown.bs.tab', function (event) {
                    const activeTab = event.target.getAttribute('id').replace('-tab', '');
                    localStorage.setItem('activeOfficerTab', activeTab);
                });
            });
        });
    </script>
</body>
</html>