<?php


// Check if user is logged in and is officer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'officer') {
    header("Location: login.php");
    exit();
}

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

// Get officer's information
try {
    $officer_stmt = $conn->prepare("
        SELECT u.*, r.name as region_name 
        FROM users u 
        LEFT JOIN regions r ON u.region_id = r.id 
        WHERE u.id = ?
    ");
    $officer_stmt->execute([$_SESSION['user_id']]);
    $officer_info = $officer_stmt->fetch(PDO::FETCH_ASSOC);

    // Get system logo
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";

    // Get contact email from system settings
    $contact_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'contact_email'");
    $contact_stmt->execute();
    $contact_result = $contact_stmt->fetch(PDO::FETCH_ASSOC);
    $contact_email = $contact_result && !empty($contact_result['setting_value']) ? $contact_result['setting_value'] : "support@crime-management.com";

    // Get officer's previous help requests
    $help_requests_stmt = $conn->prepare("
        SELECT * FROM help_requests 
        WHERE user_id = ? 
        ORDER BY created_at DESC 
        LIMIT 10
    ");
    $help_requests_stmt->execute([$_SESSION['user_id']]);
    $previous_requests = $help_requests_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching data: " . $e->getMessage());
}

// Handle help request submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_help_request'])) {
    $subject = trim($_POST['subject']);
    $category = $_POST['category'];
    $priority = $_POST['priority'];
    $description = trim($_POST['description']);

    // Validate required fields
    if (empty($subject) || empty($description)) {
        $error = "Subject and description are required.";
    } else {
        try {
            // Insert into help_requests table
            $help_stmt = $conn->prepare("
                INSERT INTO help_requests (user_id, subject, category, priority, description, status) 
                VALUES (?, ?, ?, ?, ?, 'open')
            ");
            
            if ($help_stmt->execute([$_SESSION['user_id'], $subject, $category, $priority, $description])) {
                $request_id = $conn->lastInsertId();
                
                // Create notification for admins
                $admin_notify_stmt = $conn->prepare("
                    INSERT INTO notifications (user_id, message, is_read, created_at) 
                    VALUES (NULL, ?, 0, CURRENT_TIMESTAMP)
                ");
                
                $admin_message = "New help request submitted by Officer " . $_SESSION['full_name'] . 
                               " - Subject: " . $subject . " (Priority: " . $priority . ")";
                $admin_notify_stmt->execute([$admin_message]);
                
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, 'Help request submitted', ?)");
                $log_details = "Submitted help request: " . $subject . " (Category: " . $category . ", Priority: " . $priority . ")";
                $log_stmt->execute([$_SESSION['user_id'], $log_details]);
                
                $success = "Help request submitted successfully! Your request ID is #" . $request_id . ". Our support team will get back to you soon.";
                
                // Clear form
                $subject = $description = '';
                
                // Refresh previous requests
                $help_requests_stmt->execute([$_SESSION['user_id']]);
                $previous_requests = $help_requests_stmt->fetchAll(PDO::FETCH_ASSOC);
                
            } else {
                $error = "Failed to submit help request. Please try again.";
            }
        } catch(PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Help & Support - Crime Management System</title>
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

        .help-card {
            background: white;
            border-radius: 12px;
            padding: 30px;
            text-align: center;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s;
            height: 100%;
            border-left: 4px solid var(--primary);
        }

        .help-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 15px rgba(0,0,0,0.1);
        }

        .help-card.technical { border-left-color: var(--info); }
        .help-card.feature { border-left-color: var(--secondary); }
        .help-card.bug { border-left-color: var(--danger); }
        .help-card.general { border-left-color: var(--warning); }

        .help-icon {
            font-size: 3rem;
            margin-bottom: 15px;
            opacity: 0.8;
        }

        .faq-item {
            border-bottom: 1px solid #e2e8f0;
            padding: 15px 0;
        }

        .faq-item:last-child {
            border-bottom: none;
        }

        .faq-question {
            font-weight: 600;
            color: var(--dark);
            cursor: pointer;
            display: flex;
            justify-content: between;
            align-items: center;
        }

        .faq-answer {
            color: #64748b;
            margin-top: 10px;
            display: none;
        }

        .faq-item.active .faq-answer {
            display: block;
        }

        .priority-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 500;
        }

        .priority-low { background: #d1fae5; color: #065f46; }
        .priority-medium { background: #fef3c7; color: #92400e; }
        .priority-high { background: #fee2e2; color: #991b1b; }
        .priority-urgent { background: #fecaca; color: #7f1d1d; }

        .status-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 500;
        }

        .status-open { background: #fef3c7; color: #92400e; }
        .status-in_progress { background: #dbeafe; color: #1e40af; }
        .status-resolved { background: #d1fae5; color: #065f46; }
        .status-closed { background: #e5e7eb; color: #374151; }

        .contact-method {
            text-align: center;
            padding: 20px;
            border-radius: 8px;
            background: white;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
            transition: all 0.3s;
        }

        .contact-method:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }

        .request-item {
            border-left: 4px solid var(--primary);
            padding: 15px;
            margin-bottom: 10px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .request-item.resolved { border-left-color: var(--secondary); }
        .request-item.closed { border-left-color: #64748b; }
        .request-item.in_progress { border-left-color: var(--info); }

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
                    <a class="nav-link" href="profile.php">
                        <i class="bi bi-person"></i> Profile
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="help.php">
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
                    <div class="text-muted small">Officer - <?php echo htmlspecialchars($officer_info['region_name'] ?? 'N/A'); ?></div>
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
                    <h4 class="mb-0">Help & Support Center</h4>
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
                <i class="bi bi-check-circle me-2"></i> <?php echo $success; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle me-2"></i> <?php echo $error; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Quick Help Cards -->
        <div class="row mb-4">
            <div class="col-md-3 mb-3">
                <div class="help-card technical">
                    <i class="bi bi-tools help-icon text-info"></i>
                    <h5>Technical Support</h5>
                    <p class="text-muted">Issues with system functionality, errors, or technical problems</p>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="help-card feature">
                    <i class="bi bi-lightbulb help-icon text-success"></i>
                    <h5>Feature Request</h5>
                    <p class="text-muted">Suggest new features or improvements to the system</p>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="help-card bug">
                    <i class="bi bi-bug help-icon text-danger"></i>
                    <h5>Report a Bug</h5>
                    <p class="text-muted">Found a bug or unexpected system behavior</p>
                </div>
            </div>
            <div class="col-md-3 mb-3">
                <div class="help-card general">
                    <i class="bi bi-chat-dots help-icon text-warning"></i>
                    <h5>General Help</h5>
                    <p class="text-muted">General questions about using the system</p>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Left Column - Help Request Form & Previous Requests -->
            <div class="col-lg-8">
                <!-- Help Request Form -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-headset me-2"></i>Submit Help Request</h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" id="helpRequestForm">
                            <div class="row">
                                <div class="col-md-8">
                                    <div class="mb-3">
                                        <label class="form-label">Subject <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" name="subject" value="<?php echo isset($subject) ? htmlspecialchars($subject) : ''; ?>" required placeholder="Brief description of your issue">
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="mb-3">
                                        <label class="form-label">Priority <span class="text-danger">*</span></label>
                                        <select class="form-select" name="priority" required>
                                            <option value="low">Low</option>
                                            <option value="medium" selected>Medium</option>
                                            <option value="high">High</option>
                                            <option value="urgent">Urgent</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Category <span class="text-danger">*</span></label>
                                <select class="form-select" name="category" required>
                                    <option value="technical">Technical Support</option>
                                    <option value="feature">Feature Request</option>
                                    <option value="bug">Bug Report</option>
                                    <option value="general" selected>General Help</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label">Description <span class="text-danger">*</span></label>
                                <textarea class="form-control" name="description" rows="6" required placeholder="Please provide detailed information about your issue or question..."><?php echo isset($description) ? htmlspecialchars($description) : ''; ?></textarea>
                                <div class="form-text">
                                    Be as detailed as possible. Include steps to reproduce for bugs, specific error messages, or any relevant information.
                                </div>
                            </div>
                            
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle me-2"></i>
                                Our support team typically responds within 24 hours. For urgent issues, please mark as "High" or "Urgent" priority.
                            </div>
                            
                            <button type="submit" name="submit_help_request" class="btn btn-primary">
                                <i class="bi bi-send me-1"></i> Submit Help Request
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Previous Help Requests -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><i class="bi bi-clock-history me-2"></i>My Previous Help Requests</h5>
                        <span class="badge bg-primary"><?php echo count($previous_requests); ?></span>
                    </div>
                    <div class="card-body">
                        <?php if (empty($previous_requests)): ?>
                            <div class="text-center py-4">
                                <i class="bi bi-inbox display-4 text-muted"></i>
                                <p class="mt-3 text-muted">You haven't submitted any help requests yet.</p>
                            </div>
                        <?php else: ?>
                            <div class="previous-requests">
                                <?php foreach($previous_requests as $request): ?>
                                    <div class="request-item <?php echo $request['status']; ?>">
                                        <div class="d-flex justify-content-between align-items-start mb-2">
                                            <div>
                                                <h6 class="mb-1"><?php echo htmlspecialchars($request['subject']); ?></h6>
                                                <small class="text-muted">Request #<?php echo $request['id']; ?> • <?php echo date('M j, Y g:i A', strtotime($request['created_at'])); ?></small>
                                            </div>
                                            <div class="text-end">
                                                <span class="status-badge status-<?php echo $request['status']; ?>">
                                                    <?php echo ucfirst(str_replace('_', ' ', $request['status'])); ?>
                                                </span>
                                                <br>
                                                <span class="priority-badge priority-<?php echo $request['priority']; ?>">
                                                    <?php echo ucfirst($request['priority']); ?>
                                                </span>
                                            </div>
                                        </div>
                                        <p class="mb-2"><?php echo nl2br(htmlspecialchars($request['description'])); ?></p>
                                        <?php if (!empty($request['admin_notes'])): ?>
                                            <div class="admin-response mt-2 p-2 bg-light rounded">
                                                <strong><i class="bi bi-person-check me-1"></i>Admin Response:</strong>
                                                <p class="mb-0"><?php echo nl2br(htmlspecialchars($request['admin_notes'])); ?></p>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Right Column - Contact Information & Resources -->
            <div class="col-lg-4">
                <!-- Contact Information -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-telephone me-2"></i>Contact Information</h5>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <div class="contact-method">
                                    <i class="bi bi-envelope text-primary" style="font-size: 2rem;"></i>
                                    <h6 class="mt-2 mb-1">Email Support</h6>
                                    <a href="mailto:<?php echo htmlspecialchars($contact_email); ?>" class="text-decoration-none">
                                        <?php echo htmlspecialchars($contact_email); ?>
                                    </a>
                                    <p class="small text-muted mt-1 mb-0">Typically responds within 24 hours</p>
                                </div>
                            </div>
                            
                            <div class="col-12">
                                <div class="contact-method">
                                    <i class="bi bi-telephone text-success" style="font-size: 2rem;"></i>
                                    <h6 class="mt-2 mb-1">Phone Support</h6>
                                    <div>+220 123 4567</div>
                                    <p class="small text-muted mt-1 mb-0">Mon-Fri, 8:00 AM - 5:00 PM</p>
                                </div>
                            </div>
                            
                            <div class="col-12">
                                <div class="contact-method">
                                    <i class="bi bi-clock-history text-warning" style="font-size: 2rem;"></i>
                                    <h6 class="mt-2 mb-1">Support Hours</h6>
                                    <div class="mb-1">Monday - Friday</div>
                                    <div>8:00 AM - 5:00 PM</div>
                                    <p class="small text-muted mt-1 mb-0">Excluding public holidays</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Quick Resources -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-lightning me-2"></i>Quick Resources</h5>
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <a href="officer_crime_report.php" class="btn btn-outline-primary text-start">
                                <i class="bi bi-file-earmark-plus me-2"></i> Create New Report
                            </a>
                            <a href="evidence.php" class="btn btn-outline-success text-start">
                                <i class="bi bi-cloud-upload me-2"></i> Upload Evidence
                            </a>
                            <a href="my_cases.php" class="btn btn-outline-info text-start">
                                <i class="bi bi-folder me-2"></i> View My Cases
                            </a>
                            <a href="reports.php" class="btn btn-outline-warning text-start">
                                <i class="bi bi-bar-chart me-2"></i> Generate Reports
                            </a>
                        </div>
                    </div>
                </div>

                <!-- System Status -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0"><i class="bi bi-heart-pulse me-2"></i>System Status</h5>
                    </div>
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span>Crime Reporting</span>
                            <span class="badge bg-success">Operational</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span>Evidence Management</span>
                            <span class="badge bg-success">Operational</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span>Case Management</span>
                            <span class="badge bg-success">Operational</span>
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <span>Reporting System</span>
                            <span class="badge bg-success">Operational</span>
                        </div>
                        <hr>
                        <div class="text-center">
                            <small class="text-muted">Last updated: <?php echo date('M j, Y g:i A'); ?></small>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Auto-hide alerts after 5 seconds
        setTimeout(function() {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);

        // Form validation
        document.getElementById('helpRequestForm').addEventListener('submit', function(e) {
            const subject = document.querySelector('input[name="subject"]').value.trim();
            const description = document.querySelector('textarea[name="description"]').value.trim();
            
            if (!subject || !description) {
                e.preventDefault();
                alert('Please fill in all required fields.');
                return false;
            }
            
            if (description.length < 10) {
                e.preventDefault();
                alert('Please provide a more detailed description (at least 10 characters).');
                return false;
            }
            
            // Show loading state
            const submitBtn = document.querySelector('button[type="submit"]');
            const originalText = submitBtn.innerHTML;
            submitBtn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i> Submitting...';
            submitBtn.disabled = true;
            
            // Re-enable after 3 seconds in case submission fails
            setTimeout(() => {
                submitBtn.innerHTML = originalText;
                submitBtn.disabled = false;
            }, 3000);
        });

        // Add character count for description
        const descriptionTextarea = document.querySelector('textarea[name="description"]');
        if (descriptionTextarea) {
            // Create character count element
            const charCount = document.createElement('div');
            charCount.className = 'form-text text-end';
            charCount.innerHTML = '<span id="charCount">0</span> characters';
            descriptionTextarea.parentNode.appendChild(charCount);
            
            // Update character count
            descriptionTextarea.addEventListener('input', function() {
                document.getElementById('charCount').textContent = this.value.length;
            });
            
            // Initialize character count
            document.getElementById('charCount').textContent = descriptionTextarea.value.length;
        }
    </script>
</body>
</html>