// SE2417FS051 - Download and display 3-color BMP from web
// Configured for ESP32-C3 Xiao with potentiometer control and deep sleep
// 4.2" 400x300 BWR display

#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <GxEPD2_3C.h>

// Debug control - comment out to disable all debug output
#define DEBUG
#ifdef DEBUG
  bool UseSerial = false;

  #define initDebug() do { \
    if (usb_serial_jtag_is_connected()) { \
      UseSerial = true; \
      Serial.begin(115200); \
      delay(100); \
    } \
  } while(0)

  #define debug(x)   do { if (UseSerial) Serial.print(x); } while(0)
  #define debugln(x) do { if (UseSerial) Serial.println(x); } while(0)
#else
  #define initDebug()
  #define debug(x)
  #define debugln(x)
#endif

// Debug wake-up interval - uncomment to wake every N minutes for testing
// Comment out for normal operation (7:30 AM / 5:00 PM schedule)
//#define DEBUG_WAKEUP_INTERVAL_MINUTES 5

// WiFi credentials
const char* ssid = "BIBOULAND_EXT";
const char* password = "lemotdepasse";

// Server configuration
const char* host = "marcteyssier.com";
const char* path = "/experiment/miniweather/";
const char* filename = "image.bmp";

// Pin configuration
#define POT_POWER_PIN  2   // D0 - Powers the potentiometer (to save power)
#define POT_READ_PIN   3   // D1 - Analog input from potentiometer
#define BUTTON_PIN     D2   // D2 - Wake button (active LOW)

// Deep sleep configuration
#define BUTTON_PIN_BITMASK 0x200000000 // 2^33 in hex
RTC_DATA_ATTR int bootCount = 0;
esp_sleep_wakeup_cause_t r;

// Timezone configuration (adjust for your location)
// UTC+1 for Paris/Central Europe (change first parameter for your timezone)
#define TIMEZONE_OFFSET_HOURS 1
#define DST_OFFSET_SECONDS 0

void print_wakeup_reason(){
  UseSerial = usb_serial_jtag_is_connected();
  
  esp_sleep_wakeup_cause_t wakeup_reason;

  wakeup_reason = esp_sleep_get_wakeup_cause();
  r = wakeup_reason;
  switch(wakeup_reason)
  {
    case ESP_SLEEP_WAKEUP_EXT0 : debugln("Wakeup caused by external signal using RTC_IO"); break;
    case ESP_SLEEP_WAKEUP_EXT1 : debugln("Wakeup caused by external signal using RTC_CNTL"); break;
    case ESP_SLEEP_WAKEUP_TIMER : debugln("Wakeup caused by timer (scheduled wake)"); break;
    case ESP_SLEEP_WAKEUP_TOUCHPAD : debugln("Wakeup caused by touchpad"); break;
    case ESP_SLEEP_WAKEUP_ULP : debugln("Wakeup caused by ULP program"); break;
    case ESP_SLEEP_WAKEUP_GPIO : debugln("Wakeup caused by GPIO (button press)"); break;
    default : debug("Wakeup was not caused by deep sleep: ");debugln(wakeup_reason); break;
  }
}

// Set time via NTP for scheduling wake-ups
void setClock() {
  configTime(TIMEZONE_OFFSET_HOURS * 3600, DST_OFFSET_SECONDS, "pool.ntp.org", "time.nist.gov");

  debug("Waiting for NTP time sync: ");
  time_t now = time(nullptr);
  while (now < 8 * 3600 * 2) {
    delay(500);
    debug(".");
    now = time(nullptr);
  }
  debugln("");
  struct tm timeinfo;
  localtime_r(&now, &timeinfo);
  debug("Current time: ");
  debugln(asctime(&timeinfo));
}

// Calculate seconds until next scheduled wake (7:30 AM or 5:00 PM)
uint64_t calculateSecondsUntilNextWakeup() {
  #ifdef DEBUG_WAKEUP_INTERVAL_MINUTES
    // Debug mode: wake every N minutes
    int seconds_until_wake = DEBUG_WAKEUP_INTERVAL_MINUTES * 60;
    debug("DEBUG MODE: Scheduling wake in ");
    debug(DEBUG_WAKEUP_INTERVAL_MINUTES);
    debugln(" minutes");
    return (uint64_t)seconds_until_wake;
  #else
    // Normal mode: scheduled wake times
    time_t now = time(nullptr);
    struct tm timeinfo;
    localtime_r(&now, &timeinfo);

    debug("Current time: ");
    debug(timeinfo.tm_hour);
    debug(":");
    if (timeinfo.tm_min < 10) debug("0");
    debug(timeinfo.tm_min);
    debugln("");

    // Calculate seconds since midnight
    int current_seconds = timeinfo.tm_hour * 3600 + timeinfo.tm_min * 60 + timeinfo.tm_sec;

    // Target times in seconds since midnight
    int morning_wake = 7 * 3600 + 30 * 60;  // 7:30 AM
    int evening_wake = 17 * 3600;            // 5:00 PM

    int seconds_until_wake;

    if (current_seconds < morning_wake) {
      // Wake at 7:30 AM today
      seconds_until_wake = morning_wake - current_seconds;
      debugln("Scheduling wake for 7:30 AM today");
    } else if (current_seconds < evening_wake) {
      // Wake at 5:00 PM today
      seconds_until_wake = evening_wake - current_seconds;
      debugln("Scheduling wake for 5:00 PM today");
    } else {
      // Wake at 7:30 AM tomorrow
      seconds_until_wake = (24 * 3600) - current_seconds + morning_wake;
      debugln("Scheduling wake for 7:30 AM tomorrow");
    }

    // Print hours and minutes until wake
    int hours = seconds_until_wake / 3600;
    int minutes = (seconds_until_wake % 3600) / 60;
    debug("Time until wake: ");
    debug(hours);
    debug("h ");
    debug(minutes);
    debugln("m");

    return (uint64_t)seconds_until_wake;
  #endif
}

// Display configuration for ESP32-C3 Xiao
// XIAO ESP32-C3 Pin Mapping: D0=GPIO2, D1=GPIO3, D2=GPIO4, D3=GPIO5, D4=GPIO6, D5=GPIO7, D6=GPIO21, D7=GPIO20
// Wiring:
//   E-Paper Display:
//     VCC  -> 3.3V
//     GND  -> GND
//     DIN  -> D10 (GPIO10, MOSI)
//     SCLK -> D8  (GPIO8, SCK)
//     CS   -> D7  (GPIO20)
//     DC   -> D6  (GPIO21)
//     RST  -> D5  (GPIO7)
//     BUSY -> D4  (GPIO6)
//   Potentiometer:
//     Power -> D0 (GPIO2)
//     Signal -> D1 (GPIO3, ADC)
//     GND -> GND
//   Wake Button:
//     One side -> D2 (GPIO4)
//     Other side -> GND
GxEPD2_3C<GxEPD2_420c_SE2417, GxEPD2_420c_SE2417::HEIGHT> display(
  GxEPD2_420c_SE2417(/*CS=*/ 20, /*DC=*/ 21, /*RST=*/ 7, /*BUSY=*/ 6)
);

// Buffer configuration
static const uint16_t input_buffer_pixels = 800;
static const uint16_t max_row_width = 1872;
static const uint16_t max_palette_pixels = 256;

uint8_t input_buffer[3 * input_buffer_pixels];
uint8_t output_row_mono_buffer[max_row_width / 8];
uint8_t output_row_color_buffer[max_row_width / 8];
uint8_t mono_palette_buffer[max_palette_pixels / 8];
uint8_t color_palette_buffer[max_palette_pixels / 8];



// Function declarations
void setClock();
uint64_t calculateSecondsUntilNextWakeup();
void downloadAndDisplayBMP(const char* host, const char* path, const char* filename);
uint16_t read16(WiFiClient& client);
uint32_t read32(WiFiClient& client);
uint32_t skip(WiFiClient& client, int32_t bytes);
uint32_t read8n(WiFiClient& client, uint8_t* buffer, int32_t bytes);


void setup() {
  initDebug(); // Initialize serial only if USB connected
  debugln("\n\n=== SE2417FS051 Image Download ===");

  // Increment boot count and print wake-up info
  ++bootCount;
  debug("Boot number: ");
  debugln(bootCount);
  print_wakeup_reason();
  pinMode(BUTTON_PIN, INPUT_PULLUP);

  // Read potentiometer value (power-efficient: only power it when reading)
  debugln("Reading potentiometer...");
  pinMode(POT_POWER_PIN, OUTPUT);
  digitalWrite(POT_POWER_PIN, HIGH);  // Power on potentiometer
  delay(10);  // Let voltage stabilize
  int potValue = analogRead(POT_READ_PIN);  // Read analog value (0-4095 on ESP32-C3)
  digitalWrite(POT_POWER_PIN, LOW);   // Power off to save energy

  // Map potentiometer value to 0-999 range for filename parameter
  int paramValue = map(potValue, 0, 4095, 1, 14);
  debug("Potentiometer value: ");
  debug(potValue);
  debug(" -> Parameter: ");
  debugln(paramValue);

  // Build filename with parameter and boot reason
  // Boot reasons: 0=undefined, 2=ext0, 3=ext1, 4=timer, 5=touchpad, 6=ulp, 7=gpio
  char filenameWithParam[32];
  sprintf(filenameWithParam, "image-%d-%d.bmp", paramValue, (int)r);
  debug("Filename: ");
  debugln(filenameWithParam);

  // Connect to WiFi
  debug("Connecting to WiFi: ");
  debugln(ssid);
  WiFi.begin(ssid, password);

  int timeout = 30;
  while (WiFi.status() != WL_CONNECTED && timeout > 0) {
    delay(500);
    debug(".");
    timeout--;
  }

  if (WiFi.status() != WL_CONNECTED) {
    debugln("\nWiFi connection failed!");
    enterDeepSleep();
    return;
  }

  debugln("\nWiFi connected!");
  debug("IP: ");
  debugln(WiFi.localIP());

  // Synchronize time via NTP
  debugln("\nSynchronizing time...");
  setClock();

  // Initialize display
  debugln("\nInitializing display...");
  // Use hardware SPI pins: SCK=8, MISO=9, MOSI=10
  SPI.begin(8, 9, 10, 20); // SCK, MISO, MOSI, SS
#ifdef DEBUG
  display.init(115200);
#else
  display.init();
#endif

  debugln("Display ready!");

  // Download and display image with parameter
  debugln("\nDownloading image...");
  downloadAndDisplayBMP(host, path, filenameWithParam);

  debugln("\n=== Complete ===");

  // Enter deep sleep mode
  enterDeepSleep();
}

void enterDeepSleep() {
  debugln("\nPreparing for deep sleep...");

  // Put display into deep sleep to minimize power
  display.hibernate();
  debugln("Display hibernated");

  // Disconnect WiFi to save power
  WiFi.disconnect(true);
  WiFi.mode(WIFI_OFF);

  // Calculate and set timer wake-up (7:30 AM or 5:00 PM)
  uint64_t sleep_seconds = calculateSecondsUntilNextWakeup();
  esp_sleep_enable_timer_wakeup(sleep_seconds * 1000000ULL); // Convert to microseconds
  debug("Timer wake-up configured to ");
  debug(sleep_seconds);
  debugln(" seconds. ");

  // Configure wake-up on button press (D2/GPIO4, active LOW)
  // ESP32-C3 deep sleep GPIO wakeup - allows manual wake before scheduled time
  
  //todo next fix if there is again a button error https://www.reddit.com/r/esp32/comments/1icbt52/xiao_esp32c3_deep_sleep_issue/
  esp_deep_sleep_enable_gpio_wakeup(BIT(BUTTON_PIN), ESP_GPIO_WAKEUP_GPIO_LOW);
  debugln("Button wake-up configured (press button on D2 to wake early)");

  debugln("Going to sleep now...");
  #ifdef DEBUG
    if (UseSerial) Serial.flush(); // Wait for serial to finish
  #endif
  delay(100);

  // Enter deep sleep - device will wake at scheduled time OR on button press
  esp_deep_sleep_start();
  // This line will never be reached
  debugln("This will never be printed");
}

void loop() {
  // Never reached - device enters deep sleep at end of setup()
  // On wake (button press), ESP32 resets and runs setup() again
}

void downloadAndDisplayBMP(const char* host, const char* path, const char* filename) {
  WiFiClientSecure client;
  client.setInsecure();

  debug("Connecting to ");
  debugln(host);

  if (!client.connect(host, 443)) {
    debugln("Connection failed!");
    return;
  }

  // Send HTTP request
  String url = String(path) + filename;
  debug("Requesting: ");
  debugln(url);

  client.print(String("GET ") + url + " HTTP/1.1\r\n" +
               "Host: " + host + "\r\n" +
               "Connection: close\r\n\r\n");

  // Wait for response
  bool httpOK = false;
  while (client.connected()) {
    String line = client.readStringUntil('\n');
    if (line.startsWith("HTTP/1.1 200 OK")) {
      httpOK = true;
      debugln("HTTP 200 OK");
    }
    if (line == "\r") break;
  }

  if (!httpOK) {
    debugln("HTTP request failed!");
    client.stop();
    return;
  }

  // Find BMP signature
  debugln("Looking for BMP signature...");
  uint16_t signature = 0;
  for (int i = 0; i < 50; i++) {
    if (!client.available()) delay(100);
    else {
      signature = read16(client);
      if (signature == 0x4D42) break;
    }
  }

  if (signature != 0x4D42) {
    debugln("Invalid BMP file!");
    client.stop();
    return;
  }

  debugln("BMP file found!");

  // Read BMP header
  uint32_t fileSize = read32(client);
  uint32_t creatorBytes = read32(client);
  uint32_t imageOffset = read32(client);
  uint32_t headerSize = read32(client);
  uint32_t width = read32(client);
  int32_t height = (int32_t)read32(client);
  uint16_t planes = read16(client);
  uint16_t depth = read16(client);
  uint32_t format = read32(client);

  debug("Image size: ");
  debug(width);
  debug(" x ");
  debugln(abs(height));
  debug("Bit depth: ");
  debugln(depth);

  // Check if format is supported
  if (planes != 1 || (format != 0 && format != 3)) {
    debugln("Unsupported BMP format!");
    client.stop();
    return;
  }

  bool flip = (height > 0);
  if (height < 0) height = -height;

  // Limit to display size
  uint16_t w = min((uint16_t)width, display.epd2.WIDTH);
  uint16_t h = min((uint16_t)height, display.epd2.HEIGHT);

  // Calculate row size (padded to 4-byte boundary)
  uint32_t rowSize = (width * depth / 8 + 3) & ~3;
  if (depth < 8) rowSize = ((width * depth + 8 - depth) / 8 + 3) & ~3;

  uint8_t bitmask = 0xFF;
  uint8_t bitshift = 8 - depth;
  if (depth < 8) bitmask >>= depth;

  uint32_t bytes_read = 7 * 4 + 3 * 2;

  // Read color palette if needed
  if (depth <= 8) {
    bytes_read += skip(client, imageOffset - (4 << depth) - bytes_read);

    debug("Reading ");
    debug(1 << depth);
    debugln(" color palette entries...");

    for (uint16_t pn = 0; pn < (1 << depth); pn++) {
      uint8_t blue = client.read();
      uint8_t green = client.read();
      uint8_t red = client.read();
      client.read();
      bytes_read += 4;

      // Determine if pixel is white, black, or red
      bool whitish = (red > 0x80) && (green > 0x80) && (blue > 0x80);
      bool colored = (red > 0xF0) && (green < 0x80) && (blue < 0x80); // Red is bright, green/blue are dark

      if (pn % 8 == 0) {
        mono_palette_buffer[pn / 8] = 0;
        color_palette_buffer[pn / 8] = 0;
      }
      mono_palette_buffer[pn / 8] |= whitish << (pn % 8);
      color_palette_buffer[pn / 8] |= colored << (pn % 8);
    }
  }

  // Allocate full image buffers
  uint32_t image_size = ((uint32_t)w * h) / 8;
  uint8_t* full_mono_buffer = (uint8_t*)malloc(image_size);
  uint8_t* full_color_buffer = (uint8_t*)malloc(image_size);

  if (!full_mono_buffer || !full_color_buffer) {
    debugln("Failed to allocate image buffers!");
    if (full_mono_buffer) free(full_mono_buffer);
    if (full_color_buffer) free(full_color_buffer);
    client.stop();
    return;
  }

  // Initialize buffers to white
  memset(full_mono_buffer, 0xFF, image_size);
  memset(full_color_buffer, 0xFF, image_size);

  // Position to start of image data
  uint32_t rowPosition = flip ? imageOffset + (height - h) * rowSize : imageOffset;
  bytes_read += skip(client, rowPosition - bytes_read);

  debugln("Reading and processing image data...");
  debug("Rows to process: ");
  debugln(h);

  // Process each row and accumulate in full buffers
  for (uint16_t row = 0; row < h; row++) {
    if (!(client.connected() || client.available())) {
      debug("Connection lost at row ");
      debugln(row);
      break;
    }

    if (row % 50 == 0) {
      debug("Row ");
      debug(row);
      debug("/");
      debugln(h);
    }

    uint32_t in_remain = rowSize;
    uint32_t in_idx = 0;
    uint32_t in_bytes = 0;
    uint8_t in_byte = 0;
    uint8_t in_bits = 0;

    // Calculate row offset in full buffers
    // Store rows in order as read from file - driver will handle flipping with mirror_y
    uint32_t row_offset = ((uint32_t)row * w) / 8;

    // Process each pixel in the row
    for (uint16_t col = 0; col < w; col++) {
      // Read more data if needed
      if (in_idx >= in_bytes) {
        uint32_t get = min(in_remain, (uint32_t)sizeof(input_buffer));
        uint32_t got = read8n(client, input_buffer, get);
        in_bytes = got;
        in_remain -= got;
        in_idx = 0;
        bytes_read += got;
      }

      bool whitish = false;
      bool colored = false;

      // Decode pixel based on depth
      if (depth <= 8) {
        if (in_bits == 0) {
          in_byte = input_buffer[in_idx++];
          in_bits = 8;
        }
        uint16_t pn = (in_byte >> bitshift) & bitmask;
        whitish = mono_palette_buffer[pn / 8] & (0x1 << (pn % 8));
        colored = color_palette_buffer[pn / 8] & (0x1 << (pn % 8));
        in_byte <<= depth;
        in_bits -= depth;
      } else if (depth == 24) {
        uint8_t blue = input_buffer[in_idx++];
        uint8_t green = input_buffer[in_idx++];
        uint8_t red = input_buffer[in_idx++];
        whitish = (red > 0x80) && (green > 0x80) && (blue > 0x80);
        colored = (red > 0xF0) && (green < 0x80) && (blue < 0x80); // Red is bright, green/blue are dark
      }

      // Set pixel in full buffers
      uint32_t byte_idx = row_offset + (col / 8);
      uint8_t bit_mask = 0x80 >> (col % 8);

      if (!whitish) {
        if (colored) {
          full_color_buffer[byte_idx] &= ~bit_mask;
        } else {
          full_mono_buffer[byte_idx] &= ~bit_mask;
        }
      }
    }
  }

  debugln("Data processed, writing to display...");

  // Write the entire image at once
  // Use mirror_y=true if BMP is stored bottom-up (flip=true)
  if(bootCount%3==0 || r != ESP_SLEEP_WAKEUP_GPIO)
    display.clearScreen();
  display.epd2.writeImage(full_mono_buffer, full_color_buffer, 0, 0, w, h, false, flip);

  debugln("Refreshing display...");
  display.refresh();

  // Free buffers
  free(full_mono_buffer);
  free(full_color_buffer);

  debugln("Display updated!");
  client.stop();
}

uint16_t read16(WiFiClient& client) {
  uint16_t result;
  ((uint8_t*)&result)[0] = client.read();
  ((uint8_t*)&result)[1] = client.read();
  return result;
}

uint32_t read32(WiFiClient& client) {
  uint32_t result;
  ((uint8_t*)&result)[0] = client.read();
  ((uint8_t*)&result)[1] = client.read();
  ((uint8_t*)&result)[2] = client.read();
  ((uint8_t*)&result)[3] = client.read();
  return result;
}

uint32_t skip(WiFiClient& client, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      client.read();
      remain--;
    } else {
      delay(1);
    }
    if (millis() - start > 5000) break;
  }
  return bytes - remain;
}

uint32_t read8n(WiFiClient& client, uint8_t* buffer, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      *buffer++ = (uint8_t)client.read();
      remain--;
    } else {
      delay(1);
    }
    if (millis() - start > 5000) break;
  }
  return bytes - remain;
}
