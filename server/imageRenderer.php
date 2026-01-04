<?php
/**
 * Image Renderer Component
 * Handles all graphical operations and image manipulation
 */

/**
 * Convert image to pure red with transparency preserved
 */
function convertToRed($imagick) {
    // Ensure the image has an alpha channel
    $imagick->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);
    $imagick->transformImageColorspace(Imagick::COLORSPACE_RGB);
    // Convert all visible pixels to red while preserving alpha channel
    // Set red channel to max, green and blue to 0
    $imagick->evaluateImage(Imagick::EVALUATE_SET, 255, Imagick::CHANNEL_RED);
    $imagick->evaluateImage(Imagick::EVALUATE_SET, 0, Imagick::CHANNEL_GREEN);
    $imagick->evaluateImage(Imagick::EVALUATE_SET, 0, Imagick::CHANNEL_BLUE);
    $color1 = new \ImagickPixel("rgb(255, 0, 0)");
    $imagick->colorizeImage($color1, 1, true);
//echo '<img src="data:image/jpg;base64,'.base64_encode($imagick->getImageBlob()).'" alt="" />';

    return $imagick;
}

/**
 * Create 3-color palette (black, white, red) for e-paper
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

/**
 * Draw a smooth bezier chart for precipitation forecast
 */
function drawChart($image, $x, $y, $width, $height, $data, $fontPath = null) {
    if (count($data) != 12) {
        return false;
    }

    $draw = new ImagickDraw();
    $draw->setStrokeColor('#FF0000');
    $draw->setStrokeWidth(3);
    $draw->setFillColor('#d7d7d7ff');
    $draw->setFillOpacity(0.2);
    $draw->setStrokeAntialias(false);
    $draw->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);

    $stepX = $width / 11;
    $stepY = $height / 3;

    // Create interpolated points for smoother curve
    $coordinates = [];
    $smoothness = 10;

    $coordinates[] = ['x' => $x-25, 'y' => $y + $height];

    for ($i = 0; $i < 12; $i++) {
        $pointX = $x + ($i * $stepX);
        $pointY = $y + $height - ($data[$i] * $stepY);
        $coordinates[] = ['x' => $pointX, 'y' => $pointY];

        if ($i < 11) {
            $nextPointX = $x + (($i + 1) * $stepX);
            $nextPointY = $y + $height - ($data[$i + 1] * $stepY);

            for ($j = 1; $j <= $smoothness; $j++) {
                $t = $j / ($smoothness + 1);
                $interpX = $pointX + ($nextPointX - $pointX) * $t;
                $interpY = $pointY + ($nextPointY - $pointY) * $t;
                $coordinates[] = ['x' => $interpX, 'y' => $interpY];
            }
        }
    }

        // add extra lines to close
        
    $coordinates[] = ['x' => $interpX+30, 'y' => $interpY];
    $coordinates[] = ['x' => $interpX+60, 'y' => $interpY];
    $coordinates[] = ['x' => $interpX+60, 'y' => $interpY+100];



    // Draw horizontal axis graduations
    $axisY = $y + $height - 8;
    $tickHeight = 5;
    $shadowOffset = 1;

    // Draw tick shadows
    $shadowDraw = new ImagickDraw();
    $shadowDraw->setStrokeColor('#000000');
    $shadowDraw->setStrokeWidth(1);

    for ($i = 0; $i < 12; $i++) {
        $tickX = $x + ($i * $stepX);
        $shadowDraw->line($tickX + $shadowOffset, $axisY + $shadowOffset,
                         $tickX + $shadowOffset, $axisY + $tickHeight + $shadowOffset);
    }
    $image->drawImage($shadowDraw);
    $shadowDraw->destroy();

    // Draw actual tick marks
    $axisDraw = new ImagickDraw();
    $axisDraw->setStrokeColor('#ffffffff');
    $axisDraw->setStrokeWidth(1);

    for ($i = 0; $i < 12; $i++) {
        $tickX = $x + ($i * $stepX);
        $axisDraw->line($tickX, $axisY, $tickX, $axisY + $tickHeight);
    }
    $image->drawImage($axisDraw);
    $axisDraw->destroy();

    // Draw bezier curve shadow (offset coordinates)
    $shadowCoordinates = [];
    foreach ($coordinates as $coord) {
        $shadowCoordinates[] = [
            'x' => $coord['x'] ,
            'y' => $coord['y'] - $shadowOffset
        ];
    }

    $shadowCurve = new ImagickDraw();
    $shadowCurve->setStrokeColor('#000000ff');
    $shadowCurve->setStrokeWidth(3);
    $shadowCurve->setFillOpacity(0);
    $shadowCurve->setStrokeAntialias(false);
    $shadowCurve->setStrokeLineJoin(Imagick::LINEJOIN_ROUND);
    $shadowCurve->bezier($shadowCoordinates);
    $image->drawImage($shadowCurve);
    $shadowCurve->destroy();

    // Draw bezier curve (actual red curve)
    $draw->bezier($coordinates);
    $image->drawImage($draw);
    $draw->destroy();




    // Draw time labels
    if ($fontPath && file_exists($fontPath)) {
        $timeLabels = [
            1 => '5min',
            4 => '20min',
            10 => '50min'
        ];

        // Text shadows
        $shadowLabel = new ImagickDraw();
        $shadowLabel->setFont($fontPath);
        $shadowLabel->setFontSize(8);
        $shadowLabel->setFillColor('#000000');
        $shadowLabel->setTextAlignment(Imagick::ALIGN_CENTER);
        $shadowLabel->setGravity(Imagick::GRAVITY_NORTHWEST);

        foreach ($timeLabels as $index => $label) {
            $labelX = $x + ($index * $stepX);
            $labelY = $axisY + $tickHeight + 14;
            $image->annotateImage($shadowLabel, $labelX + $shadowOffset, $labelY + $shadowOffset, 0, $label);
        }
        $shadowLabel->destroy();

        // Actual text
        $labelDraw = new ImagickDraw();
        $labelDraw->setFont($fontPath);
        $labelDraw->setFontSize(8);
        $labelDraw->setFillColor('#ffffffff');
        $labelDraw->setTextAlignment(Imagick::ALIGN_CENTER);
        $labelDraw->setGravity(Imagick::GRAVITY_NORTHWEST);

        foreach ($timeLabels as $index => $label) {
            $labelX = $x + ($index * $stepX);
            $labelY = $axisY + $tickHeight + 14;
            $image->annotateImage($labelDraw, $labelX, $labelY, 0, $label);
        }
        $labelDraw->destroy();

    }

    return true;
}

/**
 * Create radar composite from frames
 */
function createRadarComposite($frames, $opacityLevels, $cacheDir, $zoom, $debug = false) {
    if (empty($frames)) {
        return null;
    }

    if ($debug) echo "<h2>Step 4: Creating Red Overlay Composite</h2>";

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

    // Layer frames with opacity gradient
    foreach (($frames) as $index => $frame) {
        $layer = new Imagick();
        $layer->readImageBlob($frame['data']);
        $layer->setImageAlphaChannel(Imagick::ALPHACHANNEL_ACTIVATE);

        convertToRed($layer);

        $opacity = $opacityLevels[$index];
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

    if ($debug) {
        echo "<br>✓ Radar composite created<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_4_radar_composite_z{$zoom}-{$index}.png";
        $composite->writeImage($debugPath);
        echo "<img src='cache/radar/debug_4_radar_composite_z{$zoom}-{$index}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }
    }

    return $composite;
}

/**
 * Load and enhance map
 */
function loadAndEnhanceMap($mapPath, $cacheDir, $zoom, $debug = false) {
    if ($debug) echo "<h2>Step 5: Loading Base Map</h2>";

    if (!file_exists($mapPath)) {
        throw new Exception("Map not found: {$mapPath}");
    }

    $image = new Imagick($mapPath);
    $mapWidth = $image->getImageWidth();
    $mapHeight = $image->getImageHeight();
    if ($debug) echo "Map loaded: {$mapWidth}x{$mapHeight}<br>";

    // Enhance contrast and darken map
    if ($debug) echo "Enhancing map contrast...<br>";
    $image->transformImageColorspace(Imagick::COLORSPACE_GRAY);
   // $image->brightnessContrastImage(90, 50);
   // $image->normalizeImage();
    $image->transformImageColorspace(Imagick::COLORSPACE_RGB);

    if ($debug) {
        echo "✓ Map enhanced (grayscale + high contrast)<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_5_map_enhanced_z{$zoom}.png";
        $image->writeImage($debugPath);
        echo "<img src='cache/radar/debug_5_map_enhanced_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    return $image;
}

/**
 * Composite radar on map
 */
function compositeRadarOnMap($image, $radarOverlay, $config, $cacheDir, $zoom, $debug = false) {
    if ($debug) echo "<h2>Step 6: Compositing Radar on Map</h2>";

    if (!$radarOverlay) {
        if ($debug) echo "No radar data available<br><br>";
        return;
    }

    $mapWidth = $image->getImageWidth();
    $mapHeight = $image->getImageHeight();
    $radarWidth = $radarOverlay->getImageWidth();
    $radarHeight = $radarOverlay->getImageHeight();

    if ($debug) echo "Original radar size: {$radarWidth}x{$radarHeight}<br>";

    // Scale radar by configured factor
    $scaledWidth = (int)($radarWidth * $config['radar_scale']);
    $scaledHeight = (int)($radarHeight * $config['radar_scale']);
    $radarOverlay->resizeImage($scaledWidth, $scaledHeight, Imagick::FILTER_POINT, 1);

    if ($debug) echo "Scaled radar to: {$scaledWidth}x{$scaledHeight}<br>";

    // Center the scaled radar on the map
    $offsetX = (int)(($mapWidth - $scaledWidth) / 2);
    $offsetY = (int)(($mapHeight - $scaledHeight) / 2);

    if ($debug) echo "Center offset: X={$offsetX}, Y={$offsetY}<br>";

    $image->compositeImage($radarOverlay, Imagick::COMPOSITE_OVER, $offsetX, $offsetY);

    if ($debug) {
        echo "✓ Radar composited on map<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_6_map_with_radar_z{$zoom}.png";
        $image->writeImage($debugPath);
        echo "<img src='cache/radar/debug_6_map_with_radar_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }
}

/**
 * Draw weather widget (red pill with icon and temp)
 */
function drawWeatherWidget($image, $weatherData, $fonts, $debug = false) {
    $mapHeight = $image->getImageHeight();

    $rectWidth = 50;
    $rectHeight = 100;
    $rectX = 10;
    $rectY = $mapHeight - $rectHeight - 10 - 3;
    $cornerRadius = $rectWidth / 2;

    $draw = new ImagickDraw();
    $draw->setFillColor('#FF0000');
    $draw->setStrokeColor('#000000ff');
    $draw->setStrokeWidth(1);
    $draw->roundRectangle(
        $rectX, $rectY,
        $rectX + $rectWidth, $rectY + $rectHeight,
        $cornerRadius, $cornerRadius
    );
    $image->drawImage($draw);
    $draw->destroy();

    // Draw weather icon
    $drawIcon = new ImagickDraw();
    $drawIcon->setFillColor('#FFFFFF');
    $drawIcon->setFont($fonts['weatherIcons']);
    $drawIcon->setFontSize(32);
    $drawIcon->setTextAlignment(Imagick::ALIGN_CENTER);
    $image->annotateImage($drawIcon, $rectX + $rectWidth/2, $rectY+38, 0, $weatherData['icon_code']);

    // Draw temperature
    $drawTemp = new ImagickDraw();
    $drawTemp->setFillColor('#ffffff');
    $drawTemp->setFont($fonts['ddin']);
    $drawTemp->setFontSize(30);
    $drawTemp->setGravity(Imagick::GRAVITY_NORTHWEST);
    $drawTemp->setTextAlignment(Imagick::ALIGN_CENTER);
    $image->annotateImage($drawTemp, $rectX + $rectWidth / 2, $rectY + $rectHeight - 15, 0, $weatherData['temp']);

    if ($debug) {
        echo "- Weather icon: {$weatherData['description']} (ID: {$weatherData['weather_id']})<br>";
        echo "- Temperature: {$weatherData['temp']}°C<br>";
    }
}

/**
 * Draw time widget (grey pill with time)
 */
function drawTimeWidget($image, $time, $fonts, $debug = false) {
    $rectWidth = 50;
    $rectHeight = 20;
    $rectX = 10;
    $rectY = 10;
    $cornerRadius = $rectHeight / 2;

    $draw = new ImagickDraw();
    $draw->setFillColor('#ccccccff');
    $draw->setStrokeWidth(0);
    $draw->roundRectangle(
        $rectX, $rectY,
        $rectX + $rectWidth, $rectY + $rectHeight,
        $cornerRadius, $cornerRadius
    );
    $image->drawImage($draw);
    $draw->destroy();

    // Draw time
    $drawTime = new ImagickDraw();
    $drawTime->setFont($fonts['ddinBold']);
    $drawTime->setFontSize(13);
    $drawTime->setStrokeWidth(0);
    $drawTime->setFillColor('#000000');
    $drawTime->setTextAlignment(Imagick::ALIGN_CENTER);
    $image->annotateImage($drawTime, $rectX + $rectWidth / 2, $rectY + $rectHeight / 2 + 5, 0, $time);

    if ($debug) {
        echo "- Last update time: {$time}<br>";
    }
}

/**
 * Draw daily weather forecast circle (red circle with severe weather icon)
 */
function drawDailyWeatherCircle($image, $forecastData, $fonts, $debug = false) {
    $mapHeight = $image->getImageHeight();

    $circleSize = 40;
    $circleX = 15;
    $spacing = 15;

    // Position above the weather pill (pill is at mapHeight - 113 to mapHeight - 13)
    $circleY = $mapHeight - 113 - $spacing - $circleSize; // = mapHeight - 168

    // Draw red circle background
    $draw = new ImagickDraw();
    $draw->setFillColor('#FF0000');
    $draw->setStrokeColor('#000000ff');
    $draw->setStrokeWidth(1);
    $draw->circle(
        $circleX + $circleSize/2,              // Center X
        $circleY + $circleSize/2,              // Center Y
        $circleX + $circleSize/2 + $circleSize/2,  // Perimeter X (center + radius)
        $circleY + $circleSize/2               // Perimeter Y
    );
    $image->drawImage($draw);
    $draw->destroy();

    // Draw weather icon (32px, centered)
    $drawIcon = new ImagickDraw();
    $drawIcon->setFillColor('#FFFFFF');
    $drawIcon->setFont($fonts['weatherIcons']);
    $drawIcon->setFontSize(24);
    $drawIcon->setTextAlignment(Imagick::ALIGN_CENTER);
    $drawIcon->setGravity(Imagick::GRAVITY_NORTHWEST);

    // Center icon in circle (adjusted for font baseline)
    $image->annotateImage(
        $drawIcon,
        $circleX + $circleSize/2,      // X: horizontal center
        $circleY + $circleSize/2 + 10, // Y: vertical center (adjusted for baseline)
        0,
        $forecastData['icon_code']
    );
    $drawIcon->destroy();

    if ($debug) {
        echo "- Daily forecast icon: Severe weather for next 12h (ID: {$forecastData['weather_id']})<br>";
    }
}

/**
 * Draw error message banner on image
 * Displays API errors in a red banner at the top
 */
function drawErrorMessage($image, $errors, $fonts, $debug = false) {
    if (empty($errors)) {
        return;
    }

    $mapWidth = $image->getImageWidth();
    $bannerHeight = 30;
    $bannerY = 40;

    // Draw red error banner background
    $draw = new ImagickDraw();
    $draw->setFillColor('#FF0000');
    $draw->setStrokeColor('#000000ff');
    $draw->setStrokeWidth(2);
    $draw->rectangle(0, $bannerY, $mapWidth, $bannerY + $bannerHeight);
    $image->drawImage($draw);
    $draw->destroy();

    // Draw error text
    $errorText = "API ERROR: " . implode(', ', $errors);
    if (strlen($errorText) > 60) {
        $errorText = substr($errorText, 0, 57) . '...';
    }

    $drawText = new ImagickDraw();
    $drawText->setFillColor('#FFFFFF');
    $drawText->setFont($fonts['ddinBold']);
    $drawText->setFontSize(14);
    $drawText->setTextAlignment(Imagick::ALIGN_CENTER);
    $drawText->setGravity(Imagick::GRAVITY_NORTHWEST);
    $image->annotateImage($drawText, $mapWidth / 2, $bannerY + 8, 0, $errorText);
    $drawText->destroy();

    if ($debug) {
        echo "- Error banner displayed: " . implode(', ', $errors) . "<br>";
    }
}

/**
 * Main rendering function
 * Orchestrates all rendering steps
 */
function renderWeatherImage($data, $config, $zoom, $debug = false) {
    // Load fonts
    $fonts = [
        'ddin' => __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'D-DIN.ttf',
        'ddinBold' => __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'DINNextLTPro-Medium.ttf',
        'weatherIcons' => __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'weathericons-regular-webfont.ttf',
        'pixel' => __DIR__ . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . 'Minecraftia-Regular.ttf',
    ];

    $cacheDir = $config['radar_cache_dir'];

    // Create radar composite
    $radarOverlay = createRadarComposite($data['radar']['frames'], $data['radar']['opacity_levels'], $cacheDir, $zoom, $debug);

    // Load and enhance map
    $mapToLoad = $zoom + $config['map_index_difference'];
    $mapPath = $config['maps_dir'] . DIRECTORY_SEPARATOR . $config['style'] . DIRECTORY_SEPARATOR . "cropped" . DIRECTORY_SEPARATOR . "{$mapToLoad}.png";
    $image = loadAndEnhanceMap($mapPath, $cacheDir, $zoom, $debug);

    // Composite radar on map
    compositeRadarOnMap($image, $radarOverlay, $config, $cacheDir, $zoom, $debug);
    if ($radarOverlay) {
        $radarOverlay->destroy();
    }


        // Draw rain forecast chart
    if ($debug) echo "<h2>Step 7: Drawing Rain Forecast Chart</h2>";
    $mapWidth = $image->getImageWidth();
    $mapHeight = $image->getImageHeight();
    $chartWidth = $mapWidth - 60;
    $chartHeight = 40;
    $chartX = 60;
    $chartY = $mapHeight - $chartHeight - 11;

    if ($data['chart']['has_rain']) {
        drawChart($image, $chartX, $chartY, $chartWidth, $chartHeight, $data['chart']['data'], $fonts['pixel']);
    }

    if ($debug) {
        echo "✓ Chart drawn (data: " . implode(', ', $data['chart']['data']) . ")<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_7_5_with_chart_z{$zoom}.png";
        $image->writeImage($debugPath);
        echo "<img src='cache/radar/debug_7_5_with_chart_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }




    // Add UI overlay
    if ($debug) echo "<h2>Step 7.5: Adding UI Overlay</h2>";

    // Draw daily forecast circle (always visible)
    if (isset($data['daily_forecast']) && $data['daily_forecast'] !== null) {
        drawDailyWeatherCircle($image, $data['daily_forecast'], $fonts, $debug);
    }

    drawWeatherWidget($image, $data['weather'], $fonts, $debug);
    drawTimeWidget($image, $data['weather']['time'], $fonts, $debug);

    // Draw error banner if there are API errors
    if (isset($data['errors']) && !empty($data['errors'])) {
        drawErrorMessage($image, $data['errors'], $fonts, $debug);
    }

    if ($debug) {
        echo "✓ UI overlay added<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_7_with_ui_z{$zoom}.png";
        $image->writeImage($debugPath);
        echo "<img src='cache/radar/debug_7_with_ui_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    // Convert to 3-color palette
    if ($debug) echo "<h2>Step 8: Converting to 3-Color Palette</h2>";
    create3ColorPalette($image);

    if ($debug) {
        echo "✓ Converted to black/white/red palette<br>";
        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_8_3color_z{$zoom}.png";
        $image->writeImage($debugPath);
        echo "<img src='cache/radar/debug_8_3color_z{$zoom}.png' style='max-width:500px; border:1px solid #ccc;'><br><br>";
    }

    // Convert to BMP
    if ($debug) echo "<h2>Step 9: Converting to BMP Format</h2>";
    $image->setImageFormat('bmp3');
    $image->quantizeImage(3, Imagick::COLORSPACE_RGB, 0, true, false);
    $image->setImageType(Imagick::IMGTYPE_PALETTE);
    $image->setImageDepth(4);
    $image->stripImage();

    if ($debug) {
        echo "Format: " . $image->getImageFormat() . "<br>";
        echo "Depth: " . $image->getImageDepth() . " bits<br>";
        echo "Colors: " . $image->getImageColors() . "<br>";

        $debugPath = $cacheDir . DIRECTORY_SEPARATOR . "debug_9_final_z{$zoom}.bmp";
        $image->writeImage($debugPath);
        echo "<br><strong>Final BMP Output:</strong><br>";
        echo "<img src='cache/radar/debug_9_final_z{$zoom}.bmp' style='max-width:500px; border:1px solid #ccc;'><br><br>";

        echo "<h2>✅ Rendering Complete!</h2>";
        echo "Remove ?debug=true to get BMP output.<br>";
    }

    $blob = $image->getImageBlob();
    $image->destroy();

    return $blob;
}
