// Configuration portal (§5): the board's own Wi-Fi network "LMG-smsBridge-XXXX" with a page at
// http://192.168.4.1/ laid out like a phone (portal/index.html, built into portal_page.h). The page
// reads and changes the device through /api/… (JSON answers, form-encoded requests).
#include <ArduinoJson.h>
#include <DNSServer.h>
#include <WebServer.h>
#include <WiFi.h>
#include <algorithm>
#include "app.h"
#include "board.h"
#include "api.h"
#include "config.h"
#include "mobiledata.h"
#include "portal_page.h"
#include "reports.h"
#include "smslog.h"

static WebServer web(80);
static DNSServer dns;
static bool open_ = false, routes_ = false;
static uint32_t closeAt = 0, lastUse = 0;
static String why_;
static const uint32_t IDLE_CLOSE_MS = 15UL * 60 * 1000;
static const char* REALM = "LMG-smsBridge device";

static String apName() { return "LMG-smsBridge-" + deviceKey.substring(deviceKey.length() - 4); }

static void sendJson(JsonDocument& d) {
    String out;
    serializeJson(d, out);
    web.sendHeader("Cache-Control", "no-store");
    web.send(200, "application/json", out);
}

static void reply(bool ok, const String& msg) {
    JsonDocument d;
    d["ok"] = ok;
    d["msg"] = msg;
    sendJson(d);
}

static String arg(const char* name) {
    String v = web.arg(name);
    v.trim();
    return v;
}

static uint32_t secondsSince(uint32_t t) { return (millis() - t) / 1000; }

// From the set-up Wi-Fi (192.168.4.x) the page needs no password: joining that network already took the
// portal password (WPA2). From any other network (the home network, through the board's own address) the
// browser asks for it (HTTP digest: user "admin", the portal password), so a neighbour on the same
// network cannot open it.
static bool fromSetupWifi() {
    IPAddress c = web.client().remoteIP(), own = WiFi.localIP();
    bool apNet = c[0] == 192 && c[1] == 168 && c[2] == 4;
    bool homeIsSame = own[0] == 192 && own[1] == 168 && own[2] == 4;  // a home network on 192.168.4.x too
    return apNet && !homeIsSame;
}

static bool allowed() {
    if (fromSetupWifi() || web.authenticate("admin", cfg.portalPass.c_str())) return true;
    web.requestAuthentication(DIGEST_AUTH, REALM, "The set-up page needs the portal password (user admin).");
    return false;
}

// While the device works (paired, on Wi-Fi, not stopped), the portal closes after 15 minutes without use;
// while it still needs settings it stays open.
static bool idleCloses() {
    return !cfg.token.isEmpty() && !app.stopped && online() && why_ != "not set up";
}

// Every route goes through here: the password check, and what counts as use. The page's own refresh
// every 5 s is not use, unless the person touched the page since the last one (?active=1).
static void on(const char* path, HTTPMethod method, std::function<void()> fn) {
    web.on(path, method, [path, method, fn] {
        if (!allowed()) return;
        if (method == HTTP_POST || strcmp(path, "/") == 0 || web.hasArg("active")) lastUse = millis();
        fn();
    });
}

// ---------------------------------------------------------------- reading

static void onState() {
    JsonDocument d;
    JsonObject dev = d["device"].to<JsonObject>();
    dev["name"] = cfg.name;
    dev["key"] = deviceKey;
    dev["fw"] = FW_VERSION;
    dev["board"] = BOARD_NAME;
    dev["uptime"] = millis() / 1000;
    dev["heap"] = ESP.getFreeHeap();
    dev["reset"] = app.resetReason;
    dev["ap"] = apName();
    dev["closesIn"] = closeAt ? (int32_t)(closeAt - millis()) / 1000
                    : idleCloses() ? (int32_t)(IDLE_CLOSE_MS - (millis() - lastUse)) / 1000 : 0;
    dev["closeKind"] = closeAt ? "timer" : idleCloses() ? "idle" : "";
    dev["viaHome"] = !fromSetupWifi();

    JsonObject ph = d["phone"].to<JsonObject>();
    ph["sim"] = modem.simState;
    ph["iccid"] = modem.iccid;
    ph["imei"] = modem.imei;
    ph["smsc"] = modem.smsc;
    ph["pinSet"] = !cfg.simPin.isEmpty();
    ph["pinRejected"] = modem.pinRejected;
    ph["op"] = modem.op;
    ph["tech"] = modem.tech;
    ph["registered"] = modem.registered;
    ph["dbm"] = modem.rssiDbm();
    ph["level"] = modem.level();
    ph["model"] = modem.model;
    ph["revision"] = modem.revision;
    if (modem.lte.valid && modem.tech == "LTE") {
        JsonObject l = ph["lte"].to<JsonObject>();
        l["mccmnc"] = modem.lte.mccmnc;
        l["band"] = modem.lte.band;
        l["earfcn"] = modem.lte.earfcn;
        l["rsrp"] = modem.lte.rsrp10 / 10.0;
        l["rsrq"] = modem.lte.rsrq10 / 10.0;
        l["rssi"] = modem.lte.rssi10 / 10.0;
        l["sinr"] = modem.lte.sinr;
        l["cell"] = modem.lte.cell;
        l["pci"] = modem.lte.pci;
        l["tac"] = modem.lte.tac;
    }

    JsonObject md = ph["data"].to<JsonObject>();
    md["on"] = cfg.dataOn;
    md["first"] = cfg.dataFirst;
    md["apn"] = cfg.apn;
    md["poll"] = cfg.dataPoll;
    md["started"] = mobiledata::started();
    md["up"] = mobiledata::up();
    md["ip"] = mobiledata::ip();
    md["error"] = app.dataError;

    JsonObject w = d["wifi"].to<JsonObject>();
    bool up = WiFi.status() == WL_CONNECTED;
    w["connected"] = up;
    w["ssid"] = up ? WiFi.SSID() : String("");
    w["rssi"] = up ? WiFi.RSSI() : 0;
    w["ip"] = up ? WiFi.localIP().toString() : String("");
    w["host"] = WiFi.getHostname();
    w["mac"] = WiFi.macAddress();
    JsonArray nets = w["nets"].to<JsonArray>();
    for (auto& n : cfg.nets) {
        JsonObject o = nets.add<JsonObject>();
        o["ssid"] = n.ssid;
        o["open"] = n.pass.isEmpty();
    }

    JsonObject s = d["server"].to<JsonObject>();
    s["url"] = cfg.server;
    s["state"] = app.serverState;
    s["paired"] = !cfg.token.isEmpty();
    s["alias"] = cfg.alias;
    s["contact"] = app.lastContact ? (long)secondsSince(app.lastContact) : -1L;
    s["reports"] = reports::pending().size();
    s["inbound"] = app.inbound;
    s["sent"] = app.sentToday;
    s["error"] = app.lastError;
    s["stopped"] = app.stopped;
    s["paused"] = cfg.paused;
    s["net"] = app.net;
    s["requests"] = apiRequests;
    s["connections"] = apiConnections;
    sendJson(d);
}

static void onSms() {
    JsonDocument d;
    JsonArray a = d["items"].to<JsonArray>();
    for (auto& it : smslog::items()) {
        JsonObject o = a.add<JsonObject>();
        o["out"] = it.out;
        o["num"] = it.number;
        o["text"] = it.text;
        o["st"] = it.status;
        o["age"] = secondsSince(it.at);
    }
    sendJson(d);
}

static void onScan() {
    JsonDocument d;
    int n = WiFi.scanComplete();
    if (n == WIFI_SCAN_FAILED) WiFi.scanNetworks(true);
    d["busy"] = n < 0;
    JsonArray a = d["nets"].to<JsonArray>();
    std::vector<int> order;
    for (int i = 0; i < n; i++) order.push_back(i);
    std::sort(order.begin(), order.end(), [](int x, int y) { return WiFi.RSSI(x) > WiFi.RSSI(y); });
    String seen = "\n";
    for (int i : order) {
        String s = WiFi.SSID(i);
        if (s.isEmpty() || seen.indexOf("\n" + s + "\n") >= 0 || a.size() >= 15) continue;
        seen += s + "\n";
        JsonObject o = a.add<JsonObject>();
        o["ssid"] = s;
        o["rssi"] = WiFi.RSSI(i);
        o["open"] = WiFi.encryptionType(i) == WIFI_AUTH_OPEN;
    }
    sendJson(d);
}

// ---------------------------------------------------------------- changing

static void onName() {
    String name = arg("name");
    if (name.isEmpty()) return reply(false, "Give the device a name.");
    cfg.name = name.substring(0, 60);
    cfg.save();
    app.needHello = true;  // tells the server
    reply(true, "Name saved.");
}

static void onPortalPass() {
    String p = web.arg("pp");
    if (p.length() < 8 || p.length() > 63) return reply(false, "The password needs 8 to 63 characters.");
    cfg.portalPass = p;
    cfg.save();
    reply(true, "Saved. It applies the next time the set-up Wi-Fi opens.");
}

static void onPin() {
    String pin = arg("pin");
    if (pin.length() < 4 || pin.length() > 8) return reply(false, "A SIM PIN has 4 to 8 digits.");
    for (char c : pin) {
        if (!isDigit(c)) return reply(false, "A SIM PIN has digits only.");
    }
    cfg.simPin = pin;
    cfg.save();
    modem.pinRejected = false;
    modem.simReady = false;  // the main loop sets the modem up again with the new PIN
    reply(true, "PIN saved. The device tries it within 15 s.");
}

static void onWifiAdd() {
    String ssid = arg("ssid"), pass = web.arg("pass");
    if (ssid.isEmpty() || ssid.length() > 32) return reply(false, "Give the network's name (up to 32 characters).");
    if (!pass.isEmpty() && (pass.length() < 8 || pass.length() > 63)) {
        return reply(false, "A Wi-Fi password has 8 to 63 characters.");
    }
    for (auto& n : cfg.nets) {
        if (n.ssid == ssid) {
            if (!pass.isEmpty()) n.pass = pass;
            cfg.save();
            wifiChanged();
            return reply(true, pass.isEmpty() ? "\"" + ssid + "\" is already saved." : "Password of \"" + ssid + "\" changed.");
        }
    }
    if (cfg.nets.size() >= MAX_WIFI) return reply(false, "Up to 5 networks: forget one first.");
    cfg.nets.push_back({ssid, pass});
    cfg.save();
    wifiChanged();
    reply(true, "\"" + ssid + "\" saved.");
}

static int indexArg() {
    String i = arg("i");
    int n = i.toInt();
    return i.isEmpty() || n < 0 || n >= (int)cfg.nets.size() ? -1 : n;
}

static void onWifiDel() {
    int i = indexArg();
    if (i < 0) return reply(false, "No such network.");
    String ssid = cfg.nets[i].ssid;
    cfg.nets.erase(cfg.nets.begin() + i);
    if (cfg.wifiLast == i) cfg.wifiLast = 0;
    else if (cfg.wifiLast > i) cfg.wifiLast--;
    cfg.save();
    wifiChanged();
    reply(true, "\"" + ssid + "\" forgotten.");
}

static void onWifiUp() {
    int i = indexArg();
    if (i <= 0) return reply(false, "No such network.");
    std::swap(cfg.nets[i - 1], cfg.nets[i]);
    if (cfg.wifiLast == i) cfg.wifiLast = i - 1;
    else if (cfg.wifiLast == i - 1) cfg.wifiLast = i;
    cfg.save();
    reply(true, "Order saved.");
}

static void onPair() {
    String server = arg("server"), code = arg("code");
    while (server.endsWith("/")) server.remove(server.length() - 1);
    String bad = checkServerAddress(server);
    if (!bad.isEmpty()) return reply(false, "Server address: " + bad);
    bool changed = server != cfg.server;
    cfg.server = server;
    cfg.save();
    if (!code.isEmpty()) {
        bool ok;
        String r = pairNow(code, ok);
        if (ok && why_ == "not set up") closeAt = millis() + 5UL * 60 * 1000;
        return reply(ok, r);
    }
    app.stopped = false;
    if (changed && !cfg.token.isEmpty()) {
        return reply(true, "Address saved. A token from another server is refused: pair again with a code if needed.");
    }
    reply(!cfg.token.isEmpty(), cfg.token.isEmpty() ? "Address saved. Enter a pairing code to pair." : "Address saved.");
}

static void onPause() {
    bool on = arg("on") == "1";
    if (on != cfg.paused) {
        cfg.paused = on;
        cfg.save();
        app.needHello = true;  // tells the server at once
        if (!on && app.serverState == "paused") app.serverState = "connected";
        Serial.println(on ? "[portal] sending paused" : "[portal] sending resumed");
    }
    reply(true, on ? "Paused: no messages are taken until you resume. Reports and received SMS still go to the server."
                   : "Resumed: the device takes messages again.");
}

// Mobile data settings. Turning it on or off, or a new APN while it is on, needs a restart (the modem
// is reset at start and set up again for plain AT or for CMUX).
static bool restartSoon = false;
static uint32_t restartAt = 0;

static void onData() {
    bool on = arg("on") == "1", first = arg("first") == "1";
    String apn = arg("apn");
    int poll = arg("poll").toInt();
    if (apn.length() > 63) return reply(false, "An APN has up to 63 characters.");
    for (char c : apn) {
        if (!isAlphaNumeric(c) && c != '.' && c != '-' && c != '_') return reply(false, "An APN has letters, digits, dots and hyphens only.");
    }
    if (poll < 10 || poll > 600) return reply(false, "Ask the server every 10 to 600 seconds.");
    bool restart = on != cfg.dataOn || (on && apn != cfg.apn);
    cfg.dataOn = on;
    cfg.dataFirst = first;
    cfg.apn = apn;
    cfg.dataPoll = poll;
    cfg.save();
    apiReset();
    if (restart) {
        restartSoon = true;
        restartAt = millis() + 1500;
        return reply(true, on ? "Saved. The device restarts to turn mobile data on (about a minute)."
                              : "Saved. The device restarts to turn mobile data off.");
    }
    reply(true, "Saved.");
}

static void onUnpair() {
    cfg.token = "";
    cfg.alias = "";
    cfg.save();
    app.serverState = "not paired";
    reply(true, "Unpaired. Enter a pairing code to pair again.");
}

static void routes() {
    on("/", HTTP_GET, [] {
        web.sendHeader("Content-Encoding", "gzip");
        web.sendHeader("Cache-Control", "no-store");
        web.send_P(200, "text/html; charset=utf-8", (const char*)PORTAL_GZ, PORTAL_GZ_LEN);
    });
    on("/api/state", HTTP_GET, onState);
    on("/api/sms", HTTP_GET, onSms);
    on("/api/scan", HTTP_GET, onScan);
    on("/api/scan", HTTP_POST, [] {
        WiFi.scanDelete();
        WiFi.scanNetworks(true);
        reply(true, "Searching…");
    });
    on("/api/name", HTTP_POST, onName);
    on("/api/portalpass", HTTP_POST, onPortalPass);
    on("/api/pin", HTTP_POST, onPin);
    on("/api/wifi/add", HTTP_POST, onWifiAdd);
    on("/api/wifi/del", HTTP_POST, onWifiDel);
    on("/api/wifi/up", HTTP_POST, onWifiUp);
    on("/api/pair", HTTP_POST, onPair);
    on("/api/unpair", HTTP_POST, onUnpair);
    on("/api/pause", HTTP_POST, onPause);
    on("/api/data", HTTP_POST, onData);
    on("/api/close", HTTP_POST, [] {
        reply(true, "The set-up Wi-Fi closes now. Hold the BOOT button 5 s to open it again.");
        closeAt = millis() + 2000;
    });
    on("/api/restart", HTTP_POST, [] {
        reply(true, "Restarting…");
        delay(500);
        ESP.restart();
    });
    on("/api/reset", HTTP_POST, [] {
        reply(true, "Settings erased. Restarting…");
        delay(500);
        factoryReset();
    });
    web.onNotFound([] {  // captive portal: every address leads to the page
        web.sendHeader("Location", "http://192.168.4.1/", true);
        web.send(302, "text/plain", "");
    });
    routes_ = true;
}

void portalOpen(const char* why) {
    if (open_) return;
    why_ = why;
    WiFi.mode(WIFI_AP_STA);
    WiFi.softAPConfig(IPAddress(192, 168, 4, 1), IPAddress(192, 168, 4, 1), IPAddress(255, 255, 255, 0));
    WiFi.softAP(apName().c_str(), cfg.portalPass.c_str());
    dns.start(53, "*", IPAddress(192, 168, 4, 1));
    if (!routes_) routes();
    web.begin();
    WiFi.scanNetworks(true);
    open_ = true;
    closeAt = 0;
    lastUse = millis();
    Serial.printf("[portal] open (%s): Wi-Fi %s, http://192.168.4.1/\n", why, apName().c_str());
}

void portalClose() {
    if (!open_) return;
    web.stop();
    dns.stop();
    WiFi.softAPdisconnect(true);
    WiFi.mode(WIFI_STA);
    open_ = false;
    closeAt = 0;
    Serial.println("[portal] closed");
}

bool portalIsOpen() { return open_; }

void portalLoop() {
    if (!open_) return;
    dns.processNextRequest();
    web.handleClient();
    if (closeAt && (int32_t)(millis() - closeAt) >= 0) portalClose();
    if (restartSoon && (int32_t)(millis() - restartAt) >= 0) {
        Serial.println("[portal] mobile data settings changed: restarting");
        ESP.restart();
    }
    if (open_ && idleCloses() && millis() - lastUse > IDLE_CLOSE_MS) {
        Serial.println("[portal] 15 minutes without use");
        portalClose();
    }
    // Opened because Wi-Fi was down: close once it is back and the device is paired.
    if ((why_ == "no Wi-Fi for 10 minutes" || why_ == "no connection for 10 minutes") && online() && !cfg.token.isEmpty()) portalClose();
}
