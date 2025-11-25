<?php
/**
 * Weather Radar E-Paper Display
 * Serves radar overlay on map as 3-color BMP for e-paper display
 *
 * Usage: image-7.bmp (zoom level 7) or image.bmp (default zoom 7)
 */

// Configuration
$config = [
    'lat' => 47.217,
    'lon' => -1.5744,
    'tile_size' => 512,
    'time_offsets' => [0,-10,-30,-60],  // Number of frames = number of offsets
    'radar_scale' => 0.8,  // Scale factor for radar overlay (0.8 = 80% of map size)
    'map_index_difference' => 1,  // load map n+1
    'radar_cache_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'radar',
    'maps_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'maps' . DIRECTORY_SEPARATOR . 'cropped',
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

/**
 * Fetch RainViewer API data
 */
function fetchRadarAPI($config) {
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
    return ($httpCode === 200 && $data) ? json_decode($data, true) : null;
}

/**
 * Download single radar frame
 */
function downloadRadarFrame($timestamp, $config, $zoom) {
    $url = "https://tilecache.rainviewer.com/v2/radar/{$timestamp}/{$config['tile_size']}/{$zoom}/{$config['lat']}/{$config['lon']}/1/1_1.png";
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);
    if (!$config['verify_ssl']) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }
    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($httpCode === 200 && $data) ? $data : null;
}

/**
 * Convert image to pure red with transparency preserved
 */
function convertToRed($imagick) {
    $alpha = clone $imagick;
    $alpha->separateImageChannel(Imagick::CHANNEL_ALPHA);
    $width = $imagick->getImageWidth();
    $height = $imagick->getImageHeight();
    $imagick->newImage($width, $height, '#FF0000');
    $imagick->setImageFormat('png');
    $imagick->compositeImage($alpha, Imagick::COMPOSITE_COPYOPACITY, 0, 0);
    $alpha->destroy();
    return $imagick;
}

/**
 * Get or create cached radar composite
 */
function getRadarComposite($config, $zoom, $debug = false) {
    $cacheFile = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "composite_z{$zoom}.png";

    if ($debug) echo "<h2>Step 1: Fetching Radar Data</h2>";

    // Fetch fresh radar data
    $apiData = fetchRadarAPI($config);
    if (!$apiData) {
        if ($debug) echo "✗ Failed to fetch API data<br>";
        return null;
    }
    if ($debug) echo "✓ API data fetched successfully<br>";

    $radarFrames = array_merge(
        $apiData['radar']['past'] ?? [],
        $apiData['radar']['nowcast'] ?? []
    );
    if (empty($radarFrames)) {
        if ($debug) echo "✗ No radar frames available<br>";
        return null;
    }
    if ($debug) echo "✓ Found " . count($radarFrames) . " available frames<br><br>";

    // Find frames for time offsets
    if ($debug) echo "<h2>Step 2: Downloading Radar Frames</h2>";
    $frames = [];
    foreach ($config['time_offsets'] as $idx => $offsetMinutes) {
        $targetTime = time() + ($offsetMinutes * 60);
        $closest = null;
        $closestDiff = PHP_INT_MAX;
        foreach ($radarFrames as $frame) {
            $diff = abs($frame['time'] - $targetTime);
            if ($diff < $closestDiff) {
                $closestDiff = $diff;
                $closest = $frame;
            }
        }
        if ($closest) {
            $label = $offsetMinutes == 0 ? 'Latest' : $offsetMinutes . ' min';
            if ($debug) echo "Frame " . ($idx + 1) . " ($label): " . date('H:i:s', $closest['time']) . "... ";
            $data = downloadRadarFrame($closest['time'], $config, $zoom);
            if ($data) {
                $frames[] = ['data' => $data, 'time' => $closest['time'], 'offset' => $offsetMinutes];
                if ($debug) echo "✓<br>";
            } else {
                if ($debug) echo "✗<br>";
            }
        }
    }

    if (empty($frames)) {
        if ($debug) echo "✗ No frames downloaded<br>";
        return null;
    }
    if ($debug) echo "<br>";

    // Create composite
    if ($debug) echo "<h2>Step 3: Creating Red Overlay Composite</h2>";
    $firstImg = new Imagick();
    $firstImg->readImageBlob($frames[0]['data']);
    $width = $firstImg->getImageWidth();
    $height = $firstImg->getImageHeight();
    $firstImg->destroy();

    if ($debug) echo "Canvas size: {$width}x{$height}<br>";

    $composite = new Imagick();
    $composite->newImage($width, $height, new ImagickPixel('transparent'));
    $composite->setImageFormat('png');
    $composite->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

    // Layer frames with opacity gradient (newest=100%, oldest=20%)
    $numFrames = count($frames);
    $opacityStep = ($numFrames > 1) ? ((100 - 20) / ($numFrames - 1) ) : 0;

    foreach (array_reverse($frames) as $index => $frame) {
        $layer = new Imagick();
        $layer->readImageBlob($frame['data']);
        $layer->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

        convertToRed($layer);

        $opacity = 20 + ($index * $opacityStep);
        $opacityPercent = round($opacity);
        if ($debug) {
            $label = $frame['offset'] == 0 ? 'Latest' : $frame['offset'] . 'min';
            echo "Layer " . ($index + 1) . ": $label (opacity: {$opacityPercent}%)<br>";
        }

        if ($opacity < 100) {
            $layer->evaluateImage(Imagick::EVALUATE_MULTIPLY, $opacity / 100, Imagick::CHANNEL_ALPHA);
        }

        $composite->compositeImage($layer, Imagick::COMPOSITE_OVER, 0, 0);
        $layer->destroy();
    }

    // Save to cache
    $composite->writeImage($cacheFile);

    // Debug: save composite image
    if ($debug) {
        $debugPath = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "debug_composite_z{$zoom}.png";
        $composite->writeImage($debugPath);
        echo "<br><strong>Radar composite created</strong><br>";
        echo "<img src='cache/radar/debug_composite_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    return $composite;
}

/**
 * Create 3-color palette (black, white, red)
 */
function create3ColorPalette($imagick) {
    $palette = new Imagick();
    $palette->newImage(3, 1, 'white');
    $draw = new ImagickDraw();
    $draw->setFillColor('#FF0000');
    $draw->point(1, 0);
    $palette->drawImage($draw);
    $draw->setFillColor('#000000');
    $draw->point(2, 0);
    $palette->drawImage($draw);
    $imagick->remapImage($palette, Imagick::DITHERMETHOD_FLOYDSTEINBERG);
    $palette->destroy();
}

// Main execution
try {
    // Get radar composite (from cache or fresh download)
    $radarOverlay = getRadarComposite($config, $zoom, $debug);

    // Load base map
    if ($debug) echo "<h2>Step 4: Loading Base Map</h2>";
    $mapToLoad = $zoom + $config['map_index_difference'];
    $mapPath = $config['maps_dir'] . DIRECTORY_SEPARATOR . "{$mapToLoad}.png";
    if (!file_exists($mapPath)) {
        throw new Exception("Map not found for zoom level {$mapToLoad}");
    }

    $image = new Imagick($mapPath);
    $mapWidth = $image->getImageWidth();
    $mapHeight = $image->getImageHeight();
    if ($debug) echo "Map loaded: {$mapWidth}x{$mapHeight}<br>";

    // Enhance contrast and darken map for better red overlay visibility
    if ($debug) echo "Enhancing map contrast...<br>";
    $image->transformImageColorspace(Imagick::COLORSPACE_GRAY);  // Convert to grayscale
    $image->brightnessContrastImage(-20, 20);  // Darken (-30 brightness) and increase contrast (+40)
    $image->normalizeImage();  // Normalize for better contrast distribution
    $image->transformImageColorspace(Imagick::COLORSPACE_RGB);  // Convert to grayscale

    if ($debug) {
        $debugMapPath = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "debug_map_enhanced_z{$zoom}.png";
        $image->writeImage($debugMapPath);
        echo "✓ Map enhanced (grayscale + high contrast)<br>";
        echo "<img src='cache/radar/debug_map_enhanced_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    // Composite radar on map (center-aligned)
    if ($debug) echo "<h2>Step 5: Compositing Radar on Map</h2>";
    if ($radarOverlay) {
        $radarWidth = $radarOverlay->getImageWidth();
        $radarHeight = $radarOverlay->getImageHeight();

        if ($debug) echo "Original radar size: {$radarWidth}x{$radarHeight}<br>";

        // Scale radar by configured factor
        $scaledWidth = (int)($radarWidth * $config['radar_scale']);
        $scaledHeight = (int)($radarHeight * $config['radar_scale']);
        $radarOverlay->resizeImage($scaledWidth, $scaledHeight, Imagick::FILTER_POINT, 1);

        if ($debug) echo "Scaled radar to: {$scaledWidth}x{$scaledHeight} ({$config['radar_scale']}x map size)<br>";

        // Center the scaled radar on the map
        $offsetX = (int)(($mapWidth - $scaledWidth) / 2);
        $offsetY = (int)(($mapHeight - $scaledHeight) / 2);

        if ($debug) echo "Center offset: X={$offsetX}, Y={$offsetY}<br>";

        $image->compositeImage($radarOverlay, Imagick::COMPOSITE_OVER, $offsetX, $offsetY);
        $radarOverlay->destroy();

        // Debug: save map+radar composite
        if ($debug) {
            $debugPath = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "debug_map_radar_z{$zoom}.png";
            $image->writeImage($debugPath);
            echo "<br><strong>Map + Radar composite</strong><br>";
            echo "<img src='cache/radar/debug_map_radar_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
        }
    } else {
        if ($debug) echo "No radar data available<br><br>";
    }

    /*
    // Rotate 90 degrees for e-paper orientation
    if ($debug) echo "<h2>Step 6: Rotating 90°</h2>";
    $image->rotateImage(new ImagickPixel('white'), 90);
    if ($debug) echo "✓ Rotated<br><br>";
    */

    // Add UI overlay
    if ($debug) echo "<h2>Step 6: Adding UI Overlay</h2>";

    // Font paths
    $fontDDIN = __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'D-DIN.ttf';
    $fontDDINBold = __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'DINNextLTPro-Medium.ttf';
    $fontWeatherIcons = __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'weathericons-regular-webfont.ttf';

    // Bottom right: Red rounded rectangle with weather icon and temperature
    $rectWidth = 50;
    $rectHeight = 100;
    $rectX = 10;
    $rectY = $mapHeight - $rectHeight - 10;
    $cornerRadius = $rectWidth/2;  // More rounded for pill shape

    $draw = new ImagickDraw();

    // Draw rounded rectangle (red fill)
    $draw->setFillColor('#FF0000');
    $draw->setStrokeWidth(0);
    $draw->roundRectangle(
        $rectX, $rectY,
        $rectX + $rectWidth, $rectY + $rectHeight,
        $cornerRadius, $cornerRadius
    );
    $image->drawImage($draw);

    // Draw weather icon at top (using weathericons font)
    // Icon: wi_rain_mix (&#xf017;) - rain/snow mix
    $drawIcon = new ImagickDraw();
    $drawIcon->setFillColor('#FFFFFF');  // White icon
    $drawIcon->setFont($fontWeatherIcons);
    $drawIcon->setFontSize(32);
    $drawIcon->setGravity(Imagick::GRAVITY_NORTHWEST);
    $weatherIcon = html_entity_decode('&#xf017;', ENT_NOQUOTES, 'UTF-8');  // wi_rain_mix
    $image->annotateImage($drawIcon, $rectX + 8, $rectY, 0, $weatherIcon);

    // Draw temperature text at bottom (using D-DIN font)
    $drawTemp = new ImagickDraw();
    $drawTemp->setFillColor('#ffffff');  // White text
    $drawTemp->setFont($fontDDIN);
    $drawTemp->setFontSize(30);
    $drawTemp->setGravity(Imagick::GRAVITY_NORTHWEST);
    $drawTemp->setTextAlignment(Imagick::ALIGN_CENTER);
    $image->annotateImage($drawTemp, $rectX+$rectWidth/2, $rectY + $rectHeight-15, 0, '35');


    $draw->destroy();


    
// Bottom right: Red rounded rectangle with weather icon and temperature
    $rectWidth = 50;
    $rectHeight = 20;
    $rectX = 10;
    $rectY = 10;
    $cornerRadius = $rectHeight/2;  // More rounded for pill shape

    $draw = new ImagickDraw();
    $draw->setFillColor('#cbcbcbff');
    $draw->setStrokeWidth(0);
    $draw->roundRectangle(
        $rectX, $rectY,
        $rectX + $rectWidth, $rectY + $rectHeight,
        $cornerRadius, $cornerRadius
    );
    $image->drawImage($draw);


        // Draw temperature text at bottom (using D-DIN font)
    $drawTempHigh = new ImagickDraw();
    $drawTempHigh->setFillColor('#000000ff');  // White text
    $drawTempHigh->setFont($fontDDINBold);
    $drawTempHigh->setFontSize(12);
    $drawTempHigh->setGravity(Imagick::GRAVITY_NORTHWEST);
    $drawTempHigh->setTextAlignment(Imagick::ALIGN_CENTER);
    $image->annotateImage($drawTempHigh, $rectX+$rectWidth/2, $rectY + $rectHeight/2+5, 0, '13:20');


    if ($debug) {
        echo "✓ UI overlay added<br>";
        echo "- Red rounded rectangle at bottom right<br>";
        echo "- Weather icon (rain/snow) in white<br>";
        echo "- Temperature '18°' in white using D-DIN font<br>";

        $debugUIPath = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "debug_ui_overlay_z{$zoom}.png";
        $image->writeImage($debugUIPath);
        echo "<br><img src='cache/radar/debug_ui_overlay_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    // Convert to 3-color palette
    if ($debug) echo "<h2>Step 7: Converting to 3-Color Palette</h2>";
    create3ColorPalette($image);
    if ($debug) echo "✓ Converted to black/white/red palette<br><br>";

    // Convert to BMP
    if ($debug) echo "<h2>Step 8: Converting to BMP Format</h2>";
    $image->setImageFormat('bmp3');
    $image->quantizeImage(3, Imagick::COLORSPACE_RGB, 0, true, false);
    $image->setImageType(Imagick::IMGTYPE_PALETTE);
    $image->setImageDepth(4);
    $image->stripImage();
    if ($debug) {
        echo "Format: " . $image->getImageFormat() . "<br>";
        echo "Depth: " . $image->getImageDepth() . " bits<br>";
        echo "Colors: " . $image->getImageColors() . "<br><br>";
    }

    // Debug mode: save and display final image
    if ($debug) {
        $debugPath = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "debug_final_z{$zoom}.bmp";
        $image->writeImage($debugPath);
        echo "<h2>Final BMP Output</h2>";
        echo "<img src='cache/radar/debug_final_z{$zoom}.bmp' style='max-width:500px; border:1px solid #ccc;'><br>";
        echo "<br><strong>Debug complete!</strong> Remove ?debug=true to get BMP output.<br>";
        $image->destroy();
        exit;
    }

    // Output BMP
    header('Content-Type: image/bmp');
    header('Content-Length: ' . $image->getImageLength());
    echo $image->getImageBlob();
    $image->destroy();

} catch (Exception $e) {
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
?>
