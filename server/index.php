<?php
// Check for debug mode
$debugMode = isset($_GET['debug']) && $_GET['debug'] === 'true';

if ($debugMode) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);

    echo "<h1>Debug Mode</h1>";
    // System info
    /*
    echo "<h2>System Information</h2>";
   echo "PHP Version: " . phpversion() . "<br>";
    echo "Server: " . $_SERVER['SERVER_SOFTWARE'] . "<br>";

    // Check Imagick
    echo "<h2>Imagick Status</h2>";
    if (extension_loaded('imagick')) {
        echo "✓ Imagick extension is loaded<br>";
        echo "Version: " . phpversion('imagick') . "<br>";
    } else {
        echo "<strong>✗ Imagick extension is NOT loaded - THIS IS THE PROBLEM!</strong><br>";
        echo "You need to install php-imagick on your server<br>";
    }
*/
    // Check files
    echo "<h2>File Status</h2>";
    $files = ['aa.png', 'tmp.bmp'];
    foreach ($files as $file) {
        if (file_exists($file)) {
            echo "$file: EXISTS (" . filesize($file) . " bytes), ";
            echo (is_readable($file) ? "readable" : "NOT readable") . ", ";
            echo (is_writable($file) ? "writable" : "NOT writable") . "<br>";
        } else {
            echo "$file: <strong>DOES NOT EXIST</strong><br>";
        }
    }

    // Check directory
    echo "Current directory writable: " . (is_writable(__DIR__) ? "YES" : "<strong>NO - THIS IS A PROBLEM!</strong>") . "<br>";

    // URL parameters
    echo "<h2>URL Parameters</h2>";
    echo "Number: " . (isset($_GET['number']) ? htmlspecialchars($_GET['number']) : 'not set') . "<br>";

    // Try running the actual code
    echo "<h2>Code Execution Test</h2>";
}

ob_start();

try {
    // Get the number parameter from URL
    $number = isset($_GET['number']) ? $_GET['number'] : '';

    if ($debugMode) echo "Step 1: Loading image...<br>";

    // Check if Imagick is available
    if (!extension_loaded('imagick')) {
        throw new Exception('Imagick extension is not loaded. Install php-imagick on your server.');
    }

    // Check if source file exists
    if (!file_exists('aa.png')) {
        throw new Exception('Source file aa.png not found in ' . __DIR__);
    }

    // Load weather.png
    $imagick = new Imagick(realpath("aa.png"));

    if ($debugMode) echo "✓ Image loaded: " . $imagick->getImageWidth() . "x" . $imagick->getImageHeight() . "<br>";

    // If number parameter is provided, draw it in the center
    if ($number !== '') {
        if ($debugMode) echo "Step 2: Drawing number '$number'...<br>";

        $draw = new ImagickDraw();

        // Set font properties for large text
        $draw->setFillColor(new ImagickPixel('#FF0000')); // Red text
        // Note: Font might not be available on all servers, comment out if causing issues
        try {
            $draw->setFont('Arial');
        } catch (Exception $e) {
            // If Arial not available, continue without setting font (will use default)
            if ($debugMode) echo "Warning: Arial font not available, using default<br>";
        }
        $draw->setFontSize(120); // Large font size
        $draw->setFontWeight(700); // Bold
        $draw->setGravity(Imagick::GRAVITY_CENTER); // Center alignment

        // Draw the number in the center
        $imagick->annotateImage($draw, 0, 0, 0, $number);

        if ($debugMode) echo "✓ Number drawn<br>";
    }

    if ($debugMode) echo "Step 3: Processing image (3-color palette)...<br>";

    // Create a 3-color palette: white (#FFFFFF), red (#FF0000), black (#000000)
    // Create palette using drawing instead of setImagePixelColor (which isn't available in older versions)
    $palette = new Imagick();
    $palette->newImage(3, 1, 'white');

    // Draw each color as a 1x1 pixel
    $draw = new ImagickDraw();

    // Draw red pixel at position 1
    $draw->setFillColor('#FF0000');
    $draw->point(1, 0);
    $palette->drawImage($draw);

    // Draw black pixel at position 2
    $draw->setFillColor('#000000');
    $draw->point(2, 0);
    $palette->drawImage($draw);

    // Remap image to our 3-color palette with Floyd-Steinberg dithering
    $imagick->remapImage($palette, Imagick::DITHERMETHOD_FLOYDSTEINBERG);

    if ($debugMode) echo "✓ 3-color palette applied<br>";

    if ($debugMode) echo "Step 4: Converting to BMP format...<br>";

    // Set format to BMP first
    $imagick->setImageFormat('bmp3');  // BMP3 format for better compatibility

    // Quantize to 3 colors (indexed color)
    $imagick->quantizeImage(3, Imagick::COLORSPACE_RGB, 0, true, false);

    // Force to palette/indexed color type
    $imagick->setImageType(Imagick::IMGTYPE_PALETTE);

    // Set depth to 4 bits
    $imagick->setImageDepth(4);

    // Strip metadata
    $imagick->stripImage();

    if ($debugMode) {
        echo "✓ Converted to BMP<br>";
        echo "Image depth: " . $imagick->getImageDepth() . " bits<br>";
        echo "Image type: " . $imagick->getImageType() . "<br>";
        echo "Image colors: " . $imagick->getImageColors() . "<br>";
        echo "Image format: " . $imagick->getImageFormat() . "<br>";
    }

    if ($debugMode) echo "Step 5: Writing temporary file...<br>";

    // Write to temporary file
    $tmpPath = dirname(__FILE__) . DIRECTORY_SEPARATOR . "tmp.bmp";
    $imagick->writeImage($tmpPath);

    if ($debugMode) {
        echo "✓ File written: $tmpPath (" . filesize($tmpPath) . " bytes)<br>";
        echo "<h2>SUCCESS!</h2>";
        echo "<img src='tmp.bmp'>";
        echo "<br><strong>To see the actual image, remove ?debug=true from the URL</strong><br>";
        exit;
    }

    // Send headers and output
    header('Content-Type: image/bmp');
    header('Content-Length: ' . filesize(realpath('tmp.bmp')));
    echo file_get_contents('tmp.bmp');

    ob_flush();
    exit;

} catch (Exception $e) {
    // Clear output buffer
    ob_end_clean();

    if ($debugMode) {
        // Show detailed error in debug mode
        echo "<h2 style='color: red;'>ERROR FOUND!</h2>";
        echo "<strong>Error Message:</strong> " . htmlspecialchars($e->getMessage()) . "<br>";
        echo "<strong>File:</strong> " . htmlspecialchars($e->getFile()) . "<br>";
        echo "<strong>Line:</strong> " . $e->getLine() . "<br>";
        echo "<pre>" . htmlspecialchars($e->getTraceAsString()) . "</pre>";
    } else {
        // In production, show plain text error
        header('Content-Type: text/plain', true, 500);
        echo "Error: " . $e->getMessage() . "\n";
        echo "Add ?debug=true to the URL for detailed debugging information";
    }
    exit;
}
?>
