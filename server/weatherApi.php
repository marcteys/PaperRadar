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
 * @param bool $debug Debug mode
 * @return array Array of 12 values (0=no rain, 1=light, 2=moderate, 3=heavy)
 */
function fetchMeteoFranceRaincast($lat, $lon, $token, $debug = false) {
    return getCachedOrFetch('meteofrance_raincast', 600, function() use ($lat, $lon, $token, $debug) {
        $url = "https://rpcache-aa.meteofrance.com/internet2018client/2.0/nowcast/rain?lat={$lat}&lon={$lon}&token={$token}";

        if ($debug) echo "Fetching Météo-France rain forecast...<br>";

        $data = makeApiRequest($url, 10, $debug);

        if (!$data || !isset($data['properties']['forecast'])) {
            if ($debug) {
                echo "✗ Invalid response structure<br>";
                echo "Response keys: " . implode(', ', array_keys($data ?: [])) . "<br>";
            }
            throw new Exception("Météo-France API request failed");
        }

        // Transform: 90 minutes of 1-min intervals → 12 values (5-min intervals)
        $forecast = $data['properties']['forecast'];
        $rainData = [11];

        for ($i = 0; $i <= 8; $i++) {
           if (isset($forecast[$i])) {
                $rainData[$i] = (int)$forecast[$i]['rain_intensity'] - 1;
            } else {
                $rainData[$i] = 0;
           }
        }
        $rainData[11] = $rainData[8];
        $rainData[10] = $rainData[8];
        $rainData[9] = $rainData[7];
        $rainData[8] = $rainData[7];
        $rainData[7] = $rainData[6];

        if ($debug) echo "✓ Rain forecast: " . implode(', ', $rainData) . "<br>";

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
 * @param bool $debug Debug mode
 * @return array ['temp' => float, 'weather_id' => int, 'description' => string, 'time' => string]
 */
function fetchOpenWeatherCurrent($lat, $lon, $apiKey, $debug = false) {
    return getCachedOrFetch('openweather_current', 600, function() use ($lat, $lon, $apiKey, $debug) {
        $url = "https://api.openweathermap.org/data/2.5/weather?lat={$lat}&lon={$lon}&appid={$apiKey}&units=metric&lang=fr";

        if ($debug) echo "Fetching OpenWeatherMap current weather...<br>";

        $data = makeApiRequest($url, 10, $debug);

        if (!$data || !isset($data['main']['temp'])) {
            if ($debug) {
                echo "✗ Invalid response structure<br>";
                echo "Response keys: " . implode(', ', array_keys($data ?: [])) . "<br>";
            }
            throw new Exception("OpenWeatherMap API request failed");
        }

        $result = [
            'temp' => round($data['main']['temp']),
            'weather_id' => $data['weather'][0]['id'] ?? 800,
            'icon' => $data['weather'][0]['icon'] ?? '01d',
            'description' => $data['weather'][0]['description'] ?? 'N/A',
            'time' => date('H:i'),
        ];

        if ($debug) {
            echo "✓ Current weather: {$result['temp']}°C, {$result['description']} (icon: {$result['icon']})<br>";
        }

        return $result;
    });
}

/**
 * Map OpenWeatherMap weather data to weathericons unicode character
 *
 * @param int $weatherId OWM weather ID (200-900 range)
 * @param string|null $icon Optional OWM icon code (e.g., "01d", "10n")
 * @return string Unicode character for weathericons font
 */
function getWeatherIconCode($weatherId, $icon = null) {
    // Prefer icon-based mapping if available (more accurate day/night)
    if ($icon !== null) {
        return getWeatherIconCodeFromOWM($icon);
    }

    // Fallback to weather ID-based mapping (existing logic)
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
 * Map OpenWeatherMap icon code to weathericons unicode character
 * Supports day/night variants based on icon suffix (d/n)
 *
 * @param string $owmIcon OpenWeatherMap icon code (e.g., "01d", "10n")
 * @return string Unicode character for weathericons font
 */
function getWeatherIconCodeFromOWM($owmIcon) {
    // Direct mapping: OWM code => [day_icon, night_icon]
    $iconMap = [
        '01' => ["\u{f00d}", "\u{f02e}"],  // Clear: wi_day_sunny, wi_night_clear
        '02' => ["\u{f002}", "\u{f083}"],  // Few clouds: wi_day_cloudy, wi_night_partly_cloudy
        '03' => ["\u{f002}", "\u{f031}"],  // Scattered clouds: wi_day_cloudy, wi_night_cloudy
        '04' => ["\u{f013}", "\u{f031}"],  // Broken clouds: wi_cloudy, wi_night_cloudy
        '09' => ["\u{f009}", "\u{f037}"],  // Shower rain: wi_day_showers, wi_night_showers
        '10' => ["\u{f008}", "\u{f036}"],  // Rain: wi_day_rain, wi_night_rain
        '11' => ["\u{f010}", "\u{f03b}"],  // Thunderstorm: wi_day_thunderstorm, wi_night_thunderstorm
        '13' => ["\u{f00a}", "\u{f038}"],  // Snow: wi_day_snow, wi_night_snow
        '50' => ["\u{f003}", "\u{f04a}"],  // Mist/fog: wi_day_fog, wi_night_fog
    ];

    // Extract prefix (first 2 chars) and suffix (d/n)
    $prefix = substr($owmIcon, 0, 2);
    $suffix = substr($owmIcon, -1);

    // Determine if day or night (0 = day, 1 = night)
    $isNight = ($suffix === 'n') ? 1 : 0;

    // Return appropriate icon
    if (isset($iconMap[$prefix])) {
        return $iconMap[$prefix][$isNight];
    }

    // Fallback to day sunny if unknown
    return "\u{f00d}";
}

/**
 * Fetch OpenWeatherMap forecast (next 12 hours)
 * Returns 4 forecast intervals (3-hour intervals)
 *
 * @param float $lat Latitude
 * @param float $lon Longitude
 * @param string $apiKey OpenWeatherMap API key
 * @param bool $debug Debug mode
 * @return array Array of forecast objects with weather_id, description, dt
 */
function fetchOpenWeatherForecast($lat, $lon, $apiKey, $debug = false) {
    return getCachedOrFetch('openweather_forecast', 600, function() use ($lat, $lon, $apiKey, $debug) {
        $url = "https://api.openweathermap.org/data/2.5/forecast?lat={$lat}&lon={$lon}&cnt=4&appid={$apiKey}&units=metric&lang=fr";

        if ($debug) echo "Fetching OpenWeatherMap forecast (12 hours)...<br>";

        $data = makeApiRequest($url, 10, $debug);

        if (!$data || !isset($data['list'])) {
            if ($debug) {
                echo "✗ Invalid response structure<br>";
                echo "Response keys: " . implode(', ', array_keys($data ?: [])) . "<br>";
            }
            throw new Exception("OpenWeatherMap forecast API request failed");
        }

        $forecasts = [];
        foreach ($data['list'] as $item) {
            $forecasts[] = [
                'dt' => $item['dt'],
                'weather_id' => $item['weather'][0]['id'] ?? 800,
                'icon' => $item['weather'][0]['icon'] ?? '01d',
                'description' => $item['weather'][0]['description'] ?? 'N/A',
                'temp' => round($item['main']['temp']),
            ];
        }

        if ($debug) {
            echo "✓ Forecast: " . count($forecasts) . " intervals fetched<br>";
        }

        return $forecasts;
    });
}

/**
 * Get the most severe weather condition from forecast data
 * Uses severity hierarchy: Thunderstorm > Snow > Rain > Drizzle > Fog > Clouds > Clear
 *
 * @param array $forecasts Array of forecast objects with weather_id
 * @return int Most severe weather ID
 */
function getMostSevereWeatherCondition($forecasts) {
    if (empty($forecasts)) {
        return 800; // Default to clear
    }

    $severityMap = [
        2 => 1,   // Thunderstorm (200-299)
        6 => 2,   // Snow (600-699)
        5 => 3,   // Rain (500-599)
        3 => 4,   // Drizzle (300-399)
        7 => 5,   // Fog (700-799)
        8 => 6,   // Clouds (801-804)
        800 => 7, // Clear
    ];

    $mostSevere = null;
    $highestSeverity = PHP_INT_MAX;

    foreach ($forecasts as $forecast) {
        $weatherId = $forecast['weather_id'];

        // Determine category: special case for 800 (clear), otherwise use hundreds digit
        $category = ($weatherId == 800) ? 800 : (int)($weatherId / 100);

        // Get severity (lower number = higher severity)
        $severity = $severityMap[$category] ?? 99;

        if ($severity < $highestSeverity) {
            $highestSeverity = $severity;
            $mostSevere = $weatherId;
        }
    }

    return $mostSevere ?? 800;
}

/**
 * Get all weather data in one call
 *
 * @param float $lat Latitude
 * @param float $lon Longitude
 * @param bool $debug Debug mode
 * @return array ['rain_forecast' => array, 'current' => array, 'errors' => array]
 */
function getWeatherData($lat, $lon, $debug = false) {
    $secrets = loadSecrets();
    $errors = [];

    if ($debug) echo "- Météo-France API: ";
    try {
        $raincast = fetchMeteoFranceRaincast($lat, $lon, $secrets['meteofrance_token'], $debug);
        if ($debug && !$debug) echo "✓<br>";
    } catch (Exception $e) {
        if ($debug) echo "✗ FAILED: " . $e->getMessage() . " (using fallback: all zeros)<br>";
        $errors[] = "Météo-France";
        // Fallback: no rain forecast
        $raincast = array_fill(0, 12, 0);
    }

    if ($debug) echo "- OpenWeatherMap API: ";
    try {
        $current = fetchOpenWeatherCurrent($lat, $lon, $secrets['openweathermap_api_key'], $debug);
        if ($debug && !$debug) echo "✓<br>";
    } catch (Exception $e) {
        if ($debug) echo "✗ FAILED: " . $e->getMessage() . " (using fallback)<br>";
        $errors[] = "OpenWeatherMap";
        // Fallback: default values
        $current = [
            'temp' => 0,
            'weather_id' => 800,
            'icon' => '01d',
            'description' => 'N/A',
            'time' => date('H:i'),
        ];
    }

    return [
        'rain_forecast' => $raincast,
        'current' => $current,
        'errors' => $errors,
    ];
}
