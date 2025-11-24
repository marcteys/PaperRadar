<?php
/**
 * RainViewer Radar - Multiple Timeframes Downloader
 * Downloads 4 radar images: latest, -20min, -40min, -1h20min
 *
 * Usage:
 * php downloadRadarMultiple.php
 * Or via web: downloadRadarMultiple.php?zoom=7
 */

// Zoom level presets
$zoomPresets = [
    4 => ['x_min' => 7, 'x_max' => 8, 'y_min' => 5, 'y_max' => 6],
    7 => ['x_min' => 62, 'x_max' => 64, 'y_min' => 44, 'y_max' => 45],
    10 => ['x_min' => 506, 'x_max' => 508, 'y_min' => 359, 'y_max' => 665],
];

// Time offsets in minutes for the 4 images we want
$timeOffsets = [20, 10, 0, -20, -40, -60]; // 0 = latest, -20 = 20min ago, -40 = 40min ago, -80 = 1h20min ago

// Configuration
$config = [
    'api_url' => 'https://api.rainviewer.com/public/weather-maps.json',
    'zoom' => 7, // Default zoom level
    'tile_size' => 512,
    'output_tiles_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_tiles',
    'output_base_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output',
    'verify_ssl' => false,
    'timeout' => 30,
    'delay_ms' => 10,
];

// Get zoom from URL parameter
if (isset($_GET['zoom'])) {
    $requestedZoom = intval($_GET['zoom']);
    if (isset($zoomPresets[$requestedZoom])) {
        $config['zoom'] = $requestedZoom;
    }
}

// Apply zoom preset
if (!isset($zoomPresets[$config['zoom']])) {
    die("ERROR: No preset found for zoom level {$config['zoom']}. Available: " . implode(', ', array_keys($zoomPresets)) . "\n");
}

$preset = $zoomPresets[$config['zoom']];
$config['x_min'] = $preset['x_min'];
$config['x_max'] = $preset['x_max'];
$config['y_min'] = min($preset['y_min'], $preset['y_max']);
$config['y_max'] = max($preset['y_min'], $preset['y_max']);

// Check if running via web or CLI
$isWeb = php_sapi_name() !== 'cli';

if ($isWeb) {
    echo "<h1>RainViewer Radar - Multiple Timeframes</h1>";
    echo "<p>Downloading 4 radar images at different times</p>";
    ob_implicit_flush(true);
}

// Check if Imagick is available
if (!extension_loaded('imagick')) {
    die("ERROR: Imagick extension is not loaded. Please install php-imagick.\n");
}

// Create directories
if (!is_dir($config['output_tiles_dir'])) {
    mkdir($config['output_tiles_dir'], 0755, true);
}
if (!is_dir($config['output_base_dir'])) {
    mkdir($config['output_base_dir'], 0755, true);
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
 * Download a single tile
 */
function downloadTile($x, $y, $baseUrl, $config) {
    $url = str_replace(['{x}', '{y}'], [$x, $y], $baseUrl);
    $outputPath = $config['output_tiles_dir'] . DIRECTORY_SEPARATOR . "{$x}_{$y}.png";

    // Skip if already downloaded
    if (file_exists($outputPath)) {
        return ['success' => true, 'cached' => true, 'path' => $outputPath];
    }

    // Download
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);

    if (!$config['verify_ssl']) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200 && $data) {
        file_put_contents($outputPath, $data);
        return ['success' => true, 'cached' => false, 'path' => $outputPath];
    }

    return ['success' => false, 'error' => "HTTP $httpCode"];
}

/**
 * Download and stitch a single timeframe
 */
function processTimeframe($frame, $config, $apiData, $isWeb, $frameLabel) {
    global $isWeb;

    $timestamp = $frame['time'];
    $radarPath = $frame['path'];

    echo "\n<h2>$frameLabel - " . date('Y-m-d H:i:s', $timestamp) . " UTC</h2>\n";
    if ($isWeb) echo "<br>";

    // Build base URL
    $host = $apiData['host'] ?? 'https://tilecache.rainviewer.com';
    $baseUrl = $host . $radarPath . '/' . $config['tile_size'] . '/' . $config['zoom'] . '/{x}/{y}/1/0_1.png';

    // Create output directory
    $outputZoomDir = $config['output_base_dir'] . DIRECTORY_SEPARATOR . 'zoom_' . $config['zoom'];
    if (!is_dir($outputZoomDir)) {
        mkdir($outputZoomDir, 0755, true);
    }
    $outputImage = $outputZoomDir . DIRECTORY_SEPARATOR . $timestamp . '.png';

    // Check if already processed
    if (file_exists($outputImage)) {
        echo "✓ Already exists: $outputImage\n";
        if ($isWeb) echo "<br>";
        return $outputImage;
    }

    // Calculate dimensions
    $tilesX = $config['x_max'] - $config['x_min'] + 1;
    $tilesY = $config['y_max'] - $config['y_min'] + 1;
    $totalTiles = $tilesX * $tilesY;
    $finalWidth = $tilesX * $config['tile_size'];
    $finalHeight = $tilesY * $config['tile_size'];

    echo "Downloading $totalTiles tiles...\n";
    if ($isWeb) echo "<br>";

    // Download tiles
    $tilePaths = [];
    $downloaded = 0;
    $cached = 0;

    for ($y = $config['y_min']; $y <= $config['y_max']; $y++) {
        for ($x = $config['x_min']; $x <= $config['x_max']; $x++) {
            $result = downloadTile($x, $y, $baseUrl, $config);

            if ($result['success']) {
                $tilePaths[$y][$x] = $result['path'];
                if ($result['cached']) {
                    $cached++;
                } else {
                    $downloaded++;
                    usleep($config['delay_ms'] * 1000);
                }
            }
        }
    }

    echo "Downloaded: $downloaded, Cached: $cached\n";
    if ($isWeb) echo "<br>";

    // Stitch tiles
    echo "Stitching tiles...\n";
    if ($isWeb) echo "<br>";

    try {
        $canvas = new Imagick();
        $canvas->newImage($finalWidth, $finalHeight, new ImagickPixel('transparent'));
        $canvas->setImageFormat('png');

        for ($y = $config['y_min']; $y <= $config['y_max']; $y++) {
            for ($x = $config['x_min']; $x <= $config['x_max']; $x++) {
                if (isset($tilePaths[$y][$x]) && file_exists($tilePaths[$y][$x])) {
                    $tile = new Imagick($tilePaths[$y][$x]);

                    $posX = ($x - $config['x_min']) * $config['tile_size'];
                    $posY = ($y - $config['y_min']) * $config['tile_size'];

                    $canvas->compositeImage($tile, Imagick::COMPOSITE_OVER, $posX, $posY);
                    $tile->destroy();
                }
            }
        }

        $canvas->writeImage($outputImage);
        $canvas->destroy();

        $fileSize = round(filesize($outputImage) / 1024, 2);
        echo "✓ Saved: $outputImage ({$fileSize} KB)\n";
        if ($isWeb) echo "<br>";

        return $outputImage;

    } catch (Exception $e) {
        echo "ERROR: " . $e->getMessage() . "\n";
        if ($isWeb) echo "<br>";
        return null;
    }
}

// Main execution
echo "<h2>Configuration</h2>";
echo "Zoom level: {$config['zoom']}\n";
if ($isWeb) echo "<br>";
echo "Tile range: X[{$config['x_min']}-{$config['x_max']}] Y[{$config['y_min']}-{$config['y_max']}]\n";
if ($isWeb) echo "<br>";
echo "Time offsets: " . implode(', ', array_map(function($m) { return $m . 'min'; }, $timeOffsets)) . "\n";
if ($isWeb) echo "<br><br>";

// Fetch API
echo "<h2>Step 1: Fetching RainViewer API</h2>";
$apiData = fetchRainViewerAPI($config);

if (!$apiData) {
    die("ERROR: Failed to fetch RainViewer API data\n");
}

// Get all radar frames
$radarFrames = $apiData['radar']['past'] ?? [];
if (isset($apiData['radar']['nowcast'])) {
    $radarFrames = array_merge($radarFrames, $apiData['radar']['nowcast']);
}

if (empty($radarFrames)) {
    die("ERROR: No radar frames available\n");
}

echo "✓ Found " . count($radarFrames) . " available frames\n";
if ($isWeb) echo "<br><br>";

// Process each timeframe
echo "<h2>Step 2: Processing Timeframes</h2>";
$outputImages = [];

foreach ($timeOffsets as $index => $offsetMinutes) {
    $frame = findFrameByTimeOffset($radarFrames, $offsetMinutes);

    if (!$frame) {
        echo "✗ Could not find frame for offset {$offsetMinutes}min\n";
        if ($isWeb) echo "<br>";
        continue;
    }

    $label = "Frame " . ($index + 1) . " (" . ($offsetMinutes == 0 ? 'Latest' : $offsetMinutes . 'min') . ")";
    $outputPath = processTimeframe($frame, $config, $apiData, $isWeb, $label);

    if ($outputPath) {
        $outputImages[] = [
            'path' => $outputPath,
            'timestamp' => $frame['time'],
            'offset' => $offsetMinutes,
        ];
    }
}

// Summary
echo "\n<h2>✓ Complete!</h2>";
echo "Processed " . count($outputImages) . " radar images\n";
if ($isWeb) echo "<br><br>";

if ($isWeb) {
    echo "<p><strong>Next step:</strong> Run <a href='composeRadar.php?zoom={$config['zoom']}&mode=tiled'>composeRadar.php</a> to create the red overlay composite</p>";
    echo "<br>";
}

// Display individual images
if ($isWeb && !empty($outputImages)) {
    echo "<h2>Individual Frames</h2>";
    foreach ($outputImages as $img) {
        $relativePath = 'radar_output/zoom_' . $config['zoom'] . '/' . $img['timestamp'] . '.png';
        $timeLabel = $img['offset'] == 0 ? 'Latest' : $img['offset'] . ' minutes';
        echo "<h3>$timeLabel - " . date('Y-m-d H:i:s', $img['timestamp']) . " UTC</h3>";
        echo "<a href='$relativePath' target='_blank'>View full size</a><br>";
        echo "<img src='$relativePath' style='max-width: 100%; margin: 10px 0; border: 1px solid #ccc;'><br><br>";
    }
}

echo "\nDone!\n";

?>
