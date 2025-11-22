// SE2417FS051 - Download and display 3-color BMP from web
// Simplified version for 4.2" 400x300 display

#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <GxEPD2_3C.h>

// WiFi credentials
const char* ssid = "BIBOULAND_EXT";
const char* password = "lemotdepasse";

// Server configuration
const char* host = "marcteyssier.com";
const char* path = "/experiment/miniweather/";
const char* filename = "tmp.bmp";

// Display configuration
GxEPD2_3C<GxEPD2_420c_SE2417, GxEPD2_420c_SE2417::HEIGHT> display(
  GxEPD2_420c_SE2417(/*CS=*/ 15, /*DC=*/ 27, /*RST=*/ 26, /*BUSY=*/ 25)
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
void downloadAndDisplayBMP(const char* host, const char* path, const char* filename);
uint16_t read16(WiFiClient& client);
uint32_t read32(WiFiClient& client);
uint32_t skip(WiFiClient& client, int32_t bytes);
uint32_t read8n(WiFiClient& client, uint8_t* buffer, int32_t bytes);

void setup() {
  Serial.begin(115200);
  Serial.println("\n\n=== SE2417FS051 Image Download ===");

  // Connect to WiFi
  Serial.print("Connecting to WiFi: ");
  Serial.println(ssid);
  WiFi.begin(ssid, password);

  int timeout = 30;
  while (WiFi.status() != WL_CONNECTED && timeout > 0) {
    delay(500);
    Serial.print(".");
    timeout--;
  }

  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("\nWiFi connection failed!");
    return;
  }

  Serial.println("\nWiFi connected!");
  Serial.print("IP: ");
  Serial.println(WiFi.localIP());

  // Initialize display
  Serial.println("\nInitializing display...");
  SPI.end();
  SPI.begin(13, 12, 14, 15); // Remap HSPI pins
  display.init(115200);
  Serial.println("Display ready!");

  // Download and display image
  Serial.println("\nDownloading image...");
  downloadAndDisplayBMP(host, path, filename);

  Serial.println("\n=== Complete ===");
}

void loop() {
  // Nothing to do
  delay(1000);
}

void downloadAndDisplayBMP(const char* host, const char* path, const char* filename) {
  WiFiClientSecure client;
  client.setInsecure();

  Serial.print("Connecting to ");
  Serial.println(host);

  if (!client.connect(host, 443)) {
    Serial.println("Connection failed!");
    return;
  }

  // Send HTTP request
  String url = String(path) + filename;
  Serial.print("Requesting: ");
  Serial.println(url);

  client.print(String("GET ") + url + " HTTP/1.1\r\n" +
               "Host: " + host + "\r\n" +
               "Connection: close\r\n\r\n");

  // Wait for response
  bool httpOK = false;
  while (client.connected()) {
    String line = client.readStringUntil('\n');
    if (line.startsWith("HTTP/1.1 200 OK")) {
      httpOK = true;
      Serial.println("HTTP 200 OK");
    }
    if (line == "\r") break;
  }

  if (!httpOK) {
    Serial.println("HTTP request failed!");
    client.stop();
    return;
  }

  // Find BMP signature
  Serial.println("Looking for BMP signature...");
  uint16_t signature = 0;
  for (int i = 0; i < 50; i++) {
    if (!client.available()) delay(100);
    else {
      signature = read16(client);
      if (signature == 0x4D42) break;
    }
  }

  if (signature != 0x4D42) {
    Serial.println("Invalid BMP file!");
    client.stop();
    return;
  }

  Serial.println("BMP file found!");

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

  Serial.print("Image size: ");
  Serial.print(width);
  Serial.print(" x ");
  Serial.println(abs(height));
  Serial.print("Bit depth: ");
  Serial.println(depth);

  // Check if format is supported
  if (planes != 1 || (format != 0 && format != 3)) {
    Serial.println("Unsupported BMP format!");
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

    Serial.print("Reading ");
    Serial.print(1 << depth);
    Serial.println(" color palette entries...");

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
    Serial.println("Failed to allocate image buffers!");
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

  Serial.println("Reading and processing image data...");
  Serial.print("Rows to process: ");
  Serial.println(h);

  // Process each row and accumulate in full buffers
  for (uint16_t row = 0; row < h; row++) {
    if (!(client.connected() || client.available())) {
      Serial.print("Connection lost at row ");
      Serial.println(row);
      break;
    }

    if (row % 50 == 0) {
      Serial.print("Row ");
      Serial.print(row);
      Serial.print("/");
      Serial.println(h);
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

  Serial.println("Data processed, writing to display...");

  // Write the entire image at once
  // Use mirror_y=true if BMP is stored bottom-up (flip=true)
  display.clearScreen();
  display.epd2.writeImage(full_mono_buffer, full_color_buffer, 0, 0, w, h, false, flip);

  Serial.println("Refreshing display...");
  display.refresh();

  // Free buffers
  free(full_mono_buffer);
  free(full_color_buffer);

  Serial.println("Display updated!");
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
