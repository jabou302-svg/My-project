<?php
session_start();

// Database configuration for maintenance check
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";

// Maintenance mode check function
function checkMaintenanceMode() {
    global $host, $db_name, $username, $password;
    
    try {
        $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
        $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Check if maintenance mode is enabled
        $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode'");
        $stmt->execute();
        $maintenance_mode = $stmt->fetchColumn();
        
        if ($maintenance_mode && $maintenance_mode == '1') {
            // Get allowed IPs
            $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'allowed_ips'");
            $stmt->execute();
            $allowed_ips = $stmt->fetchColumn();
            $allowed_ips_array = $allowed_ips ? array_map('trim', explode(',', $allowed_ips)) : [];
            
            // Get current user's IP
            $user_ip = $_SERVER['REMOTE_ADDR'];
            
            // Check if user is allowed (admin or whitelisted IP)
            $is_allowed = false;
            
            // Check if user is logged in as admin
            if (isset($_SESSION['user_id']) && $_SESSION['role'] === 'admin') {
                $is_allowed = true;
            }
            
            // Check if user's IP is in allowed list
            if (in_array($user_ip, $allowed_ips_array)) {
                $is_allowed = true;
            }
            
            // If user is not allowed, redirect to maintenance page
            if (!$is_allowed) {
                header("Location: maintenance.php");
                exit();
            }
        }
        
        $conn = null;
        
    } catch(PDOException $e) {
        // If DB connection fails, log error but don't break the site
        error_log("Maintenance check error: " . $e->getMessage());
    }
}

// Execute maintenance mode check
checkMaintenanceMode();

// Database connection and data retrieval
function getSystemLogo() {
    $logoPath = '';    
    // Database configuration
    $servername = "localhost";
    $username = "root"; // Default AMPPS username
    $password = "novirus123"; // Default AMPPS password
    $dbname = "crime_management_system";
    
    // Create connection
    $conn = new mysqli($servername, $username, $password, $dbname);
    
    // Check connection
    if ($conn->connect_error) {
        // If connection fails, return default logo
        return getDefaultLogo();
    }
    
    // Query to get logo from system_settings table
    $sql = "SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'";
    $result = $conn->query($sql);
    
    if ($result && $result->num_rows > 0) {
        $row = $result->fetch_assoc();
        $logoPath = $row['setting_value'];
        
        // Check if the file actually exists
        if (!empty($logoPath) && file_exists($logoPath)) {
            $conn->close();
            return $logoPath;
        }
    }
    
    $conn->close();
    
    // Return default logo if no custom logo is set or file doesn't exist
    return getDefaultLogo();
}

function getDefaultLogo() {
    return 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTAwIiBoZWlnaHQ9IjEwMCIgdmlld0JveD0iMCAwIDEwMCAxMDAiIGZpbGw9Im5vbmUiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyI+PGNpcmNsZSBjeD0iNTAiIGN5PSI1MCIgcj0iNDgiIGZpbGw9IiM2MzY2ZjEiLz48cGF0aCBkPSJNNTAuNSAzMEM0Mi40OTE0IDMwIDM2IDM2LjQ5MTQgMzYgNDQuNVY2MEMzNiA2OC4wMDg2IDQyLjQ5MTQgNzQuNSA1MC41IDc0LjVDNTguNTA4NiA3NC41IDY1IDY4LjAwODYgNjUgNjBWNDQuNUM2NSAzNi40OTE0IDU4LjUwODYgMzAgNTAuNSAzMFoiIGZpbGw9IndoaXRlIi8+PHBhdGggZD0iTTUzIDQ3SDQ4VjUzSDUzVjU5SDQ4VjY1SDUzVjcxSDQ4Vjc3SDUzVjgzSDQ4Vjg5SDUzVjk1SDQ4VjEwMUg1M1oiIGZpbGw9IndoaXRlIi8+PC9zdmc+';
}

function getSystemStatistics() {
    $stats = [
        'total_users' => 0,
        'officers' => 0,
        'crime_reports' => 0,
        'solved_cases' => 0
    ];
    
    // Database configuration
    $servername = "localhost";
    $username = "root";
    $password = "novirus123";
    $dbname = "crime_management_system";
    
    // Create connection
    $conn = new mysqli($servername, $username, $password, $dbname);
    
    // Check connection
    if ($conn->connect_error) {
        return $stats;
    }
    
    try {
        // Total registered users (excluding admins)
        $sql = "SELECT COUNT(*) as total FROM users WHERE role = 'officer'";
        $result = $conn->query($sql);
        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stats['total_users'] = $row['total'];
        }
        
        // Total law enforcement officers (verified officers)
        $sql = "SELECT COUNT(*) as total FROM users WHERE role = 'officer' AND approval_status = 'Verified'";
        $result = $conn->query($sql);
        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stats['officers'] = $row['total'];
        }
        
        // Total crime reports
        $sql = "SELECT COUNT(*) as total FROM crime_reports";
        $result = $conn->query($sql);
        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stats['crime_reports'] = $row['total'];
        }
        
        // Total solved cases
        $sql = "SELECT COUNT(*) as total FROM crime_reports WHERE status = 'Solved'";
        $result = $conn->query($sql);
        if ($result && $result->num_rows > 0) {
            $row = $result->fetch_assoc();
            $stats['solved_cases'] = $row['total'];
        }
        
    } catch (Exception $e) {
        // If any query fails, return default stats
        error_log("Error fetching statistics: " . $e->getMessage());
    }
    
    $conn->close();
    return $stats;
}

// Get the logo path and statistics
$logoPath = getSystemLogo();
$statistics = getSystemStatistics();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>The Gambia Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Animate.css -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css">
    <!-- AOS CSS (Animate On Scroll) -->
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #6366f1;
            --primary-dark: #4f46e5;
            --primary-light: #818cf8;
            --secondary: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
            --info: #06b6d4;
            --dark: #1f2937;
            --light: #f8fafc;
            --gradient: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            --gradient-light: linear-gradient(135deg, var(--primary-light) 0%, var(--primary) 100%);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: #334155;
            background-color: #f8fafc;
            overflow-x: hidden;
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
        }

        ::-webkit-scrollbar-track {
            background: #f1f1f1;
        }

        ::-webkit-scrollbar-thumb {
            background: var(--primary);
            border-radius: 10px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background: var(--primary-dark);
        }

        /* Navigation */
        .navbar {
            padding: 1rem 0;
            transition: all 0.3s ease;
            backdrop-filter: blur(10px);
            background: rgba(255, 255, 255, 0.95);
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05);
        }

        .navbar.scrolled {
            padding: 0.5rem 0;
            background: rgba(255, 255, 255, 0.98);
            box-shadow: 0 5px 20px rgba(0, 0, 0, 0.1);
        }

        .nav-link {
            font-weight: 500;
            margin: 0 0.5rem;
            position: relative;
            transition: all 0.3s ease;
        }

        .nav-link::after {
            content: '';
            position: absolute;
            width: 0;
            height: 2px;
            bottom: 0;
            left: 0;
            background: var(--primary);
            transition: width 0.3s ease;
        }

        .nav-link:hover::after,
        .nav-link.active::after {
            width: 100%;
        }

        /* Logo Styling */
        .logo-container {
            display: flex;
            align-items: center;
        }

        .round-logo {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--primary);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }

        .footer-logo {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            object-fit: cover;
            border: 3px solid white;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
            margin-bottom: 1rem;
        }

        /* Hero Section */
        .hero-section {
            background: var(--gradient);
            color: white;
            padding: 120px 0 100px;
            position: relative;
            overflow: hidden;
            min-height: 100vh;
            display: flex;
            align-items: center;
        }

        .hero-section::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: url('data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMTAwJSIgaGVpZ2h0PSIxMDAlIiB2aWV3Qm94PSIwIDAgMTI4MCAxNDAiIHByZXNlcnZlQXNwZWN0UmF0aW89Im5vbmUiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyI+PGcgZmlsbD0iIzAwMDAwMCIgZmlsbC1vcGFjaXR5PSIwLjEiPjxwYXRoIGQ9Ik0wIDEyODU0MCAwNzQwIDE0MCAxMjgwIDcyVjBIMFYxMjhaIi8+PC9nPjwvc3ZnPg==');
            background-size: cover;
            opacity: 0.1;
        }

        .hero-content {
            position: relative;
            z-index: 2;
        }

        .hero-title {
            font-size: 3.5rem;
            font-weight: 700;
            margin-bottom: 1.5rem;
            line-height: 1.2;
        }

        .hero-subtitle {
            font-size: 1.25rem;
            margin-bottom: 2rem;
            opacity: 0.9;
            line-height: 1.6;
        }

        .hero-buttons {
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
        }

        .btn-hero {
            padding: 0.75rem 2rem;
            border-radius: 50px;
            font-weight: 600;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
            z-index: 1;
        }

        .btn-hero-primary {
            background: white;
            color: var(--primary);
            border: 2px solid white;
        }

        .btn-hero-primary:hover {
            background: transparent;
            color: white;
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(0, 0, 0, 0.2);
        }

        .btn-hero-outline {
            background: transparent;
            color: white;
            border: 2px solid rgba(255, 255, 255, 0.5);
        }

        .btn-hero-outline:hover {
            background: white;
            color: var(--primary);
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(0, 0, 0, 0.2);
        }

        /* Professional Survey Button Animation */
        .survey-btn-container {
            margin-top: 2rem;
            text-align: center;
        }

        .btn-survey {
            background: grey;
            color: white;
            border: none;
            padding: 1rem 2.5rem;
            border-radius: 30px;
            font-weight: 600;
            font-size: 1.1rem;
            position: relative;
            overflow: hidden;
            z-index: 1;
            box-shadow: 0 4px 15px rgba(16, 185, 129, 0.3);
            transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
        }

        .btn-survey::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: #1f2937;
            z-index: -1;
            transition: all 0.4s ease;
        }

        .btn-survey:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 25px rgba(16, 185, 129, 0.4);
            
        }

        .btn-survey:hover::before {
            transform: scale(1.05);
        }

        .btn-survey:active {
            transform: translateY(-1px);
            box-shadow: 0 4px 15px rgba(16, 185, 129, 0.4);
        }

        .floating-shapes {
            position: absolute;
            width: 100%;
            height: 100%;
            top: 0;
            left: 0;
            overflow: hidden;
            z-index: 1;
        }

        .shape {
            position: absolute;
            opacity: 0.1;
            border-radius: 50%;
            background: white;
            animation: float 15s infinite linear;
        }

        .shape-1 {
            width: 100px;
            height: 100px;
            top: 10%;
            left: 10%;
            animation-delay: 0s;
        }

        .shape-2 {
            width: 150px;
            height: 150px;
            top: 60%;
            left: 80%;
            animation-delay: 2s;
            animation-duration: 20s;
        }

        .shape-3 {
            width: 70px;
            height: 70px;
            top: 80%;
            left: 20%;
            animation-delay: 4s;
            animation-duration: 18s;
        }

        .shape-4 {
            width: 120px;
            height: 120px;
            top: 30%;
            left: 70%;
            animation-delay: 6s;
            animation-duration: 25s;
        }

        @keyframes float {
            0% {
                transform: translateY(0) rotate(0deg);
            }
            50% {
                transform: translateY(-20px) rotate(180deg);
            }
            100% {
                transform: translateY(0) rotate(360deg);
            }
        }

        /* Section Styling */
        .section {
            padding: 100px 0;
        }

        .section-title {
            position: relative;
            margin-bottom: 3rem;
            text-align: center;
            font-weight: 700;
        }

        .section-title::after {
            content: '';
            position: absolute;
            bottom: -15px;
            left: 50%;
            transform: translateX(-50%);
            width: 80px;
            height: 4px;
            background: var(--primary);
            border-radius: 2px;
        }

        /* Feature Cards */
        .feature-card {
            background: white;
            border-radius: 16px;
            padding: 2.5rem 2rem;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            transition: all 0.4s ease;
            border: none;
            height: 100%;
            position: relative;
            overflow: hidden;
            z-index: 1;
        }

        .feature-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: var(--gradient-light);
            opacity: 0;
            transition: opacity 0.4s ease;
            z-index: -1;
        }

        .feature-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            color: white;
        }

        .feature-card:hover::before {
            opacity: 1;
        }

        .feature-card:hover .feature-icon,
        .feature-card:hover .feature-title,
        .feature-card:hover .feature-text {
            color: white;
        }

        .feature-icon {
            font-size: 3rem;
            margin-bottom: 1.5rem;
            color: var(--primary);
            transition: all 0.4s ease;
        }

        .feature-title {
            font-weight: 600;
            margin-bottom: 1rem;
            transition: all 0.4s ease;
        }

        .feature-text {
            color: #64748b;
            transition: all 0.4s ease;
        }

        /* Statistics Cards */
        .stat-card {
            background: white;
            border-radius: 16px;
            padding: 2.5rem 2rem;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            transition: all 0.4s ease;
            border: none;
            position: relative;
            overflow: hidden;
            text-align: center;
            z-index: 1;
        }

        .stat-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: var(--primary);
            transition: height 0.4s ease;
            z-index: -1;
        }

        .stat-card:hover::before {
            height: 100%;
        }

        .stat-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            color: white;
        }

        .stat-card:hover .stat-number,
        .stat-card:hover .stat-label,
        .stat-card:hover .stat-icon {
            color: white;
        }

        .stat-number {
            font-size: 2.5rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            color: var(--dark);
            transition: all 0.4s ease;
        }

        .stat-label {
            color: #64748b;
            font-size: 1rem;
            font-weight: 500;
            transition: all 0.4s ease;
        }

        .stat-icon {
            font-size: 3rem;
            margin-bottom: 1rem;
            color: var(--primary);
            transition: all 0.4s ease;
        }

        /* Video Section */
        .video-section {
            background: var(--gradient);
            color: white;
            position: relative;
            overflow: hidden;
        }

        .video-container {
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
            transition: all 0.4s ease;
            background: rgba(0, 0, 0, 0.3);
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.1);
        }

        .video-container:hover {
            transform: translateY(-5px);
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.3);
        }

        .video-placeholder {
            width: 100%;
            height: 400px;
            background: rgba(0, 0, 0, 0.2);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            border-radius: 16px;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .video-placeholder:hover {
            background: rgba(0, 0, 0, 0.3);
        }

        .play-button {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.2);
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1.5rem;
            transition: all 0.3s ease;
        }

        .play-button i {
            font-size: 2rem;
            color: white;
            margin-left: 5px;
        }

        .video-placeholder:hover .play-button {
            transform: scale(1.1);
            background: rgba(255, 255, 255, 0.3);
        }

        /* Buttons */
        .btn-primary {
            background: var(--primary);
            border: none;
            padding: 0.75rem 2rem;
            border-radius: 50px;
            font-weight: 500;
            transition: all 0.3s ease;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(99, 102, 241, 0.3);
        }

        .btn-outline-primary {
            border: 2px solid var(--primary);
            color: var(--primary);
            padding: 0.75rem 2rem;
            border-radius: 50px;
            font-weight: 500;
            transition: all 0.3s ease;
        }

        .btn-outline-primary:hover {
            background: var(--primary);
            color: white;
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(99, 102, 241, 0.3);
        }

        /* Map Container */
        .map-container {
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.1);
            transition: all 0.4s ease;
        }

        .map-container:hover {
            transform: translateY(-5px);
            box-shadow: 0 15px 40px rgba(0, 0, 0, 0.15);
        }

        #homeMap {
            height: 400px;
            width: 100%;
        }

        /* Footer */
        footer {
            background: var(--dark);
            color: white;
            padding: 80px 0 30px;
        }

        .footer-title {
            font-weight: 600;
            margin-bottom: 1.5rem;
            position: relative;
            display: inline-block;
        }

        .footer-title::after {
            content: '';
            position: absolute;
            bottom: -8px;
            left: 0;
            width: 40px;
            height: 3px;
            background: var(--primary);
        }

        .footer-link {
            color: rgba(255, 255, 255, 0.7);
            text-decoration: none;
            transition: all 0.3s ease;
            display: block;
            margin-bottom: 0.5rem;
        }

        .footer-link:hover {
            color: white;
            transform: translateX(5px);
        }

        .social-links {
            display: flex;
            gap: 1rem;
            margin-top: 1.5rem;
        }

        .social-link {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.1);
            color: white;
            text-decoration: none;
            transition: all 0.3s ease;
        }

        .social-link:hover {
            background: var(--primary);
            transform: translateY(-3px);
        }

        .footer-bottom {
            border-top: 1px solid rgba(255, 255, 255, 0.1);
            padding-top: 2rem;
            margin-top: 3rem;
        }

        /* Modal */
        .modal-content {
            border-radius: 16px;
            border: none;
            overflow: hidden;
        }

        .modal-header {
            background: var(--gradient);
            color: white;
            border-bottom: none;
        }

        .modal-body {
            padding: 0;
        }

        /* Round Image Styling */
        .round-image {
            border-radius: 50%;
            object-fit: cover;
            border: 3px solid white;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
        }

        /* Responsive Adjustments */
        @media (max-width: 768px) {
            .hero-title {
                font-size: 2.5rem;
            }
            
            .hero-buttons {
                flex-direction: column;
                align-items: flex-start;
            }
            
            .btn-hero {
                width: 100%;
                text-align: center;
            }
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-light fixed-top">
        <div class="container">
            <a class="navbar-brand" href="#">
                <div class="logo-container">
                    <!-- Dynamic Logo from Database -->
                    <img id="navbar-logo" class="round-logo" src="<?php echo $logoPath; ?>" alt="Crime Management System Logo">
                    <span class="ms-2 fw-bold text-primary d-none d-sm-inline">Crime Management</span>
                </div>
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link active" href="#">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#about">About</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#features">Features</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#video">How to Use</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#statistics">Statistics</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="#contact">Contact</a>
                    </li>
                    <li class="nav-item ms-2">
                        <a class="btn btn-outline-primary" href="login.php">Login</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
    
    <!-- Hero Section -->
    <section class="hero-section">
        <div class="floating-shapes">
            <div class="shape shape-1"></div>
            <div class="shape shape-2"></div>
            <div class="shape shape-3"></div>
            <div class="shape shape-4"></div>
        </div>
        <div class="container">
            <div class="row align-items-center">
                <div class="col-lg-6 hero-content" data-aos="fade-right" data-aos-duration="1000">
                    <h1 class="hero-title">The Gambia Crime Management System</h1>
                    <p class="hero-subtitle">A comprehensive platform for crime reporting, management, and analysis across The Gambia. Enhancing public safety through technology and community engagement.</p>
                    <div class="hero-buttons">
                        <a href="login.php" class="btn btn-hero btn-hero-primary">Report a Crime</a>
                        <a href="#features" class="btn btn-hero btn-hero-outline">Learn More</a>
                    </div>
                    <div class="survey-btn-container">
                        <a href="surveys.php" class="btn btn-survey">
                            <i class="bi bi-clipboard-check"></i>
                            Participate in Surveys
                        </a>
                    </div>
                </div>
                <div class="col-lg-6 text-center" data-aos="fade-left" data-aos-duration="1000" data-aos-delay="200">
                    <img src="download.jpg" alt="Crime Management System" class="img-fluid round-image" style="width: 500px; height: 500px;">
                </div>
            </div>
        </div>
    </section>

    <!-- About Section -->
    <section id="about" class="section bg-light">
        <div class="container">
            <h2 class="section-title" data-aos="fade-up">About the System</h2>
            <div class="row">
                <div class="col-lg-6 mb-4" data-aos="fade-right" data-aos-duration="800">
                    <p class="lead">The Gambia Crime Management System is a state-of-the-art platform designed to enhance public safety and law enforcement efficiency across all regions of The Gambia.</p>
                    <p>Our system provides a centralized platform for crime reporting, investigation tracking, and data analysis. It enables law enforcement agencies, government officials, and the public to work together in creating safer communities.</p>
                    <p>Through advanced analytics and real-time reporting, we're transforming how crime data is collected, analyzed, and utilized to inform policy decisions and resource allocation.</p>
                    <div class="mt-4">
                        <a href="#" class="btn btn-primary me-2">Learn More</a>
                        <a href="#" class="btn btn-outline-primary">View Demo</a>
                    </div>
                </div>
                <div class="col-lg-6" data-aos="fade-left" data-aos-duration="800" data-aos-delay="200">
                    <div class="map-container">
                        <div id="homeMap"></div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Features Section -->
    <section id="features" class="section">
        <div class="container">
            <h2 class="section-title" data-aos="fade-up">System Features</h2>
            <div class="row g-4">
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="0">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-exclamation-triangle"></i>
                        </div>
                        <h4 class="feature-title">Crime Reporting</h4>
                        <p class="feature-text">Secure and anonymous crime reporting system accessible to all citizens. Report incidents with precise location data and multimedia evidence.</p>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="100">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-map"></i>
                        </div>
                        <h4 class="feature-title">Crime Mapping</h4>
                        <p class="feature-text">Interactive maps showing crime hotspots and trends across all regions of The Gambia. Visualize crime patterns and distribution.</p>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="200">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-bar-chart"></i>
                        </div>
                        <h4 class="feature-title">Analytics & Reporting</h4>
                        <p class="feature-text">Comprehensive analytics dashboard with detailed crime statistics, trends analysis, and automated report generation.</p>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="0">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-shield-check"></i>
                        </div>
                        <h4 class="feature-title">Officer Management</h4>
                        <p class="feature-text">Complete officer management system with role-based access, performance tracking, and resource allocation tools.</p>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="100">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-clock-history"></i>
                        </div>
                        <h4 class="feature-title">Case Management</h4>
                        <p class="feature-text">Streamlined case management from initial report to resolution. Track investigation progress and maintain complete case histories.</p>
                    </div>
                </div>
                <div class="col-md-6 col-lg-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="200">
                    <div class="feature-card">
                        <div class="feature-icon">
                            <i class="bi bi-geo-alt"></i>
                        </div>
                        <h4 class="feature-title">Regional Coverage</h4>
                        <p class="feature-text">Comprehensive coverage of all administrative regions of The Gambia with localized crime data and regional analysis.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Video Tutorial Section -->
    <section id="video" class="section video-section">
        <div class="container">
            <h2 class="section-title text-white" data-aos="fade-up">How to Use the System</h2>
            <p class="text-center text-white mb-5" data-aos="fade-up" data-aos-delay="100">Watch our tutorial to learn how to navigate and use the Crime Management System effectively</p>
            
            <div class="row justify-content-center">
                <div class="col-lg-10" data-aos="zoom-in" data-aos-duration="800">
                    <div class="video-container p-4">
                        <div class="video-placeholder" data-bs-toggle="modal" data-bs-target="#videoModal">
                            <div class="play-button">
                                <i class="bi bi-play-fill"></i>
                            </div>
                            <h4 class="mb-2">System Tutorial Video</h4>
                            <p class="text-center">Click to watch a step-by-step guide on using the platform</p>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="row mt-5">
                <div class="col-md-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="0">
                    <div class="text-center text-white p-4">
                        <div class="mb-3">
                            <i class="bi bi-person-plus" style="font-size: 2.5rem;"></i>
                        </div>
                        <h5>Create Account</h5>
                        <p>Register as a citizen or law enforcement officer to access the system</p>
                    </div>
                </div>
                <div class="col-md-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="100">
                    <div class="text-center text-white p-4">
                        <div class="mb-3">
                            <i class="bi bi-file-earmark-text" style="font-size: 2.5rem;"></i>
                        </div>
                        <h5>Submit Reports</h5>
                        <p>File crime reports with detailed information and location data</p>
                    </div>
                </div>
                <div class="col-md-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="200">
                    <div class="text-center text-white p-4">
                        <div class="mb-3">
                            <i class="bi bi-graph-up" style="font-size: 2.5rem;"></i>
                        </div>
                        <h5>Track Progress</h5>
                        <p>Monitor the status of your reports and view crime statistics</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Statistics Section -->
    <section id="statistics" class="section bg-light">
        <div class="container">
            <h2 class="section-title" data-aos="fade-up">System Statistics</h2>
            <div class="row g-4">
                <div class="col-md-6 col-lg-3" data-aos="fade-up" data-aos-duration="800" data-aos-delay="0">
                    <div class="stat-card">
                        <i class="bi bi-people stat-icon"></i>
                        <div class="stat-number"><?php echo $statistics['total_users']; ?></div>
                        <div class="stat-label">Registered Officers</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3" data-aos="fade-up" data-aos-duration="800" data-aos-delay="100">
                    <div class="stat-card">
                        <i class="bi bi-shield-check stat-icon"></i>
                        <div class="stat-number"><?php echo $statistics['officers']; ?></div>
                        <div class="stat-label">Verified Officers</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3" data-aos="fade-up" data-aos-duration="800" data-aos-delay="200">
                    <div class="stat-card">
                        <i class="bi bi-file-earmark-text stat-icon"></i>
                        <div class="stat-number"><?php echo $statistics['crime_reports']; ?></div>
                        <div class="stat-label">Crime Reports</div>
                    </div>
                </div>
                <div class="col-md-6 col-lg-3" data-aos="fade-up" data-aos-duration="800" data-aos-delay="300">
                    <div class="stat-card">
                        <i class="bi bi-check-circle stat-icon"></i>
                        <div class="stat-number"><?php echo $statistics['solved_cases']; ?></div>
                        <div class="stat-label">Cases Resolved</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Call to Action -->
    <section class="section" style="background: var(--gradient); color: white;">
        <div class="container text-center">
            <h2 class="mb-4" data-aos="fade-up">Ready to Make a Difference?</h2>
            <p class="lead mb-4" data-aos="fade-up" data-aos-delay="100">Join us in creating safer communities across The Gambia</p>
            <div class="d-flex flex-wrap justify-content-center gap-3" data-aos="fade-up" data-aos-delay="200">
                <a href="login.php" class="btn btn-light btn-lg">Report a Crime</a>
                <a href="login.php" class="btn btn-outline-light btn-lg">Officer Login</a>
            </div>
        </div>
    </section>

    <!-- Footer -->
    <footer id="contact">
        <div class="container">
            <div class="row">
                <div class="col-lg-4 mb-4" data-aos="fade-up" data-aos-duration="800">
                    <!-- Dynamic Logo from Database -->
                    <img id="footer-logo" class="footer-logo" src="<?php echo $logoPath; ?>" alt="Crime Management System Logo">
                    <h4 class="text-white mb-3">Crime Management System</h4>
                    <p class="text-light">A comprehensive platform for crime reporting, management, and analysis across The Gambia.</p>
                    <div class="social-links">
                        <a href="https://facebook.com" class="social-link" target="_blank"><i class="bi bi-facebook"></i></a>
                        <a href="https://twitter.com" class="social-link" target="_blank"><i class="bi bi-twitter"></i></a>
                        <a href="https://instagram.com" class="social-link" target="_blank"><i class="bi bi-instagram"></i></a>
                        <a href="https://linkedin.com" class="social-link" target="_blank"><i class="bi bi-linkedin"></i></a>
                    </div>
                </div>
                <div class="col-lg-2 col-md-6 mb-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="100">
                    <h5 class="footer-title">Quick Links</h5>
                    <a href="#" class="footer-link">Home</a>
                    <a href="#about" class="footer-link">About</a>
                    <a href="#features" class="footer-link">Features</a>
                    <a href="#video" class="footer-link">How to Use</a>
                    <a href="#statistics" class="footer-link">Statistics</a>
                </div>
                <div class="col-lg-3 col-md-6 mb-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="200">
                    <h5 class="footer-title">Resources</h5>
                    <a href="#" class="footer-link">Emergency Contacts</a>
                    <a href="prevention.php" class="footer-link">Crime Prevention Tips</a>
                    <a href="#" class="footer-link">Community Programs</a>
                    <a href="#" class="footer-link">Law Enforcement Directory</a>
                </div>
                <div class="col-lg-3 col-md-6 mb-4" data-aos="fade-up" data-aos-duration="800" data-aos-delay="300">
                    <h5 class="footer-title">Contact Us</h5>
                    <div class="text-light">
                        <p class="mb-2"><i class="bi bi-geo-alt me-2"></i> Police Headquarters, Banjul</p>
                        <p class="mb-2"><i class="bi bi-telephone me-2"></i> +220 123 4567</p>
                        <p class="mb-2"><i class="bi bi-envelope me-2"></i> info@gambiagov.gm</p>
                        <p><i class="bi bi-clock me-2"></i> 24/7 Emergency Services</p>
                    </div>
                </div>
            </div>
            <div class="footer-bottom">
                <div class="row">
                    <div class="col-md-6 text-center text-md-start">
                        <p class="text-light mb-0">&copy; 2023 The Gambia Crime Management System. All rights reserved.</p>
                    </div>
                    <div class="col-md-6 text-center text-md-end">
                        <p class="text-light mb-0">Designed for safer communities</p>
                    </div>
                </div>
            </div>
        </div>
    </footer>

    <!-- Video Modal -->
    <div class="modal fade" id="videoModal" tabindex="-1" aria-labelledby="videoModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="videoModalLabel">Crime Management System Tutorial</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="ratio ratio-16x9">
                        <iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" title="System Tutorial" allowfullscreen></iframe>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <!-- AOS JS (Animate On Scroll) -->
    <script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
    <!-- Leaflet JS for Map -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    
    <script>
        // Initialize AOS (Animate On Scroll)
        AOS.init({
            duration: 800,
            once: true,
            offset: 100
        });

        // Navbar scroll effect
        window.addEventListener('scroll', function() {
            const navbar = document.querySelector('.navbar');
            if (window.scrollY > 50) {
                navbar.classList.add('scrolled');
            } else {
                navbar.classList.remove('scrolled');
            }
        });

        // Initialize Map
        const map = L.map('homeMap').setView([13.4432, -15.3101], 8);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);

        // Add markers for major regions in The Gambia
        const regions = [
            { name: 'Banjul', lat: 13.4534, lng: -16.5775 },
            { name: 'Kanifing', lat: 13.4534, lng: -16.6915 },
            { name: 'Brikama', lat: 13.2714, lng: -16.6494 },
            { name: 'Mansa Konko', lat: 13.4667, lng: -15.5500 },
            { name: 'Kerewan', lat: 13.4900, lng: -16.0900 },
            { name: 'Kuntaur', lat: 13.6700, lng: -14.8900 },
            { name: 'Janjanbureh', lat: 13.5333, lng: -14.7667 },
            { name: 'Basse Santa Su', lat: 13.3100, lng: -14.2200 }
        ];

        regions.forEach(region => {
            L.marker([region.lat, region.lng]).addTo(map)
                .bindPopup(`<b>${region.name}</b><br>Regional Crime Data Available`);
        });

        // Smooth scrolling for navigation links
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                const target = document.querySelector(this.getAttribute('href'));
                if (target) {
                    target.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                }
            });
        });

        // Counter animation for statistics
        const counters = document.querySelectorAll('.stat-number');
        const speed = 200;

        const animateCounters = () => {
            counters.forEach(counter => {
                const target = +counter.innerText;
                const count = +counter.innerText;
                const increment = target / speed;
                
                if(count < target) {
                    counter.innerText = Math.ceil(count + increment);
                    setTimeout(animateCounters, 1);
                } else {
                    counter.innerText = target;
                }
            });
        };

        // Trigger counter animation when statistics section is in view
        const observer = new IntersectionObserver((entries) => {
            entries.forEach(entry => {
                if (entry.isIntersecting) {
                    animateCounters();
                    observer.unobserve(entry.target);
                }
            });
        }, { threshold: 0.5 });

        observer.observe(document.getElementById('statistics'));
    </script>
</body>
</html>