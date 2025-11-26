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

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['create_survey'])) {
        $title = $_POST['title'];
        $description = $_POST['description'];
        $target_users = $_POST['target_users'];
        $status = $_POST['status'];
        $questions = $_POST['questions'] ?? [];
        
        try {
            $pdo->beginTransaction();
            
            // Insert survey
            $survey_sql = "INSERT INTO surveys (title, description, created_by, target_users, status, created_at) 
                          VALUES (?, ?, ?, ?, ?, NOW())";
            $survey_stmt = $pdo->prepare($survey_sql);
            $survey_stmt->execute([$title, $description, $user_id, $target_users, $status]);
            $survey_id = $pdo->lastInsertId();
            
            // Store questions in session for demonstration (in real implementation, you'd store in database)
            $_SESSION['survey_questions'][$survey_id] = $questions;
            
            $pdo->commit();
            
            $_SESSION['success_message'] = "Survey created successfully with " . count($questions) . " questions!";
            
            // Log the activity
            logActivity($pdo, $user_id, 'Survey created', "Created survey: $title with " . count($questions) . " questions (Target: $target_users)");
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['error_message'] = "Failed to create survey: " . $e->getMessage();
        }
        
        header('Location: senior_officer_survey.php');
        exit();
    }
    
    if (isset($_POST['update_survey_status'])) {
        $survey_id = $_POST['survey_id'];
        $status = $_POST['status'];
        
        $sql = "UPDATE surveys SET status = ?, updated_at = NOW() WHERE id = ? AND created_by = ?";
        $stmt = $pdo->prepare($sql);
        
        if ($stmt->execute([$status, $survey_id, $user_id])) {
            $_SESSION['success_message'] = "Survey status updated successfully!";
            
            // Log the activity
            logActivity($pdo, $user_id, 'Survey status updated', "Updated survey #$survey_id status to $status");
        } else {
            $_SESSION['error_message'] = "Failed to update survey status.";
        }
        
        header('Location: senior_officer_survey.php');
        exit();
    }
    
    if (isset($_POST['delete_survey'])) {
        $survey_id = $_POST['survey_id'];
        
        try {
            $pdo->beginTransaction();
            
            // Delete survey responses first
            $delete_responses_sql = "DELETE FROM survey_responses WHERE survey_id = ?";
            $delete_responses_stmt = $pdo->prepare($delete_responses_sql);
            $delete_responses_stmt->execute([$survey_id]);
            
            // Delete survey
            $delete_survey_sql = "DELETE FROM surveys WHERE id = ? AND created_by = ?";
            $delete_survey_stmt = $pdo->prepare($delete_survey_sql);
            $delete_survey_stmt->execute([$survey_id, $user_id]);
            
            // Remove questions from session
            if (isset($_SESSION['survey_questions'][$survey_id])) {
                unset($_SESSION['survey_questions'][$survey_id]);
            }
            
            $pdo->commit();
            
            $_SESSION['success_message'] = "Survey deleted successfully!";
            
            // Log the activity
            logActivity($pdo, $user_id, 'Survey deleted', "Deleted survey #$survey_id");
            
        } catch (Exception $e) {
            $pdo->rollBack();
            $_SESSION['error_message'] = "Failed to delete survey: " . $e->getMessage();
        }
        
        header('Location: senior_officer_survey.php');
        exit();
    }
    
    if (isset($_POST['export_survey_data'])) {
        $survey_id = $_POST['survey_id'];
        
        // Export survey data as CSV
        exportSurveyData($pdo, $survey_id, $user_id);
        exit();
    }
}

// Get user's created surveys
$surveys_sql = "SELECT s.*, 
                COUNT(sr.id) as response_count,
                u.full_name as created_by_name
                FROM surveys s 
                LEFT JOIN survey_responses sr ON s.id = sr.survey_id 
                LEFT JOIN users u ON s.created_by = u.id
                WHERE s.created_by = ? 
                GROUP BY s.id 
                ORDER BY s.created_at DESC";
$surveys_stmt = $pdo->prepare($surveys_sql);
$surveys_stmt->execute([$user_id]);
$user_surveys = $surveys_stmt->fetchAll();

// Get survey statistics
$stats_sql = "SELECT 
    COUNT(*) as total_surveys,
    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_surveys,
    SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) as inactive_surveys,
    SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_surveys,
    (SELECT COUNT(DISTINCT survey_id) FROM survey_responses sr 
     JOIN surveys s ON sr.survey_id = s.id WHERE s.created_by = ?) as surveys_with_responses
    FROM surveys 
    WHERE created_by = ?";
$stats_stmt = $pdo->prepare($stats_sql);
$stats_stmt->execute([$user_id, $user_id]);
$survey_stats = $stats_stmt->fetch();

// Get total responses count
$total_responses_sql = "SELECT COUNT(*) as total_responses 
                       FROM survey_responses sr 
                       JOIN surveys s ON sr.survey_id = s.id 
                       WHERE s.created_by = ?";
$total_responses_stmt = $pdo->prepare($total_responses_sql);
$total_responses_stmt->execute([$user_id]);
$total_responses = $total_responses_stmt->fetchColumn();

// Get survey responses for analysis
$responses_analysis_sql = "SELECT s.id as survey_id, s.title, 
                          COUNT(sr.id) as response_count,
                          s.target_users,
                          s.status,
                          s.created_at
                          FROM surveys s 
                          LEFT JOIN survey_responses sr ON s.id = sr.survey_id 
                          WHERE s.created_by = ?
                          GROUP BY s.id 
                          ORDER BY s.created_at DESC 
                          LIMIT 5";
$responses_analysis_stmt = $pdo->prepare($responses_analysis_sql);
$responses_analysis_stmt->execute([$user_id]);
$recent_surveys = $responses_analysis_stmt->fetchAll();

// Get response examples for display
$response_examples_sql = "SELECT sr.*, u.full_name as respondent_name, s.title as survey_title
                         FROM survey_responses sr
                         JOIN surveys s ON sr.survey_id = s.id
                         JOIN users u ON sr.respondent_id = u.id
                         WHERE s.created_by = ?
                         ORDER BY sr.created_at DESC
                         LIMIT 5";
$response_examples_stmt = $pdo->prepare($response_examples_sql);
$response_examples_stmt->execute([$user_id]);
$recent_responses = $response_examples_stmt->fetchAll();

// Calculate percentages for statistics
$total_surveys = $survey_stats['total_surveys'] ?? 0;
$active_percentage = $total_surveys > 0 ? round(($survey_stats['active_surveys'] / $total_surveys) * 100, 1) : 0;
$response_percentage = $total_surveys > 0 ? round(($survey_stats['surveys_with_responses'] / $total_surveys) * 100, 1) : 0;

// Function to export survey data
function exportSurveyData($pdo, $survey_id, $user_id) {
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
    
    // Get survey responses
    $responses_sql = "SELECT sr.*, u.full_name as respondent_name, u.role as respondent_role
                     FROM survey_responses sr
                     JOIN users u ON sr.respondent_id = u.id
                     WHERE sr.survey_id = ?
                     ORDER BY sr.created_at DESC";
    $responses_stmt = $pdo->prepare($responses_sql);
    $responses_stmt->execute([$survey_id]);
    $responses = $responses_stmt->fetchAll();
    
    // Set headers for CSV download
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="survey_' . $survey_id . '_responses.csv"');
    
    $output = fopen('php://output', 'w');
    
    // Write CSV headers
    fputcsv($output, ['Survey ID', 'Survey Title', 'Respondent Name', 'Respondent Role', 'Response', 'Response Date']);
    
    // Write data rows
    foreach ($responses as $response) {
        fputcsv($output, [
            $survey_id,
            $survey['title'],
            $response['respondent_name'],
            $response['respondent_role'],
            $response['response_text'],
            $response['created_at']
        ]);
    }
    
    fclose($output);
    
    // Log the activity
    logActivity($pdo, $user_id, 'Survey data exported', "Exported data for survey #$survey_id");
    exit();
}

// Function to get survey questions from session
function getSurveyQuestions($survey_id) {
    return $_SESSION['survey_questions'][$survey_id] ?? [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Survey Management - Crime Management System</title>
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
        .survey-status-active { background-color: #d1ecf1; border-left: 4px solid #0dcaf0; }
        .survey-status-inactive { background-color: #f8d7da; border-left: 4px solid #dc3545; }
        .survey-status-draft { background-color: #fff3cd; border-left: 4px solid #ffc107; }
        .badge-active { background-color: #198754; }
        .badge-inactive { background-color: #6c757d; }
        .badge-draft { background-color: #fd7e14; }
        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }
        .response-count {
            font-size: 1.2rem;
            font-weight: bold;
            color: #0d6efd;
        }
        .response-example {
            border-left: 3px solid #0d6efd;
            padding-left: 1rem;
            margin-bottom: 1rem;
        }
        .question-item {
            border: 1px solid #dee2e6;
            border-radius: 0.375rem;
            padding: 1rem;
            margin-bottom: 1rem;
            background-color: #f8f9fa;
        }
        .question-header {
            display: flex;
            justify-content: between;
            align-items: center;
            margin-bottom: 0.5rem;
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
                <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
                    <h1 class="h2">Survey Management</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button class="btn btn-primary btn-responsive" data-bs-toggle="modal" data-bs-target="#createSurveyModal">
                            <i class="fas fa-plus-circle"></i> Create New Survey
                        </button>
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

                <!-- Survey Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-primary"><?= $survey_stats['total_surveys'] ?? 0 ?></div>
                            <div class="stat-label">Total Surveys</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-success"><?= $survey_stats['active_surveys'] ?? 0 ?></div>
                            <div class="stat-label">Active Surveys</div>
                            <small class="text-muted"><?= $active_percentage ?>% of total</small>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-info"><?= $total_responses ?></div>
                            <div class="stat-label">Total Responses</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-warning"><?= $survey_stats['surveys_with_responses'] ?? 0 ?></div>
                            <div class="stat-label">Surveys with Responses</div>
                            <small class="text-muted"><?= $response_percentage ?>% of total</small>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Recent Surveys with Responses -->
                    <div class="col-lg-8 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-chart-bar"></i> Recent Surveys & Responses
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($recent_surveys)): ?>
                                    <div class="chart-container">
                                        <canvas id="surveyResponseChart"></canvas>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center text-muted py-4">
                                        <i class="fas fa-chart-bar fa-3x mb-3"></i>
                                        <p>No survey data available for analysis.</p>
                                        <p class="small">Create surveys and collect responses to see analytics here.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Recent Responses & Quick Actions -->
                    <div class="col-lg-4 mb-4">
                        <!-- Quick Actions -->
                        <div class="card mb-4">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-bolt"></i> Quick Actions
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="d-grid gap-2">
                                    <button class="btn btn-primary btn-lg" data-bs-toggle="modal" data-bs-target="#createSurveyModal">
                                        <i class="fas fa-plus"></i> Create New Survey
                                    </button>
                                    <button class="btn btn-outline-success" onclick="exportAllSurveyData()">
                                        <i class="fas fa-download"></i> Export All Data
                                    </button>
                                    <a href="senior_officer_survey_analytics.php" class="btn btn-outline-warning">
                                        <i class="fas fa-chart-pie"></i> View Analytics
                                    </a>
                                </div>
                            </div>
                        </div>

                        <!-- Recent Responses -->
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-comments"></i> Recent Responses
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($recent_responses)): ?>
                                    <?php foreach ($recent_responses as $response): ?>
                                        <div class="response-example">
                                            <strong><?= htmlspecialchars($response['respondent_name']) ?></strong>
                                            <small class="text-muted">on <?= htmlspecialchars($response['survey_title']) ?></small>
                                            <p class="mb-1 small">"<?= htmlspecialchars($response['response_text'] ?? 'No response text') ?>"</p>
                                            <small class="text-muted"><?= date('M j, g:i A', strtotime($response['created_at'])) ?></small>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="text-center text-muted py-3">
                                        <i class="fas fa-comment-slash fa-2x mb-2"></i>
                                        <p>No responses yet</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Surveys Table -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-list-alt"></i> My Surveys
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($user_surveys)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Title</th>
                                            <th>Description</th>
                                            <th>Target Users</th>
                                            <th>Status</th>
                                            <th>Responses</th>
                                            <th>Created Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($user_surveys as $survey): 
                                            $questions = getSurveyQuestions($survey['id']);
                                            $question_count = count($questions);
                                        ?>
                                            <tr class="survey-status-<?= $survey['status'] ?>">
                                                <td>
                                                    <strong><?= htmlspecialchars($survey['title']) ?></strong>
                                                    <?php if ($survey['status'] === 'active'): ?>
                                                        <span class="badge bg-success ms-1">Live</span>
                                                    <?php endif; ?>
                                                    <?php if ($question_count > 0): ?>
                                                        <br><small class="text-muted"><?= $question_count ?> question(s)</small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($survey['description'] ?? 'No description') ?></td>
                                                <td>
                                                    <span class="badge bg-secondary">
                                                        <?= htmlspecialchars(ucfirst($survey['target_users'])) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge badge-<?= $survey['status'] ?>">
                                                        <?= htmlspecialchars(ucfirst($survey['status'])) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="response-count"><?= $survey['response_count'] ?></span>
                                                    <small class="text-muted">responses</small>
                                                </td>
                                                <td><?= date('M j, Y', strtotime($survey['created_at'])) ?></td>
                                                <td>
                                                    <div class="btn-group btn-group-sm">
                                                        <button class="btn btn-outline-primary view-survey" 
                                                                data-bs-toggle="modal" 
                                                                data-bs-target="#viewSurveyModal"
                                                                data-survey-id="<?= $survey['id'] ?>"
                                                                data-title="<?= htmlspecialchars($survey['title']) ?>"
                                                                data-description="<?= htmlspecialchars($survey['description'] ?? '') ?>"
                                                                data-target-users="<?= htmlspecialchars($survey['target_users']) ?>"
                                                                data-status="<?= htmlspecialchars($survey['status']) ?>"
                                                                data-response-count="<?= $survey['response_count'] ?>"
                                                                data-created-at="<?= date('M j, Y g:i A', strtotime($survey['created_at'])) ?>"
                                                                data-questions='<?= json_encode($questions) ?>'>
                                                            <i class="fas fa-eye"></i>
                                                        </button>
                                                        <form method="POST" action="senior_officer_survey_responses.php" style="display: inline;">
                                                            <input type="hidden" name="survey_id" value="<?= $survey['id'] ?>">
                                                            <input type="hidden" name="survey_title" value="<?= htmlspecialchars($survey['title']) ?>">
                                                            <button type="submit" class="btn btn-outline-success">
                                                                <i class="fas fa-chart-bar"></i>
                                                            </button>
                                                        </form>
                                                        <form method="POST" action="" style="display: inline;">
                                                            <input type="hidden" name="survey_id" value="<?= $survey['id'] ?>">
                                                            <button type="submit" name="export_survey_data" class="btn btn-outline-info" title="Export Data">
                                                                <i class="fas fa-download"></i>
                                                            </button>
                                                        </form>
                                                        <button class="btn btn-outline-danger delete-survey"
                                                                data-survey-id="<?= $survey['id'] ?>"
                                                                data-title="<?= htmlspecialchars($survey['title']) ?>">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="text-center text-muted py-4">
                                <i class="fas fa-clipboard-list fa-3x mb-3"></i>
                                <p>No surveys found.</p>
                                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createSurveyModal">
                                    Create Your First Survey
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Create Survey Modal -->
    <div class="modal fade" id="createSurveyModal" tabindex="-1" aria-labelledby="createSurveyModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" action="" id="createSurveyForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="createSurveyModalLabel">Create New Survey</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <label for="title" class="form-label">Survey Title *</label>
                                <input type="text" class="form-control" id="title" name="title" required 
                                       placeholder="Enter survey title">
                            </div>
                            <div class="col-12">
                                <label for="description" class="form-label">Description *</label>
                                <textarea class="form-control" id="description" name="description" rows="3" required 
                                          placeholder="Describe the purpose and content of this survey"></textarea>
                            </div>
                            <div class="col-md-6">
                                <label for="target_users" class="form-label">Target Users *</label>
                                <select class="form-select" id="target_users" name="target_users" required>
                                    <option value="">Select Target Users</option>
                                    <option value="all">All Users</option>
                                    <option value="officers">Officers Only</option>
                                    <option value="senior_officers">Senior Officers Only</option>
                                    <option value="admins">Admins Only</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="status" class="form-label">Status *</label>
                                <select class="form-select" id="status" name="status" required>
                                    <option value="draft">Draft</option>
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>
                            
                            <!-- Questions Section -->
                            <div class="col-12">
                                <hr>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <h6 class="mb-0">Survey Questions</h6>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="addQuestion()">
                                        <i class="fas fa-plus"></i> Add Question
                                    </button>
                                </div>
                                <div id="questions-container">
                                    <!-- Questions will be added here dynamically -->
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="create_survey" class="btn btn-primary">
                            <i class="fas fa-save"></i> Create Survey
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Survey Modal -->
    <div class="modal fade" id="viewSurveyModal" tabindex="-1" aria-labelledby="viewSurveyModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewSurveyModalLabel">Survey Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST" action="" id="surveyStatusForm">
                        <input type="hidden" name="survey_id" id="view_survey_id">
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label">Title</label>
                                <input type="text" class="form-control" id="view_title" readonly>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Responses</label>
                                <input type="text" class="form-control" id="view_response_count" readonly>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Description</label>
                                <textarea class="form-control" id="view_description" rows="3" readonly></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Target Users</label>
                                <input type="text" class="form-control" id="view_target_users" readonly>
                            </div>
                            <div class="col-md-6">
                                <label for="view_status" class="form-label">Status</label>
                                <select class="form-select" id="view_status" name="status">
                                    <option value="draft">Draft</option>
                                    <option value="active">Active</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Created Date</label>
                                <input type="text" class="form-control" id="view_created_at" readonly>
                            </div>
                            <div class="col-12" id="view_questions_section">
                                <label class="form-label">Questions</label>
                                <div id="view_questions_container">
                                    <!-- Questions will be displayed here -->
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" form="surveyStatusForm" name="update_survey_status" class="btn btn-primary">
                        <i class="fas fa-save"></i> Update Status
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Delete Survey Confirmation Modal -->
    <div class="modal fade" id="deleteSurveyModal" tabindex="-1" aria-labelledby="deleteSurveyModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form method="POST" action="" id="deleteSurveyForm">
                    <input type="hidden" name="survey_id" id="delete_survey_id">
                    <div class="modal-header">
                        <h5 class="modal-title" id="deleteSurveyModalLabel">Confirm Delete</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Are you sure you want to delete the survey "<strong id="delete_survey_title"></strong>"?</p>
                        <p class="text-danger"><strong>Warning:</strong> This action cannot be undone. All responses for this survey will also be deleted.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="delete_survey" class="btn btn-danger">
                            <i class="fas fa-trash"></i> Delete Survey
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        let questionCount = 0;

        document.addEventListener('DOMContentLoaded', function() {
            // Add first question when modal opens
            const createSurveyModal = document.getElementById('createSurveyModal');
            createSurveyModal.addEventListener('show.bs.modal', function() {
                if (questionCount === 0) {
                    addQuestion();
                }
            });

            // Handle view survey button clicks
            const viewSurveyButtons = document.querySelectorAll('.view-survey');
            viewSurveyButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const surveyId = this.getAttribute('data-survey-id');
                    const title = this.getAttribute('data-title');
                    const description = this.getAttribute('data-description');
                    const targetUsers = this.getAttribute('data-target-users');
                    const status = this.getAttribute('data-status');
                    const responseCount = this.getAttribute('data-response-count');
                    const createdAt = this.getAttribute('data-created-at');
                    const questions = JSON.parse(this.getAttribute('data-questions') || '[]');
                    
                    document.getElementById('view_survey_id').value = surveyId;
                    document.getElementById('view_title').value = title;
                    document.getElementById('view_description').value = description;
                    document.getElementById('view_target_users').value = targetUsers.charAt(0).toUpperCase() + targetUsers.slice(1);
                    document.getElementById('view_status').value = status;
                    document.getElementById('view_response_count').value = responseCount + ' responses';
                    document.getElementById('view_created_at').value = createdAt;
                    
                    // Display questions
                    const questionsContainer = document.getElementById('view_questions_container');
                    questionsContainer.innerHTML = '';
                    
                    if (questions.length > 0) {
                        questions.forEach((question, index) => {
                            const questionDiv = document.createElement('div');
                            questionDiv.className = 'question-item';
                            questionDiv.innerHTML = `
                                <div class="question-header">
                                    <strong>Question ${index + 1}</strong>
                                </div>
                                <p class="mb-0">${question.text}</p>
                                <small class="text-muted">Type: ${question.type}</small>
                            `;
                            questionsContainer.appendChild(questionDiv);
                        });
                    } else {
                        questionsContainer.innerHTML = '<p class="text-muted">No questions added to this survey.</p>';
                    }
                });
            });

            // Handle delete survey button clicks
            const deleteSurveyButtons = document.querySelectorAll('.delete-survey');
            deleteSurveyButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const surveyId = this.getAttribute('data-survey-id');
                    const surveyTitle = this.getAttribute('data-title');
                    
                    document.getElementById('delete_survey_id').value = surveyId;
                    document.getElementById('delete_survey_title').textContent = surveyTitle;
                    
                    const deleteModal = new bootstrap.Modal(document.getElementById('deleteSurveyModal'));
                    deleteModal.show();
                });
            });

            // Initialize chart if we have data
            <?php if (!empty($recent_surveys)): ?>
            initializeSurveyChart();
            <?php endif; ?>
        });

        function addQuestion() {
            questionCount++;
            const container = document.getElementById('questions-container');
            
            const questionDiv = document.createElement('div');
            questionDiv.className = 'question-item';
            questionDiv.innerHTML = `
                <div class="question-header">
                    <strong>Question ${questionCount}</strong>
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeQuestion(this)">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div class="mb-2">
                    <label class="form-label">Question Text *</label>
                    <input type="text" class="form-control" name="questions[${questionCount}][text]" required 
                           placeholder="Enter your question">
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <label class="form-label">Question Type *</label>
                        <select class="form-select" name="questions[${questionCount}][type]" required>
                            <option value="text">Text Input</option>
                            <option value="single_choice">Single Choice</option>
                            <option value="multiple_choice">Multiple Choice</option>
                            <option value="rating">Rating Scale (1-5)</option>
                            <option value="yes_no">Yes/No</option>
                        </select>
                    </div>
                </div>
            `;
            
            container.appendChild(questionDiv);
        }

        function removeQuestion(button) {
            if (questionCount > 1) {
                button.closest('.question-item').remove();
                questionCount--;
                // Renumber remaining questions
                const questions = document.querySelectorAll('.question-item');
                questions.forEach((question, index) => {
                    const header = question.querySelector('.question-header strong');
                    header.textContent = `Question ${index + 1}`;
                });
            } else {
                alert('A survey must have at least one question.');
            }
        }

        function initializeSurveyChart() {
            const ctx = document.getElementById('surveyResponseChart').getContext('2d');
            
            const surveyData = <?= json_encode($recent_surveys) ?>;
            const labels = surveyData.map(s => s.title.length > 20 ? s.title.substring(0, 20) + '...' : s.title);
            const responseCounts = surveyData.map(s => parseInt(s.response_count));
            
            new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Number of Responses',
                        data: responseCounts,
                        backgroundColor: [
                            '#0d6efd', '#6610f2', '#6f42c1', '#d63384', '#dc3545'
                        ],
                        borderColor: [
                            '#0a58ca', '#520dc2', '#59359d', '#ab296a', '#b02a37'
                        ],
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
                                text: 'Surveys'
                            }
                        }
                    },
                    plugins: {
                        legend: {
                            display: false
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    return `Responses: ${context.parsed.y}`;
                                }
                            }
                        }
                    }
                }
            });
        }

        function exportAllSurveyData() {
            // Create a form and submit it to export all data
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'senior_officer_survey_export.php';
            
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'export_all_data';
            input.value = '1';
            
            form.appendChild(input);
            document.body.appendChild(form);
            form.submit();
        }

        // Auto-resize textareas
        const textareas = document.querySelectorAll('textarea');
        textareas.forEach(textarea => {
            textarea.addEventListener('input', function() {
                this.style.height = 'auto';
                this.style.height = (this.scrollHeight) + 'px';
            });
        });

        // Clear form when create survey modal is hidden
        const createSurveyModal = document.getElementById('createSurveyModal');
        createSurveyModal.addEventListener('hidden.bs.modal', function() {
            document.getElementById('createSurveyForm').reset();
            document.getElementById('questions-container').innerHTML = '';
            questionCount = 0;
        });
    </script>
</body>
</html>