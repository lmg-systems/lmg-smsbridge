// LMG-smsBridge ESP32 firmware: the board behaves as a sending phone (docs/esp32-firmware.md §6).
#include <Arduino.h>
#include <ArduinoJson.h>
#include <ESPmDNS.h>
#include <Network.h>
#include <PPP.h>
#include <WiFi.h>
#include <esp_task_wdt.h>
#include <time.h>
#include "api.h"
#include "app.h"
#include "board.h"
#include "config.h"
#include "inbound.h"
#include "mobiledata.h"
#include "reports.h"
#include "smslog.h"
#include "sms_pdu.h"

AppState app;
Modem modem;

static volatile bool reportArrived = false;
static volatile bool inboundDue = true;  // look for received SMS on the modem
static uint32_t lastInboundSweep = 0;
static uint32_t backoffMs = 0;
static uint32_t lastRefresh = 0, unregisteredSince = 0, lastHello = 0, lastSend = 0, wifiDownSince = 0;
static int powerCycles = 0;
static int wifiTry = -1;  // index of the network being tried (-1 = none)
static uint32_t wifiTryAt = 0;
static String resetNote;
static uint32_t dataTryAt = 0;  // last attempt to start mobile data

// The connection in use for the server (§6.1). DNS servers are global in lwIP: each network's are kept
// when it gets an address and put back when it becomes the one in use.
enum class Net { NONE, WIFI, DATA };
static Net net = Net::NONE;
static IPAddress wifiDns[2], dataDns[2];

static String appVersion() { return String("esp32-") + FW_VERSION; }

// ---------------------------------------------------------------- background work

void factoryReset() {
    cfg.factoryReset();
    reports::setSendingNote("");
    ESP.restart();
}

static void checkButton() {
    static uint32_t down = 0;
    bool pressed = digitalRead(BOOT_BUTTON) == LOW;
    if (pressed && !down) down = millis();
    if (!pressed && down) {
        uint32_t held = millis() - down;
        down = 0;
        if (held >= 15000) {
            Serial.println("[button] factory reset");
            factoryReset();
        } else if (held >= 5000) {
            portalOpen("button");
        }
    }
}

// Joins the saved networks in turn, starting with the one that worked last, 15 s each.
static void wifiTick() {
    if (cfg.nets.empty()) return;
    if (WiFi.status() == WL_CONNECTED) {
        if (wifiTry >= 0) {
            if (wifiTry != cfg.wifiLast) { cfg.wifiLast = wifiTry; cfg.save(); }
            Serial.printf("[wifi] connected to %s, %s\n", WiFi.SSID().c_str(), WiFi.localIP().toString().c_str());
            wifiTry = -1;
        }
        return;
    }
    if (wifiTry >= 0 && millis() - wifiTryAt < 15000) return;
    int n = (int)cfg.nets.size();
    wifiTry = wifiTry < 0 ? (cfg.wifiLast < n ? cfg.wifiLast : 0) : (wifiTry + 1) % n;
    wifiTryAt = millis();
    WiFi.begin(cfg.nets[wifiTry].ssid.c_str(), cfg.nets[wifiTry].pass.c_str());
}

void wifiChanged() {
    if (cfg.wifiLast >= (int)cfg.nets.size()) cfg.wifiLast = 0;
    bool known = false;
    for (auto& w : cfg.nets) known |= WiFi.status() == WL_CONNECTED && w.ssid == WiFi.SSID();
    if (!known) {
        WiFi.disconnect();
        wifiTry = -1;
        wifiTryAt = 0;
    }
}

static void captureDns(arduino_event_id_t e) {
    if (e == ARDUINO_EVENT_WIFI_STA_GOT_IP) { wifiDns[0] = WiFi.STA.dnsIP(0); wifiDns[1] = WiFi.STA.dnsIP(1); }
    if (e == ARDUINO_EVENT_PPP_GOT_IP) {
        dataDns[0] = PPP.dnsIP(0);
        dataDns[1] = PPP.dnsIP(1);
        Serial.printf("[data] online: %s, DNS %s\n", PPP.localIP().toString().c_str(), dataDns[0].toString().c_str());
    }
    if (e == ARDUINO_EVENT_PPP_LOST_IP) Serial.println("[data] lost the IP address");
}

static Net chooseNet() {
    bool w = WiFi.status() == WL_CONNECTED;
    bool d = cfg.dataOn && mobiledata::up();
    if (cfg.dataFirst) return d ? Net::DATA : w ? Net::WIFI : Net::NONE;
    return w ? Net::WIFI : d ? Net::DATA : Net::NONE;
}

// Makes the chosen network the default route, with its DNS servers.
static void applyNet() {
    Net n = chooseNet();
    if (n != net) {
        Serial.printf("[net] now on %s\n", n == Net::WIFI ? "Wi-Fi" : n == Net::DATA ? "mobile data" : "no connection");
        net = n;
        app.net = n == Net::WIFI ? "Wi-Fi" : n == Net::DATA ? "mobile data" : "";
        apiReset();  // a kept connection belongs to the other network
    }
    if (n == Net::NONE) return;
    NetworkInterface& ifc = n == Net::WIFI ? (NetworkInterface&)WiFi.STA : (NetworkInterface&)PPP;
    IPAddress* dns = n == Net::WIFI ? wifiDns : dataDns;
    if (Network.getDefaultInterface() != &ifc) ifc.setDefault();
    if (dns[0] == IPAddress() && n == Net::DATA) { dns[0] = IPAddress(1, 1, 1, 1); dns[1] = IPAddress(8, 8, 8, 8); }
    if (dns[0] != IPAddress() && ifc.dnsIP(0) != dns[0]) {
        ifc.dnsIP(0, dns[0]);
        if (dns[1] != IPAddress()) ifc.dnsIP(1, dns[1]);
    }
}

bool online() { return net != Net::NONE; }

// Starts mobile data when it is on and the modem is registered; restarts the board when it stays
// without an address (the link cannot be dialled again without leaving CMUX).
static void dataTick() {
    if (!cfg.dataOn) return;
    if (!mobiledata::started()) {
        if (!modem.registered || (dataTryAt && millis() - dataTryAt < 120000)) return;
        dataTryAt = millis();
        String err;
        if (mobiledata::start(modem, cfg.apn, err)) app.dataError = "";
        else {
            app.dataError = err;
            modem.setup(cfg.simPin);
        }
        return;
    }
    bool needed = cfg.dataFirst || WiFi.status() != WL_CONNECTED;
    if (mobiledata::downFor() > (needed ? 5UL : 30UL) * 60 * 1000) {
        Serial.println("[data] no address from the mobile network for too long: restarting the board");
        ESP.restart();
    }
}

// Commands on the USB serial console (physical access only): "portal" opens the set-up page, as
// holding BOOT for 5 s does.
static void checkConsole() {
    static String line;
    while (Serial.available()) {
        char c = (char)Serial.read();
        if (c != '\n' && c != '\r') { if (line.length() < 32) line += c; continue; }
        line.trim();
        if (line == "portal") portalOpen("console");
        else if (!line.isEmpty()) Serial.println("[console] commands: portal");
        line = "";
    }
}

void service() {
    esp_task_wdt_reset();
    checkConsole();
    modem.poll();
    portalLoop();
    checkButton();
    wifiTick();
    applyNet();
    if (!cfg.nets.empty() || cfg.dataOn) {
        if (online()) {
            wifiDownSince = 0;
        } else {
            if (!wifiDownSince) wifiDownSince = millis();
            if (millis() - wifiDownSince > 10UL * 60 * 1000 && !portalIsOpen()) {
                portalOpen(cfg.dataOn ? "no connection for 10 minutes" : "no Wi-Fi for 10 minutes");
            }
        }
    }
}

void waitMs(uint32_t ms) {
    uint32_t t = millis();
    while (millis() - t < ms) {
        service();
        if (reportArrived) return;
        delay(10);
    }
}

bool clockSet() { return time(nullptr) > 1700000000; }

bool connectWifi(uint32_t timeoutMs) {
    if (WiFi.status() == WL_CONNECTED) return true;
    if (cfg.nets.empty()) return false;
    // Called from the portal (inside service()): waits here without calling service() again.
    int n = (int)cfg.nets.size();
    for (int k = 0; k < n; k++) {
        int i = (cfg.wifiLast + k) % n;
        WiFi.begin(cfg.nets[i].ssid.c_str(), cfg.nets[i].pass.c_str());
        uint32_t t = millis();
        while (WiFi.status() != WL_CONNECTED && millis() - t < timeoutMs / n) {
            esp_task_wdt_reset();
            delay(100);
        }
        if (WiFi.status() == WL_CONNECTED) {
            if (i != cfg.wifiLast) { cfg.wifiLast = i; cfg.save(); }
            wifiTry = -1;
            return true;
        }
    }
    return false;
}

String infoLine() {
    // The network, signal, Wi-Fi strength and address go in "network" (§6); this line keeps the rest,
    // the modem first: "A7670E-FASE, up 2 h".
    String s = modem.model.isEmpty() ? String("modem not answering") : modem.model;
    if (!modem.registered) s += ", no mobile network (SIM " + modem.simState + ")";
    uint32_t up = millis() / 1000;
    s += ", up ";
    if (up >= 86400) s += String(up / 86400) + " d ";
    s += String(up / 3600 % 24) + " h";
    if (net == Net::DATA) s += ", on mobile data";
    if (!resetNote.isEmpty()) s += ", " + resetNote;
    return s.substring(0, 255);
}

// ---------------------------------------------------------------- talking to the server

enum Outcome { OK_, RETRY, STOP };

// Common handling of answers that are not 200 (§6 table). Returns what the caller should do.
static Outcome handleHttp(const HttpResult& r) {
    if (r.code == 200) {
        app.lastContact = millis();
        backoffMs = 0;
        return OK_;
    }
    String err = apiErrorText(r);
    if (r.code == 0 || r.code >= 500) {
        app.lastError = err;
        app.serverState = "cannot reach the server";
        backoffMs = backoffMs ? min<uint32_t>(backoffMs * 2, 60000) : 5000;
        Serial.printf("[api] %s, retry in %lu s\n", err.c_str(), (unsigned long)(backoffMs / 1000));
        return RETRY;
    }
    app.lastContact = millis();
    if (r.code == 401) {
        app.lastError = "the server no longer accepts this device (removed or paired again): pair it again";
        app.serverState = "not paired";
        cfg.token = "";
        cfg.save();
        app.stopped = true;
        portalOpen("token refused");
        return STOP;
    }
    if (r.code == 403 && err.startsWith("HTTPS required")) {
        app.lastError = err;
        app.stopped = true;
        portalOpen("https required");
        return STOP;
    }
    if (r.code == 403) {
        app.serverState = "suspended on the server";
        app.lastError = err;
        JsonDocument d;
        int wait = 60;
        if (!deserializeJson(d, r.body) && d["retry_after"].is<int>()) wait = d["retry_after"].as<int>();
        backoffMs = (uint32_t)constrain(wait, 5, 600) * 1000;
        return RETRY;
    }
    if (r.code == 429) {
        app.lastError = err;
        backoffMs = (uint32_t)constrain(r.retryAfter > 0 ? r.retryAfter : 60, 5, 900) * 1000;
        return RETRY;
    }
    if (r.code >= 300 && r.code < 400) {
        String https = cfg.server;
        https.replace("http://", "https://");
        if (cfg.server.startsWith("http://") && r.location.startsWith(https)) {
            Serial.println("[api] the server moved to https://; address updated");
            cfg.server = https;
            cfg.save();
            return RETRY;
        }
        app.lastError = "the server redirects to " + r.location + ": correct the address";
        app.stopped = true;
        portalOpen("redirect");
        return STOP;
    }
    app.lastError = err;
    backoffMs = 30000;
    return RETRY;
}

String pairNow(const String& code, bool& ok) {
    ok = false;
    String bad = checkServerAddress(cfg.server);
    if (!bad.isEmpty()) return "Server address: " + bad;
    if (!online()) {
        if (cfg.nets.empty() && !cfg.dataOn) return "Add a Wi-Fi network first (Wi-Fi tab), or turn mobile data on (Phone tab)";
        if (!connectWifi(20000)) {
            applyNet();
            if (!online()) {
                return cfg.nets.empty() ? "No mobile data connection yet: check the Phone tab"
                                        : "Cannot join a saved Wi-Fi network: check the names and passwords";
            }
        }
        applyNet();
    }
    if (cfg.server.startsWith("https://")) {
        for (int i = 0; i < 100 && !clockSet(); i++) { esp_task_wdt_reset(); delay(100); }
        if (!clockSet()) return "The clock is not set yet (no answer from the time servers); try again in a minute";
    }
    JsonDocument d;
    d["code"] = code;
    d["name"] = cfg.name;
    d["device_key"] = deviceKey;
    d["app_version"] = appVersion();
    String body;
    serializeJson(d, body);
    HttpResult r = apiPost(cfg.server, "/device/v1/pair", body, "");
    if (r.code >= 300 && r.code < 400) return "The server redirects to " + r.location + ": use that address";
    if (r.code != 200) return apiErrorText(r);
    JsonDocument a;
    if (deserializeJson(a, r.body) || !a["token"].is<const char*>()) return "Unexpected answer from the server";
    cfg.token = a["token"].as<String>();
    cfg.alias = a["alias"] | "";
    if (a["name"].is<const char*>()) cfg.name = a["name"].as<String>();
    cfg.save();
    app.stopped = false;
    app.needHello = true;
    app.lastError = "";
    app.lastContact = millis();
    app.serverState = "paired";
    ok = true;
    String as = cfg.alias.isEmpty() ? String("") : " — alias \"" + cfg.alias + "\" on the server";
    return "Paired as \"" + cfg.name + "\"" + as;
}

static bool hello() {
    JsonDocument d;
    d["name"] = cfg.name;
    d["device_key"] = deviceKey;
    d["app_version"] = appVersion();
    d["paused"] = cfg.paused;  // the server shows the device as paused
    String body;
    serializeJson(d, body);
    HttpResult r = apiPost(cfg.server, "/device/v1/hello", body, cfg.token);
    lastHello = millis();
    if (handleHttp(r) != OK_) return false;
    JsonDocument a;
    if (!deserializeJson(a, r.body)) {
        String alias = a["alias"] | "";
        if (alias != cfg.alias) { cfg.alias = alias; cfg.save(); }
        if (a["inbound"].is<bool>()) app.inbound = a["inbound"].as<bool>();
    }
    app.needHello = false;
    app.serverState = cfg.paused ? "paused" : "connected";
    return true;
}

// Sends the waiting reports, oldest first. False = not all sent (do not ask for work).
static bool flushReports() {
    while (!reports::pending().empty()) {
        const Report rep = reports::pending().front();
        JsonDocument d;
        d["status"] = rep.status;
        if (!rep.error.isEmpty()) d["error"] = rep.error;
        String body;
        serializeJson(d, body);
        HttpResult r = apiPost(cfg.server, "/device/v1/messages/" + rep.id + "/status", body, cfg.token);
        if (r.code == 400 || r.code == 404 || r.code == 409) {
            Serial.printf("[report] %s %s dropped (HTTP %d)\n", rep.id.c_str(), rep.status.c_str(), r.code);
            app.lastContact = millis();
            reports::removeFirst();
            continue;
        }
        if (handleHttp(r) != OK_) return false;
        Serial.printf("[report] %s %s\n", rep.id.c_str(), rep.status.c_str());
        reports::removeFirst();
        service();
    }
    return true;
}

// ---------------------------------------------------------------- sending

static void sendMessage(const String& id, const String& to, const String& text) {
    smspdu::Split s = smspdu::split(std::string(text.c_str()));
    reports::setSendingNote(id);
    String status = "sent", error;
    if (!s.ok || s.parts.empty()) {
        status = "failed";
        error = s.ok ? "empty text" : "invalid text";
    } else {
        int total = (int)s.parts.size();
        int ref = cfg.smsRef = (cfg.smsRef + 1) & 0xFF;
        if (total > 1) cfg.save();
        int mr = -1;
        for (int i = 0; i < total; i++) {
            smspdu::Pdu pdu;
            if (!smspdu::buildSubmit(std::string(to.c_str()), s.parts[i], s.gsm, i == total - 1, ref, total, i + 1, pdu)) {
                status = "failed";
                error = "invalid number or text";
                break;
            }
            uint32_t gap = millis() - lastSend;
            if (gap < 1000) delay(1000 - gap);
            String err;
            Modem::Send res = modem.sendPdu(pdu.hex.c_str(), pdu.tpduLen, mr, err);
            lastSend = millis();
            if (res != Modem::SENT) {
                status = "failed";
                error = i > 0 ? err + " (part " + String(i + 1) + " of " + String(total) + ")" : err;
                break;
            }
        }
        if (status == "sent") {
            reports::rememberMr(mr, id);
            app.sentToday += total;
        }
    }
    reports::add(id, status, error);
    reports::setSendingNote("");
    smslog::sent(id, to, text, status);
    Serial.printf("[sms] %s → %s %s%s\n", id.c_str(), status.c_str(), error.c_str(), s.ok ? "" : "");
}

static void onDeliveryReport(int mr, int st) {
    if (st >= 0x20 && st <= 0x3F) return;  // still trying; a final report follows
    String id = reports::idForMr(mr, true);
    if (id.isEmpty()) {
        Serial.printf("[report] delivery report for unknown mr %d\n", mr);
        return;
    }
    smslog::status(id, st < 0x20 ? "delivered" : "undelivered");
    if (st < 0x20) reports::add(id, "delivered");
    else {
        char e[24];
        snprintf(e, sizeof e, "TP-Status 0x%02X", st);
        reports::add(id, "undelivered", e);
    }
    reportArrived = true;
}

// Received SMS: sent to the server, then deleted from the modem once the server has them.
// False = the server could not be reached (do not ask for work now).
static bool forwardInbound() {
    if (millis() - lastInboundSweep > 5UL * 60 * 1000) inboundDue = true;  // in case a +CMTI was missed
    if (!inboundDue || !modem.alive) return true;
    inboundDue = false;
    lastInboundSweep = millis();
    std::vector<InboundSms> list = inbound::collect(modem);
    if (list.empty()) return true;
    for (auto& s : list) smslog::received(s.id, s.fromE164.isEmpty() ? s.from : s.fromE164, s.text);
    if (!app.inbound) {  // forwarding switched off on the server: the messages are dropped, as on Android
        for (auto& s : list) { inbound::remove(modem, s); smslog::status(s.id, "dropped"); }
        Serial.printf("[inbound] %u SMS dropped (forwarding is off for this device)\n", (unsigned)list.size());
        return true;
    }
    for (size_t start = 0; start < list.size(); start += 20) {
        JsonDocument d;
        JsonArray arr = d["messages"].to<JsonArray>();
        size_t end = min(list.size(), start + 20);
        time_t now = time(nullptr);
        for (size_t i = start; i < end; i++) {
            JsonObject o = arr.add<JsonObject>();
            o["id"] = list[i].id;
            o["from"] = list[i].from;
            o["from_e164"] = list[i].fromE164;
            o["text"] = list[i].text;
            o["received_at"] = clockSet() ? (long long)now : list[i].sentAt;
            o["parts"] = list[i].parts;
            o["sim"] = 1;
        }
        String body;
        serializeJson(d, body);
        HttpResult r = apiPost(cfg.server, "/device/v1/inbound", body, cfg.token);
        JsonDocument a;
        bool parsed = !deserializeJson(a, r.body);
        if (parsed && (r.code == 200 || r.code == 429)) {
            int n = 0;
            for (JsonVariant id : a["accepted"].as<JsonArray>()) {
                for (size_t i = start; i < end; i++) {
                    if (list[i].id == id.as<String>()) { inbound::remove(modem, list[i]); smslog::status(list[i].id, "forwarded"); n++; }
                }
            }
            if (a["inbound"].is<bool>()) app.inbound = a["inbound"].as<bool>();
            Serial.printf("[inbound] %d SMS forwarded\n", n);
        }
        if (handleHttp(r) != OK_) {
            inboundDue = true;  // try again after the back-off
            return false;
        }
    }
    return true;
}

// Registration and modem health (§6, §9). True when the modem can send now.
static bool modemReady() {
    if (millis() - lastRefresh > 15000 || lastRefresh == 0) {
        lastRefresh = millis();
        if (!modem.simReady) modem.setup(cfg.simPin);
        else modem.refresh();
        if (modem.registered) {
            unregisteredSince = 0;
            powerCycles = 0;
        } else if (!unregisteredSince) {
            unregisteredSince = millis();
        }
        bool hung = modem.timeoutsInRow >= 3;
        // A power cycle cannot help without a SIM or with a PIN still to be given.
        bool lost = unregisteredSince && millis() - unregisteredSince > 10UL * 60 * 1000 && !modem.pinRejected
                    && modem.simState != "no SIM" && modem.simState != "PIN required";
        if ((hung || lost) && mobiledata::started()) {
            // The modem is in CMUX: a power cycle would lose the link; the board starts it all again.
            Serial.println("[modem] not answering or no network, with mobile data on: restarting the board");
            ESP.restart();
        }
        if (hung || lost) {
            if (++powerCycles > 3) {
                Serial.println("[modem] three power cycles did not help: restarting the board");
                ESP.restart();
            }
            modem.powerCycle();
            modem.timeoutsInRow = 0;
            unregisteredSince = millis();
            modem.setup(cfg.simPin);
        }
        dataTick();
    }
    return modem.registered;
}

// While idle (paused, no mobile network): how often to wait and to say hello.
static uint32_t idleMs() { return net == Net::DATA ? (uint32_t)cfg.dataPoll * 1000 : 5000; }
static uint32_t helloEveryMs() { return net == Net::DATA ? max(60000UL, (uint32_t)cfg.dataPoll * 1000UL) : 60000UL; }

static void askForWork() {
    JsonDocument d;
    d["app_version"] = appVersion();
    d["info"] = infoLine();
    JsonObject n = d["network"].to<JsonObject>();
    n["operator"] = modem.op;
    n["type"] = modem.tech;
    n["signal"] = modem.level();
    if (modem.registered && modem.csq != 99) n["dbm"] = modem.rssiDbm();
    if (net == Net::WIFI) {  // on mobile data the server shows the device without Wi-Fi
        n["wifi_dbm"] = WiFi.RSSI();
        n["wifi_ip"] = WiFi.localIP().toString();
    }
    String body;
    serializeJson(d, body);
    HttpResult r = apiPost(cfg.server, "/device/v1/next", body, cfg.token);
    if (handleHttp(r) != OK_) return;
    resetNote = "";  // told once
    app.serverState = "connected";
    JsonDocument a;
    if (deserializeJson(a, r.body)) {
        backoffMs = 5000;
        return;
    }
    if (a["inbound"].is<bool>()) app.inbound = a["inbound"].as<bool>();
    JsonObject m = a["message"];
    if (m.isNull()) {
        int wait = a["retry_after"] | 5;
        if (net == Net::DATA) wait = max(wait, cfg.dataPoll);  // fewer requests on mobile data
        backoffMs = (uint32_t)constrain(wait, 1, 600) * 1000;
        return;
    }
    sendMessage(m["id"].as<String>(), m["to"].as<String>(), m["text"].as<String>());
    backoffMs = 0;  // report, then ask again at once
}

// ---------------------------------------------------------------- start and loop

void setup() {
    Serial.begin(115200);
    delay(300);
    esp_task_wdt_config_t w = {.timeout_ms = 60000, .idle_core_mask = 0, .trigger_panic = true};
    if (esp_task_wdt_reconfigure(&w) != ESP_OK) esp_task_wdt_init(&w);  // the core usually starts it
    esp_task_wdt_add(NULL);
    pinMode(BOOT_BUTTON, INPUT_PULLUP);

    esp_reset_reason_t rr = esp_reset_reason();
    if (rr == ESP_RST_BROWNOUT) resetNote = "last reset: brownout";
    else if (rr == ESP_RST_TASK_WDT || rr == ESP_RST_INT_WDT || rr == ESP_RST_WDT) resetNote = "last reset: watchdog";
    else if (rr == ESP_RST_PANIC) resetNote = "last reset: crash";
    app.resetReason = resetNote.isEmpty() ? String("") : resetNote.substring(12);

    deviceKey = makeDeviceKey();
    cfg.load();
    String factoryPass = cfg.factoryPass();
    if (cfg.portalPass.isEmpty()) {  // first start, or after a factory reset
        cfg.portalPass = factoryPass;
        cfg.save();
    }
    String suffix = deviceKey.substring(deviceKey.length() - 4);
    // The defaults before 0.3.0 and before 1.1.0 (the LG-smsBridge name); a name the user chose stays.
    if (cfg.name.isEmpty() || cfg.name == "ESP32 " + suffix || cfg.name == "lg-smsbridge-" + suffix) {
        cfg.name = "lmg-smsbridge-" + suffix;
        cfg.save();
    }
    Serial.printf("\nLMG-smsBridge ESP32 %s on %s\n", FW_VERSION, BOARD_NAME);
    Serial.printf("device key: %s\n", deviceKey.c_str());
    // Read by show_password.py after flashing (label for the board). The factory password is printed,
    // not one changed later on the page.
    Serial.printf("configuration Wi-Fi: LMG-smsBridge-%s  password: %s\n",
                  deviceKey.substring(deviceKey.length() - 4).c_str(), factoryPass.c_str());
    if (cfg.portalPass != factoryPass) Serial.println("(the portal password was changed on the page; a factory reset brings this one back)");
    Serial.printf("server: %s  token: %s  reset reason: %d\n", cfg.server.isEmpty() ? "(none)" : cfg.server.c_str(),
                  maskSecret(cfg.token).c_str(), (int)rr);

    reports::load();
    String note = reports::sendingNote();
    if (!note.isEmpty()) {
        Serial.printf("[sms] %s was being sent when the board stopped: reported uncertain\n", note.c_str());
        reports::add(note, "uncertain", "the device restarted while sending");
        reports::setSendingNote("");
    }

    WiFi.persistent(false);
    WiFi.mode(WIFI_STA);
    String host = "lmg-smsbridge-" + deviceKey.substring(deviceKey.length() - 4);
    WiFi.setHostname(host.c_str());
    // http://lmg-smsbridge-xxxx.local/ on the home network (the page answers while the portal is open).
    if (MDNS.begin(host.c_str())) MDNS.addService("http", "tcp", 80);
    WiFi.setAutoReconnect(true);
    wifiTick();
    configTzTime("UTC0", "pool.ntp.org", "time.google.com");
    if ((cfg.nets.empty() && !cfg.dataOn) || cfg.token.isEmpty()) portalOpen("not set up");
    Network.onEvent(captureDns);

    modem.feed = [] { esp_task_wdt_reset(); };
    modem.onReport = onDeliveryReport;
    modem.onSms = [] { inboundDue = true; reportArrived = true; };  // ends a wait: forward it at once
    modem.begin();
    if (modem.powerOn()) {
        modem.setup(cfg.simPin);
        Serial.printf("[modem] %s %s, SIM %s, %s %s, CSQ %d\n", modem.model.c_str(), modem.revision.c_str(),
                      modem.simState.c_str(), modem.tech.c_str(), modem.op.c_str(), modem.csq);
        dataTick();
    }
    lastRefresh = millis();
}

void loop() {
    service();
    reportArrived = false;
    // Not able to work yet: keep the modem state fresh (status page, SIM PIN) and wait.
    if (cfg.token.isEmpty() || app.stopped || cfg.server.isEmpty()) { modemReady(); waitMs(500); return; }
    if (!online()) { app.serverState = cfg.dataOn ? "no connection" : "no Wi-Fi"; modemReady(); waitMs(1000); return; }
    if (cfg.server.startsWith("https://") && !clockSet()) { modemReady(); waitMs(500); return; }

    if (backoffMs) {
        uint32_t b = backoffMs;
        backoffMs = 0;
        waitMs(b);
        if (reportArrived) return;  // a delivery report: send it at once, the loop comes back here
    }
    if (app.needHello && !hello()) return;
    if (!flushReports()) return;
    if (!forwardInbound()) return;
    if (cfg.paused) {
        // Paused by the user: take no messages; reports and received SMS still go, and hello every minute
        // (with "paused": true) keeps the server in touch, as the Android app does.
        app.serverState = "paused";
        modemReady();
        if (millis() - lastHello > helloEveryMs()) hello();
        backoffMs = idleMs();
        return;
    }
    if (!modemReady()) {
        // Not taking work: keep in touch with hello every minute, so the server sees the device.
        app.serverState = "no mobile network";
        if (millis() - lastHello > helloEveryMs()) hello();
        backoffMs = idleMs();
        return;
    }
    askForWork();
}
