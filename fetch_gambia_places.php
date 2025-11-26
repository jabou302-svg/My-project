<?php
/**
 * Fetch all villages/towns in The Gambia by district (OpenStreetMap Overpass API)
 * Output: gambia_places_by_district.csv
 */

set_time_limit(0);

$overpassUrl = "https://overpass-api.de/api/interpreter";
$outputFile = __DIR__ . "/gambia_places_by_district.csv";

function overpassQuery($query, $url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => "data=" . urlencode($query),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 300
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    return $resp ? json_decode($resp, true) : null;
}

// Step 1: Get all districts (admin_level=6) with tags
$queryDistricts = '[out:json][timeout:180];
area["ISO3166-1"="GM"]->.country;
rel(area.country)[admin_level=6];
out tags center;';

echo "Fetching district list...\n";
$districtsResp = overpassQuery($queryDistricts, $overpassUrl);

if (!$districtsResp || empty($districtsResp['elements'])) {
    die("Failed to get districts. Check network or Overpass query.\n");
}

$districts = [];
foreach ($districtsResp['elements'] as $el) {
    if ($el['type'] === 'relation') {
        $tags = $el['tags'] ?? [];
        $districts[] = [
            'id' => $el['id'],
            'district' => $tags['name'] ?? 'Unknown',
            'lga' => $tags['is_in'] ?? '', // sometimes empty, but included
        ];
    }
}

echo "Found " . count($districts) . " districts.\n";

// Step 2: Open CSV for writing
$f = fopen($outputFile, 'w');
fputcsv($f, ['lga','district','place_type','name','latitude','longitude','source']);

// Helper: get lat/lon from node/way/relation
function getCoords($el) {
    if ($el['type'] === 'node') {
        return [$el['lat'] ?? null, $el['lon'] ?? null];
    }
    if (isset($el['center'])) {
        return [$el['center']['lat'] ?? null, $el['center']['lon'] ?? null];
    }
    return [null, null];
}

// Step 3: Loop through each district and fetch places
foreach ($districts as $i => $d) {
    $relId = $d['id'];
    $districtName = $d['district'] ?: "rel:$relId";
    $lgaName = $d['lga'];

    echo "[" . ($i+1) . "/" . count($districts) . "] Querying district: $districtName ...\n";

    $queryPlaces = "[out:json][timeout:180];
    rel($relId)->.r;
    map_to_area->.a;
    (
      node(area.a)[\"place\"~\"village|town|hamlet|locality\"];
      way(area.a)[\"place\"~\"village|town|hamlet|locality\"];
      relation(area.a)[\"place\"~\"village|town|hamlet|locality\"];
    );
    out center tags;";

    $placesResp = overpassQuery($queryPlaces, $overpassUrl);
    if (!$placesResp) {
        echo "  ⚠️ Failed to query district $districtName\n";
        continue;
    }

    foreach ($placesResp['elements'] as $el) {
        $tags = $el['tags'] ?? [];
        $name = $tags['name'] ?? '';
        if (!$name) continue;
        list($lat, $lon) = getCoords($el);
        $placeType = $tags['place'] ?? '';
        fputcsv($f, [$lgaName, $districtName, $placeType, $name, $lat, $lon, 'OpenStreetMap']);
    }

    // polite delay to avoid Overpass throttling
    sleep(2);
}

fclose($f);

echo "\n✅ Done! CSV saved as: $outputFile\n";
?>
