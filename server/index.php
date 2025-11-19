<?php
ob_start();

// Load weather.png
$imagick = new Imagick("weather.png");

// Rotate 90 degrees clockwise
$imagick->rotateImage('white', 90);

// Create a 3-color palette: white (#FFFFFF), red (#FF0000), black (#000000)
// Remap the image to these 3 colors with dithering
$imagick->posterizeImage(3, true); // Reduce to 3 color levels with dithering

// Create a palette image with our exact 3 colors
$palette = new Imagick();
$palette->newImage(1, 3, 'white');
$palette->setImageFormat('png');

// Draw the three colors we want
$draw = new ImagickDraw();
$pixelWhite = new ImagickPixel('#FFFFFF');
$pixelRed = new ImagickPixel('#FF0000');
$pixelBlack = new ImagickPixel('#000000');

$palette->newImage(3, 1, 'white');
$palette->setImagePixelColor(0, 0, $pixelWhite);
$palette->setImagePixelColor(1, 0, $pixelRed);
$palette->setImagePixelColor(2, 0, $pixelBlack);

// Remap image to our 3-color palette with Floyd-Steinberg dithering
$imagick->remapImage($palette, Imagick::DITHERMETHOD_FLOYDSTEINBERG);

// Set format to BMP
$imagick->setImageFormat('bmp');

// Set to indexed color mode with 3 colors
$imagick->quantizeImage(3, Imagick::COLORSPACE_RGB, 0, true, false);
$imagick->setImageDepth(8);

// Strip metadata
$imagick->stripImage();

// Write to temporary file
$imagick->writeImage('tmp.bmp');

// Send headers and output
header('Content-Type: image/bmp');
header('Content-Length: ' . filesize('tmp.bmp'));
echo file_get_contents('tmp.bmp');

ob_flush();
exit;

?>

