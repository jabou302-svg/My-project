<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Include database connection
require_once 'db_connection.php';

// Create database connection
$database = new Database();
$conn = $database->getConnection();

// Get system logo
try {
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    if ($logo_stmt->execute()) {
        $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
        if ($logo_result && !empty($logo_result['setting_value'])) {
            $logo_path = $logo_result['setting_value'];
        }
    }
} catch (Exception $e) {
    // Continue without logo if there's an error
    $logo_path = "";
}

// Handle admin-related form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Handle logo upload
    if (isset($_FILES['logo'])) {
        $uploadDir = 'uploads/logos/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        
        $fileName = uniqid() . '_' . basename($_FILES['logo']['name']);
        $targetFilePath = $uploadDir . $fileName;
        
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $targetFilePath)) {
            $stmt = $conn->prepare("INSERT INTO system_settings (setting_key, setting_value) 
                                   VALUES ('system_logo', ?) 
                                   ON DUPLICATE KEY UPDATE setting_value = ?");
            $stmt->execute([$targetFilePath, $targetFilePath]);
            $_SESSION['success'] = "Logo uploaded successfully!";
            header("Location: region.php");
            exit();
        } else {
            $_SESSION['error'] = "Failed to upload logo.";
        }
    }

    // Handle add admin or senior officer
    if (isset($_POST['add_admin'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $role = $_POST['role'];
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            if ($role === 'admin') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'admin', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Admin added successfully!";
                } else {
                    $_SESSION['error'] = "Failed to add admin.";
                }
            } elseif ($role === 'senior officer') {
                $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, is_active) 
                                             VALUES (?, ?, ?, 'senior officer', 'Verified', 1)");
                if ($insert_stmt->execute([$full_name, $email, $password])) {
                    $_SESSION['success'] = "Senior Officer added successfully!";
                } else {
                    $_SESSION['error'] = "Failed to add senior officer.";
                }
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: region.php");
        exit();
    }

    // Handle add senior officer (separate form)
    if (isset($_POST['add_senior_officer'])) {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $phone = trim($_POST['phone']);
        $password = password_hash($_POST['password'], PASSWORD_DEFAULT);
        $police_station = trim($_POST['police_station']);
        $region_id = $_POST['region_id'] ?: null;
        
        // Check if email exists
        $check_stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check_stmt->execute([$email]);
        
        if ($check_stmt->rowCount() == 0) {
            $insert_stmt = $conn->prepare("INSERT INTO users (full_name, email, phone, password_hash, role, police_station, region_id, approval_status, is_active) 
                                         VALUES (?, ?, ?, ?, 'senior officer', ?, ?, 'Verified', 1)");
            if ($insert_stmt->execute([$full_name, $email, $phone, $password, $police_station, $region_id])) {
                $_SESSION['success'] = "Senior Officer added successfully!";
            } else {
                $_SESSION['error'] = "Failed to add senior officer.";
            }
        } else {
            $_SESSION['error'] = "Email already exists.";
        }
        header("Location: region.php");
        exit();
    }

    // Handle region, district, and town actions
    if (isset($_POST['add_region'])) {
        $name = trim($_POST['name']);
        $latitude = $_POST['latitude'];
        $longitude = $_POST['longitude'];
        $description = trim($_POST['description']);
        
        // Check if region already exists
        $check_stmt = $conn->prepare("SELECT id FROM regions WHERE name = ?");
        $check_stmt->execute([$name]);
        
        if ($check_stmt->rowCount() == 0) {
            // Check for duplicate coordinates
            if (!empty($latitude) && !empty($longitude)) {
                $coord_stmt = $conn->prepare("SELECT id FROM regions WHERE latitude = ? AND longitude = ?");
                $coord_stmt->execute([$latitude, $longitude]);
                if ($coord_stmt->rowCount() > 0) {
                    $_SESSION['error'] = "A region with these coordinates already exists.";
                    header("Location: region.php");
                    exit();
                }
            }
            
            $stmt = $conn->prepare("INSERT INTO regions (name, latitude, longitude, description) VALUES (?, ?, ?, ?)");
            if ($stmt->execute([$name, $latitude, $longitude, $description])) {
                $_SESSION['success'] = "Region added successfully!";
                
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
                $log_details = "Region '{$name}' was added by user ID {$_SESSION['user_id']}";
                $log_stmt->execute([$_SESSION['user_id'], "Region added", $log_details]);
            } else {
                $_SESSION['error'] = "Failed to add region.";
            }
        } else {
            $_SESSION['error'] = "Region with this name already exists.";
        }
        header("Location: region.php");
        exit();
    }
    
    // Add multiple districts
    if (isset($_POST['add_districts'])) {
        $region_id = $_POST['region_id'];
        $district_data = $_POST['district_data'];
        $added_count = 0;
        $error_messages = [];
        
        foreach ($district_data as $index => $data) {
            $district_name = trim($data['name']);
            $latitude = trim($data['latitude']);
            $longitude = trim($data['longitude']);
            
            if (!empty($district_name)) {
                // Check if district already exists in this region
                $check_stmt = $conn->prepare("SELECT id FROM districts WHERE region_id = ? AND name = ?");
                $check_stmt->execute([$region_id, $district_name]);
                
                if ($check_stmt->rowCount() == 0) {
                    // Check for duplicate coordinates
                    if (!empty($latitude) && !empty($longitude)) {
                        $coord_stmt = $conn->prepare("SELECT id FROM districts WHERE latitude = ? AND longitude = ?");
                        $coord_stmt->execute([$latitude, $longitude]);
                        if ($coord_stmt->rowCount() > 0) {
                            $error_messages[] = "District '{$district_name}': Coordinates already exist for another district.";
                            continue;
                        }
                    }
                    
                    $stmt = $conn->prepare("INSERT INTO districts (region_id, name, latitude, longitude) VALUES (?, ?, ?, ?)");
                    if ($stmt->execute([$region_id, $district_name, $latitude ?: null, $longitude ?: null])) {
                        $added_count++;
                    }
                } else {
                    $error_messages[] = "District '{$district_name}' already exists in this region.";
                }
            }
        }
        
        if ($added_count > 0) {
            $_SESSION['success'] = "{$added_count} district(s) added successfully!";
            
            // Log the activity
            $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
            $log_details = "{$added_count} districts were added to region ID {$region_id} by user ID {$_SESSION['user_id']}";
            $log_stmt->execute([$_SESSION['user_id'], "Districts added", $log_details]);
        }
        
        if (!empty($error_messages)) {
            $_SESSION['error'] = implode("<br>", $error_messages);
        }
        
        if ($added_count == 0 && empty($error_messages)) {
            $_SESSION['error'] = "No districts were added.";
        }
        
        header("Location: region.php");
        exit();
    }
    
    // Add multiple towns
    if (isset($_POST['add_towns'])) {
        $district_id = $_POST['district_id'];
        $town_data = $_POST['town_data'];
        $added_count = 0;
        $error_messages = [];
        
        foreach ($town_data as $index => $data) {
            $town_name = trim($data['name']);
            $latitude = trim($data['latitude']);
            $longitude = trim($data['longitude']);
            
            if (!empty($town_name)) {
                // Check if town already exists in this district
                $check_stmt = $conn->prepare("SELECT id FROM towns WHERE district_id = ? AND name = ?");
                $check_stmt->execute([$district_id, $town_name]);
                
                if ($check_stmt->rowCount() == 0) {
                    // Check for duplicate coordinates
                    if (!empty($latitude) && !empty($longitude)) {
                        $coord_stmt = $conn->prepare("SELECT id FROM towns WHERE latitude = ? AND longitude = ?");
                        $coord_stmt->execute([$latitude, $longitude]);
                        if ($coord_stmt->rowCount() > 0) {
                            $error_messages[] = "Town '{$town_name}': Coordinates already exist for another town.";
                            continue;
                        }
                    }
                    
                    $stmt = $conn->prepare("INSERT INTO towns (district_id, name, latitude, longitude) VALUES (?, ?, ?, ?)");
                    if ($stmt->execute([$district_id, $town_name, $latitude ?: null, $longitude ?: null])) {
                        $added_count++;
                    }
                } else {
                    $error_messages[] = "Town '{$town_name}' already exists in this district.";
                }
            }
        }
        
        if ($added_count > 0) {
            $_SESSION['success'] = "{$added_count} town(s) added successfully!";
            
            // Log the activity
            $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
            $log_details = "{$added_count} towns were added to district ID {$district_id} by user ID {$_SESSION['user_id']}";
            $log_stmt->execute([$_SESSION['user_id'], "Towns added", $log_details]);
        }
        
        if (!empty($error_messages)) {
            $_SESSION['error'] = implode("<br>", $error_messages);
        }
        
        if ($added_count == 0 && empty($error_messages)) {
            $_SESSION['error'] = "No towns were added.";
        }
        
        header("Location: region.php");
        exit();
    }
    
    // Edit region
    if (isset($_POST['edit_region'])) {
        $region_id = $_POST['region_id'];
        $name = trim($_POST['name']);
        $latitude = $_POST['latitude'];
        $longitude = $_POST['longitude'];
        $description = trim($_POST['description']);
        
        // Check for duplicate coordinates (excluding current region)
        if (!empty($latitude) && !empty($longitude)) {
            $coord_stmt = $conn->prepare("SELECT id FROM regions WHERE latitude = ? AND longitude = ? AND id != ?");
            $coord_stmt->execute([$latitude, $longitude, $region_id]);
            if ($coord_stmt->rowCount() > 0) {
                $_SESSION['error'] = "These coordinates are already assigned to another region.";
                header("Location: region.php");
                exit();
            }
        }
        
        $stmt = $conn->prepare("UPDATE regions SET name = ?, latitude = ?, longitude = ?, description = ? WHERE id = ?");
        if ($stmt->execute([$name, $latitude, $longitude, $description, $region_id])) {
            $_SESSION['success'] = "Region updated successfully!";
            
            // Log the activity
            $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
            $log_details = "Region ID {$region_id} was updated by user ID {$_SESSION['user_id']}";
            $log_stmt->execute([$_SESSION['user_id'], "Region updated", $log_details]);
        } else {
            $_SESSION['error'] = "Failed to update region.";
        }
        header("Location: region.php");
        exit();
    }
    
    // Delete region
    if (isset($_POST['delete_region'])) {
        $region_id = $_POST['region_id'];
        
        // Check if region is being used in crime reports
        $check_stmt = $conn->prepare("SELECT COUNT(*) as count FROM crime_reports WHERE region_id = ?");
        $check_stmt->execute([$region_id]);
        $result = $check_stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($result['count'] == 0) {
            $stmt = $conn->prepare("DELETE FROM regions WHERE id = ?");
            if ($stmt->execute([$region_id])) {
                $_SESSION['success'] = "Region deleted successfully!";
                
                // Log the activity
                $log_stmt = $conn->prepare("INSERT INTO activity_logs (user_id, action, details) VALUES (?, ?, ?)");
                $log_details = "Region ID {$region_id} was deleted by user ID {$_SESSION['user_id']}";
                $log_stmt->execute([$_SESSION['user_id'], "Region deleted", $log_details]);
            } else {
                $_SESSION['error'] = "Failed to delete region.";
            }
        } else {
            $_SESSION['error'] = "Cannot delete region. It is being used in crime reports.";
        }
        header("Location: region.php");
        exit();
    }
}

// Get filter parameters
$items_per_page = isset($_GET['items']) ? intval($_GET['items']) : 10;
$current_page = isset($_GET['page']) ? intval($_GET['page']) : 1;
$offset = ($current_page - 1) * $items_per_page;

// Get selected region from query parameter
$selected_region_id = isset($_GET['region']) ? $_GET['region'] : 'all';

// Fetch all regions
try {
    $regions_stmt = $conn->prepare("SELECT * FROM regions ORDER BY name");
    $regions_stmt->execute();
    $regions = $regions_stmt->fetchAll(PDO::FETCH_ASSOC);
    $total_regions = count($regions);
} catch (Exception $e) {
    $regions = [];
    $total_regions = 0;
}

// Fetch all districts for typeahead
$all_districts_for_typeahead = [];
try {
    $districts_stmt = $conn->prepare("SELECT d.*, r.name as region_name FROM districts d JOIN regions r ON d.region_id = r.id ORDER BY r.name, d.name");
    $districts_stmt->execute();
    $all_districts_for_typeahead = $districts_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $all_districts_for_typeahead = [];
}

// Fetch districts for regions with pagination
$districts_by_region = [];
$total_districts = 0;
try {
    $districts_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM districts");
    $districts_count_stmt->execute();
    $total_districts = $districts_count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    $districts_stmt = $conn->prepare("SELECT d.*, r.name as region_name FROM districts d JOIN regions r ON d.region_id = r.id ORDER BY r.name, d.name LIMIT ? OFFSET ?");
    $districts_stmt->bindValue(1, $items_per_page, PDO::PARAM_INT);
    $districts_stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $districts_stmt->execute();
    $all_districts = $districts_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($all_districts as $district) {
        $region_id = $district['region_id'];
        if (!isset($districts_by_region[$region_id])) {
            $districts_by_region[$region_id] = [];
        }
        $districts_by_region[$region_id][] = $district;
    }
} catch (Exception $e) {
    $districts_by_region = [];
}

// Fetch towns for districts with pagination
$towns_by_district = [];
$total_towns = 0;
try {
    $towns_count_stmt = $conn->prepare("SELECT COUNT(*) as total FROM towns");
    $towns_count_stmt->execute();
    $total_towns = $towns_count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    
    $towns_stmt = $conn->prepare("SELECT t.*, d.name as district_name, r.name as region_name FROM towns t JOIN districts d ON t.district_id = d.id JOIN regions r ON d.region_id = r.id ORDER BY r.name, d.name, t.name LIMIT ? OFFSET ?");
    $towns_stmt->bindValue(1, $items_per_page, PDO::PARAM_INT);
    $towns_stmt->bindValue(2, $offset, PDO::PARAM_INT);
    $towns_stmt->execute();
    $all_towns = $towns_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($all_towns as $town) {
        $district_id = $town['district_id'];
        if (!isset($towns_by_district[$district_id])) {
            $towns_by_district[$district_id] = [];
        }
        $towns_by_district[$district_id][] = $town;
    }
} catch (Exception $e) {
    $towns_by_district = [];
}

// Calculate pagination
$total_district_pages = ceil($total_districts / $items_per_page);
$total_town_pages = ceil($total_towns / $items_per_page);

// Get selected region details
if ($selected_region_id !== 'all') {
    foreach ($regions as $region) {
        if ($region['id'] == $selected_region_id) {
            $selected_region = $region;
            break;
        }
    }
}

// Get user info safely
$user_full_name = isset($_SESSION['full_name']) ? $_SESSION['full_name'] : 'User';
$user_role = isset($_SESSION['role']) ? $_SESSION['role'] : 'user';
$user_id_char = strtoupper(substr($user_full_name, 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Regions - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Bootstrap Select CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-select@1.14.0-beta3/dist/css/bootstrap-select.min.css" rel="stylesheet">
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
            background-color: #f8f9fa;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: #334155;
            overflow-x: hidden;
        }

        .sidebar {
            background: linear-gradient(180deg, var(--sidebar) 0%, #1a2332 100%);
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
            background: rgba(0,0,0,0.1);
        }

        .sidebar-logo {
            max-height: 100px;
            max-width: 100px;
            margin-bottom: 10px;
            border-radius:50%;
            border: 3px solid var(--primary);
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
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            transform: translateX(5px);
            box-shadow: 0 4px 12px rgba(99, 102, 241, 0.3);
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
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            box-shadow: 0 2px 20px rgba(0,0,0,0.08);
            padding: 15px 0;
            border-radius: 16px;
            margin-bottom: 20px;
            border: 1px solid #e2e8f0;
        }

        .stat-card {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border-radius: 16px;
            padding: 25px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
            transition: all 0.3s ease;
            border: none;
            position: relative;
            overflow: hidden;
            border: 1px solid #f1f5f9;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 6px;
            height: 100%;
            background: var(--primary);
            border-radius: 16px 0 0 16px;
        }

        .stat-card:hover {
            transform: translateY(-8px);
            box-shadow: 0 12px 30px rgba(0,0,0,0.15);
        }

        .stat-card.danger::before { background: var(--danger); }
        .stat-card.warning::before { background: var(--warning); }
        .stat-card.success::before { background: var(--secondary); }
        .stat-card.info::before { background: var(--info); }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 800;
            margin-bottom: 5px;
            color: var(--dark);
            background: linear-gradient(135deg, var(--dark) 0%, #374151 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .stat-label {
            color: #64748b;
            font-size: 0.95rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .stat-icon {
            position: absolute;
            top: 20px;
            right: 20px;
            font-size: 2.2rem;
            opacity: 0.1;
            color: var(--primary);
        }

        .card {
            border: none;
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
            margin-bottom: 25px;
            transition: all 0.3s ease;
            border: 1px solid #f1f5f9;
        }

        .card:hover {
            box-shadow: 0 8px 30px rgba(0,0,0,0.12);
            transform: translateY(-2px);
        }

        .card-header {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border-bottom: 1px solid #e2e8f0;
            padding: 20px 25px;
            font-weight: 700;
            border-radius: 16px 16px 0 0 !important;
            font-size: 1.1rem;
        }

        .user-avatar {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 1.1rem;
            box-shadow: 0 4px 12px rgba(99, 102, 241, 0.3);
        }

        .btn-primary {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            border: none;
            padding: 12px 24px;
            border-radius: 12px;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(99, 102, 241, 0.3);
            transition: all 0.3s ease;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(99, 102, 241, 0.4);
        }

        .btn-success {
            background: linear-gradient(135deg, var(--secondary) 0%, #059669 100%);
            border: none;
            padding: 12px 24px;
            border-radius: 12px;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(16, 185, 129, 0.3);
        }

        .btn-info {
            background: linear-gradient(135deg, var(--info) 0%, #0891b2 100%);
            border: none;
            padding: 12px 24px;
            border-radius: 12px;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(6, 182, 212, 0.3);
        }

        .btn-warning {
            background: linear-gradient(135deg, var(--warning) 0%, #d97706 100%);
            border: none;
            padding: 12px 24px;
            border-radius: 12px;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(245, 158, 11, 0.3);
        }

        .badge {
            padding: 8px 14px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.8rem;
        }

        .table th {
            border-top: none;
            font-weight: 700;
            color: #64748b;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            background: #f8fafc;
            padding: 15px 12px;
        }

        .table td {
            padding: 15px 12px;
            vertical-align: middle;
            border-color: #f1f5f9;
        }

        .modal-content {
            border: none;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.2);
            overflow: hidden;
        }

        .modal-header {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border-bottom: 1px solid #e2e8f0;
            padding: 25px 30px;
            border-radius: 20px 20px 0 0 !important;
        }

        .modal-title {
            font-weight: 700;
            color: var(--dark);
        }

        .modal-body {
            padding: 30px;
        }

        .modal-footer {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            padding: 20px 30px;
            border-radius: 0 0 20px 20px;
        }

        .form-control {
            border-radius: 12px;
            padding: 12px 16px;
            border: 2px solid #e2e8f0;
            transition: all 0.3s ease;
            font-size: 0.95rem;
        }

        .form-control:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1);
            transform: translateY(-1px);
        }

        .form-label {
            font-weight: 600;
            color: #374151;
            margin-bottom: 8px;
            font-size: 0.9rem;
        }

        .hierarchy-item {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border-radius: 12px;
            padding: 20px;
            margin-bottom: 15px;
            border-left: 6px solid var(--primary);
            box-shadow: 0 2px 10px rgba(0,0,0,0.03);
            transition: all 0.3s ease;
        }

        .hierarchy-item:hover {
            box-shadow: 0 4px 20px rgba(0,0,0,0.08);
        }

        .hierarchy-item .district-item {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            border-radius: 10px;
            padding: 15px;
            margin: 10px 0;
            border-left: 4px solid var(--secondary);
            transition: all 0.3s ease;
        }

        .hierarchy-item .district-item:hover {
            transform: translateX(5px);
        }

        .hierarchy-item .town-item {
            background: linear-gradient(135deg, #f1f5f9 0%, #e2e8f0 100%);
            border-radius: 8px;
            padding: 12px 15px;
            margin: 8px 0 8px 25px;
            border-left: 3px solid var(--info);
            transition: all 0.3s ease;
        }

        .hierarchy-item .town-item:hover {
            transform: translateX(3px);
        }

        .add-more-btn {
            border: 2px dashed #cbd5e1;
            background: transparent;
            color: #64748b;
            padding: 12px;
            border-radius: 12px;
            transition: all 0.3s ease;
            font-weight: 500;
        }

        .add-more-btn:hover {
            border-color: var(--primary);
            color: var(--primary);
            background: rgba(99, 102, 241, 0.05);
            transform: translateY(-2px);
        }

        .coordinate-badge {
            font-size: 0.75rem;
            background: linear-gradient(135deg, #e2e8f0 0%, #cbd5e1 100%);
            color: #475569;
            border: 1px solid #cbd5e1;
        }

        .items-per-page {
            max-width: 120px;
            border-radius: 10px;
        }

        .pagination .page-link {
            border-radius: 10px;
            margin: 0 3px;
            border: 1px solid #e2e8f0;
            color: #64748b;
            font-weight: 500;
            transition: all 0.3s ease;
        }

        .pagination .page-link:hover {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
            transform: translateY(-1px);
        }

        .pagination .page-item.active .page-link {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            border-color: var(--primary);
            color: white;
        }

        .district-entry, .town-entry {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            transition: all 0.3s ease;
        }

        .district-entry:hover, .town-entry:hover {
            border-color: var(--primary);
            box-shadow: 0 4px 15px rgba(99, 102, 241, 0.1);
        }

        .bootstrap-select .dropdown-toggle {
            border-radius: 12px !important;
            padding: 12px 16px !important;
            border: 2px solid #e2e8f0 !important;
        }

        .bootstrap-select .dropdown-toggle:focus {
            border-color: var(--primary) !important;
            box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.1) !important;
        }

        .typeahead-dropdown {
            border-radius: 12px;
            border: 2px solid #e2e8f0;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
        }

        .typeahead-dropdown .dropdown-item {
            padding: 12px 16px;
            border-bottom: 1px solid #f1f5f9;
            transition: all 0.3s ease;
        }

        .typeahead-dropdown .dropdown-item:hover {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            transform: translateX(5px);
        }

        .search-container {
            position: relative;
        }

        .search-icon {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #64748b;
            z-index: 3;
        }

        .search-input {
            padding-left: 45px;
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
            .stat-card {
                margin-bottom: 15px;
            }
            .hierarchy-item .town-item {
                margin-left: 10px;
            }
        }

        /* Custom animations */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .fade-in {
            animation: fadeIn 0.5s ease-out;
        }

        /* Loading spinner */
        .spinner-border {
            width: 1.5rem;
            height: 1.5rem;
            border-width: 0.2em;
        }
    </style>
</head>
<body>
    <!-- Include Sidebar -->
    <?php include 'admin_sidebar.php'; ?>
    
    <!-- Main Content -->
    <div class="main-content">
        <!-- Navbar -->
        <nav class="navbar navbar-expand-lg navbar-custom">
            <div class="container-fluid">
                <div class="d-flex align-items-center">
                    <button class="btn btn-primary me-3 d-md-none" type="button" data-bs-toggle="collapse" data-bs-target="#sidebar">
                        <i class="bi bi-list"></i>
                    </button>
                    <h4 class="mb-0 text-dark fw-bold"><i class="bi bi-map me-2"></i>Regions Management</h4>
                </div>
                <div class="d-flex align-items-center">
                    <!-- Admin Quick Actions Dropdown -->
                    <?php if ($user_role === 'admin'): ?>
                    <div class="dropdown me-3">
                        <button class="btn btn-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                            <i class="bi bi-person-gear me-2"></i>Admin Actions
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-3">
                            <li>
                                <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#addAdminModal">
                                    <i class="bi bi-person-plus me-2"></i>Add Administrator
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#addSeniorOfficerModal">
                                    <i class="bi bi-person-badge me-2"></i>Add Senior Officer
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#uploadLogoModal">
                                    <i class="bi bi-upload me-2"></i>Upload System Logo
                                </a>
                            </li>
                        </ul>
                    </div>
                    <?php endif; ?>
                    
                    <div class="user-avatar me-2">
                        <?php echo $user_id_char; ?>
                    </div>
                    <div class="dropdown">
                        <a href="#" class="dropdown-toggle text-dark text-decoration-none fw-semibold" data-bs-toggle="dropdown">
                            <?php echo htmlspecialchars($user_full_name); ?>
                            <small class="text-muted d-block"><?php echo ucfirst($user_role); ?></small>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-3">
                            <li><a class="dropdown-item" href="#"><i class="bi bi-person me-2"></i>Profile</a></li>
                            <li><a class="dropdown-item" href="#"><i class="bi bi-gear me-2"></i>Settings</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Logout</a></li>
                        </ul>
                    </div>
                </div>
            </div>
        </nav>

        <!-- Alerts -->
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm border-0 fade-in" role="alert">
                <div class="d-flex align-items-center">
                    <i class="bi bi-check-circle-fill me-2 fs-5"></i>
                    <div class="flex-grow-1">
                        <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm border-0 fade-in" role="alert">
                <div class="d-flex align-items-center">
                    <i class="bi bi-exclamation-circle-fill me-2 fs-5"></i>
                    <div class="flex-grow-1">
                        <?php echo $_SESSION['error']; unset($_SESSION['error']); ?>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Items Per Page Selector -->
        <div class="card mb-4 fade-in">
            <div class="card-body py-3">
                <div class="row align-items-center">
                    <div class="col-md-6">
                        <h5 class="mb-0 text-dark"><i class="bi bi-sliders me-2"></i>Display Settings</h5>
                    </div>
                    <div class="col-md-6 text-end">
                        <form method="GET" class="d-inline-flex align-items-center">
                            <label class="me-2 mb-0 fw-semibold text-muted">Items per page:</label>
                            <select name="items" class="form-select items-per-page shadow-sm" onchange="this.form.submit()">
                                <option value="5" <?php echo $items_per_page == 5 ? 'selected' : ''; ?>>5</option>
                                <option value="10" <?php echo $items_per_page == 10 ? 'selected' : ''; ?>>10</option>
                                <option value="20" <?php echo $items_per_page == 20 ? 'selected' : ''; ?>>20</option>
                                <option value="50" <?php echo $items_per_page == 50 ? 'selected' : ''; ?>>50</option>
                                <option value="100" <?php echo $items_per_page == 100 ? 'selected' : ''; ?>>100</option>
                            </select>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="row mb-4 fade-in">
            <div class="col-xl-3 col-md-6">
                <div class="stat-card">
                    <div class="stat-number"><?php echo $total_regions; ?></div>
                    <div class="stat-label">Total Regions</div>
                    <i class="bi bi-map stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="stat-card info">
                    <div class="stat-number"><?php echo $total_districts; ?></div>
                    <div class="stat-label">Total Districts</div>
                    <i class="bi bi-pin-map stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="stat-card success">
                    <div class="stat-number"><?php echo $total_towns; ?></div>
                    <div class="stat-label">Total Towns</div>
                    <i class="bi bi-geo-alt stat-icon"></i>
                </div>
            </div>
            <div class="col-xl-3 col-md-6">
                <div class="stat-card warning">
                    <div class="stat-number">
                        <?php 
                        $regions_with_coords = 0;
                        foreach ($regions as $region) {
                            if (!empty($region['latitude']) && !empty($region['longitude'])) {
                                $regions_with_coords++;
                            }
                        }
                        echo $regions_with_coords;
                        ?>
                    </div>
                    <div class="stat-label">Regions with Coordinates</div>
                    <i class="bi bi-pin stat-icon"></i>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <?php if ($user_role === 'admin'): ?>
        <div class="row mb-4 fade-in">
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0 text-dark"><i class="bi bi-lightning me-2"></i>Quick Actions</h5>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-xl-4 col-md-6">
                                <button class="btn btn-primary w-100 py-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#addRegionModal">
                                    <i class="bi bi-plus-circle me-2"></i>Add New Region
                                </button>
                            </div>
                            <div class="col-xl-4 col-md-6">
                                <button class="btn btn-success w-100 py-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#addDistrictsModal">
                                    <i class="bi bi-plus-circle me-2"></i>Add Multiple Districts
                                </button>
                            </div>
                            <div class="col-xl-4 col-md-6">
                                <button class="btn btn-info w-100 py-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#addTownsModal">
                                    <i class="bi bi-plus-circle me-2"></i>Add Multiple Towns
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Regions Hierarchy -->
        <div class="card fade-in">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="text-dark"><i class="bi bi-diagram-3 me-2"></i>Regions Hierarchy</span>
                <div>
                    <span class="badge bg-primary">
                        <?php echo $total_regions; ?> regions, 
                        <?php echo $total_districts; ?> districts, 
                        <?php echo $total_towns; ?> towns
                    </span>
                    <?php if ($total_district_pages > 1 || $total_town_pages > 1): ?>
                    <small class="text-muted ms-2">(Showing <?php echo $items_per_page; ?> items per page)</small>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <?php if (empty($regions)): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-map display-1 d-block mb-3 opacity-25"></i>
                        <h4 class="fw-semibold">No regions found</h4>
                        <p class="mb-4">Add your first region to get started with geographical management.</p>
                        <?php if ($user_role === 'admin'): ?>
                        <button class="btn btn-primary btn-lg" data-bs-toggle="modal" data-bs-target="#addRegionModal">
                            <i class="bi bi-plus-circle me-2"></i>Add First Region
                        </button>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="row">
                        <?php foreach($regions as $region): 
                            $region_districts = $districts_by_region[$region['id']] ?? [];
                        ?>
                        <div class="col-lg-6 mb-4">
                            <div class="hierarchy-item">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <h5 class="mb-0 text-dark">
                                        <i class="bi bi-map me-2 text-primary"></i>
                                        <?php echo htmlspecialchars($region['name']); ?>
                                    </h5>
                                    <?php if ($user_role === 'admin'): ?>
                                    <div class="btn-group">
                                        <button class="btn btn-sm btn-outline-primary rounded-2" data-bs-toggle="modal" data-bs-target="#editRegionModal" 
                                                onclick="editRegion(<?php echo htmlspecialchars(json_encode($region)); ?>)">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger rounded-2" onclick="deleteRegion(<?php echo $region['id']; ?>, '<?php echo htmlspecialchars($region['name']); ?>')">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                
                                <?php if (!empty($region['description'])): ?>
                                    <p class="text-muted mb-3 ps-2 border-start border-3 border-light"><?php echo htmlspecialchars($region['description']); ?></p>
                                <?php endif; ?>
                                
                                <?php if (!empty($region['latitude']) && !empty($region['longitude'])): ?>
                                    <div class="mb-3">
                                        <span class="badge coordinate-badge">
                                            <i class="bi bi-geo-alt me-1"></i> 
                                            <?php echo number_format($region['latitude'], 4); ?>, 
                                            <?php echo number_format($region['longitude'], 4); ?>
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <!-- Districts for this region -->
                                <?php if (!empty($region_districts)): ?>
                                    <div class="mt-4">
                                        <h6 class="text-secondary mb-3 fw-semibold">
                                            <i class="bi bi-pin-map me-1"></i> Districts (<?php echo count($region_districts); ?>)
                                        </h6>
                                        <?php foreach($region_districts as $district): 
                                            $district_towns = $towns_by_district[$district['id']] ?? [];
                                        ?>
                                            <div class="district-item">
                                                <div class="d-flex justify-content-between align-items-start">
                                                    <div>
                                                        <strong class="text-dark"><?php echo htmlspecialchars($district['name']); ?></strong>
                                                        <?php if (!empty($district['latitude']) && !empty($district['longitude'])): ?>
                                                            <br>
                                                            <span class="badge coordinate-badge mt-1">
                                                                <i class="bi bi-geo-alt me-1"></i> 
                                                                <?php echo number_format($district['latitude'], 4); ?>, 
                                                                <?php echo number_format($district['longitude'], 4); ?>
                                                            </span>
                                                        <?php endif; ?>
                                                    </div>
                                                    <small class="text-muted fw-semibold"><?php echo count($district_towns); ?> towns</small>
                                                </div>
                                                
                                                <!-- Towns for this district -->
                                                <?php if (!empty($district_towns)): ?>
                                                    <div class="mt-3">
                                                        <?php foreach($district_towns as $town): ?>
                                                            <div class="town-item">
                                                                <div class="d-flex justify-content-between align-items-center">
                                                                    <div>
                                                                        <i class="bi bi-geo me-1 text-info"></i>
                                                                        <span class="fw-medium"><?php echo htmlspecialchars($town['name']); ?></span>
                                                                        <?php if (!empty($town['latitude']) && !empty($town['longitude'])): ?>
                                                                            <br>
                                                                            <span class="badge coordinate-badge mt-1">
                                                                                <i class="bi bi-geo-alt me-1"></i> 
                                                                                <?php echo number_format($town['latitude'], 4); ?>, 
                                                                                <?php echo number_format($town['longitude'], 4); ?>
                                                                            </span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="text-muted mt-2 text-center py-2 bg-light rounded">
                                                        <small><i class="bi bi-info-circle me-1"></i>No towns added yet</small>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="alert alert-light mt-3 text-center">
                                        <small class="text-muted">
                                            <i class="bi bi-info-circle me-1"></i>
                                            No districts added to this region yet.
                                        </small>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Pagination -->
                    <?php if ($total_district_pages > 1 || $total_town_pages > 1): ?>
                    <nav aria-label="Page navigation" class="mt-4">
                        <ul class="pagination justify-content-center">
                            <?php if ($current_page > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?page=<?php echo $current_page - 1; ?>&items=<?php echo $items_per_page; ?>">
                                        <i class="bi bi-chevron-left me-1"></i>Previous
                                    </a>
                                </li>
                            <?php endif; ?>
                            
                            <?php for ($i = 1; $i <= max($total_district_pages, $total_town_pages); $i++): ?>
                                <li class="page-item <?php echo $i == $current_page ? 'active' : ''; ?>">
                                    <a class="page-link" href="?page=<?php echo $i; ?>&items=<?php echo $items_per_page; ?>"><?php echo $i; ?></a>
                                </li>
                            <?php endfor; ?>
                            
                            <?php if ($current_page < max($total_district_pages, $total_town_pages)): ?>
                                <li class="page-item">
                                    <a class="page-link" href="?page=<?php echo $current_page + 1; ?>&items=<?php echo $items_per_page; ?>">
                                        Next<i class="bi bi-chevron-right ms-1"></i>
                                    </a>
                                </li>
                            <?php endif; ?>
                        </ul>
                    </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Regions Table (for admin) -->
        <?php if ($user_role === 'admin'): ?>
        <div class="card fade-in">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="text-dark"><i class="bi bi-table me-2"></i>Regions Management</span>
                <span class="badge bg-primary"><?php echo $total_regions; ?> regions</span>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>Region Name</th>
                                <th>Coordinates</th>
                                <th>Description</th>
                                <th>Districts</th>
                                <th>Towns</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($regions as $region): 
                                $region_districts = $districts_by_region[$region['id']] ?? [];
                                $total_towns = 0;
                                foreach ($region_districts as $district) {
                                    $district_towns = $towns_by_district[$district['id']] ?? [];
                                    $total_towns += count($district_towns);
                                }
                            ?>
                            <tr>
                                <td>
                                    <strong class="text-dark"><?php echo htmlspecialchars($region['name']); ?></strong>
                                </td>
                                <td>
                                    <?php if (!empty($region['latitude']) && !empty($region['longitude'])): ?>
                                        <span class="text-success fw-semibold">
                                            <i class="bi bi-geo-alt me-1"></i> 
                                            <?php echo number_format($region['latitude'], 4); ?>, 
                                            <?php echo number_format($region['longitude'], 4); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">No coordinates</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo !empty($region['description']) ? htmlspecialchars($region['description']) : '<span class="text-muted">No description</span>'; ?>
                                </td>
                                <td>
                                    <span class="badge bg-info"><?php echo count($region_districts); ?> districts</span>
                                </td>
                                <td>
                                    <span class="badge bg-success"><?php echo $total_towns; ?> towns</span>
                                </td>
                                <td>
                                    <div class="btn-group">
                                        <button class="btn btn-sm btn-outline-primary rounded-2" data-bs-toggle="modal" data-bs-target="#editRegionModal" 
                                                onclick="editRegion(<?php echo htmlspecialchars(json_encode($region)); ?>)">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger rounded-2" onclick="deleteRegion(<?php echo $region['id']; ?>, '<?php echo htmlspecialchars($region['name']); ?>')">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- ADMIN MODALS -->
    <!-- Add Admin Modal -->
    <div class="modal fade" id="addAdminModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Administrator</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Role</label>
                            <select class="form-select" name="role" required>
                                <option value="admin">Administrator</option>
                                <option value="senior officer">Senior Officer</option>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_admin" class="btn btn-primary">Add User</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Senior Officer Modal -->
    <div class="modal fade" id="addSeniorOfficerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Add New Senior Officer</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Full Name</label>
                            <input type="text" class="form-control" name="full_name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Email</label>
                            <input type="email" class="form-control" name="email" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Phone</label>
                            <input type="text" class="form-control" name="phone">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Password</label>
                            <input type="password" class="form-control" name="password" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Police Station</label>
                            <input type="text" class="form-control" name="police_station">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Region</label>
                            <select class="form-select" name="region_id">
                                <option value="">Select Region</option>
                                <?php foreach($regions as $region): ?>
                                    <option value="<?php echo $region['id']; ?>">
                                        <?php echo htmlspecialchars($region['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="add_senior_officer" class="btn btn-primary">Add Senior Officer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Upload Logo Modal -->
    <div class="modal fade" id="uploadLogoModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Upload System Logo</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="" enctype="multipart/form-data">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Select Logo Image</label>
                            <input type="file" class="form-control" name="logo" accept="image/*" required>
                            <div class="form-text">Recommended: Square image, PNG format with transparent background</div>
                        </div>
                        <?php 
                        // Get current logo for display
                        $current_logo = "";
                        try {
                            $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
                            $logo_stmt->execute();
                            $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
                            if ($logo_result && !empty($logo_result['setting_value'])) {
                                $current_logo = $logo_result['setting_value'];
                            }
                        } catch(PDOException $e) {
                            // Ignore error for display
                        }
                        ?>
                        <?php if (!empty($current_logo)): ?>
                        <div class="alert alert-info">
                            <strong>Current Logo:</strong><br>
                            <img src="<?php echo htmlspecialchars($current_logo); ?>" alt="Current Logo" style="max-height: 60px; margin-top: 10px;">
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Upload Logo</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- REGION MANAGEMENT MODALS -->
    <!-- Add Region Modal -->
    <?php if ($user_role === 'admin'): ?>
    <div class="modal fade" id="addRegionModal" tabindex="-1" aria-labelledby="addRegionModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addRegionModalLabel"><i class="bi bi-plus-circle me-2"></i>Add New Region</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="add_region" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Region Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name" required placeholder="Enter region name">
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Latitude</label>
                                    <input type="number" step="any" class="form-control" name="latitude" placeholder="e.g., 13.4534">
                                    <div class="form-text text-muted">Optional, but must be unique</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Longitude</label>
                                    <input type="number" step="any" class="form-control" name="longitude" placeholder="e.g., -16.5775">
                                    <div class="form-text text-muted">Optional, but must be unique</div>
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" rows="3" placeholder="Optional region description"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Add Region</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Multiple Districts Modal -->
    <div class="modal fade" id="addDistrictsModal" tabindex="-1" aria-labelledby="addDistrictsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addDistrictsModalLabel"><i class="bi bi-plus-circle me-2"></i>Add Multiple Districts</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="addDistrictsForm">
                    <input type="hidden" name="add_districts" value="1">
                    <div class="modal-body">
                        <div class="mb-4">
                            <label class="form-label">Select Region <span class="text-danger">*</span></label>
                            <select class="form-select" name="region_id" required>
                                <option value="">Choose a region...</option>
                                <?php foreach($regions as $region): ?>
                                    <option value="<?php echo $region['id']; ?>"><?php echo htmlspecialchars($region['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">District Information</label>
                            <div id="district-inputs">
                                <div class="district-entry card p-3 mb-3">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <label class="form-label">District Name <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" name="district_data[0][name]" placeholder="Enter district name" required>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Latitude</label>
                                            <input type="number" step="any" class="form-control" name="district_data[0][latitude]" placeholder="e.g., 13.4534">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Longitude</label>
                                            <input type="number" step="any" class="form-control" name="district_data[0][longitude]" placeholder="e.g., -16.5775">
                                        </div>
                                    </div>
                                    <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-district" style="display: none;">
                                        <i class="bi bi-trash me-1"></i>Remove
                                    </button>
                                </div>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm mt-2" onclick="addMoreDistrictInputs()">
                                <i class="bi bi-plus-circle me-1"></i>Add More Districts
                            </button>
                        </div>
                        
                        <div class="alert alert-info border-0">
                            <div class="d-flex">
                                <i class="bi bi-info-circle me-2 fs-5"></i>
                                <div>
                                    <small class="fw-semibold">District names must be unique within the same region. Coordinates must be unique across all districts.</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">Add Districts</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Add Multiple Towns Modal -->
    <div class="modal fade" id="addTownsModal" tabindex="-1" aria-labelledby="addTownsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="addTownsModalLabel"><i class="bi bi-plus-circle me-2"></i>Add Multiple Towns</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="" id="addTownsForm">
                    <input type="hidden" name="add_towns" value="1">
                    <div class="modal-body">
                        <div class="mb-4">
                            <label class="form-label">Select District <span class="text-danger">*</span></label>
                            <div class="search-container">
                                <i class="bi bi-search search-icon"></i>
                                <input type="text" class="form-control search-input" id="districtSearch" placeholder="Search for a district..." 
                                       data-bs-toggle="dropdown" aria-expanded="false" autocomplete="off">
                                <input type="hidden" name="district_id" id="selectedDistrictId">
                                <ul class="dropdown-menu typeahead-dropdown w-100" id="districtDropdown" aria-labelledby="districtSearch">
                                    <?php foreach($all_districts_for_typeahead as $district): ?>
                                        <li>
                                            <a class="dropdown-item" href="#" data-district-id="<?php echo $district['id']; ?>">
                                                <div class="fw-semibold"><?php echo htmlspecialchars($district['name']); ?></div>
                                                <small class="text-muted"><?php echo htmlspecialchars($district['region_name']); ?> Region</small>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <div class="form-text text-muted">Start typing to search for districts</div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">Town Information</label>
                            <div id="town-inputs">
                                <div class="town-entry card p-3 mb-3">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <label class="form-label">Town Name <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" name="town_data[0][name]" placeholder="Enter town name" required>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Latitude</label>
                                            <input type="number" step="any" class="form-control" name="town_data[0][latitude]" placeholder="e.g., 13.4534">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Longitude</label>
                                            <input type="number" step="any" class="form-control" name="town_data[0][longitude]" placeholder="e.g., -16.5775">
                                        </div>
                                    </div>
                                    <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-town" style="display: none;">
                                        <i class="bi bi-trash me-1"></i>Remove
                                    </button>
                                </div>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm mt-2" onclick="addMoreTownInputs()">
                                <i class="bi bi-plus-circle me-1"></i>Add More Towns
                            </button>
                        </div>
                        
                        <div class="alert alert-info border-0">
                            <div class="d-flex">
                                <i class="bi bi-info-circle me-2 fs-5"></i>
                                <div>
                                    <small class="fw-semibold">Town names must be unique within the same district. Coordinates must be unique across all towns.</small>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-info">Add Towns</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Edit Region Modal -->
    <div class="modal fade" id="editRegionModal" tabindex="-1" aria-labelledby="editRegionModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="editRegionModalLabel"><i class="bi bi-pencil me-2"></i>Edit Region</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="">
                    <input type="hidden" name="region_id" id="edit_region_id">
                    <input type="hidden" name="edit_region" value="1">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Region Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="name" id="edit_name" required>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Latitude</label>
                                    <input type="number" step="any" class="form-control" name="latitude" id="edit_latitude">
                                    <div class="form-text text-muted">Optional, but must be unique</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label class="form-label">Longitude</label>
                                    <input type="number" step="any" class="form-control" name="longitude" id="edit_longitude">
                                    <div class="form-text text-muted">Optional, but must be unique</div>
                                </div>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Description</label>
                            <textarea class="form-control" name="description" id="edit_description" rows="3"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Update Region</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- Bootstrap Select JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap-select@1.14.0-beta3/dist/js/bootstrap-select.min.js"></script>
    
    <script>
        let districtCounter = 1;
        let townCounter = 1;

        // Function to add more district input fields
        function addMoreDistrictInputs() {
            const container = document.getElementById('district-inputs');
            const newEntry = document.createElement('div');
            newEntry.className = 'district-entry card p-3 mb-3 fade-in';
            newEntry.innerHTML = `
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">District Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="district_data[${districtCounter}][name]" placeholder="Enter district name" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Latitude</label>
                        <input type="number" step="any" class="form-control" name="district_data[${districtCounter}][latitude]" placeholder="e.g., 13.4534">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Longitude</label>
                        <input type="number" step="any" class="form-control" name="district_data[${districtCounter}][longitude]" placeholder="e.g., -16.5775">
                    </div>
                </div>
                <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-district" onclick="this.parentElement.remove(); updateRemoveButtons('district');">
                    <i class="bi bi-trash me-1"></i>Remove
                </button>
            `;
            container.appendChild(newEntry);
            districtCounter++;
            updateRemoveButtons('district');
        }

        // Function to add more town input fields
        function addMoreTownInputs() {
            const container = document.getElementById('town-inputs');
            const newEntry = document.createElement('div');
            newEntry.className = 'town-entry card p-3 mb-3 fade-in';
            newEntry.innerHTML = `
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Town Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="town_data[${townCounter}][name]" placeholder="Enter town name" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Latitude</label>
                        <input type="number" step="any" class="form-control" name="town_data[${townCounter}][latitude]" placeholder="e.g., 13.4534">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Longitude</label>
                        <input type="number" step="any" class="form-control" name="town_data[${townCounter}][longitude]" placeholder="e.g., -16.5775">
                    </div>
                </div>
                <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-town" onclick="this.parentElement.remove(); updateRemoveButtons('town');">
                    <i class="bi bi-trash me-1"></i>Remove
                </button>
            `;
            container.appendChild(newEntry);
            townCounter++;
            updateRemoveButtons('town');
        }

        // Function to update remove buttons visibility
        function updateRemoveButtons(type) {
            const container = document.getElementById(type + '-inputs');
            const entries = container.getElementsByClassName(type + '-entry');
            
            for (let i = 0; i < entries.length; i++) {
                const removeBtn = entries[i].querySelector('.remove-' + type);
                if (entries.length > 1) {
                    removeBtn.style.display = 'block';
                } else {
                    removeBtn.style.display = 'none';
                }
            }
        }

        // Initialize remove buttons when modals are shown
        document.getElementById('addDistrictsModal').addEventListener('show.bs.modal', function () {
            districtCounter = 1;
            updateRemoveButtons('district');
        });

        document.getElementById('addTownsModal').addEventListener('show.bs.modal', function () {
            townCounter = 1;
            updateRemoveButtons('town');
        });

        // Reset forms when modals are hidden
        document.getElementById('addDistrictsModal').addEventListener('hidden.bs.modal', function () {
            document.getElementById('addDistrictsForm').reset();
            const container = document.getElementById('district-inputs');
            container.innerHTML = `
                <div class="district-entry card p-3 mb-3">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">District Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="district_data[0][name]" placeholder="Enter district name" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Latitude</label>
                            <input type="number" step="any" class="form-control" name="district_data[0][latitude]" placeholder="e.g., 13.4534">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Longitude</label>
                            <input type="number" step="any" class="form-control" name="district_data[0][longitude]" placeholder="e.g., -16.5775">
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-district" style="display: none;">
                        <i class="bi bi-trash me-1"></i>Remove
                    </button>
                </div>
            `;
        });

        document.getElementById('addTownsModal').addEventListener('hidden.bs.modal', function () {
            document.getElementById('addTownsForm').reset();
            const container = document.getElementById('town-inputs');
            container.innerHTML = `
                <div class="town-entry card p-3 mb-3">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label">Town Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="town_data[0][name]" placeholder="Enter town name" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Latitude</label>
                            <input type="number" step="any" class="form-control" name="town_data[0][latitude]" placeholder="e.g., 13.4534">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Longitude</label>
                            <input type="number" step="any" class="form-control" name="town_data[0][longitude]" placeholder="e.g., -16.5775">
                        </div>
                    </div>
                    <button type="button" class="btn btn-outline-danger btn-sm mt-2 remove-town" style="display: none;">
                        <i class="bi bi-trash me-1"></i>Remove
                    </button>
                </div>
            `;
            // Reset district search
            document.getElementById('districtSearch').value = '';
            document.getElementById('selectedDistrictId').value = '';
        });

        // Typeahead functionality for district search
        document.addEventListener('DOMContentLoaded', function() {
            const districtSearch = document.getElementById('districtSearch');
            const districtDropdown = document.getElementById('districtDropdown');
            const selectedDistrictId = document.getElementById('selectedDistrictId');
            
            if (districtSearch) {
                districtSearch.addEventListener('input', function() {
                    const searchTerm = this.value.toLowerCase();
                    const dropdownItems = districtDropdown.querySelectorAll('.dropdown-item');
                    let hasVisibleItems = false;
                    
                    dropdownItems.forEach(item => {
                        const districtName = item.querySelector('.fw-semibold').textContent.toLowerCase();
                        const regionName = item.querySelector('.text-muted').textContent.toLowerCase();
                        const searchText = districtName + ' ' + regionName;
                        
                        if (searchText.includes(searchTerm)) {
                            item.style.display = 'block';
                            hasVisibleItems = true;
                        } else {
                            item.style.display = 'none';
                        }
                    });
                    
                    // Show/hide dropdown based on search results
                    if (searchTerm.length > 0 && hasVisibleItems) {
                        new bootstrap.Dropdown(districtDropdown).show();
                    } else {
                        new bootstrap.Dropdown(districtDropdown).hide();
                    }
                });
                
                // Handle district selection
                districtDropdown.querySelectorAll('.dropdown-item').forEach(item => {
                    item.addEventListener('click', function(e) {
                        e.preventDefault();
                        const districtId = this.getAttribute('data-district-id');
                        const districtName = this.querySelector('.fw-semibold').textContent;
                        const regionName = this.querySelector('.text-muted').textContent;
                        
                        districtSearch.value = `${districtName} (${regionName})`;
                        selectedDistrictId.value = districtId;
                        
                        new bootstrap.Dropdown(districtDropdown).hide();
                    });
                });
                
                // Close dropdown when clicking outside
                document.addEventListener('click', function(e) {
                    if (!districtSearch.contains(e.target) && !districtDropdown.contains(e.target)) {
                        new bootstrap.Dropdown(districtDropdown).hide();
                    }
                });
            }
        });

        // Region management functions
        function editRegion(region) {
            document.getElementById('edit_region_id').value = region.id;
            document.getElementById('edit_name').value = region.name;
            document.getElementById('edit_latitude').value = region.latitude || '';
            document.getElementById('edit_longitude').value = region.longitude || '';
            document.getElementById('edit_description').value = region.description || '';
        }

        function deleteRegion(regionId, regionName) {
            if (confirm(`Are you sure you want to delete the region "${regionName}"? This action cannot be undone.`)) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                const regionIdInput = document.createElement('input');
                regionIdInput.type = 'hidden';
                regionIdInput.name = 'region_id';
                regionIdInput.value = regionId;
                
                const submitInput = document.createElement('input');
                submitInput.type = 'hidden';
                submitInput.name = 'delete_region';
                submitInput.value = '1';
                
                form.appendChild(regionIdInput);
                form.appendChild(submitInput);
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Auto-refresh page every 60 seconds to show real-time updates
        setInterval(() => {
            window.location.reload();
        }, 60000);
    </script>
</body>
</html>