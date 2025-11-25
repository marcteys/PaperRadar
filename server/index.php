<?php
/**
 * Weather Radar E-Paper Display
 * Serves radar overlay on map as 3-color BMP for e-paper display
 *
 * Usage: image-7.bmp (zoom level 7) or image.bmp (default zoom 7)
 * Debug: image-7.bmp?debug=true
 */

// Load components
require_once __DIR__ . DIRECTORY_SEPARATOR . 'dataProvider.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'imageRenderer.php';

// Configuration
$config = [
    'lat' => 47.217,
    'lon' => -1.5744,
    'tile_size' => 512,
    'style' => 1,
    'time_offsets' => [0, -10, -30, -60],  // Latest, 10min, 30min, 60min ago
    'radar_scale' => 0.8,  // Scale factor for radar overlay (0.8 = 80%)
    'map_index_difference' => 1,  // Load map n+1 for different zoom
    'radar_cache_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'radar',
    'maps_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'maps' . DIRECTORY_SEPARATOR,
    'api_url' => 'https://api.rainviewer.com/public/weather-maps.json',
    'verify_ssl' => false,
    'timeout' => 10,
];

// Get parameters from URL
$zoom = isset($_GET['zoom']) ? intval($_GET['zoom']) : 7;
$zoom = max(1, min(15, $zoom));  // Clamp to 1-15
$debug = isset($_GET['debug']) && $_GET['debug'] === 'true';

// Ensure cache directory exists
if (!is_dir($config['radar_cache_dir'])) {
    mkdir($config['radar_cache_dir'], 0755, true);
}

// Debug mode setup
if ($debug) {
    echo "<h1>Weather Radar Debug Mode</h1>";
    echo "<h2>Configuration</h2>";
    echo "Zoom level: {$zoom}<br>";
    echo "Location: {$config['lat']}, {$config['lon']}<br>";
    echo "Time offsets: " . implode(', ', $config['time_offsets']) . " minutes<br>";
    echo "Radar scale: {$config['radar_scale']} (" . ($config['radar_scale'] * 100) . "% of map size)<br>";
    echo "Cache dir: {$config['radar_cache_dir']}<br>";
    echo "Maps dir: {$config['maps_dir']}<br><br>";
    ob_implicit_flush(true);
}

// Main execution
try {
    // Step 1: Fetch all data (weather + radar)
    $data = getAllWeatherData($config, $zoom, $debug);

    // Step 2: Render image
    $imageBlob = renderWeatherImage($data, $config, $zoom, $debug);

    // Step 3: Output (unless in debug mode)
    if (!$debug) {
        header('Content-Type: image/bmp');
        header('Content-Length: ' . strlen($imageBlob));
        echo $imageBlob;
    }

} catch (Exception $e) {
    // Error handling
    if ($debug) {
        echo "<br><br><h2 style='color:red;'>❌ Error</h2>";
        echo "<p><strong>Message:</strong> " . htmlspecialchars($e->getMessage()) . "</p>";
        echo "<p><strong>File:</strong> " . $e->getFile() . ":" . $e->getLine() . "</p>";
        echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
        exit;
    }

    // Serve error image (simple white BMP)
    $error = new Imagick();
    $error->newImage(300, 400, 'white');
    $error->setImageFormat('bmp3');
    header('Content-Type: image/bmp');
    echo $error->getImageBlob();
    $error->destroy();
}
