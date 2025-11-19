 #define DEBUG


// LOLIND32 
 #ifdef DEBUG
   #define debug(x)   Serial.print(x)
   #define debugln(x) Serial.println(x)
 #else
   #define debug(x)
   #define debugln(x)
 #endif



/////////////////////////////////
///   WIFI
/////////////////////////////////
#include <WiFi.h>
#include <WiFiClient.h>
#include <WiFiClientSecure.h>

const char* ssid = "BIBOULAND_EXT";
const char* password = "lemotdepasse";
const int httpsPort = 443;

const char* host_rawcontent = "marcteyssier.com";
//const char* path_rawcontent = "/experiment/miniweather/";
 const char*  path_rawcontent = "/experiment/epaperDisplay/";

const char* fp_rawcontent = "49 FC E8 7E 36 A0 54 0D 74 95 6C A7 BB 33 E7 6E D0 63 14 F2";  // as of 29.7.2022


/////////////////////////////////
///         SCREEN
/////////////////////////////////
#define ENABLE_GxEPD2_GFX 0
#define MAX_HEIGHT(EPD) (EPD::HEIGHT <= (MAX_DISPLAY_BUFFER_SIZE / 2) / (EPD::WIDTH / 8) ? EPD::HEIGHT : (MAX_DISPLAY_BUFFER_SIZE / 2) / (EPD::WIDTH / 8))

#include <GxEPD2_3C.h>
GxEPD2_3C<GxEPD2_420c_SE2417, GxEPD2_420c_SE2417::HEIGHT> display(GxEPD2_420c_SE2417(/*CS=*/ 15, /*DC=*/ 27, /*RST=*/ 26, /*BUSY=*/ 25));

static const uint16_t input_buffer_pixels = 800;  // may affect performance

static const uint16_t max_row_width = 300;      // for up to 7.8" display 1872x1404
static const uint16_t max_palette_pixels = 256;  // for depth <= 8

uint8_t input_buffer[3 * input_buffer_pixels];         // up to depth 24
uint8_t output_row_mono_buffer[max_row_width / 8];     // buffer for at least one row of b/w bits
uint8_t output_row_color_buffer[max_row_width / 8];    // buffer for at least one row of color bits
uint8_t mono_palette_buffer[max_palette_pixels / 8];   // palette buffer for depth <= 8 b/w
uint8_t color_palette_buffer[max_palette_pixels / 8];  // palette buffer for depth <= 8 c/w
uint16_t rgb_palette_buffer[max_palette_pixels];       // palette buffer for depth <= 8 for buffered graphics, needed for 7-color display

void downloadAndDisplay(const char* host, const char* path, const char* filename, const char* fingerprint, int16_t x, int16_t y, bool with_color = true);


/////////////////////////////////
///         SLEEP
/////////////////////////////////

#define BUTTON_PIN_BITMASK 0x200000000  // 2^33 in hex
RTC_DATA_ATTR int bootCount = 0;

void print_wakeup_reason() {
  esp_sleep_wakeup_cause_t wakeup_reason;

  wakeup_reason = esp_sleep_get_wakeup_cause();

  switch (wakeup_reason) {
    case ESP_SLEEP_WAKEUP_EXT0: debugln("Wakeup caused by external signal using RTC_IO"); break;
    case ESP_SLEEP_WAKEUP_EXT1: debugln("Wakeup caused by external signal using RTC_CNTL"); break;
    case ESP_SLEEP_WAKEUP_TIMER: debugln("Wakeup caused by timer"); break;
    case ESP_SLEEP_WAKEUP_TOUCHPAD: debugln("Wakeup caused by touchpad"); break;
    case ESP_SLEEP_WAKEUP_ULP: debugln("Wakeup caused by ULP program"); break;
    default: Serial.printf("Wakeup was not caused by deep sleep: %d\n", wakeup_reason); break;
  }
}




void setup() {
  Serial.begin(115200);
  debugln();
  debugln("GxEPD2_WiFi_Example");

  // HARDWARE RESET
  ++bootCount;
  debugln("Boot number: " + String(bootCount));
  //Print the wakeup reason for ESP32
  print_wakeup_reason();
  esp_sleep_enable_ext0_wakeup(GPIO_NUM_2, 1);  //1 = High, 0 = Low

  // DISPLAY
  // delay(10);

#ifdef RE_INIT_NEEDED
  WiFi.persistent(true);
  WiFi.mode(WIFI_STA);  // switch off AP
  WiFi.setAutoConnect(true);
  WiFi.setAutoReconnect(true);
  WiFi.disconnect();
#endif
/*
  if (!WiFi.getAutoConnect() || (WiFi.getMode() != WIFI_STA) || ((WiFi.SSID() != ssid) && String(ssid) != "........")) {
    debugln();
    debug("WiFi.getAutoConnect() = ");
    debugln(WiFi.getAutoConnect());
    debug("WiFi.SSID() = ");
    debugln(WiFi.SSID());
    WiFi.mode(WIFI_STA);  // switch off AP
    debug("Connecting to ");
    debugln(ssid);
    WiFi.begin(ssid, password);
  }*/

    debug("Connecting to ");
    debugln(ssid);
    WiFi.begin(ssid, password);

  int ConnectTimeout = 60;  // 15 seconds
  while (WiFi.status() != WL_CONNECTED) {
    delay(200);
    debug(".");
    debug(WiFi.status());
    if (--ConnectTimeout <= 0) {
      debugln();
      debugln("WiFi connect timeout");
      return;
    }
  }
  debugln();
  debugln("WiFi connected");



#if defined(ESP32)
  // Remap SPI pins for HSPI configuration (P13=SCK, P14=MOSI, P12=MISO, P15=CS)
  // Required for the default SE2417FS051 pinout
  SPI.end();
  SPI.begin(13, 12, 14, 15); // SCK, MISO, MOSI, SS
  Serial.println("Using HSPI: SCK=13, MOSI=14, MISO=12, CS=15");
#endif



  //setClock();
  //display.init(115200); // default 10ms reset pulse, e.g. for bare panels with DESPI-C02
  display.init(115200); // Initialize display with diagnostic output at 115200 baud


  downloadAndDisplay(host_rawcontent, path_rawcontent, "image.bmp", fp_rawcontent, 0, 0);
  // delay(1000);

  display.hibernate();

  // DEEP SLEEP
  debugln("Going to sleep now");
  esp_deep_sleep_start();
}

void loop(void) {
}

void downloadAndDisplay(const char* host, const char* path, const char* filename, const char* fingerprint, int16_t x, int16_t y, bool with_color) {

  WiFiClientSecure client;

  bool connection_ok = false;
  bool valid = false;  // valid format to be handled
  bool flip = true;    // bitmap is stored bottom-to-top
  uint32_t startTime = millis();
  if ((x >= display.epd2.WIDTH) || (y >= display.epd2.HEIGHT)) return;

  debugln();
  debug("downloading file \"");
  debug(filename);
  debugln("\"");
  debug("connecting to ");
  debugln(host);

  //  if (certificate) client.setCACert(certificate);

  client.setInsecure();

  if (!client.connect(host, httpsPort)) {
    debugln("connection failed");
    return;
  }
  debug("requesting URL: ");
  debugln(String("https://") + host + path + filename);
  client.print(String("GET ") + path + filename + " HTTP/1.1\r\n" + "Host: " + host + "\r\n" + "User-Agent: GxEPD2_WiFi_Example\r\n" + "Connection: close\r\n\r\n");
  debugln("request sent");
  while (client.connected()) {
    String line = client.readStringUntil('\n');
    if (!connection_ok) {
      connection_ok = line.startsWith("HTTP/1.1 200 OK");
      if (connection_ok) debugln(line);
      //if (!connection_ok) debugln(line);
    }
    if (!connection_ok) debugln(line);
    //debugln(line);
    if (line == "\r") {
      debugln("headers received");
      break;
    }
  }
  if (!connection_ok) return;
  // Parse BMP header
  //if (read16(client) == 0x4D42) // BMP signature
  uint16_t signature = 0;
  for (int16_t i = 0; i < 50; i++) {
    if (!client.available()) delay(100);
    else signature = read16(client);
   // debug("signature: 0x"); debugln(signature);
    if (signature == 0x4D42) break;
  }
  if (signature == 0x4D42)  // BMP signature
  {
    uint32_t fileSize = read32(client);
    uint32_t creatorBytes = read32(client);
    (void)creatorBytes;                     //unused
    uint32_t imageOffset = read32(client);  // Start of image data
    uint32_t headerSize = read32(client);
    uint32_t width = read32(client);
    int32_t height = (int32_t)read32(client);
    uint16_t planes = read16(client);
    uint16_t depth = read16(client);  // bits per pixel
    uint32_t format = read32(client);
    uint32_t bytes_read = 7 * 4 + 3 * 2;                    // read so far
     debug("File size: ");
      debugln(fileSize);
      debug("Image Offset: ");
      debugln(imageOffset);
      debug("Header size: ");
      debugln(headerSize);
      debug("Bit Depth: ");
      debugln(depth);
      debug("Image size: ");
      debug(width);
      debug('x');
      debugln(height);
    if ((planes == 1) && ((format == 0) || (format == 3)))  // uncompressed is handled, 565 also
    {
      debug("File size: ");
      debugln(fileSize);
      debug("Image Offset: ");
      debugln(imageOffset);
      debug("Header size: ");
      debugln(headerSize);
      debug("Bit Depth: ");
      debugln(depth);
      debug("Image size: ");
      debug(width);
      debug('x');
      debugln(height);
      // BMP rows are padded (if needed) to 4-byte boundary
      uint32_t rowSize = (width * depth / 8 + 3) & ~3;
      if (depth < 8) rowSize = ((width * depth + 8 - depth) / 8 + 3) & ~3;
      if (height < 0) {
        height = -height;
        flip = false;
      }
      uint16_t w = width;
      uint16_t h = height;
      if ((x + w - 1) >= display.epd2.WIDTH) w = display.epd2.WIDTH - x;
      if ((y + h - 1) >= display.epd2.HEIGHT) h = display.epd2.HEIGHT - y;
      if (w <= max_row_width)  // handle with direct drawing
      {
        valid = true;
        uint8_t bitmask = 0xFF;
        uint8_t bitshift = 8 - depth;
        uint16_t red, green, blue;
        bool whitish = false;
        bool colored = false;
        if (depth == 1) with_color = false;
        if (depth <= 8) {
          if (depth < 8) bitmask >>= depth;
          //bytes_read += skip(client, 54 - bytes_read); //palette is always @ 54
          bytes_read += skip(client, imageOffset - (4 << depth) - bytes_read);  // 54 for regular, diff for colorsimportant
          for (uint16_t pn = 0; pn < (1 << depth); pn++) {
            blue = client.read();
            green = client.read();
            red = client.read();
            client.read();
            bytes_read += 4;
            whitish = with_color ? ((red > 0x80) && (green > 0x80) && (blue > 0x80)) : ((red + green + blue) > 3 * 0x80);  // whitish
            colored = (red > 0xF0) || ((green > 0xF0) && (blue > 0xF0));                                                   // reddish or yellowish?
            if (0 == pn % 8) mono_palette_buffer[pn / 8] = 0;
            mono_palette_buffer[pn / 8] |= whitish << pn % 8;
            if (0 == pn % 8) color_palette_buffer[pn / 8] = 0;
            color_palette_buffer[pn / 8] |= colored << pn % 8;
          }
        }
        display.clearScreen();
        uint32_t rowPosition = flip ? imageOffset + (height - h) * rowSize : imageOffset;
        //debug("skip "); debugln(rowPosition - bytes_read);
        bytes_read += skip(client, rowPosition - bytes_read);
        for (uint16_t row = 0; row < h; row++, rowPosition += rowSize)  // for each line
        {
          if (!connection_ok || !(client.connected() || client.available())) break;
          delay(1);  // yield() to avoid WDT
          uint32_t in_remain = rowSize;
          uint32_t in_idx = 0;
          uint32_t in_bytes = 0;
          uint8_t in_byte = 0;            // for depth <= 8
          uint8_t in_bits = 0;            // for depth <= 8
          uint8_t out_byte = 0xFF;        // white (for w%8!=0 border)
          uint8_t out_color_byte = 0xFF;  // white (for w%8!=0 border)
          uint32_t out_idx = 0;
          for (uint16_t col = 0; col < w; col++)  // for each pixel
          {
            yield();
            if (!connection_ok || !(client.connected() || client.available())) break;
            // Time to read more pixel data?
            if (in_idx >= in_bytes)  // ok, exact match for 24bit also (size IS multiple of 3)
            {
              uint32_t get = in_remain > sizeof(input_buffer) ? sizeof(input_buffer) : in_remain;
              uint32_t got = read8n(client, input_buffer, get);
              while ((got < get) && connection_ok) {
                //debug("got "); debug(got); debug(" < "); debug(get); debug(" @ "); debugln(bytes_read);
                //if ((get - got) > client.available()) delay(200); // does improve? yes, if >= 200
                uint32_t gotmore = read8n(client, input_buffer + got, get - got);
                got += gotmore;
                connection_ok = gotmore > 0;
              }
              in_bytes = got;
              in_remain -= got;
              bytes_read += got;
            }
            if (!connection_ok) {
              debug("Error: got no more after ");
              debug(bytes_read);
              debugln(" bytes read!");
              break;
            }
            switch (depth) {
              case 32:
                blue = input_buffer[in_idx++];
                green = input_buffer[in_idx++];
                red = input_buffer[in_idx++];
                in_idx++;                                                                                                      // skip alpha
                whitish = with_color ? ((red > 0x80) && (green > 0x80) && (blue > 0x80)) : ((red + green + blue) > 3 * 0x80);  // whitish
                colored = (red > 0xF0) || ((green > 0xF0) && (blue > 0xF0));                                                   // reddish or yellowish?
                break;
              case 24:
                blue = input_buffer[in_idx++];
                green = input_buffer[in_idx++];
                red = input_buffer[in_idx++];
                whitish = with_color ? ((red > 0x80) && (green > 0x80) && (blue > 0x80)) : ((red + green + blue) > 3 * 0x80);  // whitish
                colored = (red > 0xF0) || ((green > 0xF0) && (blue > 0xF0));                                                   // reddish or yellowish?
                break;
              case 16:
                {
                  uint8_t lsb = input_buffer[in_idx++];
                  uint8_t msb = input_buffer[in_idx++];
                  if (format == 0)  // 555
                  {
                    blue = (lsb & 0x1F) << 3;
                    green = ((msb & 0x03) << 6) | ((lsb & 0xE0) >> 2);
                    red = (msb & 0x7C) << 1;
                  } else  // 565
                  {
                    blue = (lsb & 0x1F) << 3;
                    green = ((msb & 0x07) << 5) | ((lsb & 0xE0) >> 3);
                    red = (msb & 0xF8);
                  }
                  whitish = with_color ? ((red > 0x80) && (green > 0x80) && (blue > 0x80)) : ((red + green + blue) > 3 * 0x80);  // whitish
                  colored = (red > 0xF0) || ((green > 0xF0) && (blue > 0xF0));                                                   // reddish or yellowish?
                }
                break;
              case 1:
              case 2:
              case 4:
              case 8:
                {
                  if (0 == in_bits) {
                    in_byte = input_buffer[in_idx++];
                    in_bits = 8;
                  }
                  uint16_t pn = (in_byte >> bitshift) & bitmask;
                  whitish = mono_palette_buffer[pn / 8] & (0x1 << pn % 8);
                  colored = color_palette_buffer[pn / 8] & (0x1 << pn % 8);
                  in_byte <<= depth;
                  in_bits -= depth;
                }
                break;
            }
            if (whitish) {
              // keep white
            } else if (colored && with_color) {
              out_color_byte &= ~(0x80 >> col % 8);  // colored
            } else {
              out_byte &= ~(0x80 >> col % 8);  // black
            }
            if ((7 == col % 8) || (col == w - 1))  // write that last byte! (for w%8!=0 border)
            {
              output_row_color_buffer[out_idx] = out_color_byte;
              output_row_mono_buffer[out_idx++] = out_byte;
              out_byte = 0xFF;        // white (for w%8!=0 border)
              out_color_byte = 0xFF;  // white (for w%8!=0 border)
            }
          }  // end pixel
          int16_t yrow = y + (flip ? h - row - 1 : row);
          display.writeImage(output_row_mono_buffer, output_row_color_buffer, x, yrow, w, 1);
        }  // end line
        debug("downloaded in ");
        debug(millis() - startTime);
        debugln(" ms");
        debug("bytes read ");
        debugln(bytes_read);
        display.refresh();
      }
    }
  }
  client.stop();
  if (!valid) {
    debugln("bitmap format not handled.");
  }
  // }
}

























uint16_t read16(WiFiClient& client) {
  // BMP data is stored little-endian, same as Arduino.
  uint16_t result;
  ((uint8_t*)&result)[0] = client.read();  // LSB
  ((uint8_t*)&result)[1] = client.read();  // MSB
  return result;
}

uint32_t read32(WiFiClient& client) {
  // BMP data is stored little-endian, same as Arduino.
  uint32_t result;
  ((uint8_t*)&result)[0] = client.read();  // LSB
  ((uint8_t*)&result)[1] = client.read();
  ((uint8_t*)&result)[2] = client.read();
  ((uint8_t*)&result)[3] = client.read();  // MSB
  return result;
}

#if USE_BearSSL

uint32_t skip(BearSSL::WiFiClientSecure& client, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      client.read();
      remain--;
    } else delay(1);
    if (millis() - start > 2000) break;  // don't hang forever
  }
  return bytes - remain;
}

uint32_t read8n(BearSSL::WiFiClientSecure& client, uint8_t* buffer, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      int16_t v = client.read();
      *buffer++ = uint8_t(v);
      remain--;
    } else delay(1);
    if (millis() - start > 2000) break;  // don't hang forever
  }
  return bytes - remain;
}

#endif

uint32_t skip(WiFiClient& client, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      client.read();
      remain--;
    } else delay(1);
    if (millis() - start > 2000) break;  // don't hang forever
  }
  return bytes - remain;
}

uint32_t read8n(WiFiClient& client, uint8_t* buffer, int32_t bytes) {
  int32_t remain = bytes;
  uint32_t start = millis();
  while ((client.connected() || client.available()) && (remain > 0)) {
    if (client.available()) {
      int16_t v = client.read();
      *buffer++ = uint8_t(v);
      remain--;
    } else delay(1);
    if (millis() - start > 2000) break;  // don't hang forever
  }
  return bytes - remain;
}

// Set time via NTP, as required for x.509 validation
void setClock() {
  configTime(3 * 3600, 0, "pool.ntp.org", "time.nist.gov");

  debug("Waiting for NTP time sync: ");
  time_t now = time(nullptr);
  while (now < 8 * 3600 * 2) {
    delay(500);
    debug(".");
    now = time(nullptr);
  }
  debugln("");
  struct tm timeinfo;
  gmtime_r(&now, &timeinfo);
  debug("Current time: ");
  debug(asctime(&timeinfo));
}