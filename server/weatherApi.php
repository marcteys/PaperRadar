<?php
/**
 * Weather API Helper Functions
 * Simplified implementation for Météo-France and OpenWeatherMap integration
 */

/**
 * Load API credentials from secrets file
 */
function loadSecrets() {
    static $secrets = null;
    if ($secrets === null) {
        $secretsFile = __DIR__ . DIRECTORY_SEPARATOR . 'secrets.php';
        if (!file_exists($secretsFile)) {
            throw new Exception("secrets.php not found. Please create it with API credentials.");
        }
        $secrets = require $secretsFile;
    }
    return $secrets;
}

/**
 * Generic cache wrapper
 * @param string $cacheKey Unique identifier for cached data
 * @param int $ttl Time to live in seconds
 * @param callable $fetchCallback Function to fetch fresh data
 * @return mixed Cached or fresh data
 */
function getCachedOrFetch($cacheKey, $ttl, $fetchCallback) {
    $cacheDir = __DIR__ . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'weather';
    if (!is_dir($cacheDir)) {
        mkdir($cacheDir, 0755, true);
    }

    $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.json';
    $timestampFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.timestamp';

    // Check cache validity
    if (file_exists($cacheFile) && file_exists($timestampFile)) {
        $lastUpdate = (int) file_get_contents($timestampFile);
        $age = time() - $lastUpdate;

        if ($age < $ttl) {
            // Return cached data
            return json_decode(file_get_contents($cacheFile), true);
        }
    }

    // Fetch fresh data
    try {
        $data = $fetchCallback();

        // Save to cache
        file_put_contents($cacheFile, json_encode($data));
        file_put_contents($timestampFile, time());

        return $data;
    } catch (Exception $e) {
        // Fallback to stale cache if available
        if (file_exists($cacheFile)) {
            return json_decode(file_get_contents($cacheFile), true);
        }
        throw $e;
    }
}

/**
 * Make HTTP request with cURL
 * @param string $url Full URL to fetch
 * @param int $timeout Timeout in seconds
 * @return array|null Decoded JSON response or null on failure
 */
function makeApiRequest($url, $timeout = 10, $debug = false) {
    if ($debug) echo "Fetching: {$url}<br>";

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);  // Disable SSL verification
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        if ($debug) echo "✗ CURL Error: {$curlError}<br>";
        throw new Exception("CURL Error: {$curlError}");
    }

    if ($httpCode !== 200) {
        if ($debug) echo "✗ HTTP {$httpCode}<br>";
        throw new Exception("HTTP Error {$httpCode}");
    }

    if ($debug) echo "✓ Success (HTTP {$httpCode})<br>";

    return json_decode($response, true);
}

/**
 * Fetch Météo-France rain forecast (nowcast)
 * Returns 12 precipitation values (0-3 scale) for next 60 minutes
 *
 * @param float $lat Latitude
 * @param float $lon Longitude
 * @param string $token Météo-France API token
 * @return array Array of 12 values (0=no rain, 1=light, 2=moderate, 3=heavy)
 */
function fetchMeteoFranceRaincast($lat, $lon, $token) {
    return getCachedOrFetch('meteofrance_raincast', 600, function() use ($lat, $lon, $token) {
        $url = "https://rpcache-aa.meteofrance.com/internet2018client/2.0/nowcast/rain?lat={$lat}&lon={$lon}&token={$token}";

        $data = makeApiRequest($url);
        if (!$data || !isset($data['properties']['forecast'])) {
            throw new Exception("Météo-France API request failed");
        }

        // Transform: 90 minutes of 1-min intervals → 12 values (5-min intervals)
        $forecast = $data['properties']['forecast'];
        $rainData = [];

        for ($i = 0; $i < 12; $i++) {
            $offset = $i * 5; // Every 5 minutes
            if (isset($forecast[$offset])) {
                // Scale rain_intensity (1-4) to (0-3)
                $intensity = max(0, (int)$forecast[$offset]['rain_intensity'] - 1);
                $rainData[] = min(3, $intensity);
            } else {
                $rainData[] = 0;
            }
        }

        return $rainData;
    });
}

/**
 * Fetch OpenWeatherMap current weather
 * Returns temperature and weather condition
 *
 * @param float $lat Latitude
 * @param float $lon Longitude
 * @param string $apiKey OpenWeatherMap API key
 * @return array ['temp' => float, 'weather_id' => int, 'description' => string, 'time' => string]
 */
function fetchOpenWeatherCurrent($lat, $lon, $apiKey) {
    return getCachedOrFetch('openweather_current', 600, function() use ($lat, $lon, $apiKey) {
        $url = "https://api.openweathermap.org/data/2.5/weather?lat={$lat}&lon={$lon}&appid={$apiKey}&units=metric&lang=fr";
        $data = makeApiRequest($url);
        if (!$data || !isset($data['main']['temp'])) {
            throw new Exception("OpenWeatherMap API request failed");
        }
        return [
            'temp' => round($data['main']['temp']),
            'weather_id' => $data['weather'][0]['id'] ?? 800,
            'description' => $data['weather'][0]['description'] ?? 'N/A',
            'time' => date('H:i'),
        ];
    });
}

/**
 * Map OpenWeatherMap weather ID to weathericons unicode character
 *
 * @param int $weatherId OWM weather ID (200-900 range)
 * @return string Unicode character for weathericons font
 */
function getWeatherIconCode($weatherId) {
    // Weather ID ranges from OpenWeatherMap:
    // 2xx = Thunderstorm, 3xx = Drizzle, 5xx = Rain, 6xx = Snow, 7xx = Fog, 800 = Clear, 80x = Clouds

    $iconMap = [
        // Thunderstorm (200-299)
        'thunderstorm' => "\u{f01e}",  // wi_thunderstorm

        // Drizzle (300-399)
        'drizzle' => "\u{f01c}",       // wi_sprinkle

        // Rain (500-599)
        'rain_light' => "\u{f01c}",    // wi_sprinkle
        'rain' => "\u{f019}",          // wi_rain
        'rain_heavy' => "\u{f019}",    // wi_rain

        // Snow (600-699)
        'snow' => "\u{f01b}",          // wi_snow
        'sleet' => "\u{f0b5}",         // wi_sleet

        // Fog/Mist (700-799)
        'fog' => "\u{f014}",           // wi_fog

        // Clear (800)
        'clear' => "\u{f00d}",         // wi_day_sunny

        // Clouds (801-804)
        'clouds_few' => "\u{f002}",    // wi_day_cloudy
        'clouds_many' => "\u{f013}",   // wi_cloudy
    ];

    // Map weather ID to icon
    if ($weatherId >= 200 && $weatherId < 300) {
        return $iconMap['thunderstorm'];
    } elseif ($weatherId >= 300 && $weatherId < 400) {
        return $iconMap['drizzle'];
    } elseif ($weatherId >= 500 && $weatherId < 600) {
        if ($weatherId == 500 || $weatherId == 501) {
            return $iconMap['rain_light'];
        } elseif ($weatherId >= 520) {
            return $iconMap['rain_heavy'];
        }
        return $iconMap['rain'];
    } elseif ($weatherId >= 600 && $weatherId < 700) {
        if ($weatherId == 611 || $weatherId == 612 || $weatherId == 613) {
            return $iconMap['sleet'];
        }
        return $iconMap['snow'];
    } elseif ($weatherId >= 700 && $weatherId < 800) {
        return $iconMap['fog'];
    } elseif ($weatherId == 800) {
        return $iconMap['clear'];
    } elseif ($weatherId == 801 || $weatherId == 802) {
        return $iconMap['clouds_few'];
    } elseif ($weatherId >= 803) {
        return $iconMap['clouds_many'];
    }

    // Default: sunny
    return $iconMap['clear'];
}

/**
 * Get all weather data in one call
 *
 * @param float $lat Latitude
 * @param float $lon Longitude
 * @return array ['rain_forecast' => array, 'current' => array]
 */
function getWeatherData($lat, $lon) {
    $secrets = loadSecrets();

    try {
        $raincast = fetchMeteoFranceRaincast($lat, $lon, $secrets['meteofrance_token']);
    } catch (Exception $e) {
        // Fallback: no rain forecast
        $raincast = array_fill(0, 12, 0);
    }

    try {
        $current = fetchOpenWeatherCurrent($lat, $lon, $secrets['openweathermap_api_key']);
    } catch (Exception $e) {
        // Fallback: default values
        $current = [
            'temp' => 0,
            'weather_id' => 800,
            'description' => 'N/A',
            'time' => date('H:i'),
        ];
    }

    return [
        'rain_forecast' => $raincast,
        'current' => $current,
    ];
}
