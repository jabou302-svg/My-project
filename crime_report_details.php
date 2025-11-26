<?php
// crime_report_details.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Get crime report ID from URL
$crime_id = $_GET['id'] ?? null;

if (!$crime_id) {
    $_SESSION['error'] = "No crime report ID specified.";
    header("Location: senior_officer_crime_report.php");
    exit();
}

// Fetch crime report details
try {
    $stmt = $conn->prepare("
        SELECT 
            cr.*,
            r.name as region_name,
            d.name as district_name,
            t.name as town_name,
            uc.full_name as created_by_name,
            uo.full_name as officer_name,
            uo.police_station as officer_station
        FROM crime_reports cr
        LEFT JOIN regions r ON cr.region_id = r.id
        LEFT JOIN districts d ON cr.district_id = d.id
        LEFT JOIN towns t ON cr.town_id = t.id
        LEFT JOIN users uc ON cr.created_by = uc.id
        LEFT JOIN users uo ON cr.officer_in_charge = uo.id
        WHERE cr.id = ?
    ");
    
    $stmt->execute([$crime_id]);
    $crime_report = $stmt->fetch();
    
    if (!$crime_report) {
        $_SESSION['error'] = "Crime report not found.";
        header("Location: senior_officer_crime_report.php");
        exit();
    }
    
} catch(PDOException $e) {
    die("Error fetching crime report: " . $e->getMessage());
}

// Fetch crime updates
$updates = [];
try {
    $updates_stmt = $conn->prepare("
        SELECT cu.*, u.full_name as updated_by_name
        FROM crime_updates cu
        LEFT JOIN users u ON cu.updated_by = u.id
        WHERE cu.report_id = ?
        ORDER BY cu.created_at DESC
    ");
    $updates_stmt->execute([$crime_id]);
    $updates = $updates_stmt->fetchAll();
} catch(PDOException $e) {
    // Continue without updates if error
}

// Fetch evidence
$evidence = [];
try {
    $evidence_stmt = $conn->prepare("
        SELECT e.*, u.full_name as uploaded_by_name
        FROM evidence e
        LEFT JOIN users u ON e.uploaded_by = u.id
        WHERE e.report_id = ?
        ORDER BY e.uploaded_at DESC
    ");
    $evidence_stmt->execute([$crime_id]);
    $evidence = $evidence_stmt->fetchAll();
} catch(PDOException $e) {
    // Continue without evidence if error
}

// Handle status update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_status'])) {
    try {
        $new_status = $_POST['status'];
        $update_text = $_POST['update_text'] ?? '';
        
        // Update crime report status
        $update_stmt = $conn->prepare("
            UPDATE crime_reports 
            SET status = ?, updated_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $update_stmt->execute([$new_status, $crime_id]);
        
        // Add crime update if text provided
        if (!empty($update_text)) {
            $update_text_stmt = $conn->prepare("
                INSERT INTO crime_updates (report_id, updated_by, update_text)
                VALUES (?, ?, ?)
            ");
            $update_text_stmt->execute([$crime_id, $session['user_id'], $update_text]);
        }
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Report status updated', "Crime report {$crime_report['report_number']} status was updated to $new_status");
        
        $_SESSION['success'] = "Crime report status updated successfully!";
        header("Location: crime_report_details.php?id=$crime_id");
        exit();
        
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error updating crime report: " . $e->getMessage();
    }
}

// Handle officer assignment
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['assign_officer'])) {
    try {
        $officer_id = $_POST['officer_id'];
        
        $assign_stmt = $conn->prepare("
            UPDATE crime_reports 
            SET officer_in_charge = ?, updated_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        $assign_stmt->execute([$officer_id, $crime_id]);
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Officer assigned', "Officer ID $officer_id was assigned to crime report {$crime_report['report_number']}");
        
        $_SESSION['success'] = "Officer assigned successfully!";
        header("Location: crime_report_details.php?id=$crime_id");
        exit();
        
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error assigning officer: " . $e->getMessage();
    }
}

// Fetch available officers for assignment
$officers = [];
try {
    $officers_stmt = $conn->prepare("
        SELECT id, full_name, police_station 
        FROM users 
        WHERE role = 'officer' AND approval_status = 'Verified' AND is_active = 1
        ORDER BY full_name
    ");
    $officers_stmt->execute();
    $officers = $officers_stmt->fetchAll();
} catch(PDOException $e) {
    // Continue without officers if error
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crime Report Details - Crime Management System</title>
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

        .badge {
            padding: 6px 12px;
            border-radius: 6px;
            font-weight: 500;
        }

        .detail-item {
            display: flex;
            justify-content: space-between;
            margin-bottom: 0.75rem;
            padding-bottom: 0.75rem;
            border-bottom: 1px solid #f1f5f9;
        }

        .detail-item:last-child {
            border-bottom: none;
            margin-bottom: 0;
        }

        .detail-label {
            font-weight: 500;
            color: #64748b;
            flex: 1;
        }

        .detail-value {
            font-weight: 600;
            color: #1e293b;
            flex: 2;
            text-align: right;
        }

        .status-badge {
            font-size: 0.8rem;
        }

        .update-card {
            border-left: 4px solid var(--primary);
            margin-bottom: 1rem;
        }

        .evidence-card {
            border-left: 4px solid var(--secondary);
            margin-bottom: 1rem;
        }

        .action-buttons {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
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
            
            .action-buttons {
                flex-direction: column;
            }
            
            .action-buttons .btn {
                width: 100%;
            }
        }

        .map-placeholder {
            background: #f8fafc;
            border-radius: 8px;
            height: 200px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #64748b;
            border: 2px dashed #e2e8f0;
        }

        .timeline {
            position: relative;
            padding-left: 30px;
        }

        .timeline::before {
            content: '';
            position: absolute;
            left: 15px;
            top: 0;
            bottom: 0;
            width: 2px;
            background: #e2e8f0;
        }

        .timeline-item {
            position: relative;
            margin-bottom: 1.5rem;
        }

        .timeline-item::before {
            content: '';
            position: absolute;
            left: -23px;
            top: 5px;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: var(--primary);
            border: 2px solid white;
        }

        .empty-state {
            text-align: center;
            padding: 2rem;
            color: #64748b;
        }

        .empty-state i {
            font-size: 3rem;
            margin-bottom: 1rem;
            opacity: 0.5;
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
                    <i class="bi bi-file-text text-primary me-2"></i>
                    Crime Report Details
                </h4>
                <div class="d-flex align-items-center">
                    <span class="text-muted me-3">Senior Officer: <?php echo htmlspecialchars($session['full_name']); ?></span>
                    <a href="senior_officer_crime_report.php" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-arrow-left me-1"></i> Back to Reports
                    </a>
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

        <div class="row">
            <!-- Left Column - Crime Details -->
            <div class="col-lg-8">
                <!-- Report Header Card -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Report Information</span>
                        <div class="action-buttons">
                            <a href="senior_officer_create_report.php" class="btn btn-primary btn-sm">
                                <i class="bi bi-plus-circle me-1"></i> New Report
                            </a>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="row mb-4">
                            <div class="col-md-6">
                                <div class="detail-item">
                                    <span class="detail-label">Report ID:</span>
                                    <span class="detail-value">
                                        <strong><?php echo htmlspecialchars($crime_report['report_number']); ?></strong>
                                    </span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Crime Type:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($crime_report['crime_type']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Severity:</span>
                                    <span class="detail-value">
                                        <span class="badge 
                                            <?php 
                                            switch($crime_report['severity']) {
                                                case 'high': echo 'bg-danger'; break;
                                                case 'medium': echo 'bg-warning'; break;
                                                case 'low': echo 'bg-success'; break;
                                                default: echo 'bg-secondary';
                                            }
                                            ?> status-badge">
                                            <?php echo ucfirst(htmlspecialchars($crime_report['severity'])); ?>
                                        </span>
                                    </span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Status:</span>
                                    <span class="detail-value">
                                        <span class="badge 
                                            <?php 
                                            switch($crime_report['status']) {
                                                case 'Solved': echo 'bg-success'; break;
                                                case 'Under Investigation': echo 'bg-warning'; break;
                                                case 'Closed': echo 'bg-secondary'; break;
                                                case 'Dismissed': echo 'bg-danger'; break;
                                                default: echo 'bg-primary';
                                            }
                                            ?> status-badge">
                                            <?php echo htmlspecialchars($crime_report['status']); ?>
                                        </span>
                                    </span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="detail-item">
                                    <span class="detail-label">Report Date:</span>
                                    <span class="detail-value">
                                        <?php echo date('M j, Y g:i A', strtotime($crime_report['report_date'])); ?>
                                    </span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Incident Date:</span>
                                    <span class="detail-value">
                                        <?php echo $crime_report['incident_date'] ? date('M j, Y g:i A', strtotime($crime_report['incident_date'])) : 'Not specified'; ?>
                                    </span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Created By:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($crime_report['created_by_name']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Officer in Charge:</span>
                                    <span class="detail-value">
                                        <?php if ($crime_report['officer_name']): ?>
                                            <?php echo htmlspecialchars($crime_report['officer_name']); ?>
                                            <?php if ($crime_report['officer_station']): ?>
                                                <br><small class="text-muted"><?php echo htmlspecialchars($crime_report['officer_station']); ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">Not assigned</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Description -->
                        <div class="mb-4">
                            <h6 class="text-muted mb-2">Description</h6>
                            <div class="bg-light p-3 rounded">
                                <?php echo nl2br(htmlspecialchars($crime_report['description'])); ?>
                            </div>
                        </div>

                        <!-- Location Information -->
                        <div class="mb-4">
                            <h6 class="text-muted mb-3">Location Information</h6>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="detail-item">
                                        <span class="detail-label">Location:</span>
                                        <span class="detail-value"><?php echo htmlspecialchars($crime_report['location']); ?></span>
                                    </div>
                                    <?php if ($crime_report['region_name']): ?>
                                    <div class="detail-item">
                                        <span class="detail-label">Region:</span>
                                        <span class="detail-value"><?php echo htmlspecialchars($crime_report['region_name']); ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div class="col-md-6">
                                    <?php if ($crime_report['district_name']): ?>
                                    <div class="detail-item">
                                        <span class="detail-label">District:</span>
                                        <span class="detail-value"><?php echo htmlspecialchars($crime_report['district_name']); ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if ($crime_report['town_name']): ?>
                                    <div class="detail-item">
                                        <span class="detail-label">Town/Village:</span>
                                        <span class="detail-value"><?php echo htmlspecialchars($crime_report['town_name']); ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <!-- Coordinates -->
                            <?php if ($crime_report['latitude'] && $crime_report['longitude']): ?>
                            <div class="detail-item">
                                <span class="detail-label">Coordinates:</span>
                                <span class="detail-value">
                                    <?php echo htmlspecialchars($crime_report['latitude']); ?>, <?php echo htmlspecialchars($crime_report['longitude']); ?>
                                </span>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Map Placeholder -->
                        <div class="mb-4">
                            <h6 class="text-muted mb-2">Location Map</h6>
                            <div class="map-placeholder">
                                <div class="text-center">
                                    <i class="bi bi-map display-4 d-block mb-2"></i>
                                    <span>Map view would be displayed here</span>
                                    <?php if ($crime_report['latitude'] && $crime_report['longitude']): ?>
                                    <br>
                                    <small class="text-muted">Coordinates: <?php echo htmlspecialchars($crime_report['latitude']); ?>, <?php echo htmlspecialchars($crime_report['longitude']); ?></small>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Reporter Information Card -->
                <div class="card">
                    <div class="card-header">
                        Reporter Information
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="detail-item">
                                    <span class="detail-label">Reporter Name:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($crime_report['reporter_name']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Reporter Type:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($crime_report['reporter_type']); ?></span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="detail-item">
                                    <span class="detail-label">Contact:</span>
                                    <span class="detail-value"><?php echo htmlspecialchars($crime_report['reporter_contact']); ?></span>
                                </div>
                                <div class="detail-item">
                                    <span class="detail-label">Verification Status:</span>
                                    <span class="detail-value">
                                        <span class="badge 
                                            <?php 
                                            switch($crime_report['verification_status']) {
                                                case 'verified': echo 'bg-success'; break;
                                                case 'false_report': echo 'bg-danger'; break;
                                                default: echo 'bg-warning';
                                            }
                                            ?> status-badge">
                                            <?php echo ucfirst(htmlspecialchars($crime_report['verification_status'] ?? 'pending')); ?>
                                        </span>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column - Actions and Updates -->
            <div class="col-lg-4">
                <!-- Quick Actions Card -->
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-lightning me-2"></i>Quick Actions
                    </div>
                    <div class="card-body">
                        <!-- Status Update Form -->
                        <form method="POST" class="mb-3">
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Update Status</label>
                                <select class="form-select form-select-sm" name="status">
                                    <option value="Under Investigation" <?php echo $crime_report['status'] == 'Under Investigation' ? 'selected' : ''; ?>>Under Investigation</option>
                                    <option value="Solved" <?php echo $crime_report['status'] == 'Solved' ? 'selected' : ''; ?>>Solved</option>
                                    <option value="Closed" <?php echo $crime_report['status'] == 'Closed' ? 'selected' : ''; ?>>Closed</option>
                                    <option value="Dismissed" <?php echo $crime_report['status'] == 'Dismissed' ? 'selected' : ''; ?>>Dismissed</option>
                                </select>
                            </div>
                            <div class="mb-2">
                                <textarea class="form-control form-control-sm" name="update_text" rows="2" placeholder="Add update note (optional)"></textarea>
                            </div>
                            <button type="submit" name="update_status" class="btn btn-primary btn-sm w-100">
                                <i class="bi bi-check-circle me-1"></i> Update Status
                            </button>
                        </form>

                        <!-- Assign Officer Form -->
                        <form method="POST">
                            <div class="mb-2">
                                <label class="form-label small fw-bold">Assign Officer</label>
                                <select class="form-select form-select-sm" name="officer_id">
                                    <option value="">Select Officer</option>
                                    <?php foreach($officers as $officer): ?>
                                        <option value="<?php echo $officer['id']; ?>" <?php echo $crime_report['officer_in_charge'] == $officer['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($officer['full_name']); ?>
                                            <?php if ($officer['police_station']): ?>
                                                (<?php echo htmlspecialchars($officer['police_station']); ?>)
                                            <?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" name="assign_officer" class="btn btn-outline-primary btn-sm w-100">
                                <i class="bi bi-person-plus me-1"></i> Assign Officer
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Updates Timeline -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Case Updates</span>
                        <span class="badge bg-primary"><?php echo count($updates); ?></span>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($updates)): ?>
                            <div class="timeline">
                                <?php foreach($updates as $update): ?>
                                    <div class="timeline-item">
                                        <div class="small text-muted">
                                            <?php echo date('M j, Y g:i A', strtotime($update['created_at'])); ?>
                                        </div>
                                        <div class="fw-medium mb-1"><?php echo htmlspecialchars($update['updated_by_name']); ?></div>
                                        <div class="small"><?php echo nl2br(htmlspecialchars($update['update_text'])); ?></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-clock-history"></i>
                                <p class="mb-0">No updates yet</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Evidence Card -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>Evidence</span>
                        <span class="badge bg-secondary"><?php echo count($evidence); ?></span>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($evidence)): ?>
                            <?php foreach($evidence as $item): ?>
                                <div class="evidence-card p-3 bg-light rounded mb-2">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <div class="fw-medium small"><?php echo htmlspecialchars($item['description'] ?? 'Evidence File'); ?></div>
                                            <div class="small text-muted">
                                                Uploaded by <?php echo htmlspecialchars($item['uploaded_by_name']); ?>
                                                <br>
                                                <?php echo date('M j, Y g:i A', strtotime($item['uploaded_at'])); ?>
                                            </div>
                                        </div>
                                        <a href="<?php echo htmlspecialchars($item['file_path']); ?>" class="btn btn-sm btn-outline-primary" target="_blank">
                                            <i class="bi bi-download"></i>
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="empty-state">
                                <i class="bi bi-file-earmark"></i>
                                <p class="mb-0">No evidence uploaded</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- jQuery for easier DOM manipulation -->
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>

    <script>
        $(document).ready(function() {
            // Auto-focus on update textarea when status is changed
            $('select[name="status"]').change(function() {
                $('textarea[name="update_text"]').focus();
            });

            // Confirm before changing to certain statuses
            $('form').on('submit', function(e) {
                const status = $('select[name="status"]').val();
                const currentStatus = '<?php echo $crime_report['status']; ?>';
                
                if (status !== currentStatus) {
                    if (status === 'Closed' || status === 'Dismissed') {
                        if (!confirm('Are you sure you want to mark this case as ' + status + '? This action may limit further updates.')) {
                            e.preventDefault();
                        }
                    }
                }
            });
        });
    </script>
</body>
</html>