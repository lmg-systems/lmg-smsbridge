// Settings kept in NVS (namespace "smsbridge"), docs/esp32-firmware.md §4.
#pragma once
#include <Arduino.h>
#include <vector>

struct WifiNet {
    String ssid, pass;
};

const size_t MAX_WIFI = 5;

struct Config {
    std::vector<WifiNet> nets;  // known Wi-Fi networks, in the order the user chose (at most MAX_WIFI)
    int wifiLast = 0;           // the one that worked last: tried first
    String server, token, name, portalPass, simPin;
    String alias;      // given by the server
    int smsRef = 0;    // concatenation reference, one per multipart message
    bool paused = false;  // sending paused by the user: no messages are asked for (§6)

    void load();
    void save();
    void factoryReset();     // erases the settings; the factory portal password stays (§5)
    String factoryPass();    // the board's own portal password, made once and kept in NVS "factory"
};

extern Config cfg;
extern String deviceKey;  // esp32- + 16 hex of SHA-256(factory MAC)

String makeDeviceKey();
String randomPassword(int n);
String maskSecret(const String& s);

// Server address check: "" when fine, else why not. http:// only on a private network (tests).
String checkServerAddress(const String& url);
bool isPrivateHost(const String& host);
String hostOf(const String& url);
