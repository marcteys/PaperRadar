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
    'input_base_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output',
    'output_dir' => __DIR__ . DIRECTORY_SEPARATOR . 'radar_output' . DIRECTORY_SEPARATOR . 'composite',
    'num_frames' => 4, // Number of most recent frames to composite
];

// Get zoom from URL
if (isset($_GET['zoom'])) {
    $config['zoom'] = intval($_GET['zoom']);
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

// Create output directory
if (!is_dir($config['output_dir'])) {
    mkdir($config['output_dir'], 0755, true);
}

// Find input images
$inputDir = $config['input_base_dir'] . DIRECTORY_SEPARATOR . 'zoom_' . $config['zoom'];
if (!is_dir($inputDir)) {
    die("ERROR: Input directory not found: $inputDir\nRun downloadRadarMultiple.php first.\n");
}

// Get all PNG files, sorted by timestamp (filename)
$files = glob($inputDir . DIRECTORY_SEPARATOR . '*.png');
if (empty($files)) {
    die("ERROR: No images found in $inputDir\n");
}

// Sort by timestamp (newest first)
usort($files, function($a, $b) {
    return basename($b) <=> basename($a);
});

// Take only the number of frames we need
$files = array_slice($files, 0, $config['num_frames']);

if (count($files) < 2) {
    die("ERROR: Need at least 2 images to create composite. Found: " . count($files) . "\n");
}

echo "<h2>Found " . count($files) . " images</h2>\n";
if ($isWeb) echo "<br>";

foreach ($files as $idx => $file) {
    $timestamp = basename($file, '.png');
    echo ($idx + 1) . ". " . date('Y-m-d H:i:s', $timestamp) . " UTC ($timestamp.png)\n";
    if ($isWeb) echo "<br>";
}

echo "\n";
if ($isWeb) echo "<br>";

/**
 * Convert image to red while preserving transparency and intensity
 */
function convertToRed($imagick) {
    // Clone the alpha channel
    $alphaChannel = clone $imagick;
    $alphaChannel->separateImageChannel(Imagick::CHANNEL_ALPHA);

    // Convert to grayscale to get intensity
    $imagick->transformImageColorspace(Imagick::COLORSPACE_GRAY);

    // Create red version: keep intensity in red channel, zero out green and blue
    $imagick->levelImage(0, 1.0, 65535, Imagick::CHANNEL_RED);
    $imagick->evaluateImage(Imagick::EVALUATE_MULTIPLY, 0, Imagick::CHANNEL_GREEN);
    $imagick->evaluateImage(Imagick::EVALUATE_MULTIPLY, 0, Imagick::CHANNEL_BLUE);

    // Restore alpha channel
    $imagick->compositeImage($alphaChannel, Imagick::COMPOSITE_COPYOPACITY, 0, 0);
    $alphaChannel->destroy();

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

        $timestamp = basename($filepath, '.png');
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
    $outputFilename = 'composite_zoom_' . $config['zoom'] . '_' . time() . '.png';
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
        echo "<img src='$relativePath' style='max-width: 100%; border: 1px solid #ccc; background: repeating-linear-gradient(45deg, #ccc 0, #ccc 10px, #fff 10px, #fff 20px);'>";
    }

} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    if ($isWeb) echo "<br>";
    exit(1);
}

echo "\n\nDone!\n";

?>
