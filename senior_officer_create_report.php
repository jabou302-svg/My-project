<?php
// senior_officer_create_report.php

// Check authentication and get session data
require_once 'db_connection.php';
$session = checkAuth('senior officer');

// Database connection
$database = new Database();
$conn = $database->getConnection();

// Get all locations data for typeahead
$locations_data = [];
try {
    // Get all locations with their hierarchical data
    $locations_stmt = $conn->prepare("
        SELECT 
            r.name as region_name,
            d.name as district_name, 
            t.name as town_name,
            CONCAT(t.name, ', ', d.name, ', ', r.name) as full_location,
            r.id as region_id,
            d.id as district_id,
            t.id as town_id,
            t.latitude,
            t.longitude
        FROM towns t
        LEFT JOIN districts d ON t.district_id = d.id
        LEFT JOIN regions r ON d.region_id = r.id
        WHERE t.name IS NOT NULL AND t.name != ''
        ORDER BY t.name, d.name, r.name
    ");
    $locations_stmt->execute();
    $locations_data = $locations_stmt->fetchAll();
} catch(PDOException $e) {
    die("Error loading location data: " . $e->getMessage());
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        // Check for duplicate crime report
        $duplicate_check_stmt = $conn->prepare("
            SELECT id, report_number, created_at, status
            FROM crime_reports 
            WHERE crime_type = ? 
            AND location = ? 
            AND DATE(incident_date) = DATE(?)
            AND reporter_name = ?
            LIMIT 1
        ");
        
        $duplicate_check_stmt->execute([
            $_POST['crime_type'],
            $_POST['location'],
            $_POST['incident_date'],
            $_POST['reporter_name']
        ]);
        
        $duplicate_result = $duplicate_check_stmt->fetch();
        
        if ($duplicate_result) {
            $_SESSION['error'] = "This crime has already been registered in the system! Please check existing reports.";
            header("Location: senior_officer_create_report.php");
            exit();
        }
        
        // Generate report number
        $report_number = 'CR-' . date('Ymd') . '-' . rand(1000, 9999);
        
        // Get location details from hidden fields
        $region_id = $_POST['region_id'] ?: null;
        $district_id = $_POST['district_id'] ?: null;
        $town_id = $_POST['town_id'] ?: null;
        $latitude = $_POST['latitude'] ?: null;
        $longitude = $_POST['longitude'] ?: null;
        
        // Prepare the insert statement
        $stmt = $conn->prepare("
            INSERT INTO crime_reports 
            (report_number, created_by, crime_type, description, reporter_name, 
             reporter_contact, reporter_type, region_id, district_id, town_id, 
             location, latitude, longitude, report_date, incident_date, severity)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?)
        ");
        
        // Bind parameters
        $stmt->execute([
            $report_number,
            $session['user_id'],
            $_POST['crime_type'],
            $_POST['description'],
            $_POST['reporter_name'],
            $_POST['reporter_contact'],
            $_POST['reporter_type'],
            $region_id,
            $district_id,
            $town_id,
            $_POST['location'],
            $latitude,
            $longitude,
            $_POST['incident_date'],
            $_POST['severity']
        ]);
        
        // Get the inserted report ID
        $report_id = $conn->lastInsertId();
        
        // Log activity
        logActivity($conn, $session['user_id'], 'Report created', "Crime report $report_number was created by senior officer");
        
        $_SESSION['success'] = "Crime report created successfully! Report ID: $report_number";
        header("Location: senior_officer_crime_report.php");
        exit();
        
    } catch(PDOException $e) {
        $_SESSION['error'] = "Error creating crime report: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report Crime - Crime Management System</title>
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

        .form-control, .form-select {
            border-radius: 8px;
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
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

        .required::after {
            content: " *";
            color: var(--danger);
        }

        .typeahead-dropdown {
            position: absolute;
            z-index: 1000;
            width: 100%;
            background: white;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            max-height: 200px;
            overflow-y: auto;
            display: none;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
        }

        .typeahead-item {
            padding: 8px 12px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
        }

        .typeahead-item:hover, .typeahead-item.active {
            background: var(--primary);
            color: white;
        }

        .typeahead-item:last-child {
            border-bottom: none;
        }

        .location-details {
            background: #f8fafc;
            border-radius: 8px;
            padding: 10px;
            margin-top: 5px;
            display: none;
        }

        .location-badge {
            font-size: 0.75rem;
            margin-right: 5px;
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

        .location-wrapper {
            position: relative;
        }

        /* Custom Modal Styles */
        .duplicate-modal .modal-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            border-bottom: none;
        }

        .duplicate-modal .modal-content {
            border-radius: 15px;
            border: none;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }

        .duplicate-modal .modal-body {
            padding: 2rem;
            text-align: center;
        }

        .duplicate-modal .warning-icon {
            font-size: 4rem;
            color: #f59e0b;
            margin-bottom: 1rem;
        }

        .duplicate-modal .modal-title {
            font-weight: 600;
            font-size: 1.5rem;
        }

        .duplicate-modal .btn-close {
            filter: invert(1);
        }

        .action-buttons {
            display: flex;
            gap: 10px;
            justify-content: center;
            flex-wrap: wrap;
        }

        .action-buttons .btn {
            min-width: 140px;
        }

        @media (max-width: 576px) {
            .action-buttons {
                flex-direction: column;
            }
            
            .action-buttons .btn {
                width: 100%;
            }
        }

        .voice-notification {
            position: fixed;
            top: 20px;
            right: 20px;
            background: white;
            border-radius: 10px;
            padding: 15px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.2);
            z-index: 1050;
            display: none;
            align-items: center;
            max-width: 300px;
        }

        .voice-icon {
            font-size: 1.5rem;
            color: #6366f1;
            margin-right: 10px;
        }

        .info-card {
            background: linear-gradient(135deg, #f0f9ff 0%, #e0f2fe 100%);
            border: 1px solid #bae6fd;
            border-radius: 10px;
            padding: 1.5rem;
            margin: 1rem 0;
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

    <!-- Voice Notification -->
    <div class="voice-notification" id="voiceNotification">
        <i class="bi bi-megaphone-fill voice-icon"></i>
        <div>
            <strong>Duplicate Detected</strong>
            <div class="small text-muted">A similar crime report already exists</div>
        </div>
    </div>

    <!-- Duplicate Crime Modal -->
    <div class="modal fade duplicate-modal" id="duplicateModal" tabindex="-1" aria-labelledby="duplicateModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="duplicateModalLabel">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        Similar Report Found
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="warning-icon">
                        <i class="bi bi-shield-exclamation"></i>
                    </div>
                    
                    <h4 class="text-dark mb-3">Similar Crime Report Found</h4>
                    
                    <p class="text-muted mb-4">
                        We found an existing report with similar details in our system. 
                        This helps us maintain accurate records and avoid duplicates.
                    </p>

                    <div class="info-card">
                        <div class="d-flex align-items-center mb-2">
                            <i class="bi bi-info-circle-fill text-info me-2"></i>
                            <h6 class="mb-0 text-info">What would you like to do?</h6>
                        </div>
                        <p class="small text-muted mb-0">
                            You can view the existing report to verify if it's the same incident, 
                            or continue with your submission if this is a different crime.
                        </p>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <div class="action-buttons w-100">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                            <i class="bi bi-pencil me-1"></i> Edit Details
                        </button>
                        <a href="#" class="btn btn-info" id="viewExistingReportBtn">
                            <i class="bi bi-eye me-1"></i> View Existing Report
                        </a>
                        <button type="button" class="btn btn-primary" id="continueSubmitBtn">
                            <i class="bi bi-check-circle me-1"></i> Continue Anyway
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-light bg-white rounded shadow-sm mb-4">
            <div class="container-fluid">
                <h4 class="mb-0">
                    <i class="bi bi-plus-circle text-primary me-2"></i>
                    Report New Crime
                </h4>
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

        <!-- Crime Report Form -->
        <div class="card">
            <div class="card-header">
                Crime Report Details
            </div>
            <div class="card-body">
                <form method="POST" id="crimeReportForm">
                    <div class="row">
                        <!-- Crime Information -->
                        <div class="col-md-6">
                            <h6 class="border-bottom pb-2 mb-3">Crime Information</h6>
                            
                            <div class="mb-3">
                                <label class="form-label required">Crime Type</label>
                                <select class="form-select" name="crime_type" id="crime_type" required>
                                    <option value="">Select Crime Type</option>
                                    <option value="Theft">Theft</option>
                                    <option value="Assault">Assault</option>
                                    <option value="Burglary">Burglary</option>
                                    <option value="Robbery">Robbery</option>
                                    <option value="Sexual Assault">Sexual Assault</option>
                                    <option value="Domestic Violence">Domestic Violence</option>
                                    <option value="Vandalism">Vandalism</option>
                                    <option value="Fraud">Fraud</option>
                                    <option value="Drug Offense">Drug Offense</option>
                                    <option value="Traffic Violation">Traffic Violation</option>
                                    <option value="Homicide">Homicide</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label required">Severity Level</label>
                                <select class="form-select" name="severity" required>
                                    <option value="low">Low</option>
                                    <option value="medium" selected>Medium</option>
                                    <option value="high">High</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label required">Incident Date & Time</label>
                                <input type="datetime-local" class="form-control" name="incident_date" id="incident_date" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label required">Description</label>
                                <textarea class="form-control" name="description" rows="4" placeholder="Provide detailed description of the crime..." required></textarea>
                            </div>
                        </div>

                        <!-- Location & Reporter Information -->
                        <div class="col-md-6">
                            <h6 class="border-bottom pb-2 mb-3">Location & Reporter Information</h6>
                            
                            <!-- Unified Location Search with Typeahead -->
                            <div class="mb-3">
                                <label class="form-label required">Crime Location</label>
                                <div class="location-wrapper">
                                    <input type="text" class="form-control" name="location" id="location" 
                                           placeholder="Type town, district, or region in The Gambia..." required
                                           autocomplete="off">
                                    <div class="typeahead-dropdown" id="locationDropdown"></div>
                                </div>
                                <small class="text-muted">Start typing any location in The Gambia (town, village, district, or region)</small>
                                
                                <!-- Location Details Display -->
                                <div class="location-details" id="locationDetails">
                                    <div class="row small">
                                        <div class="col-4">
                                            <strong>Region:</strong>
                                            <span id="displayRegion">-</span>
                                        </div>
                                        <div class="col-4">
                                            <strong>District:</strong>
                                            <span id="displayDistrict">-</span>
                                        </div>
                                        <div class="col-4">
                                            <strong>Town/Village:</strong>
                                            <span id="displayTown">-</span>
                                        </div>
                                    </div>
                                    <div class="row small mt-1">
                                        <div class="col-6">
                                            <strong>Coordinates:</strong>
                                            <span id="displayCoordinates">-</span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Hidden fields for location data -->
                            <input type="hidden" name="region_id" id="region_id">
                            <input type="hidden" name="district_id" id="district_id">
                            <input type="hidden" name="town_id" id="town_id">
                            <input type="hidden" name="latitude" id="latitude">
                            <input type="hidden" name="longitude" id="longitude">

                            <!-- Reporter Information -->
                            <h6 class="border-bottom pb-2 mt-4 mb-3">Reporter Information</h6>
                            
                            <div class="mb-3">
                                <label class="form-label required">Reporter Name</label>
                                <input type="text" class="form-control" name="reporter_name" id="reporter_name" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label required">Reporter Contact</label>
                                <input type="text" class="form-control" name="reporter_contact" required>
                            </div>

                            <div class="mb-3">
                                <label class="form-label required">Reporter Type</label>
                                <select class="form-select" name="reporter_type" required>
                                    <option value="Victim">Victim</option>
                                    <option value="Witness">Witness</option>
                                    <option value="Officer">Officer</option>
                                    <option value="Anonymous">Anonymous</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Form Actions -->
                    <div class="row mt-4">
                        <div class="col-12">
                            <div class="d-flex justify-content-between">
                                <a href="senior_officer_crime_report.php" class="btn btn-outline-secondary">
                                    <i class="bi bi-arrow-left me-1"></i> Back to Reports
                                </a>
                                <button type="button" class="btn btn-primary" id="submitBtn">
                                    <i class="bi bi-check-circle me-1"></i> Submit Crime Report
                                </button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <!-- Quick Tips Card -->
        <div class="card">
            <div class="card-header">
                <i class="bi bi-lightbulb me-2"></i>Reporting Guidelines
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <h6>Location Search Tips:</h6>
                        <ul class="small">
                            <li>Type any location name (town, village, district, or region)</li>
                            <li>System automatically detects region, district, and town</li>
                            <li>GPS coordinates are automatically filled when available</li>
                            <li>Use specific locations for better accuracy</li>
                        </ul>
                    </div>
                    <div class="col-md-6">
                        <h6>Duplicate Prevention:</h6>
                        <ul class="small">
                            <li>System will check for duplicates when you submit</li>
                            <li>You can complete the entire form without interruptions</li>
                            <li>If a duplicate is found, you can view the existing report</li>
                            <li>Use detailed descriptions to distinguish similar incidents</li>
                        </ul>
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
            // Location data from PHP
            const locations = <?php echo json_encode($locations_data); ?>;
            
            // DOM elements
            const locationInput = document.getElementById('location');
            const locationDropdown = document.getElementById('locationDropdown');
            const locationDetails = document.getElementById('locationDetails');
            const duplicateModal = new bootstrap.Modal(document.getElementById('duplicateModal'));
            const voiceNotification = document.getElementById('voiceNotification');
            let activeItemIndex = -1;
            let currentLocations = [];
            let duplicateCrimeId = null;

            // Location typeahead functionality
            locationInput.addEventListener('input', function() {
                const value = this.value.toLowerCase().trim();
                currentLocations = locations.filter(loc => 
                    loc.town_name.toLowerCase().includes(value) ||
                    loc.district_name.toLowerCase().includes(value) ||
                    loc.region_name.toLowerCase().includes(value) ||
                    loc.full_location.toLowerCase().includes(value)
                );

                if (currentLocations.length > 0 && value.length > 1) {
                    showLocationDropdown(currentLocations);
                } else {
                    hideLocationDropdown();
                    hideLocationDetails();
                }
            });

            locationInput.addEventListener('keydown', function(e) {
                const items = locationDropdown.querySelectorAll('.typeahead-item');
                
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    activeItemIndex = Math.min(activeItemIndex + 1, items.length - 1);
                    updateActiveItem(items);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    activeItemIndex = Math.max(activeItemIndex - 1, -1);
                    updateActiveItem(items);
                } else if (e.key === 'Enter' && activeItemIndex >= 0) {
                    e.preventDefault();
                    items[activeItemIndex].click();
                } else if (e.key === 'Escape') {
                    hideLocationDropdown();
                }
            });

            function showLocationDropdown(filteredLocations) {
                locationDropdown.innerHTML = '';
                filteredLocations.forEach((location, index) => {
                    const item = document.createElement('div');
                    item.className = 'typeahead-item';
                    item.innerHTML = `
                        <div class="fw-bold">${location.town_name}</div>
                        <div class="small text-muted">
                            <span class="badge bg-primary location-badge">${location.district_name}</span>
                            <span class="badge bg-secondary location-badge">${location.region_name}</span>
                        </div>
                    `;
                    item.addEventListener('click', function() {
                        selectLocation(location);
                    });
                    item.addEventListener('mouseenter', function() {
                        activeItemIndex = index;
                        updateActiveItem();
                    });
                    locationDropdown.appendChild(item);
                });
                locationDropdown.style.display = 'block';
                activeItemIndex = -1;
            }

            function hideLocationDropdown() {
                locationDropdown.style.display = 'none';
                activeItemIndex = -1;
            }

            function updateActiveItem() {
                const items = locationDropdown.querySelectorAll('.typeahead-item');
                items.forEach((child, index) => {
                    child.classList.toggle('active', index === activeItemIndex);
                });
            }

            function selectLocation(location) {
                locationInput.value = location.full_location;
                
                // Set hidden fields
                $('#region_id').val(location.region_id);
                $('#district_id').val(location.district_id);
                $('#town_id').val(location.town_id);
                $('#latitude').val(location.latitude);
                $('#longitude').val(location.longitude);
                
                // Display location details
                $('#displayRegion').text(location.region_name);
                $('#displayDistrict').text(location.district_name);
                $('#displayTown').text(location.town_name);
                $('#displayCoordinates').text(
                    location.latitude && location.longitude ? 
                    `${location.latitude}, ${location.longitude}` : 'Not available'
                );
                
                locationDetails.style.display = 'block';
                hideLocationDropdown();
            }

            function hideLocationDetails() {
                locationDetails.style.display = 'none';
                $('#region_id').val('');
                $('#district_id').val('');
                $('#town_id').val('');
                $('#latitude').val('');
                $('#longitude').val('');
            }

            // Hide dropdown when clicking outside
            document.addEventListener('click', function(e) {
                if (!locationInput.contains(e.target) && !locationDropdown.contains(e.target)) {
                    hideLocationDropdown();
                }
            });

            // Voice notification function with soft female voice
            function speakMessage(message) {
                if ('speechSynthesis' in window) {
                    // Stop any ongoing speech
                    window.speechSynthesis.cancel();
                    
                    const speech = new SpeechSynthesisUtterance();
                    speech.text = message;
                    
                    // Soft, calm voice settings
                    speech.volume = 0.6;      // Lower volume for softness (0-1)
                    speech.rate = 0.85;       // Slower rate for calmness (0.1-10)
                    speech.pitch = 1.1;       // Slightly higher for female tone (0-2)
                    
                    // Wait for voices to load
                    function speakWithVoice() {
                        const voices = window.speechSynthesis.getVoices();
                        
                        // Prefer female voices
                        const preferredVoices = [
                            'Microsoft Zira Desktop',
                            'Google UK English Female',
                            'Samantha',
                            'Karen',
                            'Tessa',
                            'Veena',
                            'Fiona',
                        ];
                        
                        let selectedVoice = null;
                        
                        // Try to find preferred voices first
                        for (const voiceName of preferredVoices) {
                            const voice = voices.find(v => v.name.includes(voiceName));
                            if (voice) {
                                selectedVoice = voice;
                                break;
                            }
                        }
                        
                        // If no preferred voice found, look for any female voice
                        if (!selectedVoice) {
                            selectedVoice = voices.find(voice => 
                                voice.name.toLowerCase().includes('female') ||
                                voice.name.toLowerCase().includes('zira') ||
                                voice.name.toLowerCase().includes('samantha') ||
                                voice.name.toLowerCase().includes('karen') ||
                                voice.name.toLowerCase().includes('tessa') ||
                                voice.name.toLowerCase().includes('fiona') ||
                                voice.name.toLowerCase().includes('veena')
                            );
                        }
                        
                        // If still no female voice, use the default but adjust settings
                        if (selectedVoice) {
                            speech.voice = selectedVoice;
                        } else {
                            // For default voice, make it even softer
                            speech.volume = 0.5;
                            speech.rate = 0.8;
                        }
                        
                        window.speechSynthesis.speak(speech);
                    }
                    
                    // Check if voices are loaded
                    if (window.speechSynthesis.getVoices().length > 0) {
                        speakWithVoice();
                    } else {
                        window.speechSynthesis.addEventListener('voiceschanged', speakWithVoice);
                    }
                }
            }

            // Show voice notification
            function showVoiceNotification() {
                voiceNotification.style.display = 'flex';
                
                // Speak the duplicate message with soft, calm female voice
                speakMessage("Please note, a similar crime report has already been registered in our system. This helps us maintain accurate records and avoid duplicates.");
                
                // Auto-hide after 6 seconds
                setTimeout(() => {
                    voiceNotification.style.display = 'none';
                }, 6000);
            }

            // Duplicate detection on form submission
            $('#submitBtn').click(function(e) {
                e.preventDefault();
                
                // Basic form validation
                let valid = true;
                $('#crimeReportForm [required]').each(function() {
                    if (!$(this).val()) {
                        valid = false;
                        $(this).addClass('is-invalid');
                    } else {
                        $(this).removeClass('is-invalid');
                    }
                });

                if (!valid) {
                    alert('Please fill in all required fields.');
                    return;
                }

                // Show loading state
                const originalText = $('#submitBtn').html();
                $('#submitBtn').html('<i class="bi bi-hourglass-split me-1"></i> Checking for duplicates...');
                $('#submitBtn').prop('disabled', true);

                // Check for duplicates
                const crimeType = $('#crime_type').val();
                const location = $('#location').val();
                const incidentDate = $('#incident_date').val();
                const reporterName = $('#reporter_name').val();

                $.ajax({
                    url: 'check_duplicate_crime.php',
                    type: 'POST',
                    data: {
                        crime_type: crimeType,
                        location: location,
                        incident_date: incidentDate,
                        reporter_name: reporterName
                    },
                    success: function(response) {
                        // Reset button state
                        $('#submitBtn').html(originalText);
                        $('#submitBtn').prop('disabled', false);

                        if (response.isDuplicate) {
                            // Store the duplicate crime ID
                            duplicateCrimeId = response.duplicateData.id;
                            
                            // Set the view report button href
                            $('#viewExistingReportBtn').attr('href', 'crime_report_details.php?id=' + duplicateCrimeId);
                            
                            // Show voice notification first
                            showVoiceNotification();
                            
                            // Show duplicate modal after a short delay to let voice finish
                            setTimeout(() => {
                                duplicateModal.show();
                            }, 1500);
                        } else {
                            // No duplicate found, submit the form
                            $('#crimeReportForm').submit();
                        }
                    },
                    error: function() {
                        // Reset button state on error
                        $('#submitBtn').html(originalText);
                        $('#submitBtn').prop('disabled', false);
                        alert('Error checking for duplicates. Please try again.');
                    }
                });
            });

            // Continue submission despite duplicate
            $('#continueSubmitBtn').click(function() {
                duplicateModal.hide();
                $('#crimeReportForm').submit();
            });

            // Set incident date to current time if not set
            if (!$('input[name="incident_date"]').val()) {
                const now = new Date();
                now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                $('input[name="incident_date"]').val(now.toISOString().slice(0, 16));
            }

            // Close voice notification when clicked
            voiceNotification.addEventListener('click', function() {
                this.style.display = 'none';
                window.speechSynthesis.cancel();
            });
        });
    </script>
</body>
</html>