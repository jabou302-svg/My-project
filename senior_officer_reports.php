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
$region_filter = isset($_GET['region']) ? $_GET['region'] : '';
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';
$report_type = isset($_GET['report_type']) ? $_GET['report_type'] : 'overview';

// Get all regions for filter dropdown
$regions_sql = "SELECT * FROM regions ORDER BY name";
$regions_stmt = $pdo->prepare($regions_sql);
$regions_stmt->execute();
$regions = $regions_stmt->fetchAll();

// Build base SQL for reports
$where_conditions = [];
$params = [];

// Region filter
if (!empty($region_filter)) {
    $where_conditions[] = "cr.region_id = ?";
    $params[] = $region_filter;
}

// Date filter
if (!empty($date_from)) {
    $where_conditions[] = "DATE(cr.report_date) >= ?";
    $params[] = $date_from;
}
if (!empty($date_to)) {
    $where_conditions[] = "DATE(cr.report_date) <= ?";
    $params[] = $date_to;
}

$where_clause = '';
if (!empty($where_conditions)) {
    $where_clause = "WHERE " . implode(" AND ", $where_conditions);
}

// Get overview statistics
$overview_sql = "
    SELECT 
        COUNT(*) as total_reports,
        SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) as solved_cases,
        SUM(CASE WHEN cr.status = 'Under Investigation' THEN 1 ELSE 0 END) as under_investigation,
        SUM(CASE WHEN cr.status = 'Closed' THEN 1 ELSE 0 END) as closed_cases,
        SUM(CASE WHEN cr.status = 'Dismissed' THEN 1 ELSE 0 END) as dismissed_cases,
        COUNT(DISTINCT cr.created_by) as reporting_officers,
        AVG(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) * 100 as clearance_rate
    FROM crime_reports cr
    $where_clause
";

$overview_stmt = $pdo->prepare($overview_sql);
$overview_stmt->execute($params);
$overview_stats = $overview_stmt->fetch();

// Get crime type statistics
$crime_types_sql = "
    SELECT 
        crime_type,
        COUNT(*) as count,
        ROUND((COUNT(*) * 100.0 / (SELECT COUNT(*) FROM crime_reports cr $where_clause)), 1) as percentage
    FROM crime_reports cr
    $where_clause
    GROUP BY crime_type
    ORDER BY count DESC
    LIMIT 10
";

$crime_types_stmt = $pdo->prepare($crime_types_sql);
$crime_types_stmt->execute($params);
$crime_types = $crime_types_stmt->fetchAll();

// Get regional statistics
$regional_sql = "
    SELECT 
        r.name as region_name,
        COUNT(cr.id) as report_count,
        SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) as solved_count,
        ROUND((SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) * 100.0 / COUNT(cr.id)), 1) as clearance_rate
    FROM regions r
    LEFT JOIN crime_reports cr ON r.id = cr.region_id
    GROUP BY r.id, r.name
    ORDER BY report_count DESC
";

$regional_stmt = $pdo->prepare($regional_sql);
$regional_stmt->execute();
$regional_stats = $regional_stmt->fetchAll();

// Get monthly trend data
$monthly_trend_sql = "
    SELECT 
        DATE_FORMAT(report_date, '%Y-%m') as month,
        COUNT(*) as report_count,
        SUM(CASE WHEN status = 'Solved' THEN 1 ELSE 0 END) as solved_count
    FROM crime_reports
    WHERE report_date >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
    GROUP BY DATE_FORMAT(report_date, '%Y-%m')
    ORDER BY month DESC
    LIMIT 12
";

$monthly_trend_stmt = $pdo->prepare($monthly_trend_sql);
$monthly_trend_stmt->execute();
$monthly_trends = $monthly_trend_stmt->fetchAll();

// Get officer performance
$officer_performance_sql = "
    SELECT 
        u.full_name,
        u.police_station,
        COUNT(cr.id) as total_reports,
        SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) as solved_reports,
        ROUND((SUM(CASE WHEN cr.status = 'Solved' THEN 1 ELSE 0 END) * 100.0 / COUNT(cr.id)), 1) as clearance_rate
    FROM users u
    JOIN crime_reports cr ON u.id = cr.created_by
    WHERE u.role = 'officer' AND u.is_active = 1
    GROUP BY u.id, u.full_name, u.police_station
    HAVING total_reports >= 1
    ORDER BY clearance_rate DESC, total_reports DESC
    LIMIT 10
";

$officer_performance_stmt = $pdo->prepare($officer_performance_sql);
$officer_performance_stmt->execute();
$officer_performance = $officer_performance_stmt->fetchAll();

// Handle report generation
if (isset($_GET['generate_report'])) {
    $report_format = $_GET['format'] ?? 'pdf';
    $report_type = $_GET['report_type'] ?? 'overview';
    
    // Log the report generation
    $log_sql = "INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)";
    $log_stmt = $pdo->prepare($log_sql);
    $log_details = "Generated $report_type report in $report_format format" . 
                   ($region_filter ? " for region $region_filter" : "") .
                   ($date_from ? " from $date_from" : "") .
                   ($date_to ? " to $date_to" : "");
    $log_stmt->execute([$user_id, 'Report generated', $log_details]);
    
    // For now, just show a success message - actual file generation would be implemented here
    $report_message = "Report generated successfully! Format: " . strtoupper($report_format);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics Reports - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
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
            background: #f8f9fa;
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
        .stat-card {
            text-align: center;
            padding: 1.5rem;
            border-radius: 0.5rem;
            background: white;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
            margin-bottom: 1.5rem;
            transition: transform 0.2s ease-in-out;
        }
        .stat-card:hover {
            transform: translateY(-2px);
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
        .chart-container {
            background: white;
            border-radius: 0.5rem;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
        }
        .filter-section {
            background: white;
            border-radius: 0.5rem;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 0.125rem 0.25rem rgba(0,0,0,0.075);
        }
        .nav-tabs .nav-link.active {
            background: #007bff;
            color: white;
            border-color: #007bff;
        }
        .table-responsive {
            border-radius: 0.5rem;
            overflow: hidden;
        }
        .progress {
            height: 8px;
        }
        .report-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 2rem 0;
            margin-bottom: 2rem;
            border-radius: 0.5rem;
        }
    </style>
</head>
<body>
    <div class="d-flex flex-column flex-lg-row">
        <?php include 'senior_officer_sidebar.php'; ?>

        <div class="main-content flex-grow-1">
            <div class="container-fluid">
                <!-- Page Header -->
                <div class="report-header">
                    <div class="row">
                        <div class="col-lg-8 mx-auto text-center">
                            <h1 class="display-5 mb-3">
                                <i class="fas fa-chart-bar"></i> Analytics & Reports
                            </h1>
                            <p class="lead mb-0">Comprehensive crime statistics and analytical reports</p>
                        </div>
                    </div>
                </div>

                <!-- Report Generation Section -->
                <div class="filter-section">
                    <div class="row">
                        <div class="col-md-8">
                            <h5 class="mb-3">
                                <i class="fas fa-filter"></i> Filter Reports
                            </h5>
                            <form method="GET" action="" class="row g-3">
                                <div class="col-md-3">
                                    <label class="form-label">Region</label>
                                    <select name="region" class="form-select">
                                        <option value="">All Regions</option>
                                        <?php foreach ($regions as $region): ?>
                                            <option value="<?= $region['id'] ?>" <?= $region_filter == $region['id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($region['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Date From</label>
                                    <input type="date" name="date_from" class="form-control" value="<?= $date_from ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Date To</label>
                                    <input type="date" name="date_to" class="form-control" value="<?= $date_to ?>">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Report Type</label>
                                    <select name="report_type" class="form-select">
                                        <option value="overview" <?= $report_type == 'overview' ? 'selected' : '' ?>>Overview</option>
                                        <option value="regional" <?= $report_type == 'regional' ? 'selected' : '' ?>>Regional</option>
                                        <option value="detailed" <?= $report_type == 'detailed' ? 'selected' : '' ?>>Detailed</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-search"></i> Apply Filters
                                    </button>
                                    <a href="senior_officer_reports.php" class="btn btn-outline-secondary">
                                        <i class="fas fa-refresh"></i> Clear Filters
                                    </a>
                                </div>
                            </form>
                        </div>
                        <div class="col-md-4">
                            <h5 class="mb-3">
                                <i class="fas fa-download"></i> Generate Report
                            </h5>
                            <form method="GET" action="" class="row g-3">
                                <input type="hidden" name="region" value="<?= $region_filter ?>">
                                <input type="hidden" name="date_from" value="<?= $date_from ?>">
                                <input type="hidden" name="date_to" value="<?= $date_to ?>">
                                <input type="hidden" name="report_type" value="<?= $report_type ?>">
                                
                                <div class="col-md-6">
                                    <select name="format" class="form-select">
                                        <option value="pdf">PDF Format</option>
                                        <option value="excel">Excel Format</option>
                                        <option value="csv">CSV Format</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <button type="submit" name="generate_report" class="btn btn-success w-100">
                                        <i class="fas fa-file-export"></i> Export Report
                                    </button>
                                </div>
                            </form>
                            <?php if (isset($report_message)): ?>
                                <div class="alert alert-success mt-3" role="alert">
                                    <i class="fas fa-check-circle"></i> <?= $report_message ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Overview Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-primary"><?= $overview_stats['total_reports'] ?></div>
                            <div class="stat-label">Total Crime Reports</div>
                            <i class="fas fa-clipboard-list fa-2x text-primary opacity-25"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-success"><?= $overview_stats['solved_cases'] ?></div>
                            <div class="stat-label">Solved Cases</div>
                            <i class="fas fa-check-circle fa-2x text-success opacity-25"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-warning"><?= $overview_stats['under_investigation'] ?></div>
                            <div class="stat-label">Under Investigation</div>
                            <i class="fas fa-search fa-2x text-warning opacity-25"></i>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="stat-card">
                            <div class="stat-number text-info"><?= round($overview_stats['clearance_rate'], 1) ?>%</div>
                            <div class="stat-label">Clearance Rate</div>
                            <i class="fas fa-chart-line fa-2x text-info opacity-25"></i>
                        </div>
                    </div>
                </div>

                <!-- Charts and Detailed Statistics -->
                <div class="row">
                    <!-- Crime Types Chart -->
                    <div class="col-lg-6 mb-4">
                        <div class="chart-container">
                            <h5 class="mb-3">
                                <i class="fas fa-chart-pie text-primary"></i> Crime Types Distribution
                            </h5>
                            <canvas id="crimeTypesChart" height="250"></canvas>
                        </div>
                    </div>

                    <!-- Monthly Trends Chart -->
                    <div class="col-lg-6 mb-4">
                        <div class="chart-container">
                            <h5 class="mb-3">
                                <i class="fas fa-chart-line text-success"></i> Monthly Crime Trends
                            </h5>
                            <canvas id="monthlyTrendsChart" height="250"></canvas>
                        </div>
                    </div>
                </div>

                <!-- Regional Statistics -->
                <div class="row">
                    <div class="col-lg-6 mb-4">
                        <div class="chart-container">
                            <h5 class="mb-3">
                                <i class="fas fa-map-marked-alt text-warning"></i> Regional Crime Statistics
                            </h5>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Region</th>
                                            <th>Total Reports</th>
                                            <th>Solved</th>
                                            <th>Clearance Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($regional_stats as $region): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($region['region_name']) ?></td>
                                                <td><?= $region['report_count'] ?></td>
                                                <td><?= $region['solved_count'] ?></td>
                                                <td>
                                                    <div class="d-flex align-items-center">
                                                        <div class="progress flex-grow-1 me-2" style="height: 6px;">
                                                            <div class="progress-bar bg-success" 
                                                                 style="width: <?= $region['clearance_rate'] ?>%"></div>
                                                        </div>
                                                        <span><?= $region['clearance_rate'] ?>%</span>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Officer Performance -->
                    <div class="col-lg-6 mb-4">
                        <div class="chart-container">
                            <h5 class="mb-3">
                                <i class="fas fa-user-shield text-info"></i> Top Performing Officers
                            </h5>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Officer</th>
                                            <th>Station</th>
                                            <th>Total Reports</th>
                                            <th>Solved</th>
                                            <th>Clearance Rate</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($officer_performance as $officer): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($officer['full_name']) ?></td>
                                                <td><?= htmlspecialchars($officer['police_station'] ?? 'N/A') ?></td>
                                                <td><?= $officer['total_reports'] ?></td>
                                                <td><?= $officer['solved_reports'] ?></td>
                                                <td>
                                                    <span class="badge bg-<?= 
                                                        $officer['clearance_rate'] >= 80 ? 'success' : 
                                                        ($officer['clearance_rate'] >= 60 ? 'warning' : 'danger')
                                                    ?>">
                                                        <?= $officer['clearance_rate'] ?>%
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

                <!-- Detailed Crime Types Table -->
                <div class="row">
                    <div class="col-12">
                        <div class="chart-container">
                            <h5 class="mb-3">
                                <i class="fas fa-list-alt text-danger"></i> Crime Types Breakdown
                            </h5>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Crime Type</th>
                                            <th>Number of Cases</th>
                                            <th>Percentage</th>
                                            <th>Progress</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($crime_types as $crime): ?>
                                            <tr>
                                                <td><?= htmlspecialchars($crime['crime_type']) ?></td>
                                                <td><?= $crime['count'] ?></td>
                                                <td><?= $crime['percentage'] ?>%</td>
                                                <td>
                                                    <div class="progress" style="height: 8px;">
                                                        <div class="progress-bar bg-primary" 
                                                             style="width: <?= $crime['percentage'] ?>%"></div>
                                                    </div>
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

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Crime Types Chart
        const crimeTypesCtx = document.getElementById('crimeTypesChart').getContext('2d');
        const crimeTypesChart = new Chart(crimeTypesCtx, {
            type: 'doughnut',
            data: {
                labels: [
                    <?php foreach ($crime_types as $crime): ?>
                        '<?= addslashes($crime['crime_type']) ?>',
                    <?php endforeach; ?>
                ],
                datasets: [{
                    data: [
                        <?php foreach ($crime_types as $crime): ?>
                            <?= $crime['count'] ?>,
                        <?php endforeach; ?>
                    ],
                    backgroundColor: [
                        '#FF6384', '#36A2EB', '#FFCE56', '#4BC0C0', '#9966FF',
                        '#FF9F40', '#FF6384', '#C9CBCF', '#4BC0C0', '#FF6384'
                    ]
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: {
                        position: 'right',
                    },
                    title: {
                        display: true,
                        text: 'Crime Types Distribution'
                    }
                }
            }
        });

        // Monthly Trends Chart
        const monthlyTrendsCtx = document.getElementById('monthlyTrendsChart').getContext('2d');
        const monthlyTrendsChart = new Chart(monthlyTrendsCtx, {
            type: 'line',
            data: {
                labels: [
                    <?php foreach (array_reverse($monthly_trends) as $trend): ?>
                        '<?= date('M Y', strtotime($trend['month'] . '-01')) ?>',
                    <?php endforeach; ?>
                ],
                datasets: [{
                    label: 'Total Reports',
                    data: [
                        <?php foreach (array_reverse($monthly_trends) as $trend): ?>
                            <?= $trend['report_count'] ?>,
                        <?php endforeach; ?>
                    ],
                    borderColor: '#36A2EB',
                    backgroundColor: 'rgba(54, 162, 235, 0.1)',
                    tension: 0.4,
                    fill: true
                }, {
                    label: 'Solved Cases',
                    data: [
                        <?php foreach (array_reverse($monthly_trends) as $trend): ?>
                            <?= $trend['solved_count'] ?>,
                        <?php endforeach; ?>
                    ],
                    borderColor: '#4BC0C0',
                    backgroundColor: 'rgba(75, 192, 192, 0.1)',
                    tension: 0.4,
                    fill: true
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    title: {
                        display: true,
                        text: 'Monthly Crime Trends'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });

        // Auto-refresh data every 5 minutes
        setInterval(() => {
            window.location.reload();
        }, 300000);

        // Print functionality
        function printReport() {
            window.print();
        }

        // Add print button event listener
        document.addEventListener('DOMContentLoaded', function() {
            const printBtn = document.createElement('button');
            printBtn.className = 'btn btn-outline-primary';
            printBtn.innerHTML = '<i class="fas fa-print"></i> Print Report';
            printBtn.onclick = printReport;
            
            const filterSection = document.querySelector('.filter-section .col-md-4');
            filterSection.appendChild(printBtn);
        });
    </script>
</body>
</html>