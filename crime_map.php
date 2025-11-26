<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';
$database = new Database();
$conn = $database->getConnection();

// Fetch all regions for the filter
$regions_query = "SELECT id, name FROM regions ORDER BY name";
$regions_stmt = $conn->prepare($regions_query);
$regions_stmt->execute();
$regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);

// Check if region filter is set
$selected_region = isset($_GET['region_id']) ? $_GET['region_id'] : '';

// Build the base query
$query = "SELECT cr.*, r.name as region_name 
          FROM crime_reports cr 
          LEFT JOIN regions r ON cr.region_id = r.id 
          WHERE cr.latitude IS NOT NULL AND cr.longitude IS NOT NULL";

// Add region filter if selected
if (!empty($selected_region)) {
    $query .= " AND cr.region_id = :region_id";
}

$query .= " ORDER BY cr.created_at DESC";

$stmt = $conn->prepare($query);

// Bind region parameter if selected
if (!empty($selected_region)) {
    $stmt->bindParam(':region_id', $selected_region, PDO::PARAM_INT);
}

$stmt->execute();
$crime_reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get region name for display if a region is selected
$selected_region_name = '';
if (!empty($selected_region)) {
    foreach ($regions as $region) {
        if ($region['id'] == $selected_region) {
            $selected_region_name = $region['name'];
            break;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crime Map - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Leaflet CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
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
            color: #334155;
            margin: 0;
            padding: 0;
            overflow-x: hidden;
        }

        .navbar-custom {
            background: white;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            padding: 15px 0;
            margin-bottom: 0;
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

        #crimeMap {
            height: 75vh;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            transition: all 0.3s ease;
        }

        #crimeMap.fullscreen {
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            width: 100vw !important;
            height: 100vh !important;
            z-index: 9999 !important;
            border-radius: 0 !important;
            margin: 0 !important;
        }

        .crime-marker {
            background: var(--danger);
            border: 3px solid white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }

        .crime-marker-solved {
            background: var(--secondary);
            border: 3px solid white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }

        .crime-marker-closed {
            background: var(--warning);
            border: 3px solid white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }

        .crime-marker-dismissed {
            background: #6b7280;
            border: 3px solid white;
            border-radius: 50%;
            width: 20px;
            height: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }

        .map-container {
            padding: 20px;
        }

        .legend-item {
            display: flex;
            align-items: center;
            margin-bottom: 8px;
        }

        .legend-color {
            width: 20px;
            height: 20px;
            border-radius: 50%;
            margin-right: 10px;
            border: 2px solid white;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .stats-card {
            background: white;
            border-radius: 12px;
            padding: 15px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-bottom: 15px;
        }

        .stats-number {
            font-size: 1.5rem;
            font-weight: 700;
            margin-bottom: 5px;
            color: var(--dark);
        }

        .stats-label {
            color: #64748b;
            font-size: 0.8rem;
            font-weight: 500;
        }

        .region-active {
            border-left: 4px solid var(--primary);
            background-color: #f8f9fa;
        }

        .filter-badge {
            font-size: 0.7rem;
        }

        .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 0.2rem rgba(99, 102, 241, 0.25);
        }

        .full-map-btn {
            position: absolute;
            top: 10px;
            right: 10px;
            z-index: 1000;
            background: white;
            border: none;
            border-radius: 5px;
            padding: 8px 12px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
            font-size: 0.9rem;
            transition: all 0.3s ease;
        }

        .full-map-btn:hover {
            background: #f8f9fa;
            transform: translateY(-1px);
        }

        .map-controls {
            position: absolute;
            top: 10px;
            left: 10px;
            z-index: 1000;
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .map-control-btn {
            background: white;
            border: none;
            border-radius: 5px;
            padding: 8px 12px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
            font-size: 0.9rem;
            transition: all 0.3s ease;
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .map-control-btn:hover {
            background: #f8f9fa;
            transform: translateY(-1px);
        }

        .fullscreen-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            background: rgba(0,0,0,0.8);
            z-index: 9998;
            display: none;
        }

        .fullscreen-header {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            background: white;
            padding: 15px 20px;
            z-index: 10000;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            display: none;
        }

        .refresh-spinner {
            display: none;
            margin-right: 5px;
        }

        .refreshing .refresh-spinner {
            display: inline-block;
        }
    </style>
</head>
<body>
    <!-- Full Screen Header -->
    <div class="fullscreen-header" id="fullscreenHeader">
        <div class="container-fluid d-flex justify-content-between align-items-center">
            <h4 class="mb-0 text-dark">
                <i class="bi bi-map text-primary me-2"></i>
                Crime Map - The Gambia - Full Screen View
            </h4>
            <div class="d-flex align-items-center gap-2">
                <button class="btn btn-sm btn-outline-primary" onclick="exitFullscreen()">
                    <i class="bi bi-fullscreen-exit me-1"></i> Exit Full Screen
                </button>
                <button class="btn btn-sm btn-primary" onclick="refreshMapData()">
                    <i class="bi bi-arrow-clockwise refresh-spinner"></i> Refresh Data
                </button>
            </div>
        </div>
    </div>

    <!-- Full Screen Overlay -->
    <div class="fullscreen-overlay" id="fullscreenOverlay"></div>

    <!-- Navbar -->
    <nav class="navbar navbar-expand-lg navbar-custom">
        <div class="container-fluid">
            <div class="d-flex align-items-center">
                <h4 class="mb-0">
                    <i class="bi bi-map text-primary me-2"></i>
                    Crime Map - The Gambia
                </h4>
            </div>
            <div class="d-flex align-items-center">
                <a href="crime_report.php" class="btn btn-outline-primary me-3">
                    <i class="bi bi-arrow-left me-1"></i> Back to Reports
                </a>
                <div class="user-avatar me-2">
                    <?php echo strtoupper(substr($_SESSION['full_name'], 0, 1)); ?>
                </div>
                <div class="dropdown">
                    <a href="#" class="dropdown-toggle text-dark text-decoration-none" data-bs-toggle="dropdown">
                        <?php echo htmlspecialchars($_SESSION['full_name']); ?>
                        <small class="text-muted d-block"><?php echo ucfirst($_SESSION['role']); ?></small>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="crime_report.php"><i class="bi bi-file-earmark-text me-2"></i>Crime Reports</a></li>
                        <li><a class="dropdown-item" href="admin_dashboard.php"><i class="bi bi-speedometer2 me-2"></i>Dashboard</a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </nav>

    <!-- Main Content -->
    <div class="map-container">
        <div class="row">
            <!-- Statistics Column -->
            <div class="col-md-3">
                <div class="stats-card">
                    <div class="stats-number"><?php echo count($crime_reports); ?></div>
                    <div class="stats-label">Reports with Coordinates</div>
                    <i class="bi bi-geo-alt text-primary"></i>
                </div>
                
                <!-- Region Filter Section -->
                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-funnel me-2"></i>Region Filter
                    </div>
                    <div class="card-body">
                        <form method="GET" action="" id="regionFilterForm">
                            <div class="mb-3">
                                <label for="region_select" class="form-label small">Select Region</label>
                                <select class="form-select" id="region_select" name="region_id">
                                    <option value="">All Regions</option>
                                    <?php foreach ($regions as $region): ?>
                                        <option value="<?php echo $region['id']; ?>" 
                                            <?php echo ($selected_region == $region['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($region['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="d-grid gap-2">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bi bi-filter me-1"></i> Apply Filter
                                </button>
                                <?php if (!empty($selected_region)): ?>
                                    <a href="crime_map.php" class="btn btn-outline-secondary btn-sm">
                                        <i class="bi bi-x-circle me-1"></i> Clear Filter
                                    </a>
                                <?php endif; ?>
                            </div>
                        </form>
                        
                        <?php if (!empty($selected_region_name)): ?>
                            <div class="mt-3 p-2 bg-light rounded">
                                <small class="text-muted">
                                    <i class="bi bi-info-circle me-1"></i>
                                    Showing crimes in: <strong><?php echo htmlspecialchars($selected_region_name); ?></strong>
                                </small>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-info-circle me-2"></i>Map Legend
                    </div>
                    <div class="card-body">
                        <div class="legend-item">
                            <div class="legend-color" style="background: #10b981;"></div>
                            <span>Solved Cases</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color" style="background: #ef4444;"></div>
                            <span>Under Investigation</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color" style="background: #f59e0b;"></div>
                            <span>Closed Cases</span>
                        </div>
                        <div class="legend-item">
                            <div class="legend-color" style="background: #6b7280;"></div>
                            <span>Dismissed Cases</span>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <i class="bi bi-gear me-2"></i>Map Controls
                    </div>
                    <div class="card-body">
                        <ul class="list-unstyled">
                            <li class="mb-2">
                                <i class="bi bi-zoom-in text-primary me-2"></i>
                                <small>Zoom in/out to see details</small>
                            </li>
                            <li class="mb-2">
                                <i class="bi bi-cursor text-primary me-2"></i>
                                <small>Click markers for info</small>
                            </li>
                            <li class="mb-2">
                                <i class="bi bi-geo-alt text-primary me-2"></i>
                                <small>Only reports with coordinates shown</small>
                            </li>
                            <li class="mb-2">
                                <i class="bi bi-filter text-primary me-2"></i>
                                <small>Filter by region using dropdown</small>
                            </li>
                            <li>
                                <i class="bi bi-fullscreen text-primary me-2"></i>
                                <small>Use "Full Screen" for better view</small>
                            </li>
                        </ul>
                    </div>
                </div>

                <!-- Quick Stats -->
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <span><i class="bi bi-bar-chart me-2"></i>Quick Stats</span>
                        <?php if (!empty($selected_region)): ?>
                            <span class="badge bg-primary"><?php echo htmlspecialchars($selected_region_name); ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="card-body">
                        <?php
                        $status_count = [
                            'Under Investigation' => 0,
                            'Solved' => 0,
                            'Closed' => 0,
                            'Dismissed' => 0
                        ];
                        
                        $region_count = 0;
                        $total_reports = count($crime_reports);
                        
                        foreach ($crime_reports as $report) {
                            if (isset($status_count[$report['status']])) {
                                $status_count[$report['status']]++;
                            }
                            if (!empty($selected_region) && $report['region_id'] == $selected_region) {
                                $region_count++;
                            }
                        }
                        ?>
                        
                        <!-- Total Reports -->
                        <div class="d-flex justify-content-between align-items-center mb-3 p-2 bg-light rounded">
                            <span class="small">Total Reports</span>
                            <span class="badge bg-dark"><?php echo $total_reports; ?></span>
                        </div>
                        
                        <?php if (!empty($selected_region)): ?>
                            <!-- Region-specific count -->
                            <div class="d-flex justify-content-between align-items-center mb-3 p-2 bg-primary text-white rounded">
                                <span class="small">In Selected Region</span>
                                <span class="badge bg-light text-dark"><?php echo $region_count; ?></span>
                            </div>
                        <?php endif; ?>
                        
                        <!-- Status Breakdown -->
                        <h6 class="mt-3 mb-2 small text-muted">Status Breakdown</h6>
                        <?php foreach ($status_count as $status => $count): ?>
                            <?php if ($count > 0): ?>
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="small"><?php echo $status; ?></span>
                                    <span class="badge 
                                        <?php 
                                        switch($status) {
                                            case 'Solved': echo 'bg-success'; break;
                                            case 'Under Investigation': echo 'bg-warning'; break;
                                            case 'Closed': echo 'bg-secondary'; break;
                                            case 'Dismissed': echo 'bg-danger'; break;
                                            default: echo 'bg-primary';
                                        }
                                        ?>">
                                        <?php echo $count; ?>
                                    </span>
                                </div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Map Column -->
            <div class="col-md-9">
                <div class="card">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>
                            <span>Crime Reports Map</span>
                            <?php if (!empty($selected_region_name)): ?>
                                <small class="text-muted ms-2">- <?php echo htmlspecialchars($selected_region_name); ?></small>
                            <?php endif; ?>
                        </div>
                        <div class="btn-group">
                            <button class="btn btn-sm btn-outline-primary" onclick="enterFullscreen()">
                                <i class="bi bi-fullscreen me-1"></i> Full Screen
                            </button>
                            <?php if (!empty($selected_region)): ?>
                                <button class="btn btn-sm btn-outline-success" onclick="zoomToSelectedRegion()">
                                    <i class="bi bi-geo-alt me-1"></i> Zoom to Region
                                </button>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-outline-secondary" id="refreshBtn" onclick="refreshMapData()">
                                <i class="bi bi-arrow-clockwise refresh-spinner"></i> Refresh
                            </button>
                        </div>
                    </div>
                    <div class="card-body p-0 position-relative">
                        <div id="crimeMap"></div>
                        <div class="map-controls">
                            <button class="map-control-btn" onclick="enterFullscreen()" title="Full Screen">
                                <i class="bi bi-fullscreen"></i>
                            </button>
                            <button class="map-control-btn" onclick="refreshMapData()" title="Refresh Data">
                                <i class="bi bi-arrow-clockwise"></i>
                            </button>
                            <?php if (!empty($selected_region)): ?>
                                <button class="map-control-btn" onclick="zoomToSelectedRegion()" title="Zoom to Region">
                                    <i class="bi bi-geo-alt"></i>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Recent Reports -->
                <div class="card mt-4">
                    <div class="card-header">
                        <i class="bi bi-clock-history me-2"></i>Recent Reports with Coordinates
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead>
                                    <tr>
                                        <th>Report No.</th>
                                        <th>Crime Type</th>
                                        <th>Location</th>
                                        <th>Region</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach(array_slice($crime_reports, 0, 5) as $report): ?>
                                    <tr>
                                        <td>
                                            <small><?php echo htmlspecialchars($report['report_number']); ?></small>
                                        </td>
                                        <td><?php echo htmlspecialchars($report['crime_type']); ?></td>
                                        <td>
                                            <small><?php echo htmlspecialchars($report['location']); ?></small>
                                        </td>
                                        <td>
                                            <small><?php echo htmlspecialchars($report['region_name']); ?></small>
                                        </td>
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
                                        <td>
                                            <small><?php echo date('M j, Y', strtotime($report['report_date'])); ?></small>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($crime_reports)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-3">
                                            <i class="bi bi-geo-alt-fill display-4 d-block mb-2"></i>
                                            No crime reports with coordinates found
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

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Leaflet JS -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    
    <script>
        // Global variables
        let map;
        let markers = [];
        let isFullscreen = false;

        // Full Gambia bounds
        const fullGambiaBounds = [[13.0, -17.0], [13.9, -13.5]];

        // Region boundaries for zooming
        const regionBounds = {
            '1': [[13.43, -16.59], [13.47, -16.56]], // Banjul
            '2': [[13.40, -16.70], [13.48, -16.65]], // Kanifing Municipal
            '3': [[13.20, -16.70], [13.35, -16.60]], // West Coast
            '4': [[13.45, -16.10], [13.65, -15.90]], // North Bank
            '5': [[13.30, -15.90], [13.50, -15.70]], // Lower River
            '6': [[13.50, -15.00], [13.70, -14.80]], // Central River
            '7': [[13.20, -14.30], [13.50, -14.00]]  // Upper River
        };

        // Initialize Map with full view of The Gambia
        function initializeMap() {
            map = L.map('crimeMap').setView([13.4432, -15.3101], 9);

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
            }).addTo(map);

            // Add scale control
            L.control.scale().addTo(map);

            // Add crime markers to map
            const crimeReports = <?php echo json_encode($crime_reports); ?>;
            
            crimeReports.forEach(report => {
                if (report.latitude && report.longitude) {
                    addMarkerToMap(report);
                }
            });

            // Auto-zoom to region if a region is selected on page load
            const selectedRegion = '<?php echo $selected_region; ?>';
            if (selectedRegion) {
                setTimeout(() => zoomToSelectedRegion(), 500);
            } else {
                setTimeout(() => showFullMap(), 500);
            }
        }

        // Helper function to add a single marker to the map
        function addMarkerToMap(report) {
            // Determine marker color and class based on status
            let markerColor = '#ef4444'; // default red for Under Investigation
            let markerClass = 'crime-marker';
            
            if (report.status === 'Solved') {
                markerColor = '#10b981'; // green for solved
                markerClass = 'crime-marker-solved';
            } else if (report.status === 'Closed') {
                markerColor = '#f59e0b'; // orange for closed
                markerClass = 'crime-marker-closed';
            } else if (report.status === 'Dismissed') {
                markerColor = '#6b7280'; // gray for dismissed
                markerClass = 'crime-marker-dismissed';
            }

            const marker = L.marker([parseFloat(report.latitude), parseFloat(report.longitude)], {
                icon: L.divIcon({
                    className: markerClass,
                    html: '',
                    iconSize: [20, 20],
                    style: `background: ${markerColor};`
                })
            }).addTo(map);

            // Store marker reference
            markers.push({
                marker: marker,
                status: report.status
            });

            marker.bindPopup(`
                <div style="min-width: 250px;">
                    <h6 class="mb-2">${report.crime_type}</h6>
                    <div class="row small">
                        <div class="col-12">
                            <strong>Report No:</strong> ${report.report_number}
                        </div>
                        <div class="col-12">
                            <strong>Location:</strong> ${report.location}
                        </div>
                        <div class="col-12">
                            <strong>Region:</strong> ${report.region_name || 'N/A'}
                        </div>
                        <div class="col-12">
                            <strong>Status:</strong> <span class="badge ${getStatusBadgeClass(report.status)}">${report.status}</span>
                        </div>
                        <div class="col-12">
                            <strong>Date:</strong> ${new Date(report.report_date).toLocaleDateString()}
                        </div>
                        ${report.description ? `
                        <div class="col-12 mt-2">
                            <strong>Description:</strong> 
                            <p class="mb-1">${report.description.substring(0, 100)}${report.description.length > 100 ? '...' : ''}</p>
                        </div>
                        ` : ''}
                    </div>
                    <div class="mt-2 text-center">
                        <a href="crime_report.php" class="btn btn-sm btn-primary">
                            <i class="bi bi-eye me-1"></i> View Full Report
                        </a>
                    </div>
                </div>
            `);
        }

        // Helper function to get status badge class
        function getStatusBadgeClass(status) {
            switch(status) {
                case 'Solved': return 'bg-success';
                case 'Under Investigation': return 'bg-warning';
                case 'Closed': return 'bg-secondary';
                case 'Dismissed': return 'bg-danger';
                default: return 'bg-primary';
            }
        }

        // Function to show full map of The Gambia
        function showFullMap() {
            map.fitBounds(fullGambiaBounds);
        }

        // Function to zoom to selected region
        function zoomToSelectedRegion() {
            const selectedRegion = '<?php echo $selected_region; ?>';
            
            if (selectedRegion && regionBounds[selectedRegion]) {
                const bounds = regionBounds[selectedRegion];
                map.fitBounds(bounds);
            }
        }

        // Enter fullscreen mode
        function enterFullscreen() {
            const mapElement = document.getElementById('crimeMap');
            const overlay = document.getElementById('fullscreenOverlay');
            const header = document.getElementById('fullscreenHeader');
            
            mapElement.classList.add('fullscreen');
            overlay.style.display = 'block';
            header.style.display = 'block';
            
            isFullscreen = true;
            
            // Trigger map resize to ensure it fills the full screen
            setTimeout(() => {
                map.invalidateSize();
                showFullMap(); // Show full Gambia in fullscreen mode
            }, 300);
        }

        // Exit fullscreen mode
        function exitFullscreen() {
            const mapElement = document.getElementById('crimeMap');
            const overlay = document.getElementById('fullscreenOverlay');
            const header = document.getElementById('fullscreenHeader');
            
            mapElement.classList.remove('fullscreen');
            overlay.style.display = 'none';
            header.style.display = 'none';
            
            isFullscreen = false;
            
            // Trigger map resize
            setTimeout(() => {
                map.invalidateSize();
            }, 300);
        }

        // Refresh map data
        function refreshMapData() {
            const refreshBtn = document.getElementById('refreshBtn');
            refreshBtn.classList.add('refreshing');
            refreshBtn.disabled = true;

            // Clear existing markers
            markers.forEach(markerData => {
                map.removeLayer(markerData.marker);
            });
            markers = [];

            // Fetch updated data
            fetch('crime_map.php?ajax=1<?php echo !empty($selected_region) ? '&region_id=' . $selected_region : ''; ?>')
                .then(response => response.json())
                .then(data => {
                    data.forEach(report => {
                        if (report.latitude && report.longitude) {
                            addMarkerToMap(report);
                        }
                    });
                    
                    // Update stats display if needed
                    console.log('Map refreshed with', data.length, 'reports');
                })
                .catch(error => {
                    console.error('Error refreshing map data:', error);
                    alert('Error refreshing map data. Please try again.');
                })
                .finally(() => {
                    refreshBtn.classList.remove('refreshing');
                    refreshBtn.disabled = false;
                });
        }

        // Initialize the map when page loads
        document.addEventListener('DOMContentLoaded', function() {
            initializeMap();

            // Add keyboard event listener for ESC key to exit fullscreen
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && isFullscreen) {
                    exitFullscreen();
                }
            });

            // Add form submission handler for better UX
            document.getElementById('regionFilterForm').addEventListener('submit', function(e) {
                const submitBtn = this.querySelector('button[type="submit"]');
                const originalText = submitBtn.innerHTML;
                submitBtn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i> Loading...';
                submitBtn.disabled = true;
                
                setTimeout(() => {
                    submitBtn.innerHTML = originalText;
                    submitBtn.disabled = false;
                }, 1000);
            });
        });

        // Handle page visibility changes (for when user returns to tab)
        document.addEventListener('visibilitychange', function() {
            if (!document.hidden && map) {
                setTimeout(() => {
                    map.invalidateSize();
                }, 300);
            }
        });
    </script>

    <!-- AJAX endpoint simulation -->
    <?php
    if (isset($_GET['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode($crime_reports);
        exit();
    }
    ?>
</body>
</html>