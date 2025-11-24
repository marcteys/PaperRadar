<?php
/**
 * Simple RainViewer Radar Downloader (Lat/Long Method)
 * Downloads radar images using latitude/longitude instead of tile coordinates
 *
 * Usage:
 * php downloadRadarSimple.php
 * Or via web: downloadRadarSimple.php?lat=47.217&lon=-1.5744&zoom=7
 */

// Configuration
$config = [
    'api_url' => 'https://api.rainviewer.com/public/weather-maps.json',
    'lat' => 47.217,      // Latitude
    'lon' => -1.5744,     // Longitude
    'zoom' => 7,          // Zoom level (1-10)
    'tile_size' => 512,   // Tile size (256 or 512)
    'color_scheme' => 1,  // Color scheme
    'smooth' => 1,        // Smooth interpolation (0 or 1)
    'snow' => 1,          // Snow display (0 or 1)
    'output_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output' . DIRECTORY_SEPARATOR . 'simple',
    'verify_ssl' => false,
    'timeout' => 30,
    'num_frames' => 4,    // Number of frames to download
];

// Time offsets in minutes for the 4 images
$timeOffsets = [0, -10, -20, -40, -60]; // Latest, -20min, -40min, -1hr

// Get parameters from URL
if (isset($_GET['lat'])) $config['lat'] = floatval($_GET['lat']);
if (isset($_GET['lon'])) $config['lon'] = floatval($_GET['lon']);
if (isset($_GET['zoom'])) $config['zoom'] = intval($_GET['zoom']);
if (isset($_GET['frames'])) $config['num_frames'] = intval($_GET['frames']);

// Check if running via web or CLI
$isWeb = php_sapi_name() !== 'cli';

if ($isWeb) {
    echo "<h1>Simple RainViewer Radar Downloader</h1>";
    echo "<p>Using lat/long method - much simpler!</p>";
    ob_implicit_flush(true);
}

// Create output directory
if (!is_dir($config['output_dir'])) {
    mkdir($config['output_dir'], 0755, true);
}

/**
 * Fetch RainViewer API data
 */
function fetchRainViewerAPI($config) {
    $ch = curl_init($config['api_url']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);

    if (!$config['verify_ssl']) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200 && $data) {
        return json_decode($data, true);
    }

    return null;
}

/**
 * Find frame closest to target time
 */
function findFrameByTimeOffset($radarFrames, $offsetMinutes) {
    $targetTime = time() + ($offsetMinutes * 60);
    $closestFrame = null;
    $closestDiff = PHP_INT_MAX;

    foreach ($radarFrames as $frame) {
        $diff = abs($frame['time'] - $targetTime);
        if ($diff < $closestDiff) {
            $closestDiff = $diff;
            $closestFrame = $frame;
        }
    }

    return $closestFrame;
}

/**
 * Download a single radar image
 */
function downloadRadarImage($timestamp, $config) {
    // Build URL using lat/long
    $url = "https://tilecache.rainviewer.com/v2/radar/{$timestamp}/{$config['tile_size']}/{$config['zoom']}/{$config['lat']}/{$config['lon']}/{$config['color_scheme']}/{$config['smooth']}_{$config['snow']}.png";

    $outputFilename = "radar_{$timestamp}_z{$config['zoom']}.png";
    $outputPath = $config['output_dir'] . DIRECTORY_SEPARATOR . $outputFilename;

    // Skip if already exists
    if (file_exists($outputPath)) {
        return ['success' => true, 'cached' => true, 'path' => $outputPath, 'url' => $url];
    }

    // Download
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);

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
        return ['success' => true, 'cached' => false, 'path' => $outputPath, 'url' => $url];
    }

    return ['success' => false, 'error' => "HTTP $httpCode: $error", 'url' => $url];
}

// Display configuration
echo "<h2>Configuration</h2>";
echo "Location: {$config['lat']}, {$config['lon']}\n";
if ($isWeb) echo "<br>";
echo "Zoom level: {$config['zoom']}\n";
if ($isWeb) echo "<br>";
echo "Tile size: {$config['tile_size']}px\n";
if ($isWeb) echo "<br>";
echo "Frames to download: {$config['num_frames']}\n";
if ($isWeb) echo "<br>";
echo "Time offsets: " . implode(', ', array_map(function($m) { return $m . 'min'; }, $timeOffsets)) . "\n";
if ($isWeb) echo "<br><br>";

// Fetch API
echo "<h2>Step 1: Fetching RainViewer API</h2>";
$apiData = fetchRainViewerAPI($config);

if (!$apiData) {
    die("ERROR: Failed to fetch RainViewer API data\n");
}

// Get radar frames
$radarFrames = $apiData['radar']['past'] ?? [];
if (isset($apiData['radar']['nowcast'])) {
    $radarFrames = array_merge($radarFrames, $apiData['radar']['nowcast']);
}

if (empty($radarFrames)) {
    die("ERROR: No radar frames available\n");
}

echo "✓ Found " . count($radarFrames) . " available frames\n";
if ($isWeb) echo "<br><br>";

// Download frames
echo "<h2>Step 2: Downloading Radar Images</h2>";
$outputImages = [];

foreach ($timeOffsets as $index => $offsetMinutes) {
    $frame = findFrameByTimeOffset($radarFrames, $offsetMinutes);

    if (!$frame) {
        echo "✗ Could not find frame for offset {$offsetMinutes}min\n";
        if ($isWeb) echo "<br>";
        continue;
    }

    $timestamp = $frame['time'];
    $label = $offsetMinutes == 0 ? 'Latest' : $offsetMinutes . ' min';

    echo "Frame " . ($index + 1) . ": $label - " . date('Y-m-d H:i:s', $timestamp) . " UTC\n";
    if ($isWeb) echo "<br>";

    $result = downloadRadarImage($timestamp, $config);

    if ($result['success']) {
        if ($result['cached']) {
            echo "  ✓ Cached\n";
        } else {
            echo "  ✓ Downloaded\n";
        }
        if ($isWeb) echo "<br>";

        $outputImages[] = [
            'path' => $result['path'],
            'timestamp' => $timestamp,
            'offset' => $offsetMinutes,
            'url' => $result['url'],
        ];
    } else {
        echo "  ✗ Failed: {$result['error']}\n";
        if ($isWeb) echo "<br>";
        echo "  URL: {$result['url']}\n";
        if ($isWeb) echo "<br>";
    }
}

// Summary
echo "\n";
if ($isWeb) echo "<br>";
echo "<h2>✓ Complete!</h2>";
echo "Downloaded " . count($outputImages) . " radar images\n";
if ($isWeb) echo "<br><br>";

if ($isWeb) {
    echo "<p><strong>Next step:</strong> Run <a href='composeRadar.php?zoom={$config['zoom']}&mode=simple'>composeRadar.php</a> to create the red overlay composite</p>";
    echo "<br>";
}

// Display images
if ($isWeb && !empty($outputImages)) {
    echo "<h2>Downloaded Images</h2>";
    foreach ($outputImages as $img) {
        $relativePath = 'radar_output/simple/' . basename($img['path']);
        $timeLabel = $img['offset'] == 0 ? 'Latest' : $img['offset'] . ' minutes';
        echo "<h3>$timeLabel - " . date('Y-m-d H:i:s', $img['timestamp']) . " UTC</h3>";
        echo "<a href='$relativePath' target='_blank'>View full size</a><br>";
        echo "<code style='font-size: 10px;'>{$img['url']}</code><br>";
        echo "<img src='$relativePath' style='max-width: 100%; margin: 10px 0; border: 1px solid #ccc;'><br><br>";
    }
}

echo "\nDone!\n";

?>
