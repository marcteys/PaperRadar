# PaperRadar - Beautiful E-Paper Weather and Rain Radar Display


> Why do epaper dashboards have to be ugly ?  

This project is a compact weather display system using an ESP32-C3 Xiao microcontroller and a 4.2" 3-color e-paper display. Displays real-time weather information, including radar maps, rain forecasts, and more with ultra-low power consumption.

I made this projet to know when to walk my dog. 🐕


## How it work

The PaperRadar display operates in deep sleep mode to conserve battery, waking up automatically at **7:30 AM and 5:00 PM** each day to fetch fresh weather data. You can also **press the wake button** anytime for an instant update. Before the display refreshes, **adjust the potentiometer** to select your preferred radar zoom level - from wide regional view to focused local area. The device then connects to WiFi, downloads the latest weather image from your server, updates the e-paper display, and returns to sleep.

**Important**: Currently the maps are fixed images. I am thinking of a new way to automate the map screenshot. 

## Features
- **Low Power**: Epaper + Deep sleep mode with scheduled wake-ups (7:30 AM / 5:00 PM)

- **Real-time Weather**: Current temperature and conditions with day/night icons
- **12-Hour Forecast**: Widgte showing most severe weather expected (Open Weather Map)
- **Rain Forecast Chart**: Precipitation for next 60 minutes (meteofrance API)
- **Radar Overlay**: Animated radar frames showing precipitation movement
- **Manual Wake**: Button-triggered updates with potentiometer brightness control
- **Error Display**: Visual indication when API services are unavailable

## Hardware Requirements

### ESP32-C3 Xiao Board
- **Microcontroller**: Seeed Studio XIAO ESP32-C3
- **WiFi**: Built-in 2.4GHz 802.11b/g/n
- **Power**: 3.3V operation with deep sleep support

### E-Paper Display
- **Model**: GxEPD2_420c_SE2417 (or compatible)
- **Size**: 4.2 inch (400x300 pixels)
- **Colors**: Black, White, Red (3-color)
- **Interface**: SPI

### Additional Components
- **Potentiometer**: 10kΩ linear (for brightness/contrast control)
- **Wake Button**: Momentary push button (normally open)
- **Power Supply**: 3.3V or USB-C (via Xiao board)

## Pin Configuration

### ESP32-C3 Xiao Pin Mapping
```
D0 = GPIO2   D1 = GPIO3   D2 = GPIO4   D3 = GPIO5
D4 = GPIO6   D5 = GPIO7   D6 = GPIO21  D7 = GPIO20
D8 = GPIO8   D10 = GPIO10
```

### Wiring Diagram

**E-Paper Display:**
| Display Pin | ESP32-C3 Pin | GPIO |
|-------------|--------------|------|
| VCC         | 3.3V         | -    |
| GND         | GND          | -    |
| DIN (MOSI)  | D10          | 10   |
| SCLK (SCK)  | D8           | 8    |
| CS          | D7           | 20   |
| DC          | D6           | 21   |
| RST         | D5           | 7    |
| BUSY        | D4           | 6    |

**Potentiometer:**
| Potentiometer | ESP32-C3 Pin | GPIO |
|---------------|--------------|------|
| Power         | D0           | 2    |
| Signal (ADC)  | D1           | 3    |
| GND           | GND          | -    |

**Wake Button:**
| Button        | ESP32-C3 Pin | GPIO |
|---------------|--------------|------|
| Terminal 1    | D2           | 4    |
| Terminal 2    | GND          | -    |

*Note: Button is active LOW (press connects to ground)*


## Server Setup

### Requirements
- PHP 7.4+ with Imagick extension
- Apache with mod_rewrite
- OpenWeatherMap API key
- Météo-France API token (i use one by default, found online)

### Installation

1. **Clone the repository:**
   ```bash
   git clone https://github.com/yourusername/PaperRadar.git
   cd PaperRadar/server
   ```

2. **Create secrets file:**
   ```bash
   cp secrets.example.php secrets.php
   ```

3. **Configure API keys in `secrets.php`:**
   ```php
   <?php
   return [
       'openweathermap_api_key' => 'your_owm_api_key_here',
       'meteofrance_token' => 'your_meteofrance_token_here', // use the one by default if you wannot find any  : __Wj7dVSTjV9YGu1guveLyDq0g7S7TfTjaHBTPTpO0kj8__
   ];
   ```

4. **Configure location in `index.php`:**

Example for my City, Nantes, France. 

   ```php
   'lat' => 47.21,    // Your latitude
   'lon' => -1.57,   // Your longitude
   ```

5. **Set up Apache:**
   - Ensure mod_rewrite is enabled
   - Point document root to `/server` directory
   - The `.htaccess` file handles URL rewriting

6. **Test the endpoint:**
   ```bash
   curl https://your-domain.com/image.bmp --output test.bmp
   ```

### API Configuration

The server fetches data from multiple sources:
- **OpenWeatherMap**: Current weather and 12-hour forecast
- **Météo-France**: Rain nowcast (next 60 minutes)
- **RainViewer**: Radar imagery

All data is cached for 10 minutes to minimize API calls.

## Firmware Setup

### Arduino IDE Configuration

1. **Install ESP32 board support:**
   - Add to Board Manager URLs: `https://raw.githubusercontent.com/espressif/arduino-esp32/gh-pages/package_esp32_index.json`
   - Install "esp32" by Espressif Systems

2. **Install required libraries:**
   - GxEPD2 by Jean-Marc Zingg (for e-paper display), use my fork for display compatiblity; https://github.com/marcteys/GxEPD2
   - WiFi (built-in)
   - WiFiClientSecure (built-in)

3. **Configure WiFi credentials in `PaperRadar_firmware.ino`:**
   ```cpp
   const char* ssid = "YOUR_WIFI_SSID";
   const char* password = "YOUR_WIFI_PASSWORD";
   ```

4. **Configure server endpoint:**
   ```cpp
   const char* host = "your-domain.com";
   const char* path = "/path/to/server/";
   ```

5. **Upload to ESP32-C3 Xiao:**
   - Board: "XIAO_ESP32C3"
   - Upload Speed: 115200
   - CPU Frequency: 160MHz
   - Flash Size: 4MB

### Deep Sleep Modes

The firmware supports two wake-up modes:

**Scheduled Wake (Default):**
- 7:30 AM: Morning update
- 5:00 PM: Evening update
- Low power consumption (~10µA in deep sleep)

**Debug Mode (Optional):**
Uncomment `#define DEBUG_WAKEUP_INTERVAL_MINUTES 5` for testing:
- Wakes every 5 minutes
- Useful for development and testing

**Manual Wake:**
- Press the wake button (D2/GPIO4)
- Instant display update
- Returns to sleep after update


## Image Processing Pipeline

The server generates a 3-color BMP optimized for e-paper displays:

1. **Fetch Data**: Weather, forecast, rain, and radar from APIs
2. **Composite Radar**: Blend 4 radar frames with opacity gradient
3. **Overlay on Map**: Composite radar onto grayscale base map
4. **Add UI Elements**:
   - Daily forecast circle (red, shows severe weather)
   - Current weather pill (red, shows temp + icon)
   - Time widget (gray, shows update time)
   - Rain chart (bezier curve with shadow)
   - Error banner (if API failures occur)
5. **Color Palette**: Dither to 3 colors (black, white, red)
6. **Format**: Convert to BMP with proper headers
7. **Rotate**: 90° clockwise for landscape display

## Troubleshooting

### Display Issues
- **Partial update**: Normal for e-paper, wait for full refresh
- **Red not appearing**: Check 3-color palette conversion
- **Image rotated**: Verify rotation setting in firmware

### Connection Issues
- **WiFi fails**: Check SSID/password, signal strength
- **HTTPS fails**: Verify server SSL certificate
- **No data**: Check API keys and server logs

### Error Messages on Display
- **"API ERROR: OpenWeatherMap"**: Check API key and quota
- **"API ERROR: Radar"**: RainViewer service may be down
- **"API ERROR: Forecast"**: Verify API endpoint and parameters

### Debug Mode
Access `https://your-domain.com/image.bmp?debug=true` to see:
- API request/response details
- Image processing steps
- Intermediate PNG outputs
- Error messages

## Power Consumption

Typical power usage:
- **Deep Sleep**: ~10µA
- **WiFi Active**: ~80mA for 10-15 seconds
- **Display Update**: ~20mA for 5-10 seconds
- **Total per update**: ~0.5mAh

Battery life estimates (with 1000mAh battery):
- 2 updates/day: ~2.5 years
- 10 updates/day: ~6 months
=
## License

This project is open source. See LICENSE file for details.

## Credits

- **WeatherIcons**: [Erik Flowers](https://erikflowers.github.io/weather-icons/)
- **GxEPD2**: [Jean-Marc Zingg](https://github.com/ZinggJM/GxEPD2)
- **OpenWeatherMap**: Weather data API
- **Météo-France**: Rain forecast API
- **RainViewer**: Radar imagery API