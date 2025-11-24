<?php
/**
 * Map Tile Downloader
 * Downloads map tiles from tile services (OpenStreetMap, etc.)
 *
 * Usage:
 * php downloadMap.php --lat1=45.5 --lon1=-122.7 --lat2=45.6 --lon2=-122.6 --zoom=15
 *
 * Or via web:
 * downloadMap.php?lat1=45.5&lon1=-122.7&lat2=45.6&lon2=-122.6&zoom=15
 */

// Configuration
$config = [
    'tile_server' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    'output_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'tiles',
    'user_agent' => 'MapTileDownloader/1.0 (Your Email: your@email.com)', // IMPORTANT: Change this!
    'delay_ms' => 200, // Delay between requests (milliseconds) - be respectful!
    'max_zoom' => 18,
    'timeout' => 30,
    'verify_ssl' => true, // Set to false to bypass SSL verification (Windows fix)
];

// Get parameters from command line or URL
$params = [];
if (php_sapi_name() === 'cli') {
    // Command line arguments
    $options = getopt('', ['lat1:', 'lon1:', 'lat2:', 'lon2:', 'zoom:', 'server:', 'output:']);
    $params = $options;
} else {
    // Web request
    $params = $_GET;
    echo "<h1>Map Tile Downloader</h1>";
}

// Parse parameters
$lat1 = isset($params['lat1']) ? floatval($params['lat1']) : null;
$lon1 = isset($params['lon1']) ? floatval($params['lon1']) : null;
$lat2 = isset($params['lat2']) ? floatval($params['lat2']) : null;
$lon2 = isset($params['lon2']) ? floatval($params['lon2']) : null;
$zoom = isset($params['zoom']) ? intval($params['zoom']) : null;

if (isset($params['server'])) {
    $config['tile_server'] = $params['server'];
}
if (isset($params['output'])) {
    $config['output_dir'] = $params['output'];
}
if (isset($params['no-ssl-verify'])) {
    $config['verify_ssl'] = false;
}

// Validate parameters
if (!$lat1 || !$lon1 || !$lat2 || !$lon2 || !$zoom) {
    die("Usage: downloadMap.php?lat1=MIN_LAT&lon1=MIN_LON&lat2=MAX_LAT&lon2=MAX_LON&zoom=ZOOM_LEVEL\n\n" .
        "Example: downloadMap.php?lat1=45.5&lon1=-122.7&lat2=45.6&lon2=-122.6&zoom=15\n\n" .
        "Optional parameters:\n" .
        "  server=TILE_URL   Custom tile server URL (use {z}, {x}, {y} placeholders)\n" .
        "  output=PATH       Custom output directory\n");
}

if ($zoom > $config['max_zoom']) {
    die("Zoom level too high! Maximum: " . $config['max_zoom'] . "\n");
}

// Ensure min/max are correct
$minLat = min($lat1, $lat2);
$maxLat = max($lat1, $lat2);
$minLon = min($lon1, $lon2);
$maxLon = max($lon1, $lon2);

/**
 * Convert lat/lon to tile coordinates
 */
function latLonToTile($lat, $lon, $zoom) {
    $x = floor((($lon + 180) / 360) * pow(2, $zoom));
    $y = floor((1 - log(tan(deg2rad($lat)) + 1 / cos(deg2rad($lat))) / pi()) / 2 * pow(2, $zoom));
    return [$x, $y];
}

/**
 * Download a single tile
 */
function downloadTile($url, $outputPath, $config) {
    // Create directory if needed
    $dir = dirname($outputPath);
    if (!file_exists($dir)) {
        mkdir($dir, 0755, true);
    }

    // Skip if file already exists
    if (file_exists($outputPath)) {
        return ['success' => true, 'cached' => true];
    }

    // Download tile
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_USERAGENT, $config['user_agent']);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

    // SSL verification settings
    if (!$config['verify_ssl']) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($httpCode === 200 && $data) {
        file_put_contents($outputPath, $data);
        return ['success' => true, 'cached' => false];
    }

    return ['success' => false, 'error' => "HTTP $httpCode: $error"];
}

// Calculate tile range
list($minX, $maxY) = latLonToTile($minLat, $minLon, $zoom);
list($maxX, $minY) = latLonToTile($maxLat, $maxLon, $zoom);

// Ensure correct order
if ($minX > $maxX) {
    list($minX, $maxX) = [$maxX, $minX];
}
if ($minY > $maxY) {
    list($minY, $maxY) = [$maxY, $minY];
}

$totalTiles = ($maxX - $minX + 1) * ($maxY - $minY + 1);

echo "<h2>Download Configuration</h2>";
echo "Bounding box: ($minLat, $minLon) to ($maxLat, $maxLon)<br>";
echo "Zoom level: $zoom<br>";
echo "Tile range: X[$minX-$maxX] Y[$minY-$maxY]<br>";
echo "Total tiles: $totalTiles<br>";
echo "Server: " . htmlspecialchars($config['tile_server']) . "<br>";
echo "Output: " . htmlspecialchars($config['output_dir']) . "<br>";

if (!$config['verify_ssl']) {
    echo "<br><strong style='color: orange;'>⚠️ WARNING: SSL verification is DISABLED</strong><br>";
}
echo "<br>";

if ($totalTiles > 1000) {
    die("<strong>ERROR: Too many tiles ($totalTiles)! Reduce your area or zoom level.</strong>\n");
}

echo "<h2>Downloading...</h2>";
echo "<pre>";

$downloaded = 0;
$cached = 0;
$failed = 0;
$startTime = microtime(true);

// Download tiles
for ($x = $minX; $x <= $maxX; $x++) {
    for ($y = $minY; $y <= $maxY; $y++) {
        $url = str_replace(
            ['{z}', '{x}', '{y}'],
            [$zoom, $x, $y],
            $config['tile_server']
        );

        $outputPath = $config['output_dir'] . DIRECTORY_SEPARATOR .
                      $zoom . DIRECTORY_SEPARATOR .
                      $x . DIRECTORY_SEPARATOR .
                      $y . '.png';

        $result = downloadTile($url, $outputPath, $config);

        if ($result['success']) {
            if ($result['cached']) {
                echo "✓ Cached: $zoom/$x/$y\n";
                $cached++;
            } else {
                echo "✓ Downloaded: $zoom/$x/$y\n";
                $downloaded++;
                // Be respectful - add delay between downloads
                usleep($config['delay_ms'] * 1000);
            }
        } else {
            echo "✗ Failed: $zoom/$x/$y - " . $result['error'] . "\n";
            $failed++;
        }

        // Flush output
        if (php_sapi_name() !== 'cli') {
            ob_flush();
            flush();
        }
    }
}

$elapsed = microtime(true) - $startTime;

echo "</pre>";
echo "<h2>Summary</h2>";
echo "Total tiles: $totalTiles<br>";
echo "Downloaded: $downloaded<br>";
echo "Cached: $cached<br>";
echo "Failed: $failed<br>";
echo "Time: " . round($elapsed, 2) . " seconds<br>";
echo "<br><strong>Done!</strong><br>";

// Create an index.html for viewing tiles
$indexPath = $config['output_dir'] . DIRECTORY_SEPARATOR . 'index.html';
if (!file_exists($indexPath)) {
    $html = '<!DOCTYPE html>
<html>
<head>
    <title>Downloaded Map Tiles</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
        body { margin: 0; padding: 0; }
        #map { height: 100vh; width: 100%; }
    </style>
</head>
<body>
    <div id="map"></div>
    <script>
        var map = L.map("map").setView([' . (($minLat + $maxLat) / 2) . ', ' . (($minLon + $maxLon) / 2) . '], ' . $zoom . ');
        L.tileLayer("./{z}/{x}/{y}.png", {
            maxZoom: ' . $zoom . ',
            attribution: "© OpenStreetMap contributors"
        }).addTo(map);
    </script>
</body>
</html>';
    file_put_contents($indexPath, $html);
    echo "<br><a href='tiles/index.html'>View downloaded tiles</a>";
}

?>
