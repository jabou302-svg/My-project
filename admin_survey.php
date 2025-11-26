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

// Handle survey creation
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['create_survey'])) {
    $title = trim($_POST['title']);
    $description = trim($_POST['description']);
    $target_users = $_POST['target_users'] ?? 'all';
    $status = $_POST['status'] ?? 'active';
    $created_by = $_SESSION['user_id'];

    try {
        $stmt = $conn->prepare("INSERT INTO surveys (title, description, created_by, target_users, status) VALUES (?, ?, ?, ?, ?)");
        if ($stmt->execute([$title, $description, $created_by, $target_users, $status])) {
            $_SESSION['success'] = "Survey created successfully!";
        } else {
            $_SESSION['error'] = "Failed to create survey.";
        }
    } catch(PDOException $e) {
        $_SESSION['error'] = "Database error: " . $e->getMessage();
    }
    header("Location: admin_survey.php");
    exit();
}

// Handle survey deletion
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete_survey'])) {
    $survey_id = $_POST['survey_id'];
    
    try {
        // Start transaction
        $conn->beginTransaction();
        
        // Delete responses first
        $stmt = $conn->prepare("DELETE FROM survey_responses WHERE survey_id = ?");
        $stmt->execute([$survey_id]);
        
        // Then delete the survey
        $stmt = $conn->prepare("DELETE FROM surveys WHERE id = ?");
        if ($stmt->execute([$survey_id])) {
            $_SESSION['success'] = "Survey deleted successfully!";
            $conn->commit();
        } else {
            $_SESSION['error'] = "Failed to delete survey.";
            $conn->rollBack();
        }
    } catch(PDOException $e) {
        $conn->rollBack();
        $_SESSION['error'] = "Database error: " . $e->getMessage();
    }
    header("Location: admin_survey.php");
    exit();
}

// Handle survey status update
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_status'])) {
    $survey_id = $_POST['survey_id'];
    $status = $_POST['status'];
    
    $stmt = $conn->prepare("UPDATE surveys SET status = ? WHERE id = ?");
    if ($stmt->execute([$status, $survey_id])) {
        $_SESSION['success'] = "Survey status updated successfully!";
    } else {
        $_SESSION['error'] = "Failed to update survey status.";
    }
    header("Location: admin_survey.php");
    exit();
}

// Handle bulk actions
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['bulk_action'])) {
    $bulk_action = $_POST['bulk_action'];
    $selected_surveys = $_POST['selected_surveys'] ?? [];
    
    if (!empty($selected_surveys)) {
        try {
            $placeholders = str_repeat('?,', count($selected_surveys) - 1) . '?';
            
            if ($bulk_action === 'activate') {
                $stmt = $conn->prepare("UPDATE surveys SET status = 'active' WHERE id IN ($placeholders)");
                $stmt->execute($selected_surveys);
                $_SESSION['success'] = count($selected_surveys) . " survey(s) activated successfully!";
            } elseif ($bulk_action === 'deactivate') {
                $stmt = $conn->prepare("UPDATE surveys SET status = 'inactive' WHERE id IN ($placeholders)");
                $stmt->execute($selected_surveys);
                $_SESSION['success'] = count($selected_surveys) . " survey(s) deactivated successfully!";
            } elseif ($bulk_action === 'delete') {
                // Start transaction for bulk delete
                $conn->beginTransaction();
                
                // Delete responses first
                $stmt = $conn->prepare("DELETE FROM survey_responses WHERE survey_id IN ($placeholders)");
                $stmt->execute($selected_surveys);
                
                // Then delete surveys
                $stmt = $conn->prepare("DELETE FROM surveys WHERE id IN ($placeholders)");
                $stmt->execute($selected_surveys);
                
                $conn->commit();
                $_SESSION['success'] = count($selected_surveys) . " survey(s) deleted successfully!";
            }
        } catch(PDOException $e) {
            if ($bulk_action === 'delete') {
                $conn->rollBack();
            }
            $_SESSION['error'] = "Error performing bulk action: " . $e->getMessage();
        }
    } else {
        $_SESSION['error'] = "No surveys selected for bulk action.";
    }
    header("Location: admin_survey.php");
    exit();
}

// Get filter parameters
$status_filter = $_GET['status_filter'] ?? 'all';
$search_term = $_GET['search_term'] ?? '';

// Build the base query with filters
$query = "
    SELECT s.*, 
           u.full_name as creator_name,
           COUNT(sr.survey_id) as response_count
    FROM surveys s 
    LEFT JOIN users u ON s.created_by = u.id 
    LEFT JOIN survey_responses sr ON s.id = sr.survey_id 
";

$where_conditions = [];
$params = [];

// Apply status filter
if ($status_filter !== 'all') {
    $where_conditions[] = "s.status = ?";
    $params[] = $status_filter;
}

// Apply search filter
if (!empty($search_term)) {
    $where_conditions[] = "(s.title LIKE ? OR s.description LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}

// Add WHERE clause if there are conditions
if (!empty($where_conditions)) {
    $query .= " WHERE " . implode(" AND ", $where_conditions);
}

$query .= " GROUP BY s.id, s.title, s.description, s.created_by, s.created_at, s.target_users, s.status, u.full_name
            ORDER BY s.created_at DESC";

// Fetch all surveys with filters
try {
    $surveys_stmt = $conn->prepare($query);
    $surveys_stmt->execute($params);
    $surveys = $surveys_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch response statistics for charts
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(DISTINCT s.id) as total_surveys,
            COUNT(DISTINCT sr.id) as total_responses,
            COUNT(DISTINCT sr.respondent_id) as unique_respondents,
            CASE 
                WHEN COUNT(DISTINCT s.id) > 0 THEN 
                    COUNT(DISTINCT sr.id) / COUNT(DISTINCT s.id)
                ELSE 0 
            END as avg_responses_per_survey
        FROM surveys s
        LEFT JOIN survey_responses sr ON s.id = sr.survey_id
    ");
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

    // Fetch recent responses
    $recent_responses_stmt = $conn->prepare("
        SELECT sr.*, s.title as survey_title, u.full_name as respondent_name
        FROM survey_responses sr
        JOIN surveys s ON sr.survey_id = s.id
        JOIN users u ON sr.respondent_id = u.id
        ORDER BY sr.created_at DESC 
        LIMIT 10
    ");
    $recent_responses_stmt->execute();
    $recent_responses = $recent_responses_stmt->fetchAll(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching survey data: " . $e->getMessage());
}

// Fetch system logo for sidebar
try {
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";
} catch(PDOException $e) {
    $logo_path = "";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Survey Management - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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

        .survey-item {
            border-left: 4px solid var(--primary);
            transition: all 0.3s;
        }

        .survey-item:hover {
            border-left-color: var(--primary-dark);
            background-color: #f8fafc;
        }

        .response-item {
            border-left: 3px solid var(--secondary);
            padding-left: 15px;
            margin-bottom: 15px;
            background: #f8f9fa;
            padding: 15px;
            border-radius: 8px;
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

        .modal-content {
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }

        /* Bulk Actions Styles */
        .bulk-actions {
            background: #f8f9fa;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
        }

        .bulk-actions select {
            max-width: 200px;
            display: inline-block;
            margin-right: 10px;
        }

        /* Filter Styles */
        .filter-section {
            background: white;
            padding: 20px;
            border-radius: 12px;
            margin-bottom: 20px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }

        .filter-row {
            display: flex;
            gap: 15px;
            align-items: end;
            flex-wrap: wrap;
        }

        .filter-group {
            flex: 1;
            min-width: 200px;
        }

        /* Checkbox styles */
        .checkbox-column {
            width: 40px;
        }

        .select-all-checkbox {
            margin-right: 10px;
        }

        /* Mobile responsiveness */
        @media (max-width: 768px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
            .filter-row {
                flex-direction: column;
            }
            .filter-group {
                width: 100%;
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
                    <a class="nav-link active" href="admin_survey.php">
                        <i class="bi bi-clipboard-data"></i> Surveys
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="permission.php">
                        <i class="bi bi-shield-check"></i> Permissions
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="settings.php">
                        <i class="bi bi-gear"></i> System Settings
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link" href="help_Support.php">
                        <i class="bi bi-question-circle"></i> Help & Support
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
                    <h4 class="mb-0">Survey Management</h4>
                </div>
                <div class="d-flex align-items-center">
                    <a href="survey_responses.php" class="btn btn-success me-2">
                        <i class="bi bi-eye me-1"></i> View All Responses
                    </a>
                    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createSurveyModal">
                        <i class="bi bi-plus-circle me-1"></i> Create New Survey
                    </button>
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
                    <div class="stat-number"><?php echo $stats['total_surveys'] ?? 0; ?></div>
                    <div class="stat-label">Total Surveys</div>
                    <i class="bi bi-clipboard-data stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $stats['total_responses'] ?? 0; ?></div>
                    <div class="stat-label">Total Responses</div>
                    <i class="bi bi-chat-square-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['unique_respondents'] ?? 0; ?></div>
                    <div class="stat-label">Unique Respondents</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo round($stats['avg_responses_per_survey'] ?? 0, 1); ?></div>
                    <div class="stat-label">Avg Responses/Survey</div>
                    <i class="bi bi-graph-up stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h5 class="mb-3">Filter Surveys</h5>
            <form method="GET" action="">
                <div class="filter-row">
                    <div class="filter-group">
                        <label class="form-label">Status</label>
                        <select class="form-select" name="status_filter">
                            <option value="all" <?php echo $status_filter === 'all' ? 'selected' : ''; ?>>All Statuses</option>
                            <option value="active" <?php echo $status_filter === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo $status_filter === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                            <option value="closed" <?php echo $status_filter === 'closed' ? 'selected' : ''; ?>>Closed</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label class="form-label">Search</label>
                        <input type="text" class="form-control" name="search_term" placeholder="Search by title or description..." value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    <div class="filter-group">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="admin_survey.php" class="btn btn-outline-secondary">Clear</a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Bulk Actions -->
        <div class="bulk-actions" id="bulkActions" style="display: none;">
            <form method="POST" action="" id="bulkActionForm">
                <div class="d-flex align-items-center">
                    <span class="me-3" id="selectedCount">0 surveys selected</span>
                    <select class="form-select me-2" name="bulk_action" style="max-width: 200px;">
                        <option value="">Choose Action...</option>
                        <option value="activate">Activate Selected</option>
                        <option value="deactivate">Deactivate Selected</option>
                        <option value="delete">Delete Selected</option>
                    </select>
                    <button type="submit" class="btn btn-primary me-2">Apply</button>
                    <button type="button" class="btn btn-outline-secondary" onclick="clearSelection()">Clear Selection</button>
                </div>
            </form>
        </div>

        <!-- Surveys and Analytics Row -->
        <div class="row">
            <!-- Surveys List -->
            <div class="col-lg-8">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span>All Surveys</span>
                        <span class="badge bg-primary"><?php echo count($surveys); ?> surveys</span>
                    </div>
                    <div class="card-body">
                        <?php if (empty($surveys)): ?>
                            <div class="text-center py-5">
                                <i class="bi bi-clipboard-x text-muted" style="font-size: 3rem;"></i>
                                <h5 class="mt-3 text-muted">No Surveys Found</h5>
                                <p class="text-muted">Create your first survey to start collecting feedback</p>
                                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createSurveyModal">
                                    <i class="bi bi-plus-circle me-1"></i> Create Survey
                                </button>
                            </div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th class="checkbox-column">
                                                <input type="checkbox" class="form-check-input select-all-checkbox" id="selectAll">
                                            </th>
                                            <th>Title</th>
                                            <th>Responses</th>
                                            <th>Status</th>
                                            <th>Created By</th>
                                            <th>Created Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($surveys as $survey): ?>
                                        <tr class="survey-item">
                                            <td>
                                                <input type="checkbox" class="form-check-input survey-checkbox" name="selected_surveys[]" value="<?php echo $survey['id']; ?>">
                                            </td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($survey['title']); ?></strong>
                                                <?php if ($survey['description']): ?>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($survey['description']); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge bg-info"><?php echo $survey['response_count']; ?></span>
                                            </td>
                                            <td>
                                                <span class="badge <?php echo $survey['status'] === 'active' ? 'bg-success' : ($survey['status'] === 'inactive' ? 'bg-secondary' : 'bg-warning'); ?>">
                                                    <?php echo ucfirst($survey['status']); ?>
                                                </span>
                                            </td>
                                            <td><?php echo htmlspecialchars($survey['creator_name']); ?></td>
                                            <td><?php echo date('M j, Y', strtotime($survey['created_at'])); ?></td>
                                            <td>
                                                <div class="btn-group btn-group-sm">
                                                    <button class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#viewResponsesModal<?php echo $survey['id']; ?>">
                                                        <i class="bi bi-eye"></i>
                                                    </button>
                                                    <button class="btn btn-outline-warning" data-bs-toggle="modal" data-bs-target="#editSurveyModal<?php echo $survey['id']; ?>">
                                                        <i class="bi bi-pencil"></i>
                                                    </button>
                                                    <form method="POST" style="display: inline;">
                                                        <input type="hidden" name="survey_id" value="<?php echo $survey['id']; ?>">
                                                        <button type="submit" name="delete_survey" class="btn btn-outline-danger" onclick="return confirm('Are you sure you want to delete this survey? All responses will be lost.')">
                                                            <i class="bi bi-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>

                                        <!-- View Responses Modal -->
                                        <div class="modal fade" id="viewResponsesModal<?php echo $survey['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog modal-lg">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Responses for: <?php echo htmlspecialchars($survey['title']); ?></h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <?php
                                                        // Fetch responses for this survey
                                                        $response_stmt = $conn->prepare("
                                                            SELECT sr.*, u.full_name, u.role 
                                                            FROM survey_responses sr 
                                                            JOIN users u ON sr.respondent_id = u.id 
                                                            WHERE sr.survey_id = ? 
                                                            ORDER BY sr.created_at DESC
                                                        ");
                                                        $response_stmt->execute([$survey['id']]);
                                                        $responses = $response_stmt->fetchAll(PDO::FETCH_ASSOC);
                                                        ?>
                                                        
                                                        <?php if (empty($responses)): ?>
                                                            <div class="text-center py-4">
                                                                <i class="bi bi-chat-square-text text-muted" style="font-size: 3rem;"></i>
                                                                <p class="text-muted mt-2">No responses yet for this survey</p>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="response-list">
                                                                <?php foreach($responses as $response): ?>
                                                                    <div class="response-item mb-3">
                                                                        <div class="d-flex justify-content-between align-items-start mb-2">
                                                                            <strong><?php echo htmlspecialchars($response['full_name']); ?></strong>
                                                                            <small class="text-muted">
                                                                                <?php echo date('M j, Y g:i A', strtotime($response['created_at'])); ?>
                                                                            </small>
                                                                        </div>
                                                                        <p class="mb-1"><?php echo nl2br(htmlspecialchars($response['response_text'])); ?></p>
                                                                        <small class="text-muted">Role: <?php echo ucfirst($response['role']); ?></small>
                                                                    </div>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Edit Survey Modal -->
                                        <div class="modal fade" id="editSurveyModal<?php echo $survey['id']; ?>" tabindex="-1">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">Edit Survey</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                    </div>
                                                    <form method="POST" action="">
                                                        <div class="modal-body">
                                                            <input type="hidden" name="survey_id" value="<?php echo $survey['id']; ?>">
                                                            <div class="mb-3">
                                                                <label class="form-label">Status</label>
                                                                <select class="form-select" name="status">
                                                                    <option value="active" <?php echo $survey['status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                                                                    <option value="inactive" <?php echo $survey['status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                                                                    <option value="closed" <?php echo $survey['status'] === 'closed' ? 'selected' : ''; ?>>Closed</option>
                                                                </select>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" name="update_status" class="btn btn-primary">Update Status</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Analytics and Recent Responses -->
            <div class="col-lg-4">
                <!-- Response Analytics -->
                <div class="card">
                    <div class="card-header">Response Analytics</div>
                    <div class="card-body">
                        <canvas id="responseChart" height="250"></canvas>
                    </div>
                </div>

                <!-- Recent Responses -->
                <div class="card">
                    <div class="card-header">Recent Responses</div>
                    <div class="card-body">
                        <?php if (empty($recent_responses)): ?>
                            <div class="text-center text-muted py-3">
                                <i class="bi bi-chat-square-text"></i>
                                <p class="mt-2 mb-0">No recent responses</p>
                            </div>
                        <?php else: ?>
                            <div class="recent-responses">
                                <?php foreach($recent_responses as $response): ?>
                                    <div class="response-item mb-3">
                                        <div class="d-flex justify-content-between align-items-start">
                                            <strong class="text-primary"><?php echo htmlspecialchars($response['respondent_name']); ?></strong>
                                            <small class="text-muted"><?php echo date('M j', strtotime($response['created_at'])); ?></small>
                                        </div>
                                        <p class="mb-1 small"><?php echo htmlspecialchars($response['survey_title']); ?></p>
                                        <p class="mb-0 text-muted small"><?php echo substr($response['response_text'], 0, 100); ?>...</p>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="text-center mt-3">
                                <a href="survey_responses.php" class="btn btn-sm btn-outline-primary">View All Responses</a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Create Survey Modal -->
    <div class="modal fade" id="createSurveyModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Create New Survey</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Survey Title</label>
                            <input type="text" class="form-control" name="title" required placeholder="Enter survey title">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" rows="3" placeholder="Enter survey description (optional)"></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Target Users</label>
                            <select class="form-select" name="target_users">
                                <option value="all">All Users</option>
                                <option value="officers">Officers Only</option>
                                <option value="admins">Admins Only</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Initial Status</label>
                            <select class="form-select" name="status">
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="create_survey" class="btn btn-primary">Create Survey</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Initialize Response Chart
        const responseCtx = document.getElementById('responseChart').getContext('2d');
        
        // Sample data - you would replace this with actual data from your database
        const responseData = {
            labels: ['Active Surveys', 'Total Responses', 'Avg per Survey'],
            datasets: [{
                label: 'Survey Metrics',
                data: [
                    <?php echo count(array_filter($surveys, function($s) { return $s['status'] === 'active'; })); ?>,
                    <?php echo $stats['total_responses'] ?? 0; ?>,
                    <?php echo round($stats['avg_responses_per_survey'] ?? 0, 1); ?>
                ],
                backgroundColor: [
                    '#6366f1',
                    '#10b981',
                    '#f59e0b'
                ],
                borderWidth: 1
            }]
        };

        new Chart(responseCtx, {
            type: 'bar',
            data: responseData,
            options: {
                responsive: true,
                scales: { 
                    y: { 
                        beginAtZero: true,
                        ticks: {
                            stepSize: 1
                        }
                    } 
                },
                plugins: {
                    legend: { display: false }
                }
            }
        });

        // Bulk Selection Functionality
        document.addEventListener('DOMContentLoaded', function() {
            const selectAllCheckbox = document.getElementById('selectAll');
            const surveyCheckboxes = document.querySelectorAll('.survey-checkbox');
            const bulkActions = document.getElementById('bulkActions');
            const selectedCount = document.getElementById('selectedCount');
            const bulkActionForm = document.getElementById('bulkActionForm');

            // Select All functionality
            selectAllCheckbox.addEventListener('change', function() {
                surveyCheckboxes.forEach(checkbox => {
                    checkbox.checked = this.checked;
                });
                updateBulkActions();
            });

            // Individual checkbox change
            surveyCheckboxes.forEach(checkbox => {
                checkbox.addEventListener('change', updateBulkActions);
            });

            // Update bulk actions visibility and count
            function updateBulkActions() {
                const selectedCountValue = document.querySelectorAll('.survey-checkbox:checked').length;
                if (selectedCountValue > 0) {
                    bulkActions.style.display = 'block';
                    selectedCount.textContent = selectedCountValue + ' survey(s) selected';
                    // Update select all checkbox state
                    selectAllCheckbox.checked = selectedCountValue === surveyCheckboxes.length;
                    selectAllCheckbox.indeterminate = selectedCountValue > 0 && selectedCountValue < surveyCheckboxes.length;
                } else {
                    bulkActions.style.display = 'none';
                    selectAllCheckbox.checked = false;
                    selectAllCheckbox.indeterminate = false;
                }
            }

            // Clear selection
            window.clearSelection = function() {
                surveyCheckboxes.forEach(checkbox => {
                    checkbox.checked = false;
                });
                updateBulkActions();
            }

            // Bulk action form validation
            bulkActionForm.addEventListener('submit', function(e) {
                const action = this.bulk_action.value;
                if (!action) {
                    e.preventDefault();
                    alert('Please select an action to perform.');
                    return false;
                }
                
                if (action === 'delete') {
                    if (!confirm('Are you sure you want to delete the selected surveys? This action cannot be undone.')) {
                        e.preventDefault();
                        return false;
                    }
                }
            });
        });

        // Auto-dismiss alerts after 5 seconds
        setTimeout(() => {
            const alerts = document.querySelectorAll('.alert');
            alerts.forEach(alert => {
                const bsAlert = new bootstrap.Alert(alert);
                bsAlert.close();
            });
        }, 5000);
    </script>
</body>
</html>