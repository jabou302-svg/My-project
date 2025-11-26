<?php
session_start();

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";
$conn = null;

try {
    $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $exception) {
    die("Database connection failed: " . $exception->getMessage());
}

// Get filter parameters
$survey_filter = $_GET['survey_filter'] ?? '';
$role_filter = $_GET['role_filter'] ?? '';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$search_term = $_GET['search_term'] ?? '';

// Pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 20;
$offset = ($page - 1) * $per_page;

// Build the base query with filters
$query = "
    SELECT sr.*, 
           s.title as survey_title,
           u.full_name as respondent_name,
           u.role as respondent_role,
           u.email as respondent_email
    FROM survey_responses sr 
    JOIN surveys s ON sr.survey_id = s.id 
    JOIN users u ON sr.respondent_id = u.id 
";

$where_conditions = [];
$params = [];

// Apply survey filter
if (!empty($survey_filter)) {
    $where_conditions[] = "sr.survey_id = ?";
    $params[] = $survey_filter;
}

// Apply role filter
if (!empty($role_filter)) {
    $where_conditions[] = "u.role = ?";
    $params[] = $role_filter;
}

// Apply date filters
if (!empty($date_from)) {
    $where_conditions[] = "DATE(sr.created_at) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "DATE(sr.created_at) <= ?";
    $params[] = $date_to;
}

// Apply search filter
if (!empty($search_term)) {
    $where_conditions[] = "(sr.response_text LIKE ? OR u.full_name LIKE ? OR s.title LIKE ?)";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
    $params[] = "%$search_term%";
}

// Add WHERE clause if there are conditions
if (!empty($where_conditions)) {
    $query .= " WHERE " . implode(" AND ", $where_conditions);
}

// Count total records for pagination
$count_query = "SELECT COUNT(*) as total FROM (" . $query . ") as count_table";
$count_stmt = $conn->prepare($count_query);
$count_stmt->execute($params);
$total_responses = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_responses / $per_page);

// Add ordering and pagination to main query
$query .= " ORDER BY sr.created_at DESC LIMIT $per_page OFFSET $offset";

// Fetch all responses with filters and pagination
try {
    $responses_stmt = $conn->prepare($query);
    $responses_stmt->execute($params);
    $responses = $responses_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch all surveys for filter dropdown
    $surveys_stmt = $conn->prepare("SELECT id, title FROM surveys ORDER BY title");
    $surveys_stmt->execute();
    $surveys = $surveys_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch response statistics
    $stats_stmt = $conn->prepare("
        SELECT 
            COUNT(*) as total_responses,
            COUNT(DISTINCT respondent_id) as unique_respondents,
            COUNT(DISTINCT survey_id) as surveys_with_responses,
            AVG(LENGTH(response_text)) as avg_response_length
        FROM survey_responses
    ");
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

} catch(PDOException $e) {
    die("Error fetching response data: " . $e->getMessage());
}

// Handle CSV export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=survey_responses_' . date('Y-m-d') . '.csv');
    
    $output = fopen('php://output', 'w');
    
    // Add CSV headers
    fputcsv($output, [
        'Response ID',
        'Survey Title',
        'Respondent Name',
        'Respondent Role',
        'Respondent Email',
        'Response Text',
        'Response Date'
    ]);
    
    // Fetch all data for export (without pagination)
    $export_query = "
        SELECT sr.id, 
               s.title as survey_title,
               u.full_name as respondent_name,
               u.role as respondent_role,
               u.email as respondent_email,
               sr.response_text,
               sr.created_at
        FROM survey_responses sr 
        JOIN surveys s ON sr.survey_id = s.id 
        JOIN users u ON sr.respondent_id = u.id 
    ";
    
    if (!empty($where_conditions)) {
        $export_query .= " WHERE " . implode(" AND ", $where_conditions);
    }
    
    $export_query .= " ORDER BY sr.created_at DESC";
    
    $export_stmt = $conn->prepare($export_query);
    $export_stmt->execute($params);
    $export_data = $export_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($export_data as $row) {
        fputcsv($output, [
            $row['id'],
            $row['survey_title'],
            $row['respondent_name'],
            $row['respondent_role'],
            $row['respondent_email'],
            $row['response_text'],
            $row['created_at']
        ]);
    }
    
    fclose($output);
    exit();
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
    <title>Survey Responses - Crime Management System</title>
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

        .response-item {
            border-left: 4px solid var(--primary);
            transition: all 0.3s;
        }

        .response-item:hover {
            border-left-color: var(--primary-dark);
            background-color: #f8fafc;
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

        .response-text {
            max-height: 100px;
            overflow: hidden;
            position: relative;
        }

        .response-text.expanded {
            max-height: none;
        }

        .read-more {
            background: linear-gradient(transparent, white);
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            text-align: center;
            padding: 20px 0 5px 0;
            cursor: pointer;
        }

        .read-more:hover {
            text-decoration: underline;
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

        /* Pagination */
        .pagination {
            justify-content: center;
            margin-top: 20px;
        }

        .page-link {
            border-radius: 8px;
            margin: 0 2px;
            border: 1px solid #e2e8f0;
        }

        .page-item.active .page-link {
            background: var(--primary);
            border-color: var(--primary);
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
                    <a class="nav-link" href="admin_survey.php">
                        <i class="bi bi-clipboard-data"></i> Surveys
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link active" href="survey_responses.php">
                        <i class="bi bi-chat-square-text"></i> All Responses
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
                    <h4 class="mb-0">All Survey Responses</h4>
                </div>
                <div class="d-flex align-items-center">
                    <a href="admin_survey.php" class="btn btn-outline-primary me-2">
                        <i class="bi bi-arrow-left me-1"></i> Back to Surveys
                    </a>
                    <a href="?export=csv<?php echo !empty($_GET) ? '&' . http_build_query($_GET) : ''; ?>" class="btn btn-success">
                        <i class="bi bi-download me-1"></i> Export CSV
                    </a>
                </div>
            </div>
        </nav>

        <!-- Statistics Cards -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_responses; ?></div>
                    <div class="stat-label">Total Responses</div>
                    <i class="bi bi-chat-square-text stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $stats['unique_respondents'] ?? 0; ?></div>
                    <div class="stat-label">Unique Respondents</div>
                    <i class="bi bi-people stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card warning">
                    <div class="stat-number"><?php echo $stats['surveys_with_responses'] ?? 0; ?></div>
                    <div class="stat-label">Surveys with Responses</div>
                    <i class="bi bi-clipboard-data stat-icon"></i>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo round($stats['avg_response_length'] ?? 0); ?></div>
                    <div class="stat-label">Avg Response Length</div>
                    <i class="bi bi-text-paragraph stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Filter Section -->
        <div class="filter-section">
            <h5 class="mb-3">Filter Responses</h5>
            <form method="GET" action="">
                <div class="filter-row">
                    <div class="filter-group">
                        <label class="form-label">Survey</label>
                        <select class="form-select" name="survey_filter">
                            <option value="">All Surveys</option>
                            <?php foreach($surveys as $survey): ?>
                                <option value="<?php echo $survey['id']; ?>" <?php echo $survey_filter == $survey['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($survey['title']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label class="form-label">Respondent Role</label>
                        <select class="form-select" name="role_filter">
                            <option value="">All Roles</option>
                            <option value="admin" <?php echo $role_filter === 'admin' ? 'selected' : ''; ?>>Admin</option>
                            <option value="officer" <?php echo $role_filter === 'officer' ? 'selected' : ''; ?>>Officer</option>
                        </select>
                    </div>
                    <div class="filter-group">
                        <label class="form-label">Date From</label>
                        <input type="date" class="form-control" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-group">
                        <label class="form-label">Date To</label>
                        <input type="date" class="form-control" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                </div>
                <div class="filter-row mt-3">
                    <div class="filter-group">
                        <label class="form-label">Search</label>
                        <input type="text" class="form-control" name="search_term" placeholder="Search in responses, names, or survey titles..." value="<?php echo htmlspecialchars($search_term); ?>">
                    </div>
                    <div class="filter-group">
                        <button type="submit" class="btn btn-primary">Apply Filters</button>
                        <a href="survey_responses.php" class="btn btn-outline-secondary">Clear</a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Responses Table -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span>Survey Responses (<?php echo $total_responses; ?> total)</span>
                <span class="badge bg-primary">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>
            </div>
            <div class="card-body">
                <?php if (empty($responses)): ?>
                    <div class="text-center py-5">
                        <i class="bi bi-chat-square-text text-muted" style="font-size: 3rem;"></i>
                        <h5 class="mt-3 text-muted">No Responses Found</h5>
                        <p class="text-muted">No survey responses match your current filters.</p>
                        <a href="survey_responses.php" class="btn btn-primary">Clear Filters</a>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>Survey</th>
                                    <th>Respondent</th>
                                    <th>Response</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($responses as $response): ?>
                                <tr class="response-item">
                                    <td>
                                        <strong><?php echo htmlspecialchars($response['survey_title']); ?></strong>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="user-avatar me-2">
                                                <?php echo strtoupper(substr($response['respondent_name'], 0, 1)); ?>
                                            </div>
                                            <div>
                                                <div class="fw-bold"><?php echo htmlspecialchars($response['respondent_name']); ?></div>
                                                <small class="text-muted">
                                                    <?php echo ucfirst($response['respondent_role']); ?>
                                                </small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="response-text" id="response-text-<?php echo $response['id']; ?>">
                                            <?php echo nl2br(htmlspecialchars($response['response_text'])); ?>
                                            <?php if (strlen($response['response_text']) > 200): ?>
                                                <div class="read-more" onclick="toggleResponseText(<?php echo $response['id']; ?>)">
                                                    Read more...
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <small class="text-muted">
                                            <?php echo date('M j, Y g:i A', strtotime($response['created_at'])); ?>
                                        </small>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-outline-primary" onclick="viewFullResponse(<?php echo $response['id']; ?>, '<?php echo htmlspecialchars($response['survey_title']); ?>', '<?php echo htmlspecialchars($response['respondent_name']); ?>', `<?php echo htmlspecialchars($response['response_text']); ?>`, '<?php echo date('M j, Y g:i A', strtotime($response['created_at'])); ?>')">
                                            <i class="bi bi-eye"></i> View
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination -->
                    <?php if ($total_pages > 1): ?>
                    <nav aria-label="Page navigation">
                        <ul class="pagination">
                            <?php if ($page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">Previous</a>
                                </li>
                            <?php endif; ?>

                            <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>"><?php echo $i; ?></a>
                                </li>
                            <?php endfor; ?>

                            <?php if ($page < $total_pages): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">Next</a>
                                </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- View Response Modal -->
    <div class="modal fade" id="viewResponseModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="responseModalTitle">Response Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <strong>Survey:</strong>
                            <p id="modalSurveyTitle" class="mb-1"></p>
                        </div>
                        <div class="col-md-6">
                            <strong>Respondent:</strong>
                            <p id="modalRespondentName" class="mb-1"></p>
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <strong>Submitted:</strong>
                            <p id="modalResponseDate" class="mb-1"></p>
                        </div>
                    </div>
                    <div class="mb-3">
                        <strong>Response:</strong>
                        <div class="border rounded p-3 mt-2 bg-light">
                            <p id="modalResponseText" class="mb-0"></p>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        // Toggle response text expansion
        function toggleResponseText(responseId) {
            const element = document.getElementById('response-text-' + responseId);
            const readMore = element.querySelector('.read-more');
            
            if (element.classList.contains('expanded')) {
                element.classList.remove('expanded');
                readMore.textContent = 'Read more...';
            } else {
                element.classList.add('expanded');
                readMore.textContent = 'Read less';
            }
        }

        // View full response in modal
        function viewFullResponse(responseId, surveyTitle, respondentName, responseText, responseDate) {
            document.getElementById('modalSurveyTitle').textContent = surveyTitle;
            document.getElementById('modalRespondentName').textContent = respondentName;
            document.getElementById('modalResponseDate').textContent = responseDate;
            document.getElementById('modalResponseText').textContent = responseText;
            document.getElementById('responseModalTitle').textContent = 'Response from ' + respondentName;
            
            const modal = new bootstrap.Modal(document.getElementById('viewResponseModal'));
            modal.show();
        }

        // Auto-apply date validation
        document.addEventListener('DOMContentLoaded', function() {
            const dateFrom = document.querySelector('input[name="date_from"]');
            const dateTo = document.querySelector('input[name="date_to"]');
            
            if (dateFrom && dateTo) {
                dateFrom.addEventListener('change', function() {
                    dateTo.min = this.value;
                });
                
                dateTo.addEventListener('change', function() {
                    dateFrom.max = this.value;
                });
            }
        });
    </script>
</body>
</html>