<?php
// MySQL connection
$pdo = new PDO('mysql:host=localhost;dbname=yourdb;charset=utf8', 'username', 'password');

// Overpass Turbo API URL with optimized query
$overpassQuery = <<<QUERY
[out:csv(::id, name, ::lat, ::lon, "region", "district"; true)];
area["name"="The Gambia"]->.country;
way["highway"](area.country);
out center;
QUERY;

// Encode query for URL
$overpassUrl = 'https://overpass-api.de/api/interpreter?data=' . urlencode($overpassQuery);

// Local CSV file path
$csvFile = __DIR__ . '/gambia-streets.csv';

// Download CSV from Overpass API
file_put_contents($csvFile, fopen($overpassUrl, 'r'));
echo "Downloaded CSV from Overpass API.\n";

// Create MySQL table if not exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS streets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255),
    latitude DOUBLE,
    longitude DOUBLE,
    region VARCHAR(100),
    district VARCHAR(100),
    created_at DATETIME,
    updated_at DATETIME
)
");

// Import CSV into MySQL
if (($handle = fopen($csvFile, 'r')) !== false) {
    fgetcsv($handle); // skip header

    $sqlValues = [];
    while (($data = fgetcsv($handle, 1000, ',')) !== false) {
        $name = addslashes($data[1] ?? 'Unknown');
        $lat = $data[2] ?? 'NULL';
        $lng = $data[3] ?? 'NULL';
        $region = addslashes($data[4] ?? '');
        $district = addslashes($data[5] ?? '');

        $sqlValues[] = "('$name', $lat, $lng, '$region', '$district', NOW(), NOW())";
    }
    fclose($handle);

    // Insert in batches of 500
    $chunks = array_chunk($sqlValues, 500);
    foreach ($chunks as $chunk) {
        $sql = "INSERT INTO streets (name, latitude, longitude, region, district, created_at, updated_at) VALUES " . implode(',', $chunk) . ";";
        $pdo->exec($sql);
    }

    echo "All streets with region and district info have been imported into MySQL!\n";
}
?>
