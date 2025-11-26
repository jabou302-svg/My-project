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

// Get survey ID from POST or GET
$survey_id = $_POST['survey_id'] ?? $_GET['survey_id'] ?? null;
$survey_title = $_POST['survey_title'] ?? $_GET['survey_title'] ?? '';

// Redirect if no survey ID provided
if (!$survey_id) {
    $_SESSION['error_message'] = "No survey specified.";
    header('Location: senior_officer_survey.php');
    exit();
}

// Verify the survey belongs to the user
$survey_sql = "SELECT s.*, COUNT(sr.id) as response_count 
               FROM surveys s 
               LEFT JOIN survey_responses sr ON s.id = sr.survey_id 
               WHERE s.id = ? AND s.created_by = ? 
               GROUP BY s.id";
$survey_stmt = $pdo->prepare($survey_sql);
$survey_stmt->execute([$survey_id, $user_id]);
$survey = $survey_stmt->fetch();

if (!$survey) {
    $_SESSION['error_message'] = "Survey not found or access denied.";
    header('Location: senior_officer_survey.php');
    exit();
}

// Get survey responses with respondent details
$responses_sql = "SELECT sr.*, u.full_name, u.role, u.email, u.phone, r.name as region_name
                  FROM survey_responses sr
                  JOIN users u ON sr.respondent_id = u.id
                  LEFT JOIN regions r ON u.region_id = r.id
                  WHERE sr.survey_id = ?
                  ORDER BY sr.created_at DESC";
$responses_stmt = $pdo->prepare($responses_sql);
$responses_stmt->execute([$survey_id]);
$responses = $responses_stmt->fetchAll();

// Get response statistics
$stats_sql = "SELECT 
    COUNT(*) as total_responses,
    COUNT(DISTINCT respondent_id) as unique_respondents,
    MIN(created_at) as first_response,
    MAX(created_at) as last_response
    FROM survey_responses 
    WHERE survey_id = ?";
$stats_stmt = $pdo->prepare($stats_sql);
$stats_stmt->execute([$survey_id]);
$response_stats = $stats_stmt->fetch();

// Get response distribution by role
$role_distribution_sql = "SELECT u.role, COUNT(*) as count
                         FROM survey_responses sr
                         JOIN users u ON sr.respondent_id = u.id
                         WHERE sr.survey_id = ?
                         GROUP BY u.role
                         ORDER BY count DESC";
$role_distribution_stmt = $pdo->prepare($role_distribution_sql);
$role_distribution_stmt->execute([$survey_id]);
$role_distribution = $role_distribution_stmt->fetchAll();

// Get response distribution by region
$region_distribution_sql = "SELECT r.name as region_name, COUNT(*) as count
                           FROM survey_responses sr
                           JOIN users u ON sr.respondent_id = u.id
                           LEFT JOIN regions r ON u.region_id = r.id
                           WHERE sr.survey_id = ?
                           GROUP BY r.name
                           ORDER BY count DESC";
$region_distribution_stmt = $pdo->prepare($region_distribution_sql);
$region_distribution_stmt->execute([$survey_id]);
$region_distribution = $region_distribution_stmt->fetchAll();

// Handle response filtering
$filter_role = $_GET['filter_role'] ?? '';
$filter_region = $_GET['filter_region'] ?? '';
$filter_date_from = $_GET['filter_date_from'] ?? '';
$filter_date_to = $_GET['filter_date_to'] ?? '';

// Build filtered responses query
$filtered_responses_sql = "SELECT sr.*, u.full_name, u.role, u.email, u.phone, r.name as region_name
                          FROM survey_responses sr
                          JOIN users u ON sr.respondent_id = u.id
                          LEFT JOIN regions r ON u.region_id = r.id
                          WHERE sr.survey_id = ?";
$filtered_params = [$survey_id];

if ($filter_role) {
    $filtered_responses_sql .= " AND u.role = ?";
    $filtered_params[] = $filter_role;
}

if ($filter_region) {
    $filtered_responses_sql .= " AND r.name = ?";
    $filtered_params[] = $filter_region;
}

if ($filter_date_from) {
    $filtered_responses_sql .= " AND DATE(sr.created_at) >= ?";
    $filtered_params[] = $filter_date_from;
}

if ($filter_date_to) {
    $filtered_responses_sql .= " AND DATE(sr.created_at) <= ?";
    $filtered_params[] = $filter_date_to;
}

$filtered_responses_sql .= " ORDER BY sr.created_at DESC";

$filtered_responses_stmt = $pdo->prepare($filtered_responses_sql);
$filtered_responses_stmt->execute($filtered_params);
$filtered_responses = $filtered_responses_stmt->fetchAll();

// Get unique roles and regions for filters
$roles_sql = "SELECT DISTINCT u.role 
              FROM survey_responses sr
              JOIN users u ON sr.respondent_id = u.id
              WHERE sr.survey_id = ?
              ORDER BY u.role";
$roles_stmt = $pdo->prepare($roles_sql);
$roles_stmt->execute([$survey_id]);
$available_roles = $roles_stmt->fetchAll();

$regions_sql = "SELECT DISTINCT r.name as region_name
                FROM survey_responses sr
                JOIN users u ON sr.respondent_id = u.id
                LEFT JOIN regions r ON u.region_id = r.id
                WHERE sr.survey_id = ? AND r.name IS NOT NULL
                ORDER BY r.name";
$regions_stmt = $pdo->prepare($regions_sql);
$regions_stmt->execute([$survey_id]);
$available_regions = $regions_stmt->fetchAll();

// Handle export request
if (isset($_POST['export_responses'])) {
    exportSurveyResponses($pdo, $survey_id, $user_id, $filtered_responses);
    exit();
}

// Function to export responses
function exportSurveyResponses($pdo, $survey_id, $user_id, $responses) {
    // Verify the survey belongs to the user
    $verify_sql = "SELECT id, title FROM surveys WHERE id = ? AND created_by = ?";
    $verify_stmt = $pdo->prepare($verify_sql);
    $verify_stmt->execute([$survey_id, $user_id]);
    $survey = $verify_stmt->fetch();
    
    if (!$survey) {
        $_SESSION['error_message'] = "Survey not found or access denied.";
        header('Location: senior_officer_survey.php');
        exit();
    }
    
    // Set headers for CSV download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="survey_' . $survey_id . '_detailed_responses.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Write CSV headers
    fputcsv($output, [
        'Response ID', 
        'Respondent Name', 
        'Respondent Role', 
        'Region', 
        'Email', 
        'Phone', 
        'Response Text', 
        'Response Date'
    ]);
    
    // Write data rows
    foreach ($responses as $response) {
        fputcsv($output, [
            $response['id'],
            $response['full_name'],
            $response['role'],
            $response['region_name'] ?? 'N/A',
            $response['email'],
            $response['phone'],
            $response['response_text'],
            $response['created_at']
        ]);
    }
    
    fclose($output);
    
    // Log the activity
    logActivity($pdo, $user_id, 'Survey responses exported', "Exported detailed responses for survey #$survey_id");
    exit();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Survey Responses - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
            height: 250px;
            width: 100%;
        }
        .response-text {
            max-width: 300px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .response-detail {
            background-color: #f8f9fa;
            border-left: 4px solid #0d6efd;
            padding: 1rem;
            margin-bottom: 1rem;
            border-radius: 0.375rem;
        }
        .badge-role {
            background-color: #6f42c1;
        }
        .badge-region {
            background-color: #20c997;
        }
        .filter-section {
            background-color: #e9ecef;
            padding: 1rem;
            border-radius: 0.375rem;
            margin-bottom: 1rem;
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
                <!-- Header -->
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <div>
                        <h1 class="h2">Survey Responses</h1>
                        <p class="lead mb-0"><?= htmlspecialchars($survey['title']) ?></p>
                        <small class="text-muted"><?= htmlspecialchars($survey['description'] ?? 'No description') ?></small>
                    </div>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <div class="btn-group me-2">
                            <a href="senior_officer_survey.php" class="btn btn-outline-secondary">
                                <i class="fas fa-arrow-left"></i> Back to Surveys
                            </a>
                            <form method="POST" action="" style="display: inline;">
                                <input type="hidden" name="survey_id" value="<?= $survey_id ?>">
                                <button type="submit" name="export_responses" class="btn btn-success">
                                    <i class="fas fa-download"></i> Export CSV
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Success/Error Messages -->
                <?php if (isset($_SESSION['success_message'])): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <?= $_SESSION['success_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['success_message']); ?>
                <?php endif; ?>

                <?php if (isset($_SESSION['error_message'])): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <?= $_SESSION['error_message'] ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                    <?php unset($_SESSION['error_message']); ?>
                <?php endif; ?>

                <!-- Response Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-primary"><?= $response_stats['total_responses'] ?? 0 ?></div>
                            <div class="stat-label">Total Responses</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-success"><?= $response_stats['unique_respondents'] ?? 0 ?></div>
                            <div class="stat-label">Unique Respondents</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-info">
                                <?= $response_stats['first_response'] ? date('M j', strtotime($response_stats['first_response'])) : 'N/A' ?>
                            </div>
                            <div class="stat-label">First Response</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-warning">
                                <?= $response_stats['last_response'] ? date('M j', strtotime($response_stats['last_response'])) : 'N/A' ?>
                            </div>
                            <div class="stat-label">Last Response</div>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Response Distribution Charts -->
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-users"></i> Responses by Role
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($role_distribution)): ?>
                                    <div class="chart-container">
                                        <canvas id="roleDistributionChart"></canvas>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center text-muted py-4">
                                        <i class="fas fa-chart-pie fa-2x mb-3"></i>
                                        <p>No response data available for analysis.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-map-marker-alt"></i> Responses by Region
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($region_distribution)): ?>
                                    <div class="chart-container">
                                        <canvas id="regionDistributionChart"></canvas>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center text-muted py-4">
                                        <i class="fas fa-chart-bar fa-2x mb-3"></i>
                                        <p>No regional data available.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filters -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-filter"></i> Filter Responses
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="GET" action="" class="row g-3">
                            <input type="hidden" name="survey_id" value="<?= $survey_id ?>">
                            <input type="hidden" name="survey_title" value="<?= htmlspecialchars($survey_title) ?>">
                            
                            <div class="col-md-3">
                                <label for="filter_role" class="form-label">Filter by Role</label>
                                <select class="form-select" id="filter_role" name="filter_role">
                                    <option value="">All Roles</option>
                                    <?php foreach ($available_roles as $role): ?>
                                        <option value="<?= $role['role'] ?>" <?= $filter_role == $role['role'] ? 'selected' : '' ?>>
                                            <?= ucfirst($role['role']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="col-md-3">
                                <label for="filter_region" class="form-label">Filter by Region</label>
                                <select class="form-select" id="filter_region" name="filter_region">
                                    <option value="">All Regions</option>
                                    <?php foreach ($available_regions as $region): ?>
                                        <option value="<?= $region['region_name'] ?>" <?= $filter_region == $region['region_name'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($region['region_name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="col-md-3">
                                <label for="filter_date_from" class="form-label">Date From</label>
                                <input type="date" class="form-control" id="filter_date_from" name="filter_date_from" value="<?= $filter_date_from ?>">
                            </div>
                            
                            <div class="col-md-3">
                                <label for="filter_date_to" class="form-label">Date To</label>
                                <input type="date" class="form-control" id="filter_date_to" name="filter_date_to" value="<?= $filter_date_to ?>">
                            </div>
                            
                            <div class="col-12">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-filter"></i> Apply Filters
                                </button>
                                <a href="senior_officer_survey_responses.php?survey_id=<?= $survey_id ?>&survey_title=<?= urlencode($survey_title) ?>" class="btn btn-outline-secondary">
                                    <i class="fas fa-times"></i> Clear Filters
                                </a>
                                <span class="text-muted ms-2">
                                    Showing <?= count($filtered_responses) ?> of <?= count($responses) ?> responses
                                </span>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Responses Table -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-list-alt"></i> Survey Responses
                            <?php if ($filter_role || $filter_region || $filter_date_from || $filter_date_to): ?>
                                <span class="badge bg-warning">Filtered</span>
                            <?php endif; ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($filtered_responses)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Respondent</th>
                                            <th>Role</th>
                                            <th>Region</th>
                                            <th>Response</th>
                                            <th>Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($filtered_responses as $response): ?>
                                            <tr>
                                                <td>
                                                    <strong><?= htmlspecialchars($response['full_name']) ?></strong>
                                                    <br>
                                                    <small class="text-muted"><?= htmlspecialchars($response['email']) ?></small>
                                                    <?php if ($response['phone']): ?>
                                                        <br>
                                                        <small class="text-muted"><?= htmlspecialchars($response['phone']) ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <span class="badge badge-role"><?= htmlspecialchars(ucfirst($response['role'])) ?></span>
                                                </td>
                                                <td>
                                                    <?php if ($response['region_name']): ?>
                                                        <span class="badge badge-region"><?= htmlspecialchars($response['region_name']) ?></span>
                                                    <?php else: ?>
                                                        <span class="text-muted">N/A</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="response-text" title="<?= htmlspecialchars($response['response_text']) ?>">
                                                        <?= htmlspecialchars($response['response_text']) ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <?= date('M j, Y', strtotime($response['created_at'])) ?>
                                                    <br>
                                                    <small class="text-muted"><?= date('g:i A', strtotime($response['created_at'])) ?></small>
                                                </td>
                                                <td>
                                                    <button class="btn btn-sm btn-outline-primary view-response"
                                                            data-response-id="<?= $response['id'] ?>"
                                                            data-respondent-name="<?= htmlspecialchars($response['full_name']) ?>"
                                                            data-respondent-role="<?= htmlspecialchars($response['role']) ?>"
                                                            data-respondent-region="<?= htmlspecialchars($response['region_name'] ?? 'N/A') ?>"
                                                            data-respondent-email="<?= htmlspecialchars($response['email']) ?>"
                                                            data-respondent-phone="<?= htmlspecialchars($response['phone'] ?? 'N/A') ?>"
                                                            data-response-text="<?= htmlspecialchars($response['response_text']) ?>"
                                                            data-response-date="<?= date('M j, Y g:i A', strtotime($response['created_at'])) ?>">
                                                        <i class="fas fa-eye"></i> View
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="text-center text-muted py-4">
                                <i class="fas fa-comment-slash fa-3x mb-3"></i>
                                <p>No responses found.</p>
                                <?php if ($filter_role || $filter_region || $filter_date_from || $filter_date_to): ?>
                                    <p class="small">Try adjusting your filters to see more results.</p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- View Response Modal -->
    <div class="modal fade" id="viewResponseModal" tabindex="-1" aria-labelledby="viewResponseModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewResponseModalLabel">Response Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><strong>Respondent Name</strong></label>
                            <p id="modal_respondent_name" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><strong>Role</strong></label>
                            <p id="modal_respondent_role" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><strong>Region</strong></label>
                            <p id="modal_respondent_region" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><strong>Response Date</strong></label>
                            <p id="modal_response_date" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><strong>Email</strong></label>
                            <p id="modal_respondent_email" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><strong>Phone</strong></label>
                            <p id="modal_respondent_phone" class="form-control-plaintext"></p>
                        </div>
                        <div class="col-12">
                            <label class="form-label"><strong>Response Text</strong></label>
                            <div class="response-detail">
                                <p id="modal_response_text" class="mb-0"></p>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Handle view response button clicks
            const viewResponseButtons = document.querySelectorAll('.view-response');
            viewResponseButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const respondentName = this.getAttribute('data-respondent-name');
                    const respondentRole = this.getAttribute('data-respondent-role');
                    const respondentRegion = this.getAttribute('data-respondent-region');
                    const respondentEmail = this.getAttribute('data-respondent-email');
                    const respondentPhone = this.getAttribute('data-respondent-phone');
                    const responseText = this.getAttribute('data-response-text');
                    const responseDate = this.getAttribute('data-response-date');
                    
                    document.getElementById('modal_respondent_name').textContent = respondentName;
                    document.getElementById('modal_respondent_role').textContent = respondentRole;
                    document.getElementById('modal_respondent_region').textContent = respondentRegion;
                    document.getElementById('modal_respondent_email').textContent = respondentEmail;
                    document.getElementById('modal_respondent_phone').textContent = respondentPhone;
                    document.getElementById('modal_response_text').textContent = responseText;
                    document.getElementById('modal_response_date').textContent = responseDate;
                    
                    const viewModal = new bootstrap.Modal(document.getElementById('viewResponseModal'));
                    viewModal.show();
                });
            });

            // Initialize charts if we have data
            <?php if (!empty($role_distribution)): ?>
            initializeRoleDistributionChart();
            <?php endif; ?>

            <?php if (!empty($region_distribution)): ?>
            initializeRegionDistributionChart();
            <?php endif; ?>
        });

        function initializeRoleDistributionChart() {
            const ctx = document.getElementById('roleDistributionChart').getContext('2d');
            
            const roleData = <?= json_encode($role_distribution) ?>;
            const labels = roleData.map(r => r.role.charAt(0).toUpperCase() + r.role.slice(1));
            const counts = roleData.map(r => parseInt(r.count));
            
            new Chart(ctx, {
                type: 'doughnut',
                data: {
                    labels: labels,
                    datasets: [{
                        data: counts,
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
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    const label = context.label || '';
                                    const value = context.parsed;
                                    const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                    const percentage = Math.round((value / total) * 100);
                                    return `${label}: ${value} (${percentage}%)`;
                                }
                            }
                        }
                    }
                }
            });
        }

        function initializeRegionDistributionChart() {
            const ctx = document.getElementById('regionDistributionChart').getContext('2d');
            
            const regionData = <?= json_encode($region_distribution) ?>;
            const labels = regionData.map(r => r.region_name);
            const counts = regionData.map(r => parseInt(r.count));
            
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Responses',
                        data: counts,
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

        // Auto-expand response text on hover
        const responseTexts = document.querySelectorAll('.response-text');
        responseTexts.forEach(text => {
            text.addEventListener('mouseenter', function() {
                this.style.whiteSpace = 'normal';
                this.style.overflow = 'visible';
            });
            
            text.addEventListener('mouseleave', function() {
                this.style.whiteSpace = 'nowrap';
                this.style.overflow = 'hidden';
                this.style.textOverflow = 'ellipsis';
            });
        });
    </script>
</body>
</html>