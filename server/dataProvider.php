<?php
/**
 * Data Provider Component
 * Handles all data fetching, caching, and transformation
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'weatherApi.php';

/**
 * Fetch RainViewer API data for radar frames
 */
function fetchRadarAPI($config, $debug = false) {
    if ($debug) echo "Fetching RainViewer API...<br>";

    $ch = curl_init('https://api.rainviewer.com/public/weather-maps.json');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($data === false) {
        if ($debug) echo "✗ CURL Error: {$curlError}<br>";
        debugLog("RainViewer API: Failed (CURL error)");
        return null;
    }

    if ($httpCode !== 200) {
        if ($debug) echo "✗ HTTP {$httpCode}<br>";
        debugLog("RainViewer API: Failed (HTTP {$httpCode})");
        return null;
    }

    $decoded = json_decode($data, true);
    if ($debug) echo "✓ Success<br>";
    debugLog("RainViewer API: Reached successfully");
    return $decoded;
}

/**
 * Clean up old cache files (older than 1 day)
 */
function cleanOldCache($cacheDir) {
    if (!is_dir($cacheDir)) return;

    $oneDayAgo = time() - (24 * 60 * 60);
    $files = glob($cacheDir . DIRECTORY_SEPARATOR . 'frame_*.png');

    foreach ($files as $file) {
        if (is_file($file) && filemtime($file) < $oneDayAgo) {
            unlink($file);
        }
    }
}

/**
 * Download single radar frame (with caching)
 */
function downloadRadarFrame($timestamp, $config, $zoom, $debug = false) {
    // Generate cache filename
    $cacheFile = $config['radar_cache_dir'] . DIRECTORY_SEPARATOR . "frame_{$timestamp}_{$zoom}.png";

    // Check if cached file exists
    if (file_exists($cacheFile)) {
        if ($debug) echo " ✓ (cached)";
        return file_get_contents($cacheFile);
    }

    // Download from API
    $url = "https://tilecache.rainviewer.com/v2/radar/{$timestamp}/{$config['tile_size']}/{$zoom}/{$config['lat']}/{$config['lon']}/{$config['style']}/1_1.png";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $config['timeout']);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($data === false) {
        if ($debug) echo " ✗ CURL Error: {$curlError}";
        return null;
    }

    if ($httpCode !== 200) {
        if ($debug) echo " ✗ HTTP {$httpCode}";
        return null;
    }

    // Save to cache
    file_put_contents($cacheFile, $data);

    return $data;
}

/**
 * Get radar frames data (without processing)
 * Returns array of frame data with timestamps and offsets
 */
function getRadarFramesData($config, $zoom, $debug = false) {
    if ($debug) echo "<h2>Step 2: Fetching Radar Data</h2>";

    // Clean up old cache files
    cleanOldCache($config['radar_cache_dir']);

    // Fetch fresh radar data
    $apiData = fetchRadarAPI($config, $debug);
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
    if ($debug) echo "<h2>Step 3: Downloading Radar Frames</h2>";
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
            $data = downloadRadarFrame($closest['time'], $config, $zoom, $debug);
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

    return $frames;
}

/**
 * Get all data needed for image generation
 * Main entry point for data provider
 *
 * @param array $config Configuration array
 * @param int $zoom Zoom level
 * @param bool $debug Debug mode
 * @return array Unified data structure
 */
function getAllWeatherData($config, $zoom, $debug = false) {
    // Track API errors
    $errors = [];

    // Fetch weather data (current + rain forecast)
    if ($debug) echo "<h2>Step 1: Fetching Weather Data</h2>";

    $weatherData = getWeatherData($config['lat'], $config['lon'], $debug);

    // Collect weather API errors
    if (isset($weatherData['errors']) && !empty($weatherData['errors'])) {
        $errors = array_merge($errors, $weatherData['errors']);
    }

    if ($debug) {
        echo "<br>✓ Weather data fetched<br>";
        echo "- Current temperature: {$weatherData['current']['temp']}°C<br>";
        echo "- Weather condition: {$weatherData['current']['description']} (ID: {$weatherData['current']['weather_id']})<br>";
        echo "- Last update: {$weatherData['current']['time']}<br>";
        echo "- Rain forecast (12 values): " . implode(', ', $weatherData['rain_forecast']) . "<br><br>";
    }

    // Fetch 12-hour forecast for daily weather widget
    $dailyForecast = null;
    try {
        $secrets = loadSecrets();
        $forecastData = fetchOpenWeatherForecast(
            $config['lat'],
            $config['lon'],
            $secrets['openweathermap_api_key'],
            $debug
        );

        $severeWeatherId = getMostSevereWeatherCondition($forecastData);

        // Find the icon corresponding to the most severe weather
        $severeIcon = null;
        foreach ($forecastData as $forecast) {
            if ($forecast['weather_id'] === $severeWeatherId) {
                $severeIcon = $forecast['icon'] ?? null;
                break;
            }
        }

        $dailyForecast = [
            'weather_id' => $severeWeatherId,
            'icon_code' => getWeatherIconCode($severeWeatherId, $severeIcon),
            'description' => 'Forecast',
        ];

        if ($debug) {
            echo "✓ Daily forecast: Most severe weather ID: {$severeWeatherId}<br><br>";
        }
    } catch (Exception $e) {
        if ($debug) echo "✗ Daily forecast failed: " . $e->getMessage() . "<br><br>";
        $errors[] = "Forecast";
        // Gracefully skip widget on error
        $dailyForecast = null;
    }

    // Fetch radar frames
    $radarFrames = getRadarFramesData($config, $zoom, $debug);

    // Check if radar fetch failed
    if ($radarFrames === null) {
        $errors[] = "Radar";
    }

    // Calculate opacity levels for radar frames
    $numFrames = count($config['time_offsets']);
    $opacityStep = ($numFrames > 1) ? ((100 - 20) / ($numFrames - 1)) : 0;
    $opacityLevels = [];
    for ($i = 0; $i < $numFrames; $i++) {
        $opacityLevels[] = 20 + ($i * $opacityStep);
    }

    // Return unified data structure
    return [
        'weather' => [
            'temp' => $weatherData['current']['temp'],
            'icon_code' => getWeatherIconCode(
                $weatherData['current']['weather_id'],
                $weatherData['current']['icon'] ?? null
            ),
            'description' => $weatherData['current']['description'],
            'weather_id' => $weatherData['current']['weather_id'],
            'time' => $weatherData['current']['time'],
        ],
        'radar' => [
            'frames' => $radarFrames,
            'opacity_levels' => array_reverse($opacityLevels),  // Reversed: newest first
        ],
        'chart' => [
            'data' => $weatherData['rain_forecast'],
            'has_rain' => array_sum($weatherData['rain_forecast']) > 0,
        ],
        'daily_forecast' => $dailyForecast,
        'errors' => $errors,
    ];
}
