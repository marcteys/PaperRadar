<?php
/**
 * Radar Image Compositor
 * Takes multiple radar images and creates a red overlay composite
 *
 * Usage:
 * php composeRadar.php
 * Or via web: composeRadar.php?zoom=7
 */

// Configuration
$config = [
    'zoom' => 7,
    'mode' => 'simple', // 'simple' or 'tiled' - which download method was used
    'input_base_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output',
    'output_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output' . DIRECTORY_SEPARATOR . 'composite',
    'num_frames' => 2, // Number of most recent frames to composite
];

// Get parameters from URL
if (isset($_GET['zoom'])) {
    $config['zoom'] = intval($_GET['zoom']);
}
if (isset($_GET['mode'])) {
    $mode = $_GET['mode'];
    if (in_array($mode, ['simple', 'tiled'])) {
        $config['mode'] = $mode;
    }
}

// Check if running via web or CLI
$isWeb = php_sapi_name() !== 'cli';

if ($isWeb) {
    echo "<h1>Radar Image Compositor</h1>";
    ob_implicit_flush(true);
}

// Check if Imagick is available
if (!extension_loaded('imagick')) {
    die("ERROR: Imagick extension is not loaded.\n");
}

// Display configuration
echo "<h2>Configuration</h2>\n";
echo "Mode: {$config['mode']}\n";
if ($isWeb) echo "<br>";
echo "Zoom level: {$config['zoom']}\n";
if ($isWeb) echo "<br>";
echo "Frames to composite: {$config['num_frames']}\n";
if ($isWeb) echo "<br><br>";

// Create output directory
if (!is_dir($config['output_dir'])) {
    mkdir($config['output_dir'], 0755, true);
}

// Find input images based on mode
if ($config['mode'] === 'simple') {
    $inputDir = $config['input_base_dir'] . DIRECTORY_SEPARATOR . 'simple';
    $downloadScript = 'downloadRadarSimple.php';
} else {
    $inputDir = $config['input_base_dir'] . DIRECTORY_SEPARATOR . 'zoom_' . $config['zoom'];
    $downloadScript = 'downloadRadarMultiple.php';
}

if (!is_dir($inputDir)) {
    die("ERROR: Input directory not found: $inputDir\nRun $downloadScript first.\n");
}

// Get all PNG files, sorted by timestamp (filename)
if ($config['mode'] === 'simple') {
    // Simple mode: radar_{timestamp}_z{zoom}.png
    $files = glob($inputDir . DIRECTORY_SEPARATOR . 'radar_*_z' . $config['zoom'] . '.png');
} else {
    // Tiled mode: {timestamp}.png
    $files = glob($inputDir . DIRECTORY_SEPARATOR . '*.png');
}

if (empty($files)) {
    die("ERROR: No images found in $inputDir\n");
}

/**
 * Extract timestamp from filename based on mode
 */
function extractTimestamp($filename, $mode) {
    $basename = basename($filename, '.png');
    if ($mode === 'simple') {
        // Simple mode: radar_{timestamp}_z{zoom}.png
        if (preg_match('/^radar_(\d+)_z\d+$/', $basename, $matches)) {
            return intval($matches[1]);
        }
    } else {
        // Tiled mode: {timestamp}.png
        return intval($basename);
    }
    return 0;
}

// Sort by timestamp (newest first)
usort($files, function($a, $b) use ($config) {
    $timestampA = extractTimestamp($a, $config['mode']);
    $timestampB = extractTimestamp($b, $config['mode']);
    return $timestampB <=> $timestampA;
});

// Take only the number of frames we need
$files = array_slice($files, 0, $config['num_frames']);

if (count($files) < 2) {
    die("ERROR: Need at least 2 images to create composite. Found: " . count($files) . "\n");
}

echo "<h2>Found " . count($files) . " images</h2>\n";
if ($isWeb) echo "<br>";

foreach ($files as $idx => $file) {
    $timestamp = extractTimestamp($file, $config['mode']);
    $displayName = basename($file);
    echo ($idx + 1) . ". " . date('Y-m-d H:i:s', $timestamp) . " UTC ($displayName)\n";
    if ($isWeb) echo "<br>";
}

echo "\n";
if ($isWeb) echo "<br>";

/**
 * Convert image to pure red (#FF0000) while preserving transparency
 */
function convertToRed($imagick) {
    // Save the alpha channel (transparency mask - where radar data exists)
    $alpha = clone $imagick;
    $alpha->separateImageChannel(Imagick::CHANNEL_ALPHA);

    // Get image dimensions
    $width = $imagick->getImageWidth();
    $height = $imagick->getImageHeight();

    // Create a new solid red image
    $imagick->newImage($width, $height, '#FF0000');
    $imagick->setImageFormat('png');

    // Apply the saved alpha channel (transparent where no radar, opaque where radar exists)
    $imagick->compositeImage($alpha, Imagick::COMPOSITE_COPYOPACITY, 0, 0);
    $alpha->destroy();

    return $imagick;
}

// Create composite
echo "<h2>Creating Composite</h2>\n";
if ($isWeb) echo "<br>";

try {
    // Get dimensions from first image
    $firstImg = new Imagick($files[0]);
    $width = $firstImg->getImageWidth();
    $height = $firstImg->getImageHeight();
    $firstImg->destroy();

    echo "Canvas size: {$width}x{$height}\n";
    if ($isWeb) echo "<br>";

    // Create transparent canvas
    $composite = new Imagick();
    $composite->newImage($width, $height, new ImagickPixel('transparent'));
    $composite->setImageFormat('png');
    $composite->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

    // Calculate opacity values (100% to 20%)
    $numImages = count($files);
    $opacityStep = ($numImages > 1) ? (100 - 20) / ($numImages - 1) : 0;

    // Process each image (oldest to newest, so newest appears on top)
    foreach (array_reverse($files, true) as $index => $filepath) {
        $reverseIndex = $numImages - $index - 1;
        $opacity = 100 - ($reverseIndex * $opacityStep);
        $opacityPercent = round($opacity);

        $timestamp = extractTimestamp($filepath, $config['mode']);
        echo "Layer " . ($numImages - $index) . "/{$numImages}: " . date('H:i', $timestamp) . " - Opacity: {$opacityPercent}%\n";
        if ($isWeb) echo "<br>";

        // Load image
        $layer = new Imagick($filepath);

        // Ensure alpha channel is activated
        $layer->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

        // Convert to red while preserving transparency
        convertToRed($layer);

        // Apply layer opacity
        if ($opacity < 100) {
            $layer->evaluateImage(Imagick::EVALUATE_MULTIPLY, $opacity / 100, Imagick::CHANNEL_ALPHA);
        }

        // Composite onto canvas
        $composite->compositeImage($layer, Imagick::COMPOSITE_OVER, 0, 0);

        $layer->destroy();
    }

    // Save composite
    $outputFilename = 'composite_' . $config['mode'] . '_zoom_' . $config['zoom'] . '_' . time() . '.png';
    $outputPath = $config['output_dir'] . DIRECTORY_SEPARATOR . $outputFilename;

    $composite->writeImage($outputPath);
    $composite->destroy();

    $fileSize = round(filesize($outputPath) / 1024, 2);

    echo "\n";
    if ($isWeb) echo "<br>";
    echo "<h2>✓ Success!</h2>\n";
    echo "Composite saved: $outputPath\n";
    if ($isWeb) echo "<br>";
    echo "File size: {$fileSize} KB\n";
    if ($isWeb) echo "<br><br>";

    // Display result
    if ($isWeb) {
        $relativePath = 'radar_output/composite/' . $outputFilename;
        echo "<h2>Result</h2>";
        echo "<p>Red overlay showing weather movement (brightest = most recent)</p>";
        echo "<a href='$relativePath' target='_blank'>View full size</a><br><br>";
        echo "<img src='$relativePath' style='max-width: 100%; border: 1px solid #ccc;'>";
    }

} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    if ($isWeb) echo "<br>";
    exit(1);
}

echo "\n\nDone!\n";

?>
