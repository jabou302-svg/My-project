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

// Handle mark as read action
if (isset($_GET['mark_read']) && is_numeric($_GET['mark_read'])) {
    $notification_id = $_GET['mark_read'];
    $mark_read_sql = "UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?";
    $mark_read_stmt = $pdo->prepare($mark_read_sql);
    $mark_read_stmt->execute([$notification_id, $user_id]);
    
    // Redirect to avoid resubmission
    header('Location: senior_officer_notifications.php');
    exit();
}

// Handle mark all as read action
if (isset($_GET['mark_all_read'])) {
    $mark_all_sql = "UPDATE notifications SET is_read = 1 WHERE user_id = ?";
    $mark_all_stmt = $pdo->prepare($mark_all_sql);
    $mark_all_stmt->execute([$user_id]);
    
    // Redirect to avoid resubmission
    header('Location: senior_officer_notifications.php');
    exit();
}

// Handle delete action
if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $notification_id = $_GET['delete'];
    $delete_sql = "DELETE FROM notifications WHERE id = ? AND user_id = ?";
    $delete_stmt = $pdo->prepare($delete_sql);
    $delete_stmt->execute([$notification_id, $user_id]);
    
    // Redirect to avoid resubmission
    header('Location: senior_officer_notifications.php');
    exit();
}

// Handle clear all read action
if (isset($_GET['clear_read'])) {
    $clear_sql = "DELETE FROM notifications WHERE user_id = ? AND is_read = 1";
    $clear_stmt = $pdo->prepare($clear_sql);
    $clear_stmt->execute([$user_id]);
    
    // Redirect to avoid resubmission
    header('Location: senior_officer_notifications.php');
    exit();
}

// Get notifications with pagination
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 10;
$offset = ($page - 1) * $per_page;

// Get total notifications count
$count_sql = "SELECT COUNT(*) as total FROM notifications WHERE user_id = ?";
$count_stmt = $pdo->prepare($count_sql);
$count_stmt->execute([$user_id]);
$total_notifications = $count_stmt->fetch()['total'];
$total_pages = ceil($total_notifications / $per_page);

// Get notifications
$notifications_sql = "SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT ? OFFSET ?";
$notifications_stmt = $pdo->prepare($notifications_sql);
$notifications_stmt->bindValue(1, $user_id, PDO::PARAM_INT);
$notifications_stmt->bindValue(2, $per_page, PDO::PARAM_INT);
$notifications_stmt->bindValue(3, $offset, PDO::PARAM_INT);
$notifications_stmt->execute();
$notifications = $notifications_stmt->fetchAll();

// Get unread count for badge
$unread_sql = "SELECT COUNT(*) as unread_count FROM notifications WHERE user_id = ? AND is_read = 0";
$unread_stmt = $pdo->prepare($unread_sql);
$unread_stmt->execute([$user_id]);
$unread_count = $unread_stmt->fetch()['unread_count'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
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
        .notification-item {
            border-left: 4px solid #007bff;
            transition: all 0.3s ease;
        }
        .notification-item.unread {
            background-color: #f0f8ff;
            border-left-color: #dc3545;
        }
        .notification-item:hover {
            transform: translateX(5px);
            box-shadow: 0 4px 8px rgba(0,0,0,0.1);
        }
        .notification-time {
            font-size: 0.875rem;
            color: #6c757d;
        }
        .badge-unread {
            background-color: #dc3545;
        }
        .action-buttons .btn {
            padding: 0.25rem 0.5rem;
            font-size: 0.875rem;
        }
        .empty-state {
            text-align: center;
            padding: 3rem;
            color: #6c757d;
        }
        .empty-state i {
            font-size: 4rem;
            margin-bottom: 1rem;
            color: #dee2e6;
        }
        .filter-buttons .btn-group {
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }
        .page-item.active .page-link {
            background-color: #1e293b;
            border-color: #1e293b;
        }
        .page-link {
            color: #1e293b;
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
                <!-- Page Header -->
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h1 class="h3 mb-1">
                            <i class="fas fa-bell text-warning"></i> Notifications
                        </h1>
                        <p class="text-muted mb-0">Stay updated with system activities and alerts</p>
                    </div>
                    <div class="d-flex gap-2">
                        <?php if ($unread_count > 0): ?>
                            <span class="badge bg-danger fs-6"><?= $unread_count ?> Unread</span>
                        <?php endif; ?>
                        <div class="btn-group">
                            <button type="button" class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown">
                                <i class="fas fa-cog"></i> Actions
                            </button>
                            <ul class="dropdown-menu">
                                <?php if ($unread_count > 0): ?>
                                    <li>
                                        <a class="dropdown-item" href="?mark_all_read=1">
                                            <i class="fas fa-check-double text-success"></i> Mark All as Read
                                        </a>
                                    </li>
                                <?php endif; ?>
                                <li>
                                    <a class="dropdown-item" href="?clear_read=1" onclick="return confirm('Are you sure you want to clear all read notifications?')">
                                        <i class="fas fa-trash text-danger"></i> Clear Read Notifications
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- Statistics Cards -->
                <div class="row mb-4">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card border-start border-primary border-4">
                            <div class="card-body">
                                <div class="d-flex align-items-center">
                                    <div class="flex-grow-1">
                                        <h5 class="card-title text-primary">Total</h5>
                                        <h2 class="mb-0"><?= $total_notifications ?></h2>
                                    </div>
                                    <div class="flex-shrink-0">
                                        <i class="fas fa-bell fa-2x text-primary opacity-25"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card border-start border-danger border-4">
                            <div class="card-body">
                                <div class="d-flex align-items-center">
                                    <div class="flex-grow-1">
                                        <h5 class="card-title text-danger">Unread</h5>
                                        <h2 class="mb-0"><?= $unread_count ?></h2>
                                    </div>
                                    <div class="flex-shrink-0">
                                        <i class="fas fa-envelope fa-2x text-danger opacity-25"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card border-start border-success border-4">
                            <div class="card-body">
                                <div class="d-flex align-items-center">
                                    <div class="flex-grow-1">
                                        <h5 class="card-title text-success">Read</h5>
                                        <h2 class="mb-0"><?= $total_notifications - $unread_count ?></h2>
                                    </div>
                                    <div class="flex-shrink-0">
                                        <i class="fas fa-check-circle fa-2x text-success opacity-25"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card border-start border-info border-4">
                            <div class="card-body">
                                <div class="d-flex align-items-center">
                                    <div class="flex-grow-1">
                                        <h5 class="card-title text-info">This Page</h5>
                                        <h2 class="mb-0"><?= count($notifications) ?></h2>
                                    </div>
                                    <div class="flex-shrink-0">
                                        <i class="fas fa-list fa-2x text-info opacity-25"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Filter Buttons -->
                <div class="row mb-4">
                    <div class="col-12">
                        <div class="filter-buttons">
                            <div class="btn-group" role="group">
                                <a href="senior_officer_notifications.php" class="btn btn-outline-primary">
                                    <i class="fas fa-list"></i> All Notifications
                                </a>
                                <a href="senior_officer_notifications.php?filter=unread" class="btn btn-outline-danger">
                                    <i class="fas fa-envelope"></i> Unread Only
                                </a>
                                <a href="senior_officer_notifications.php?filter=read" class="btn btn-outline-success">
                                    <i class="fas fa-check-circle"></i> Read Only
                                </a>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Notifications List -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-list-alt"></i> Notifications List
                            <?php if ($unread_count > 0): ?>
                                <span class="badge bg-danger ms-2"><?= $unread_count ?> New</span>
                            <?php endif; ?>
                        </h5>
                    </div>
                    <div class="card-body p-0">
                        <?php if (empty($notifications)): ?>
                            <div class="empty-state">
                                <i class="fas fa-bell-slash"></i>
                                <h4>No Notifications</h4>
                                <p class="text-muted">You're all caught up! No notifications at the moment.</p>
                            </div>
                        <?php else: ?>
                            <div class="list-group list-group-flush">
                                <?php foreach ($notifications as $notification): ?>
                                    <div class="list-group-item notification-item <?= $notification['is_read'] ? '' : 'unread' ?>">
                                        <div class="row align-items-center">
                                            <div class="col-md-8">
                                                <div class="d-flex align-items-start">
                                                    <div class="flex-shrink-0 me-3">
                                                        <?php if (!$notification['is_read']): ?>
                                                            <span class="badge badge-unread rounded-pill p-1">
                                                                <i class="fas fa-circle fa-xs"></i>
                                                            </span>
                                                        <?php else: ?>
                                                            <i class="fas fa-check-circle text-success"></i>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="flex-grow-1">
                                                        <p class="mb-1"><?= htmlspecialchars($notification['message']) ?></p>
                                                        <small class="notification-time">
                                                            <i class="fas fa-clock"></i> 
                                                            <?= date('M j, Y g:i A', strtotime($notification['created_at'])) ?>
                                                        </small>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-4">
                                                <div class="action-buttons d-flex justify-content-end gap-2">
                                                    <?php if (!$notification['is_read']): ?>
                                                        <a href="?mark_read=<?= $notification['id'] ?>" 
                                                           class="btn btn-success btn-sm" 
                                                           title="Mark as Read">
                                                            <i class="fas fa-check"></i>
                                                        </a>
                                                    <?php endif; ?>
                                                    <a href="?delete=<?= $notification['id'] ?>" 
                                                       class="btn btn-danger btn-sm" 
                                                       title="Delete"
                                                       onclick="return confirm('Are you sure you want to delete this notification?')">
                                                        <i class="fas fa-trash"></i>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Pagination -->
                <?php if ($total_pages > 1): ?>
                <div class="row mt-4">
                    <div class="col-12">
                        <nav aria-label="Notifications pagination">
                            <ul class="pagination justify-content-center">
                                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                    <a class="page-link" href="?page=<?= $page - 1 ?>" aria-label="Previous">
                                        <span aria-hidden="true">&laquo;</span>
                                    </a>
                                </li>
                                
                                <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                                    <li class="page-item <?= $i == $page ? 'active' : '' ?>">
                                        <a class="page-link" href="?page=<?= $i ?>"><?= $i ?></a>
                                    </li>
                                <?php endfor; ?>
                                
                                <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                                    <a class="page-link" href="?page=<?= $page + 1 ?>" aria-label="Next">
                                        <span aria-hidden="true">&raquo;</span>
                                    </a>
                                </li>
                            </ul>
                        </nav>
                        <div class="text-center text-muted">
                            <small>Showing <?= count($notifications) ?> of <?= $total_notifications ?> notifications</small>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Quick Actions -->
                <div class="row mt-4">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-bolt"></i> Quick Actions
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="row">
                                    <div class="col-md-4 text-center mb-3">
                                        <a href="senior_officer_dashboard.php" class="btn btn-outline-primary w-100">
                                            <i class="fas fa-tachometer-alt"></i><br>
                                            Dashboard
                                        </a>
                                    </div>
                                    <div class="col-md-4 text-center mb-3">
                                        <a href="senior_officer_reports.php" class="btn btn-outline-success w-100">
                                            <i class="fas fa-chart-bar"></i><br>
                                            Reports
                                        </a>
                                    </div>
                                    <div class="col-md-4 text-center mb-3">
                                        <a href="senior_officer_crime_reports.php" class="btn btn-outline-warning w-100">
                                            <i class="fas fa-clipboard-list"></i><br>
                                            Crime Reports
                                        </a>
                                    </div>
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
        // Auto-refresh notifications every 30 seconds
        setInterval(function() {
            // Only refresh if user is on notifications page and there are unread notifications
            if (window.location.pathname.includes('notifications')) {
                window.location.reload();
            }
        }, 30000);

        // Mark notification as read when clicked
        document.addEventListener('DOMContentLoaded', function() {
            const notificationItems = document.querySelectorAll('.notification-item');
            
            notificationItems.forEach(item => {
                item.addEventListener('click', function(e) {
                    // Don't trigger if user clicked on action buttons
                    if (!e.target.closest('.action-buttons')) {
                        const markReadBtn = this.querySelector('a[href*="mark_read"]');
                        if (markReadBtn) {
                            window.location.href = markReadBtn.href;
                        }
                    }
                });
            });

            // Add smooth animations
            const notifications = document.querySelectorAll('.notification-item');
            notifications.forEach((notification, index) => {
                notification.style.animationDelay = (index * 0.1) + 's';
                notification.classList.add('animate__animated', 'animate__fadeInUp');
            });
        });

        // Show notification count in tab title
        document.addEventListener('DOMContentLoaded', function() {
            const unreadCount = <?= $unread_count ?>;
            if (unreadCount > 0) {
                document.title = `(${unreadCount}) Notifications - Crime Management System`;
            }
        });
    </script>
</body>
</html>