<?php
// get_location_suggestions.php
require_once 'db_connection.php';

session_start();

// Security check - only allow authenticated officers
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'officer') {
    http_response_code(403);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

$query = $_GET['query'] ?? '';

if (empty($query)) {
    echo json_encode([]);
    exit();
}

try {
    $database = new Database();
    $conn = $database->getConnection();
    
    // Search across regions, districts, and towns
    $sql = "
        (SELECT name as location, 'region' as type, latitude, longitude 
         FROM regions 
         WHERE name LIKE :query1 
         LIMIT 5)
        
        UNION
        
        (SELECT d.name as location, 'district' as type, d.latitude, d.longitude 
         FROM districts d
         LEFT JOIN regions r ON d.region_id = r.id 
         WHERE d.name LIKE :query2 
         LIMIT 5)
        
        UNION
        
        (SELECT t.name as location, 'town' as type, t.latitude, t.longitude 
         FROM towns t
         LEFT JOIN districts d ON t.district_id = d.id
         LEFT JOIN regions r ON d.region_id = r.id 
         WHERE t.name LIKE :query3 
         LIMIT 5)
         
        ORDER BY 
            CASE 
                WHEN location LIKE :query4 THEN 1 
                ELSE 2 
            END,
            location
        LIMIT 15
    ";
    
    $stmt = $conn->prepare($sql);
    $searchTerm = "%$query%";
    $exactStart = "$query%";
    
    $stmt->bindValue(':query1', $searchTerm);
    $stmt->bindValue(':query2', $searchTerm);
    $stmt->bindValue(':query3', $searchTerm);
    $stmt->bindValue(':query4', $exactStart);
    
    $stmt->execute();
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo json_encode($results);
    
} catch (PDOException $e) {
    error_log("Location suggestion error: " . $e->getMessage());
    echo json_encode([]);
}
?>