<?php
session_start();

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php?redirect=take_survey.php?id=" . $_GET['id']);
    exit();
}

// Database configuration
$host = "localhost";
$db_name = "crime_management_system";
$username = "root";
$password = "novirus123";
$conn = null;

try {
    $conn = new PDO("mysql:host=$host;dbname=$db_name", $username, $password);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $exception) {
    die("Database connection failed: " . $exception->getMessage());
}

// Check if survey exists and get details
$survey_id = $_GET['id'] ?? null;
if (!$survey_id) {
    die("Survey ID is required.");
}

try {
    $survey_stmt = $conn->prepare("
        SELECT s.*, u.full_name as creator_name
        FROM surveys s 
        LEFT JOIN users u ON s.created_by = u.id 
        WHERE s.id = ? AND s.status = 'active'
    ");
    $survey_stmt->execute([$survey_id]);
    $survey = $survey_stmt->fetch(PDO::FETCH_ASSOC);

    if (!$survey) {
        die("Survey not found or inactive.");
    }
} catch(PDOException $e) {
    die("Error fetching survey: " . $e->getMessage());
}

// Check if the user has already responded to this survey
try {
    $response_stmt = $conn->prepare("
        SELECT id FROM survey_responses 
        WHERE survey_id = ? AND respondent_id = ?
    ");
    $response_stmt->execute([$survey_id, $_SESSION['user_id']]);
    $existing_response = $response_stmt->fetch(PDO::FETCH_ASSOC);
} catch(PDOException $e) {
    die("Error checking existing response: " . $e->getMessage());
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_response'])) {
    $response_text = trim($_POST['response_text']);
    
    if (empty($response_text)) {
        $error = "Please enter your response.";
    } elseif ($existing_response) {
        $error = "You have already submitted a response to this survey.";
    } else {
        try {
            $insert_stmt = $conn->prepare("
                INSERT INTO survey_responses (survey_id, respondent_id, response_text) 
                VALUES (?, ?, ?)
            ");
            if ($insert_stmt->execute([$survey_id, $_SESSION['user_id'], $response_text])) {
                $success = "Thank you for your response!";
                // Refresh to show success and hide form
                header("Location: take_survey.php?id=" . $survey_id . "&success=1");
                exit();
            } else {
                $error = "Failed to submit response. Please try again.";
            }
        } catch(PDOException $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}

// If success parameter is set, show success message
if (isset($_GET['success']) && $_GET['success'] == 1) {
    $success = "Thank you for your response!";
}

// Fetch system logo for header
try {
    $logo_stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'system_logo'");
    $logo_stmt->execute();
    $logo_result = $logo_stmt->fetch(PDO::FETCH_ASSOC);
    $logo_path = $logo_result && !empty($logo_result['setting_value']) ? $logo_result['setting_value'] : "";
} catch(PDOException $e) {
    $logo_path = "";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Take Survey - Crime Management System</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <style>
        :root {
            --primary: #6366f1;
            --primary-dark: #4f46e5;
        }

        body {
            background-color: #f1f5f9;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
            color: #334155;
        }

        .navbar {
            background: white;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }

        .survey-container {
            background: white;
            border-radius: 12px;
            padding: 2rem;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-top: 2rem;
        }

        .btn-primary {
            background: var(--primary);
            border: none;
            padding: 0.75rem 1.5rem;
            border-radius: 8px;
            font-weight: 500;
        }

        .btn-primary:hover {
            background: var(--primary-dark);
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-light">
        <div class="container">
            <a class="navbar-brand" href="index.php">
                <div class="d-flex align-items-center">
                    <?php if (!empty($logo_path)): ?>
                        <img src="<?php echo htmlspecialchars($logo_path); ?>" alt="System Logo" class="rounded-circle" style="width: 40px; height: 40px; object-fit: cover;">
                    <?php else: ?>
                        <i class="bi bi-shield-check text-primary" style="font-size: 1.5rem;"></i>
                    <?php endif; ?>
                    <span class="ms-2 fw-bold text-primary">Crime Management</span>
                </div>
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="index.php">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="surveys.php">Surveys</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php">Logout</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Main Content -->
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8">
                <div class="survey-container">
                    <?php if (isset($success)): ?>
                        <div class="alert alert-success text-center">
                            <i class="bi bi-check-circle-fill me-2"></i>
                            <?php echo $success; ?>
                        </div>
                        <div class="text-center mt-4">
                            <a href="surveys.php" class="btn btn-primary">Back to Surveys</a>
                        </div>
                    <?php else: ?>
                        <h2><?php echo htmlspecialchars($survey['title']); ?></h2>
                        <?php if ($survey['description']): ?>
                            <p class="text-muted mb-4"><?php echo htmlspecialchars($survey['description']); ?></p>
                        <?php endif; ?>

                        <?php if ($existing_response): ?>
                            <div class="alert alert-info">
                                <i class="bi bi-info-circle-fill me-2"></i>
                                You have already submitted a response to this survey.
                            </div>
                            <div class="text-center mt-4">
                                <a href="surveys.php" class="btn btn-primary">Back to Surveys</a>
                            </div>
                        <?php else: ?>
                            <?php if (isset($error)): ?>
                                <div class="alert alert-danger">
                                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                                    <?php echo $error; ?>
                                </div>
                            <?php endif; ?>

                            <form method="POST">
                                <div class="mb-3">
                                    <label for="response_text" class="form-label">Your Response</label>
                                    <textarea class="form-control" id="response_text" name="response_text" rows="5" placeholder="Enter your response here..." required><?php echo isset($_POST['response_text']) ? htmlspecialchars($_POST['response_text']) : ''; ?></textarea>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <a href="surveys.php" class="btn btn-outline-secondary">Cancel</a>
                                    <button type="submit" name="submit_response" class="btn btn-primary">Submit Response</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>