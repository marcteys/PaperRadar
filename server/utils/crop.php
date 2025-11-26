<?php
/**
 * Image Cropper - Batch crop images
 * Crops 61px from top and 61px from left of all images in /maps folder
 * Optionally adds a semi-transparent overlay rectangle
 *
 * Usage:
 * php crop.php
 * Or via web: crop.php
 *
 * Features:
 * - Crops images (configurable pixels from top/left)
 * - Resizes to 400x300 with center cropping
 * - Optional semi-transparent overlay (position, size, color, opacity configurable)
 *
 * https://cloud.maptiler.com/maps/019abb6f-2f6e-7839-93b2-d55ffb2fefe5/
 * 
 * https://api.maptiler.com/maps/019abb6f-2f6e-7839-93b2-d55ffb2fefe5/?key=zoko4FaR4QZqWq4eXNo8#15/47.217/-1.5744
 */

// Configuration
$config = [
    'input_dir' => __DIR__ . DIRECTORY_SEPARATOR . '../maps/3',
    'output_dir' => __DIR__ . DIRECTORY_SEPARATOR . '../maps/3' . DIRECTORY_SEPARATOR . 'cropped',
    'crop_top' => 61,
    'crop_left' => 61,
    'supported_formats' => ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'],

    // Overlay configuration
    'overlay_enabled' => true,  // Set to true to enable overlay
    'overlay_color' => 'rgba(255, 255, 255, 0.5)',  // Color with alpha (white at 30% opacity)
    'overlay_x' => -20,           // X position (pixels from left)
    'overlay_y' => -20,           // Y position (pixels from top)
    'overlay_width' => 2000,      // Width in pixels
    'overlay_height' => 2000,     // Height in pixels
];

// Check if running via web or CLI
$isWeb = php_sapi_name() !== 'cli';

if ($isWeb) {
    echo "<h1>Image Cropper</h1>";
}

// Check if Imagick is available
if (!extension_loaded('imagick')) {
    die("ERROR: Imagick extension is not loaded. Please install php-imagick.\n");
}

// Check if input directory exists
if (!is_dir($config['input_dir'])) {
    die("ERROR: Input directory does not exist: {$config['input_dir']}\n");
}

// Create output directory if it doesn't exist
if (!is_dir($config['output_dir'])) {
    if (!mkdir($config['output_dir'], 0755, true)) {
        die("ERROR: Could not create output directory: {$config['output_dir']}\n");
    }
    echo "Created output directory: {$config['output_dir']}\n";
    if ($isWeb) echo "<br>";
}

echo "Input directory: {$config['input_dir']}\n";
if ($isWeb) echo "<br>";
echo "Output directory: {$config['output_dir']}\n";
if ($isWeb) echo "<br>";
echo "Crop: {$config['crop_left']}px from left, {$config['crop_top']}px from top\n";
if ($isWeb) echo "<br>";
if ($config['overlay_enabled']) {
    echo "Overlay: ENABLED ({$config['overlay_width']}x{$config['overlay_height']} at {$config['overlay_x']},{$config['overlay_y']}, color: {$config['overlay_color']})\n";
} else {
    echo "Overlay: DISABLED\n";
}
if ($isWeb) echo "<br><br>";

// Get all image files from input directory
$files = [];
$dir = new DirectoryIterator($config['input_dir']);
foreach ($dir as $fileinfo) {
    if ($fileinfo->isFile()) {
        $ext = strtolower($fileinfo->getExtension());
        if (in_array($ext, $config['supported_formats'])) {
            $files[] = $fileinfo->getFilename();
        }
    }
}

if (empty($files)) {
    die("No image files found in {$config['input_dir']}\n");
}

echo "Found " . count($files) . " image(s) to process\n";
if ($isWeb) echo "<br><br>";

if ($isWeb) echo "<h2>Processing...</h2><pre>";

$processed = 0;
$skipped = 0;
$failed = 0;

foreach ($files as $filename) {
    $inputPath = $config['input_dir'] . DIRECTORY_SEPARATOR . $filename;
    $outputPath = $config['output_dir'] . DIRECTORY_SEPARATOR . $filename;

    // Skip if output file already exists
    /*
    if (file_exists($outputPath)) {
        echo "⊘ Skipped (exists): $filename\n";
        $skipped++;
        continue;
    }
*/
    try {
        // Load image
        $imagick = new Imagick($inputPath);

        // Get original dimensions
        $width = $imagick->getImageWidth();
        $height = $imagick->getImageHeight();

        // Calculate new dimensions
        $newWidth = $width - $config['crop_left'];
        $newHeight = $height - $config['crop_top'];

        // Check if image is large enough to crop
        if ($newWidth <= 0 || $newHeight <= 0) {
            echo "✗ Failed: $filename - Image too small to crop ({$width}x{$height})\n";
            $failed++;
            $imagick->destroy();
            continue;
        }

        // Crop image: remove crop_left pixels from left and crop_top pixels from top
        $imagick->cropImage(
            $newWidth,           // new width
            $newHeight,          // new height
            $config['crop_left'], // x offset (pixels to remove from left)
            $config['crop_top']   // y offset (pixels to remove from top)
        );

        // Remove any remaining canvas/virtual pixels
        $imagick->setImagePage(0, 0, 0, 0);

        // Resize to 400x300 with center cropping
        $targetWidth = 400;
        $targetHeight = 300;

        // Calculate aspect ratios
        $currentRatio = $newWidth / $newHeight;
        $targetRatio = $targetWidth / $targetHeight;

        if ($currentRatio > $targetRatio) {
            // Image is wider - fit by height, crop width
            $resizeHeight = $targetHeight;
            $resizeWidth = (int)($resizeHeight * $currentRatio);
        } else {
            // Image is taller - fit by width, crop height
            $resizeWidth = $targetWidth;
            $resizeHeight = (int)($resizeWidth / $currentRatio);
        }

        // Resize image
        $imagick->resizeImage($resizeWidth, $resizeHeight, Imagick::FILTER_LANCZOS, 1);

        // Center crop to exact 400x300
        if ($resizeWidth > $targetWidth || $resizeHeight > $targetHeight) {
            $cropX = (int)(($resizeWidth - $targetWidth) / 2);
            $cropY = (int)(($resizeHeight - $targetHeight) / 2);
            $imagick->cropImage($targetWidth, $targetHeight, $cropX, $cropY);
            $imagick->setImagePage(0, 0, 0, 0);
        }

        // Add semi-transparent overlay if enabled
        if ($config['overlay_enabled']) {
            // Parse RGBA color
            if (preg_match('/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/', $config['overlay_color'], $matches)) {
                $r = (int)$matches[1];
                $g = (int)$matches[2];
                $b = (int)$matches[3];
                $alpha = isset($matches[4]) ? (float)$matches[4] : 1.0;

                // Create overlay rectangle
                $draw = new ImagickDraw();
                $draw->setFillColor(sprintf('rgb(%d, %d, %d)', $r, $g, $b));
                $draw->setFillOpacity($alpha);
                $draw->rectangle(
                    $config['overlay_x'],
                    $config['overlay_y'],
                    $config['overlay_x'] + $config['overlay_width'],
                    $config['overlay_y'] + $config['overlay_height']
                );
                $imagick->drawImage($draw);
                $draw->destroy();
            }
        }

        // Save processed image
        $imagick->writeImage($outputPath);
        $imagick->destroy();

        echo "✓ Processed: $filename ({$width}x{$height} → {$newWidth}x{$newHeight} → {$targetWidth}x{$targetHeight})\n";
        $processed++;

    } catch (Exception $e) {
        echo "✗ Failed: $filename - " . $e->getMessage() . "\n";
        $failed++;
    }

    // Flush output for web
    if ($isWeb) {
        ob_flush();
        flush();
    }
}

if ($isWeb) echo "</pre>";

echo "\n";
if ($isWeb) echo "<br>";
echo "<h2>Summary</h2>";
if ($isWeb) echo "<br>";
echo "Total files: " . count($files) . "\n";
if ($isWeb) echo "<br>";
echo "Processed: $processed\n";
if ($isWeb) echo "<br>";
echo "Skipped: $skipped\n";
if ($isWeb) echo "<br>";
echo "Failed: $failed\n";
if ($isWeb) echo "<br>";
echo "\nDone!\n";

?>
