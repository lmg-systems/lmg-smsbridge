// Settings kept in NVS (namespace "smsbridge"), docs/esp32-firmware.md §4.
#pragma once
#include <Arduino.h>

struct Config {
    String wifiSsid, wifiPass, server, token, name, portalPass, simPin;
    String alias;      // given by the server
    int smsRef = 0;    // concatenation reference, one per multipart message

    void load();
    void save();
    void factoryReset();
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
