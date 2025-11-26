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
    if (isset($_POST['submit_ticket'])) {
        $subject = $_POST['subject'];
        $category = $_POST['category'];
        $priority = $_POST['priority'];
        $description = $_POST['description'];
        
        // Insert new help request (using existing help_requests table)
        $sql = "INSERT INTO help_requests (user_id, subject, category, priority, description, status, created_at) 
                VALUES (?, ?, ?, ?, ?, 'open', NOW())";
        $stmt = $pdo->prepare($sql);
        
        if ($stmt->execute([$user_id, $subject, $category, $priority, $description])) {
            $_SESSION['success_message'] = "Help request submitted successfully!";
            
            // Log the activity
            logActivity($pdo, $user_id, 'Help request submitted', "Submitted help request: $subject (Category: $category, Priority: $priority)");
        } else {
            $_SESSION['error_message'] = "Failed to submit help request. Please try again.";
        }
        
        header('Location: senior_officer_help_Support.php');
        exit();
    }
    
    if (isset($_POST['update_ticket'])) {
        $ticket_id = $_POST['ticket_id'];
        $status = $_POST['status'];
        $user_response = $_POST['user_response'] ?? '';
        
        // Update help request status and add user response
        $sql = "UPDATE help_requests SET status = ?, admin_notes = CONCAT(COALESCE(admin_notes, ''), '\n\nUser Update: ', ?), updated_at = NOW() WHERE id = ? AND user_id = ?";
        $stmt = $pdo->prepare($sql);
        
        if ($stmt->execute([$status, $user_response, $ticket_id, $user_id])) {
            $_SESSION['success_message'] = "Request updated successfully!";
            
            // Log the activity
            logActivity($pdo, $user_id, 'Help request updated', "Updated help request #$ticket_id status to $status");
        } else {
            $_SESSION['error_message'] = "Failed to update request. Please try again.";
        }
        
        header('Location: senior_officer_help_Support.php');
        exit();
    }
}

// Get user's help requests (using existing help_requests table)
$tickets_sql = "SELECT * FROM help_requests WHERE user_id = ? ORDER BY created_at DESC";
$tickets_stmt = $pdo->prepare($tickets_sql);
$tickets_stmt->execute([$user_id]);
$user_tickets = $tickets_stmt->fetchAll();

// Get request statistics
$stats_sql = "SELECT 
    COUNT(*) as total_requests,
    SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open_requests,
    SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_requests,
    SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) as resolved_requests,
    SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed_requests
    FROM help_requests 
    WHERE user_id = ?";
$stats_stmt = $pdo->prepare($stats_sql);
$stats_stmt->execute([$user_id]);
$request_stats = $stats_stmt->fetch();

// Get FAQ data - Create a temporary FAQ array since we don't have an faqs table
$faqs = [
    'General' => [
        [
            'question' => 'How do I create a new crime report?',
            'answer' => 'Navigate to the Crime Reports section and click on "Create New Report". Fill in all required fields including crime type, location, description, and reporter information.'
        ],
        [
            'question' => 'How can I update a case status?',
            'answer' => 'Go to the Case Management section, find the case you want to update, and click on the status dropdown to change it to Under Investigation, Solved, Closed, or Dismissed.'
        ]
    ],
    'Technical' => [
        [
            'question' => 'What should I do if I forget my password?',
            'answer' => 'Click on the "Forgot Password" link on the login page. You will receive an email with instructions to reset your password.'
        ],
        [
            'question' => 'How do I generate analytical reports?',
            'answer' => 'Go to the Analytics Dashboard and use the report generation feature. You can filter by date range, region, and crime type, then export in CSV or PDF format.'
        ]
    ],
    'System Features' => [
        [
            'question' => 'Can I assign cases to other officers?',
            'answer' => 'Yes, as a senior officer you can assign cases to other officers through the Case Management section by selecting an officer from the dropdown menu.'
        ],
        [
            'question' => 'How do I view regional crime statistics?',
            'answer' => 'Use the Analytics Dashboard to view crime distribution by region, crime type, and status. You can also generate detailed reports for specific time periods.'
        ]
    ]
];

// Calculate percentages for statistics
$total_requests = $request_stats['total_requests'] ?? 0;
$open_percentage = $total_requests > 0 ? round(($request_stats['open_requests'] / $total_requests) * 100, 1) : 0;
$in_progress_percentage = $total_requests > 0 ? round(($request_stats['in_progress_requests'] / $total_requests) * 100, 1) : 0;
$resolved_percentage = $total_requests > 0 ? round(($request_stats['resolved_requests'] / $total_requests) * 100, 1) : 0;
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Help & Support - Crime Management System</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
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
        .ticket-status-open { background-color: #d1ecf1; border-left: 4px solid #0dcaf0; }
        .ticket-status-in_progress { background-color: #fff3cd; border-left: 4px solid #ffc107; }
        .ticket-status-resolved { background-color: #d4edda; border-left: 4px solid #198754; }
        .ticket-status-closed { background-color: #f8d7da; border-left: 4px solid #dc3545; }
        .priority-high { color: #dc3545; font-weight: bold; }
        .priority-medium { color: #fd7e14; font-weight: bold; }
        .priority-low { color: #198754; font-weight: bold; }
        .priority-urgent { color: #dc3545; font-weight: bold; background-color: #ffe6e6; padding: 2px 6px; border-radius: 4px; }
        .faq-category {
            margin-bottom: 2rem;
        }
        .accordion-button:not(.collapsed) {
            background-color: #e7f1ff;
            color: #0c63e4;
        }
        .resource-card {
            transition: transform 0.2s ease-in-out;
            height: 100%;
        }
        .resource-card:hover {
            transform: translateY(-5px);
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
                    <h1 class="h2">Help & Support</h1>
                    <div class="btn-toolbar mb-2 mb-md-0">
                        <button class="btn btn-primary btn-responsive" data-bs-toggle="modal" data-bs-target="#newTicketModal">
                            <i class="fas fa-plus-circle"></i> New Help Request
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

                <!-- Support Statistics -->
                <div class="row">
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-primary"><?= $request_stats['total_requests'] ?? 0 ?></div>
                            <div class="stat-label">Total Requests</div>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-warning"><?= $request_stats['open_requests'] ?? 0 ?></div>
                            <div class="stat-label">Open Requests</div>
                            <small class="text-muted"><?= $open_percentage ?>% of total</small>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-info"><?= $request_stats['in_progress_requests'] ?? 0 ?></div>
                            <div class="stat-label">In Progress</div>
                            <small class="text-muted"><?= $in_progress_percentage ?>% of total</small>
                        </div>
                    </div>
                    <div class="col-xl-3 col-md-6 mb-4">
                        <div class="card stat-card">
                            <div class="stat-number text-success"><?= $request_stats['resolved_requests'] ?? 0 ?></div>
                            <div class="stat-label">Resolved</div>
                            <small class="text-muted"><?= $resolved_percentage ?>% of total</small>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- FAQ Section -->
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-question-circle"></i> Frequently Asked Questions
                                </h5>
                            </div>
                            <div class="card-body">
                                <?php if (!empty($faqs)): ?>
                                    <div class="accordion" id="faqAccordion">
                                        <?php $faq_index = 0; ?>
                                        <?php foreach ($faqs as $category => $category_faqs): ?>
                                            <div class="faq-category">
                                                <h6 class="text-primary mb-3"><?= htmlspecialchars($category) ?></h6>
                                                <?php foreach ($category_faqs as $faq): ?>
                                                    <div class="accordion-item">
                                                        <h2 class="accordion-header" id="faqHeading<?= $faq_index ?>">
                                                            <button class="accordion-button collapsed" type="button" 
                                                                    data-bs-toggle="collapse" 
                                                                    data-bs-target="#faqCollapse<?= $faq_index ?>" 
                                                                    aria-expanded="false" 
                                                                    aria-controls="faqCollapse<?= $faq_index ?>">
                                                                <?= htmlspecialchars($faq['question']) ?>
                                                            </button>
                                                        </h2>
                                                        <div id="faqCollapse<?= $faq_index ?>" 
                                                             class="accordion-collapse collapse" 
                                                             aria-labelledby="faqHeading<?= $faq_index ?>" 
                                                             data-bs-parent="#faqAccordion">
                                                            <div class="accordion-body">
                                                                <?= nl2br(htmlspecialchars($faq['answer'])) ?>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <?php $faq_index++; ?>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="text-center text-muted py-4">
                                        <i class="fas fa-info-circle fa-3x mb-3"></i>
                                        <p>No FAQs available at the moment.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <!-- Quick Support Resources -->
                    <div class="col-lg-6 mb-4">
                        <div class="card">
                            <div class="card-header">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-life-ring"></i> Quick Support Resources
                                </h5>
                            </div>
                            <div class="card-body">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="card resource-card bg-light border-0">
                                            <div class="card-body text-center">
                                                <i class="fas fa-book fa-2x text-primary mb-3"></i>
                                                <h6>User Manual</h6>
                                                <p class="small text-muted">Complete system documentation and guides</p>
                                                <button class="btn btn-outline-primary btn-sm">
                                                    <i class="fas fa-download"></i> Download PDF
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="card resource-card bg-light border-0">
                                            <div class="card-body text-center">
                                                <i class="fas fa-video fa-2x text-success mb-3"></i>
                                                <h6>Video Tutorials</h6>
                                                <p class="small text-muted">Step-by-step video guides</p>
                                                <button class="btn btn-outline-success btn-sm">
                                                    <i class="fas fa-play"></i> Watch Videos
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="card resource-card bg-light border-0">
                                            <div class="card-body text-center">
                                                <i class="fas fa-phone-alt fa-2x text-info mb-3"></i>
                                                <h6>Contact Support</h6>
                                                <p class="small text-muted">+220-123-4567</p>
                                                <button class="btn btn-outline-info btn-sm">
                                                    <i class="fas fa-phone"></i> Call Now
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="card resource-card bg-light border-0">
                                            <div class="card-body text-center">
                                                <i class="fas fa-envelope fa-2x text-warning mb-3"></i>
                                                <h6>Email Support</h6>
                                                <p class="small text-muted">support@cms.gov</p>
                                                <button class="btn btn-outline-warning btn-sm">
                                                    <i class="fas fa-envelope"></i> Send Email
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Help Requests Table -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="fas fa-ticket-alt"></i> My Help Requests
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php if (!empty($user_tickets)): ?>
                            <div class="table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Request ID</th>
                                            <th>Subject</th>
                                            <th>Category</th>
                                            <th>Priority</th>
                                            <th>Status</th>
                                            <th>Created Date</th>
                                            <th>Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($user_tickets as $ticket): ?>
                                            <tr class="ticket-status-<?= strtolower(str_replace(' ', '_', $ticket['status'])) ?>">
                                                <td>#<?= str_pad($ticket['id'], 6, '0', STR_PAD_LEFT) ?></td>
                                                <td><?= htmlspecialchars($ticket['subject']) ?></td>
                                                <td>
                                                    <?php 
                                                    $category_labels = [
                                                        'technical' => 'Technical',
                                                        'feature' => 'Feature Request',
                                                        'bug' => 'Bug Report',
                                                        'general' => 'General',
                                                        'other' => 'Other'
                                                    ];
                                                    echo $category_labels[$ticket['category']] ?? ucfirst($ticket['category']);
                                                    ?>
                                                </td>
                                                <td>
                                                    <span class="priority-<?= strtolower($ticket['priority']) ?>">
                                                        <?= htmlspecialchars(ucfirst($ticket['priority'])) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <span class="badge 
                                                        <?= $ticket['status'] === 'open' ? 'bg-info' : '' ?>
                                                        <?= $ticket['status'] === 'in_progress' ? 'bg-warning' : '' ?>
                                                        <?= $ticket['status'] === 'resolved' ? 'bg-success' : '' ?>
                                                        <?= $ticket['status'] === 'closed' ? 'bg-danger' : '' ?>">
                                                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $ticket['status']))) ?>
                                                    </span>
                                                </td>
                                                <td><?= date('M j, Y g:i A', strtotime($ticket['created_at'])) ?></td>
                                                <td>
                                                    <button class="btn btn-sm btn-outline-primary view-ticket" 
                                                            data-bs-toggle="modal" 
                                                            data-bs-target="#viewTicketModal"
                                                            data-ticket-id="<?= $ticket['id'] ?>"
                                                            data-subject="<?= htmlspecialchars($ticket['subject']) ?>"
                                                            data-category="<?= htmlspecialchars($ticket['category']) ?>"
                                                            data-priority="<?= htmlspecialchars($ticket['priority']) ?>"
                                                            data-status="<?= htmlspecialchars($ticket['status']) ?>"
                                                            data-description="<?= htmlspecialchars($ticket['description']) ?>"
                                                            data-admin-notes="<?= htmlspecialchars($ticket['admin_notes'] ?? 'No response yet.') ?>"
                                                            data-created-at="<?= date('M j, Y g:i A', strtotime($ticket['created_at'])) ?>">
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
                                <i class="fas fa-ticket-alt fa-3x mb-3"></i>
                                <p>No help requests found.</p>
                                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newTicketModal">
                                    Create Your First Request
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- New Request Modal -->
    <div class="modal fade" id="newTicketModal" tabindex="-1" aria-labelledby="newTicketModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form method="POST" action="">
                    <div class="modal-header">
                        <h5 class="modal-title" id="newTicketModalLabel">Create New Help Request</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="subject" class="form-label">Subject *</label>
                                <input type="text" class="form-control" id="subject" name="subject" required 
                                       placeholder="Brief description of your issue">
                            </div>
                            <div class="col-md-6">
                                <label for="category" class="form-label">Category *</label>
                                <select class="form-select" id="category" name="category" required>
                                    <option value="">Select Category</option>
                                    <option value="technical">Technical Issue</option>
                                    <option value="feature">Feature Request</option>
                                    <option value="bug">Bug Report</option>
                                    <option value="general">General Inquiry</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="priority" class="form-label">Priority *</label>
                                <select class="form-select" id="priority" name="priority" required>
                                    <option value="">Select Priority</option>
                                    <option value="low">Low</option>
                                    <option value="medium">Medium</option>
                                    <option value="high">High</option>
                                    <option value="urgent">Urgent</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label for="description" class="form-label">Description *</label>
                                <textarea class="form-control" id="description" name="description" rows="6" 
                                          placeholder="Please provide detailed information about your issue or request. Include any error messages, steps to reproduce, and what you were trying to accomplish..." required></textarea>
                                <div class="form-text">
                                    Be as detailed as possible to help us resolve your issue quickly.
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="submit_ticket" class="btn btn-primary">
                            <i class="fas fa-paper-plane"></i> Submit Request
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- View Request Modal -->
    <div class="modal fade" id="viewTicketModal" tabindex="-1" aria-labelledby="viewTicketModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewTicketModalLabel">Request Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <form method="POST" action="" id="ticketUpdateForm">
                        <input type="hidden" name="ticket_id" id="view_ticket_id">
                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label">Subject</label>
                                <input type="text" class="form-control" id="view_subject" readonly>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Category</label>
                                <input type="text" class="form-control" id="view_category" readonly>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label">Priority</label>
                                <input type="text" class="form-control" id="view_priority" readonly>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Status</label>
                                <select class="form-select" id="view_status" name="status">
                                    <option value="open">Open</option>
                                    <option value="in_progress">In Progress</option>
                                    <option value="resolved">Resolved</option>
                                    <option value="closed">Closed</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Created Date</label>
                                <input type="text" class="form-control" id="view_created_at" readonly>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Description</label>
                                <textarea class="form-control" id="view_description" rows="4" readonly></textarea>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Admin Response</label>
                                <textarea class="form-control" id="view_admin_notes" rows="4" readonly></textarea>
                            </div>
                            <div class="col-12">
                                <label for="user_response" class="form-label">Your Response (Optional)</label>
                                <textarea class="form-control" id="user_response" name="user_response" rows="3" 
                                          placeholder="Add any additional information or follow-up questions..."></textarea>
                            </div>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" form="ticketUpdateForm" name="update_ticket" class="btn btn-primary">
                        <i class="fas fa-save"></i> Update Request
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // Handle view ticket button clicks
            const viewTicketButtons = document.querySelectorAll('.view-ticket');
            viewTicketButtons.forEach(button => {
                button.addEventListener('click', function() {
                    const ticketId = this.getAttribute('data-ticket-id');
                    const subject = this.getAttribute('data-subject');
                    const category = this.getAttribute('data-category');
                    const priority = this.getAttribute('data-priority');
                    const status = this.getAttribute('data-status');
                    const description = this.getAttribute('data-description');
                    const adminNotes = this.getAttribute('data-admin-notes');
                    const createdAt = this.getAttribute('data-created-at');
                    
                    // Format category for display
                    const categoryLabels = {
                        'technical': 'Technical',
                        'feature': 'Feature Request',
                        'bug': 'Bug Report',
                        'general': 'General',
                        'other': 'Other'
                    };
                    
                    document.getElementById('view_ticket_id').value = ticketId;
                    document.getElementById('view_subject').value = subject;
                    document.getElementById('view_category').value = categoryLabels[category] || category;
                    document.getElementById('view_priority').value = priority.charAt(0).toUpperCase() + priority.slice(1);
                    document.getElementById('view_status').value = status;
                    document.getElementById('view_description').value = description;
                    document.getElementById('view_admin_notes').value = adminNotes;
                    document.getElementById('view_created_at').value = createdAt;
                });
            });

            // Auto-resize textareas
            const textareas = document.querySelectorAll('textarea');
            textareas.forEach(textarea => {
                textarea.addEventListener('input', function() {
                    this.style.height = 'auto';
                    this.style.height = (this.scrollHeight) + 'px';
                });
            });

            // Clear form when new ticket modal is hidden
            const newTicketModal = document.getElementById('newTicketModal');
            newTicketModal.addEventListener('hidden.bs.modal', function() {
                document.getElementById('newTicketModal').querySelector('form').reset();
            });

            // Add character counter for description field
            const descriptionField = document.getElementById('description');
            if (descriptionField) {
                const counter = document.createElement('div');
                counter.className = 'form-text text-end';
                counter.textContent = '0 characters';
                descriptionField.parentNode.appendChild(counter);

                descriptionField.addEventListener('input', function() {
                    counter.textContent = this.value.length + ' characters';
                });
            }
        });
    </script>
</body>
</html>