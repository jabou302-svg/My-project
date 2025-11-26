<?php
session_start();
require_once 'db_connection.php';

// Check if user is logged in and is a senior officer
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'senior officer') {
    header('Location: login.php');
    exit();
}

// Create database connection
$database = new Database();
$pdo = $database->getConnection();

// Get user information
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'];

// Get filter parameters
$date_range = $_GET['date_range'] ?? 'all_time';
$survey_filter = $_GET['survey_filter'] ?? 'all';
$target_users_filter = $_GET['target_users_filter'] ?? 'all';

// Calculate date range
$date_conditions = '';
$date_params = [];
switch ($date_range) {
    case 'last_7_days':
        $date_conditions = " AND s.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)";
        break;
    case 'last_30_days':
        $date_conditions = " AND s.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)";
        break;
    case 'last_90_days':
        $date_conditions = " AND s.created_at >= DATE_SUB(NOW(), INTERVAL 90 DAY)";
        break;
    case 'this_year':
        $date_conditions = " AND YEAR(s.created_at) = YEAR(NOW())";
        break;
    default:
        $date_conditions = "";
}

// Get all surveys for filter dropdown
$surveys_sql = "SELECT id, title FROM surveys WHERE created_by = ? ORDER BY created_at DESC";
$surveys_stmt = $pdo->prepare($surveys_sql);
$surveys_stmt->execute([$user_id]);
$all_surveys = $surveys_stmt->fetchAll();

// Build base SQL conditions
$base_conditions = "WHERE s.created_by = ?";
$base_params = [$user_id];

if ($survey_filter !== 'all') {
    $base_conditions .= " AND s.id = ?";
    $base_params[] = $survey_filter;
}

if ($target_users_filter !== 'all') {
    $base_conditions .= " AND s.target_users = ?";
    $base_params[] = $target_users_filter;
}

// Overall Statistics
$stats_sql = "SELECT 
    COUNT(DISTINCT s.id) as total_surveys,
    COUNT(sr.id) as total_responses,
    COUNT(DISTINCT sr.respondent_id) as unique_respondents,
    AVG(response_count) as avg_responses_per_survey,
    MAX(response_count) as max_responses,
    MIN(response_count) as min_responses
    FROM surveys s
    LEFT JOIN (
        SELECT survey_id, COUNT(*) as response_count 
        FROM survey_responses 
        GROUP BY survey_id
    ) rc ON s.id = rc.survey_id
    LEFT JOIN survey_responses sr ON s.id = sr.survey_id
    $base_conditions $date_conditions";

$stats_stmt = $pdo->prepare($stats_sql);
$stats_params = $base_params;
$stats_stmt->execute($stats_params);
$overall_stats = $stats_stmt->fetch();

// Survey Performance Metrics
$performance_sql = "SELECT 
    s.id,
    s.title,
    s.target_users,
    s.status,
    s.created_at,
    COUNT(sr.id) as response_count,
    COUNT(DISTINCT sr.respondent_id) as unique_respondents,
    MIN(sr.created_at) as first_response,
    MAX(sr.created_at) as last_response,
    DATEDIFF(COALESCE(MAX(sr.created_at), NOW()), s.created_at) as days_active
    FROM surveys s
    LEFT JOIN survey_responses sr ON s.id = sr.survey_id
    $base_conditions $date_conditions
    GROUP BY s.id
    ORDER BY response_count DESC";

$performance_stmt = $pdo->prepare($performance_sql);
$performance_params = $base_params;
$performance_stmt->execute($performance_params);
$survey_performance = $performance_stmt->fetchAll();

// Response Trends (Monthly)
$trends_sql = "SELECT 
    DATE_FORMAT(sr.created_at, '%Y-%m') as month,
    COUNT(*) as response_count,
    COUNT(DISTINCT sr.respondent_id) as unique_respondents
    FROM survey_responses sr
    JOIN surveys s ON sr.survey_id = s.id
    $base_conditions
    GROUP BY DATE_FORMAT(sr.created_at, '%Y-%m')
    ORDER BY month DESC
    LIMIT 12";

$trends_stmt = $pdo->prepare($trends_sql);
$trends_params = $base_params;
$trends_stmt->execute($trends_params);
$response_trends = $trends_stmt->fetchAll();

// Role Distribution
$role_distribution_sql = "SELECT 
    u.role,
    COUNT(*) as response_count,
    COUNT(DISTINCT sr.respondent_id) as unique_respondents
    FROM survey_responses sr
    JOIN surveys s ON sr.survey_id = s.id
    JOIN users u ON sr.respondent_id = u.id
    $base_conditions $date_conditions
    GROUP BY u.role
    ORDER BY response_count DESC";

$role_distribution_stmt = $pdo->prepare($role_distribution_sql);
$role_distribution_params = $base_params;
$role_distribution_stmt->execute($role_distribution_params);
$role_distribution = $role_distribution_stmt->fetchAll();

// Region Distribution
$region_distribution_sql = "SELECT 
    r.name as region_name,
    COUNT(*) as response_count,
    COUNT(DISTINCT sr.respondent_id) as unique_respondents
    FROM survey_responses sr
    JOIN surveys s ON sr.survey_id = s.id
    JOIN users u ON sr.respondent_id = u.id
    LEFT JOIN regions r ON u.region_id = r.id
    $base_conditions $date_conditions
    GROUP BY r.name
    ORDER BY response_count DESC";

$region_distribution_stmt = $pdo->prepare($region_distribution_sql);
$region_distribution_params = $base_params;
$region_distribution_stmt->execute($region_distribution_params);
$region_distribution = $region_distribution_stmt->fetchAll();

// Survey Status Distribution
$status_distribution_sql = "SELECT 
    status,
    COUNT(*) as survey_count,
    SUM(response_count) as total_responses
    FROM (
        SELECT 
            s.status,
            COUNT(sr.id) as response_count
        FROM surveys s
        LEFT JOIN survey_responses sr ON s.id = sr.survey_id
        $base_conditions $date_conditions
        GROUP BY s.id, s.status
    ) as subquery
    GROUP BY status";

$status_distribution_stmt = $pdo->prepare($status_distribution_sql);
$status_distribution_params = $base_params;
$status_distribution_stmt->execute($status_distribution_params);
$status_distribution = $status_distribution_stmt->fetchAll();

// Target Users Distribution
$target_distribution_sql = "SELECT 
    target_users,
    COUNT(*) as survey_count,
    SUM(response_count) as total_responses
    FROM (
        SELECT 
            s.target_users,
            COUNT(sr.id) as response_count
        FROM surveys s
        LEFT JOIN survey_responses sr ON s.id = sr.survey_id
        $base_conditions $date_conditions
        GROUP BY s.id, s.target_users
    ) as subquery
    GROUP BY target_users";

$target_distribution_stmt = $pdo->prepare($target_distribution_sql);
$target_distribution_params = $base_params;
$target_distribution_stmt->execute($target_distribution_params);
$target_distribution = $target_distribution_stmt->fetchAll();

// Response Time Analysis (Average time to first response)
$response_time_sql = "SELECT 
    s.id,
    s.title,
    TIMESTAMPDIFF(HOUR, s.created_at, MIN(sr.created_at)) as hours_to_first_response
    FROM surveys s
    JOIN survey_responses sr ON s.id = sr.survey_id
    $base_conditions $date_conditions
    GROUP BY s.id, s.title
    HAVING hours_to_first_response IS NOT NULL
    ORDER BY hours_to_first_response ASC";

$response_time_stmt = $pdo->prepare($response_time_sql);
$response_time_params = $base_params;
$response_time_stmt->execute($response_time_params);
$response_times = $response_time_stmt->fetchAll();

// Most Active Respondents
$active_respondents_sql = "SELECT 
    u.full_name,
    u.role,
    r.name as region_name,
    COUNT(sr.id) as response_count,
    COUNT(DISTINCT sr.survey_id) as surveys_responded
    FROM survey_responses sr
    JOIN users u ON sr.respondent_id = u.id
    LEFT JOIN regions r ON u.region_id = r.id
    JOIN surveys s ON sr.survey_id = s.id
    $base_conditions $date_conditions
    GROUP BY u.id, u.full_name, u.role, r.name
    ORDER BY response_count DESC
    LIMIT 10";

$active_respondents_stmt = $pdo->prepare($active_respondents_sql);
$active_respondents_params = $base_params;
$active_respondents_stmt->execute($active_respondents_params);
$active_respondents = $active_respondents_stmt->fetchAll();

// Calculate percentages and averages
$total_surveys = $overall_stats['total_surveys'] ?? 0;
$total_responses = $overall_stats['total_responses'] ?? 0;
$unique_respondents = $overall_stats['unique_respondents'] ?? 0;
$avg_responses = $overall_stats['avg_responses_per_survey'] ?? 0;

$response_rate = $total_surveys > 0 ? round(($total_responses / $total_surveys), 1) : 0;
$avg_responses_per_respondent = $unique_respondents > 0 ? round(($total_responses / $unique_respondents), 1) : 0;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Survey Analytics - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns"></script>
    <style>
        .card {
            box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
            border: 1px solid rgba(0, 0, 0, 0.125);
            margin-bottom: 1.5rem;
        }
        .stat-card {
            text-align: center;
            padding: 1.5rem;
        }
        .stat-number {
            font-size: 2.5rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
        }
        .stat-label {
            color: #6c757d;
            font-size: 0.9rem;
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
            background-color: #f8f9fa;
        }
        @media (max-width: 992px) {
            .sidebar {
                width: 100%;
                height: auto;
                position: relative;
            }
            .main-content {
                margin-left: 0;
            }
        }
        @media (max-width: 768px) {
            .stat-number { font-size: 2rem; }
            .card-body { padding: 1rem; }
        }
        @media (max-width: 576px) {
            .stat-number { font-size: 1.5rem; }
            .card-body { padding: 0.75rem; }
            .btn-responsive { 
                font-size: 0.875rem; 
                padding: 0.375rem 0.75rem; 
            }
        }
        .table-responsive {
            overflow-x: auto;
        }
        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }
        .chart-container-sm {
            position: relative;
            height: 250px;
            width: 100%;
        }
        .metric-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-radius: 0.5rem;
            padding: 1.5rem;
            margin-bottom: 1rem;
        }
        .metric-number {
            font-size: 2rem;
            font-weight: bold;
            margin-bottom: 0.5rem;
        }
        .metric-label {
            font-size: 0.9rem;
            opacity: 0.9;
        }
        .filter-section {
            background-color: #e9ecef;
            padding: 1rem;
            border-radius: 0.375rem;
            margin-bottom: 1rem;
        }
        .progress-thin {
            height: 6px;
        }
        .trend-up {
            color: #198754;
        }
        .trend-down {
            color: #dc3545;
        }
        .analytics-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem 0;
            margin-bottom: 2rem;
            border-radius: 0.5rem;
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
    <div class="d-flex flex-column flex-lg-row">
        <?php include 'senior_officer_sidebar.php'; ?>

        <div class="main-content flex-grow-1">
            <div class="container-fluid">
                <!-- Analytics Header -->
                <div class="analytics-header">
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <h1 class="h2 mb-1"><i class="fas fa-chart-line"></i> Survey Analytics Dashboard</h1>
                            <p class="mb-0 opacity-75">Comprehensive insights and performance metrics for your surveys</p>
                        </div>
                        <div class="col-md-4 text-end">
                            <a href="senior_officer_survey.php" class="btn btn-light">
                                <i class="fas fa-arrow-left"></i> Back to Surveys
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-filter"></i> Analytics Filters
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="" class="row g-3">
                            <div class="col-md-3">
                                <label for="date_range" class="form-label">Date Range</label>
                                <select class="form-select" id="date_range" name="date_range">
                                    <option value="all_time" <?= $date_range === 'all_time' ? 'selected' : '' ?>>All Time</option>
                                    <option value="last_7_days" <?= $date_range === 'last_7_days' ? 'selected' : '' ?>>Last 7 Days</option>
                                    <option value="last_30_days" <?= $date_range === 'last_30_days' ? 'selected' : '' ?>>Last 30 Days</option>
                                    <option value="last_90_days" <?= $date_range === 'last_90_days' ? 'selected' : '' ?>>Last 90 Days</option>
                                    <option value="this_year" <?= $date_range === 'this_year' ? 'selected' : '' ?>>This Year</option>
                                </select>
                            </div>
                            
                            <div class="col-md-3">
                                <label for="survey_filter" class="form-label">Survey</label>
                                <select class="form-select" id="survey_filter" name="survey_filter">
                                    <option value="all" <?= $survey_filter === 'all' ? 'selected' : '' ?>>All Surveys</option>
                                    <?php foreach ($all_surveys as $survey): ?>
                                        <option value="<?= $survey['id'] ?>" <?= $survey_filter == $survey['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($survey['title']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="col-md-3">
                                <label for="target_users_filter" class="form-label">Target Users</label>
                                <select class="form-select" id="target_users_filter" name="target_users_filter">
                                    <option value="all" <?= $target_users_filter === 'all' ? 'selected' : '' ?>>All Targets</option>
                                    <option value="all" <?= $target_users_filter === 'all' ? 'selected' : '' ?>>All Users</option>
                                    <option value="officers" <?= $target_users_filter === 'officers' ? 'selected' : '' ?>>Officers Only</option>
                                    <option value="senior_officers" <?= $target_users_filter === 'senior_officers' ? 'selected' : '' ?>>Senior Officers Only</option>
                                    <option value="admins" <?= $target_users_filter === 'admins' ? 'selected' : '' ?>>Admins Only</option>
                                </select>
                            </div>
                            
                            <div class="col-md-3 d-flex align-items-end">
                                <button type="submit" class="btn btn-primary me-2">
                                    <i class="fas fa-chart-bar"></i> Apply Filters
                                </button>
                                <a href="senior_officer_survey_analytics.php" class="btn btn-outline-secondary">
                                    <i class="fas fa-times"></i> Clear
                                </a>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Key Metrics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="metric-card">
                            <div class="metric-number"><?= $total_surveys ?></div>
                            <div class="metric-label">Total Surveys</div>
                            <div class="small opacity-75">Across all time periods</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="metric-card" style="background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);">
                            <div class="metric-number"><?= $total_responses ?></div>
                            <div class="metric-label">Total Responses</div>
                            <div class="small opacity-75"><?= $unique_respondents ?> unique respondents</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="metric-card" style="background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%);">
                            <div class="metric-number"><?= round($avg_responses, 1) ?></div>
                            <div class="metric-label">Avg Responses/Survey</div>
                            <div class="small opacity-75">Across all surveys</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="metric-card" style="background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);">
                            <div class="metric-number"><?= $avg_responses_per_respondent ?></div>
                            <div class="metric-label">Avg Responses/Respondent</div>
                            <div class="small opacity-75">Engagement rate</div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Response Trends -->
                    <div class="col-lg-8 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-chart-line"></i> Response Trends (Last 12 Months)
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="responseTrendsChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Role Distribution -->
                    <div class="col-lg-4 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-users"></i> Responses by Role
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="roleDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Survey Performance -->
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-trophy"></i> Top Performing Surveys
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Survey Title</th>
                                                <th>Target</th>
                                                <th>Responses</th>
                                                <th>Unique</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach (array_slice($survey_performance, 0, 5) as $survey): ?>
                                                <tr>
                                                    <td>
                                                        <strong><?= htmlspecialchars($survey['title']) ?></strong>
                                                        <br>
                                                        <small class="text-muted">Created: <?= date('M j, Y', strtotime($survey['created_at'])) ?></small>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-secondary"><?= ucfirst($survey['target_users']) ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="fw-bold text-primary"><?= $survey['response_count'] ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="text-success"><?= $survey['unique_respondents'] ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?= $survey['status'] === 'active' ? 'success' : ($survey['status'] === 'draft' ? 'warning' : 'secondary') ?>">
                                                            <?= ucfirst($survey['status']) ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Region Distribution -->
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-map-marker-alt"></i> Responses by Region
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container">
                                    <canvas id="regionDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Status Distribution -->
                    <div class="col-lg-4 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-chart-pie"></i> Survey Status Distribution
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container-sm">
                                    <canvas id="statusDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Target Users Distribution -->
                    <div class="col-lg-4 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-bullseye"></i> Target Users Distribution
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="chart-container-sm">
                                    <canvas id="targetDistributionChart"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Most Active Respondents -->
                    <div class="col-lg-4 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-star"></i> Top Respondents
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-sm">
                                        <thead>
                                            <tr>
                                                <th>Respondent</th>
                                                <th>Role</th>
                                                <th>Responses</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($active_respondents as $respondent): ?>
                                                <tr>
                                                    <td>
                                                        <strong><?= htmlspecialchars($respondent['full_name']) ?></strong>
                                                        <?php if ($respondent['region_name']): ?>
                                                            <br>
                                                            <small class="text-muted"><?= $respondent['region_name'] ?></small>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-info"><?= ucfirst($respondent['role']) ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="fw-bold text-primary"><?= $respondent['response_count'] ?></span>
                                                        <br>
                                                        <small class="text-muted"><?= $respondent['surveys_responded'] ?> surveys</small>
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

                <!-- Response Time Analysis -->
                <div class="row">
                    <div class="col-12 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-clock"></i> Response Time Analysis
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-hover">
                                        <thead>
                                            <tr>
                                                <th>Survey Title</th>
                                                <th>Time to First Response</th>
                                                <th>Response Speed</th>
                                                <th>Total Responses</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($response_times as $response_time): ?>
                                                <?php
                                                $hours = $response_time['hours_to_first_response'];
                                                $speed = 'Slow';
                                                $speed_class = 'danger';
                                                
                                                if ($hours < 1) {
                                                    $speed = 'Very Fast';
                                                    $speed_class = 'success';
                                                } elseif ($hours < 24) {
                                                    $speed = 'Fast';
                                                    $speed_class = 'success';
                                                } elseif ($hours < 72) {
                                                    $speed = 'Moderate';
                                                    $speed_class = 'warning';
                                                }
                                                ?>
                                                <tr>
                                                    <td><?= htmlspecialchars($response_time['title']) ?></td>
                                                    <td>
                                                        <?php if ($hours < 24): ?>
                                                            <?= $hours ?> hours
                                                        <?php else: ?>
                                                            <?= round($hours / 24, 1) ?> days
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <span class="badge bg-<?= $speed_class ?>"><?= $speed ?></span>
                                                    </td>
                                                    <td>
                                                        <?php 
                                                        $survey_responses = array_filter($survey_performance, function($s) use ($response_time) {
                                                            return $s['id'] == $response_time['id'];
                                                        });
                                                        $survey_response_count = !empty($survey_responses) ? current($survey_responses)['response_count'] : 0;
                                                        ?>
                                                        <span class="fw-bold"><?= $survey_response_count ?></span>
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Initialize all charts
            initializeResponseTrendsChart();
            initializeRoleDistributionChart();
            initializeRegionDistributionChart();
            initializeStatusDistributionChart();
            initializeTargetDistributionChart();
        });

        function initializeResponseTrendsChart() {
            const ctx = document.getElementById('responseTrendsChart').getContext('2d');
            
            const trendsData = <?= json_encode($response_trends) ?>;
            const labels = trendsData.map(t => {
                const date = new Date(t.month + '-01');
                return date.toLocaleDateString('en-US', { month: 'short', year: 'numeric' });
            }).reverse();
            
            const responseCounts = trendsData.map(t => parseInt(t.response_count)).reverse();
            const uniqueRespondents = trendsData.map(t => parseInt(t.unique_respondents)).reverse();
            
            new Chart(ctx, {
                type: 'line',
                data: {
                    labels: labels,
                    datasets: [
                        {
                            label: 'Total Responses',
                            data: responseCounts,
                            borderColor: '#0d6efd',
                            backgroundColor: 'rgba(13, 110, 253, 0.1)',
                            borderWidth: 2,
                            fill: true,
                            tension: 0.4
                        },
                        {
                            label: 'Unique Respondents',
                            data: uniqueRespondents,
                            borderColor: '#198754',
                            backgroundColor: 'rgba(25, 135, 84, 0.1)',
                            borderWidth: 2,
                            fill: true,
                            tension: 0.4
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Number of Responses'
                            }
                        },
                        x: {
                            title: {
                                display: true,
                                text: 'Month'
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            position: 'top',
                        },
                        tooltip: {
                            mode: 'index',
                            intersect: false
                        }
                    }
                }
            });
        }

        function initializeRoleDistributionChart() {
            const ctx = document.getElementById('roleDistributionChart').getContext('2d');
            
            const roleData = <?= json_encode($role_distribution) ?>;
            const labels = roleData.map(r => r.role.charAt(0).toUpperCase() + r.role.slice(1));
            const responseCounts = roleData.map(r => parseInt(r.response_count));
            
            new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: responseCounts,
                        backgroundColor: [
                            '#0d6efd', '#6610f2', '#6f42c1', '#d63384', '#dc3545',
                            '#fd7e14', '#ffc107', '#198754', '#20c997', '#0dcaf0'
                        ],
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom'
                        }
                    }
                }
            });
        }

        function initializeRegionDistributionChart() {
            const ctx = document.getElementById('regionDistributionChart').getContext('2d');
            
            const regionData = <?= json_encode($region_distribution) ?>;
            const labels = regionData.map(r => r.region_name || 'No Region');
            const responseCounts = regionData.map(r => parseInt(r.response_count));
            
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Responses',
                        data: responseCounts,
                        backgroundColor: '#20c997',
                        borderColor: '#199d73',
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: {
                            beginAtZero: true,
                            title: {
                                display: true,
                                text: 'Number of Responses'
                            }
                        },
                        x: {
                            title: {
                                display: true,
                                text: 'Regions'
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: false
                        }
                    }
                }
            });
        }

        function initializeStatusDistributionChart() {
            const ctx = document.getElementById('statusDistributionChart').getContext('2d');
            
            const statusData = <?= json_encode($status_distribution) ?>;
            const labels = statusData.map(s => s.status.charAt(0).toUpperCase() + s.status.slice(1));
            const surveyCounts = statusData.map(s => parseInt(s.survey_count));
            
            new Chart(ctx, {
                type: 'pie',
                data: {
                    labels: labels,
                    datasets: [{
                        data: surveyCounts,
                        backgroundColor: ['#198754', '#ffc107', '#6c757d'],
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom'
                        }
                    }
                }
            });
        }

        function initializeTargetDistributionChart() {
            const ctx = document.getElementById('targetDistributionChart').getContext('2d');
            
            const targetData = <?= json_encode($target_distribution) ?>;
            const labels = targetData.map(t => {
                const target = t.target_users;
                return target === 'all' ? 'All Users' : 
                       target === 'officers' ? 'Officers Only' :
                       target === 'senior_officers' ? 'Senior Officers Only' :
                       target === 'admins' ? 'Admins Only' : target;
            });
            const responseCounts = targetData.map(t => parseInt(t.total_responses));
            
            new Chart(ctx, {
                type: 'polarArea',
                data: {
                    labels: labels,
                    datasets: [{
                        data: responseCounts,
                        backgroundColor: [
                            'rgba(13, 110, 253, 0.7)',
                            'rgba(102, 16, 242, 0.7)',
                            'rgba(111, 66, 193, 0.7)',
                            'rgba(214, 51, 132, 0.7)'
                        ],
                        borderWidth: 1
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: {
                            position: 'bottom'
                        }
                    }
                }
            });
        }

        // Auto-refresh charts when filters change
        document.getElementById('date_range').addEventListener('change', function() {
            document.querySelector('form').submit();
        });

        document.getElementById('survey_filter').addEventListener('change', function() {
            document.querySelector('form').submit();
        });

        document.getElementById('target_users_filter').addEventListener('change', function() {
            document.querySelector('form').submit();
        });
    </script>
</body>
</html>