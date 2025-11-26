<?php
session_start();
// Set maintenance HTTP status
http_response_code(503);
header("Retry-After: 3600"); // Retry after 1 hour

// Security headers
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Maintenance Mode - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        body {
            background: linear-gradient(135deg, #1f2937 0%, #1f2937 100%);
            color: white;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .maintenance-container {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            border-radius: 15px;
            padding: 40px;
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
            border: 1px solid rgba(255, 255, 255, 0.18);
            text-align: center;
            max-width: 600px;
        }
        .maintenance-icon {
            font-size: 4rem;
            margin-bottom: 20px;
            color: #f59e0b;
        }
        .admin-login-btn {
            background: #1a73e8;
            border: none;
            color: white;
            padding: 10px 20px;
            border-radius: 8px;
            text-decoration: none;
            display: inline-block;
            margin-top: 20px;
            transition: background 0.3s ease;
        }
        .admin-login-btn:hover {
            background: #0d62d9;
            color: white;
        }
    </style>
</head>
<body>
    <div class="maintenance-container">
        <div class="maintenance-icon">
            <i class="bi bi-tools"></i>
        </div>
        <h1>System Under Maintenance</h1>
        <p class="lead">The Crime Management System is currently undergoing scheduled maintenance to improve your experience.</p>
        
        <div class="alert alert-warning mt-4">
            <i class="bi bi-info-circle me-2"></i>
            <strong>Notice:</strong> Only administrators and authorized personnel can access the system during this time.
        </div>
        
        <div class="mt-4">
            <p>Expected to be back online soon. Thank you for your patience.</p>
            
            <?php if (isset($_SESSION['user_id']) && $_SESSION['role'] !== 'admin'): ?>
                <div class="alert alert-info mt-3">
                    <i class="bi bi-person me-2"></i>
                    You are logged in as a non-admin user. Please wait for maintenance to complete.
                </div>
            <?php endif; ?>
            
            <!-- Show admin login link for non-logged in admins -->
            <?php if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin'): ?>
                <div class="mt-4">
                    <p>Are you an administrator?</p>
                    <a href="login.php" class="admin-login-btn">
                        <i class="bi bi-box-arrow-in-right me-2"></i>Admin Login
                    </a>
                </div>
            <?php endif; ?>
        </div>
        
        <div class="mt-4 text-muted">
            <small>
                <i class="bi bi-clock me-1"></i>
                Maintenance started: <?php echo date('F j, Y, g:i a'); ?>
            </small>
        </div>
    </div>
</body>
</html>