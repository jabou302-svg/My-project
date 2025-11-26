<?php
// check_duplicate_crime.php
require_once 'db_connection.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $database = new Database();
    $conn = $database->getConnection();
    
    $crime_type = $_POST['crime_type'] ?? '';
    $location = $_POST['location'] ?? '';
    $incident_date = $_POST['incident_date'] ?? '';
    $reporter_name = $_POST['reporter_name'] ?? '';
    
    try {
        // Check for exact duplicates (same crime type, location, incident date, and reporter)
        $exact_duplicate_stmt = $conn->prepare("
            SELECT id, report_number, crime_type, location, incident_date, reporter_name, status
            FROM crime_reports 
            WHERE crime_type = ? 
            AND location = ? 
            AND DATE(incident_date) = DATE(?)
            AND reporter_name = ?
            LIMIT 1
        ");
        
        $exact_duplicate_stmt->execute([$crime_type, $location, $incident_date, $reporter_name]);
        $exact_duplicate = $exact_duplicate_stmt->fetch();
        
        if ($exact_duplicate) {
            echo json_encode([
                'isDuplicate' => true,
                'duplicateData' => $exact_duplicate
            ]);
            exit;
        }
        
        // Check for similar crimes (same crime type and location within 24 hours)
        $similar_stmt = $conn->prepare("
            SELECT id, report_number, crime_type, location, incident_date, reporter_name, status
            FROM crime_reports 
            WHERE crime_type = ? 
            AND location = ? 
            AND incident_date BETWEEN DATE_SUB(?, INTERVAL 1 DAY) AND DATE_ADD(?, INTERVAL 1 DAY)
            LIMIT 1
        ");
        
        $similar_stmt->execute([$crime_type, $location, $incident_date, $incident_date]);
        $similar_crime = $similar_stmt->fetch();
        
        if ($similar_crime) {
            echo json_encode([
                'isDuplicate' => true,
                'duplicateData' => $similar_crime
            ]);
            exit;
        }
        
        echo json_encode(['isDuplicate' => false]);
        
    } catch(PDOException $e) {
        echo json_encode(['isDuplicate' => false, 'error' => $e->getMessage()]);
    }
}
?>