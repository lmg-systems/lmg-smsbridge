#include "config.h"
#include <Preferences.h>
#include <esp_mac.h>
#include <esp_random.h>
#include <SHA2Builder.h>

Config cfg;
String deviceKey;

static Preferences prefs;

void Config::load() {
    prefs.begin("smsbridge", true);
    nets.clear();
    int n = prefs.getUChar("wifi_n", 255);
    if (n == 255) {  // before 0.3.0: one network
        String ssid = prefs.getString("wifi_ssid", "");
        if (!ssid.isEmpty()) nets.push_back({ssid, prefs.getString("wifi_pass", "")});
    } else {
        for (int i = 0; i < n && i < (int)MAX_WIFI; i++) {
            String ssid = prefs.getString(("ws" + String(i)).c_str(), "");
            if (!ssid.isEmpty()) nets.push_back({ssid, prefs.getString(("wp" + String(i)).c_str(), "")});
        }
    }
    wifiLast = prefs.getUChar("wifi_last", 0);
    server = prefs.getString("server", "");
    token = prefs.getString("token", "");
    name = prefs.getString("name", "");
    portalPass = prefs.getString("portal_pass", "");
    simPin = prefs.getString("sim_pin", "");
    alias = prefs.getString("alias", "");
    smsRef = prefs.getInt("sms_ref", 0);
    paused = prefs.getBool("paused", false);
    dataOn = prefs.getBool("data_on", false);
    dataFirst = prefs.getBool("data_first", false);
    apn = prefs.getString("apn", "");
    dataPoll = constrain((int)prefs.getUShort("data_poll", 30), 10, 600);
    prefs.end();
}

void Config::save() {
    prefs.begin("smsbridge", false);
    prefs.putUChar("wifi_n", (uint8_t)nets.size());
    for (size_t i = 0; i < MAX_WIFI; i++) {
        String ks = "ws" + String(i), kp = "wp" + String(i);
        if (i < nets.size()) {
            prefs.putString(ks.c_str(), nets[i].ssid);
            prefs.putString(kp.c_str(), nets[i].pass);
        } else if (prefs.isKey(ks.c_str())) {
            prefs.remove(ks.c_str());
            prefs.remove(kp.c_str());
        }
    }
    prefs.putUChar("wifi_last", (uint8_t)wifiLast);
    if (prefs.isKey("wifi_ssid")) prefs.remove("wifi_ssid");
    if (prefs.isKey("wifi_pass")) prefs.remove("wifi_pass");
    prefs.putString("server", server);
    prefs.putString("token", token);
    prefs.putString("name", name);
    prefs.putString("portal_pass", portalPass);
    prefs.putString("sim_pin", simPin);
    prefs.putString("alias", alias);
    prefs.putInt("sms_ref", smsRef);
    prefs.putBool("paused", paused);
    prefs.putBool("data_on", dataOn);
    prefs.putBool("data_first", dataFirst);
    prefs.putString("apn", apn);
    prefs.putUShort("data_poll", (uint16_t)dataPoll);
    prefs.end();
}

// Made on the first start after flashing (or, on a board flashed before 0.3.0, taken from the
// password it already had) and kept in its own namespace, which a factory reset does not erase:
// a label with it stays valid. Only erasing the whole flash makes a new one.
String Config::factoryPass() {
    prefs.begin("factory", false);
    String p = prefs.getString("portal_pass", "");
    if (p.isEmpty()) {
        p = portalPass.isEmpty() ? randomPassword(10) : portalPass;
        prefs.putString("portal_pass", p);
    }
    prefs.end();
    return p;
}

void Config::factoryReset() {
    prefs.begin("smsbridge", false);
    prefs.clear();
    prefs.end();
    *this = Config();
}

String makeDeviceKey() {
    uint8_t mac[6], hash[32];
    esp_efuse_mac_get_default(mac);
    SHA256Builder sha;
    sha.begin();
    sha.add(mac, sizeof mac);
    sha.calculate();
    sha.getBytes(hash);
    String k = "esp32-";
    for (int i = 0; i < 8; i++) {
        char b[3];
        snprintf(b, sizeof b, "%02x", hash[i]);
        k += b;
    }
    return k;
}

String randomPassword(int n) {
    static const char* chars = "abcdefghijkmnpqrstuvwxyzACDEFGHJKLMNPQRSTUVWXYZ23456789";
    String p;
    for (int i = 0; i < n; i++) p += chars[esp_random() % strlen(chars)];
    return p;
}

String maskSecret(const String& s) {
    if (s.isEmpty()) return "(none)";
    return s.length() <= 4 ? String("****") : s.substring(0, 2) + "****";
}

String hostOf(const String& url) {
    int s = url.indexOf("://");
    String h = s >= 0 ? url.substring(s + 3) : url;
    int e = h.indexOf('/');
    if (e >= 0) h = h.substring(0, e);
    if (h.startsWith("[")) return h.substring(1, h.indexOf(']'));
    int c = h.lastIndexOf(':');
    if (c >= 0) h = h.substring(0, c);
    return h;
}

bool isPrivateHost(const String& host) {
    if (host.endsWith(".local")) return true;
    IPAddress ip;
    if (!ip.fromString(host)) return false;
    return ip[0] == 10 || (ip[0] == 172 && ip[1] >= 16 && ip[1] <= 31) || (ip[0] == 192 && ip[1] == 168);
}

String checkServerAddress(const String& url) {
    if (url.startsWith("https://")) return hostOf(url).isEmpty() ? "the address has no host" : "";
    if (url.startsWith("http://")) {
        return isPrivateHost(hostOf(url)) ? "" : "use https:// (http:// is only allowed on a local network, for tests)";
    }
    return "the address must start with https://";
}
